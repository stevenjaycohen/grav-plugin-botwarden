<?php
namespace Grav\Plugin\Botwarden\Tests;

use Grav\Common\Grav;
use Grav\Plugin\BotwardenPlugin;
use Grav\Plugin\Botwarden\AbuseIpDbClient;
use Grav\Plugin\Botwarden\AbuseReportQueue;
use Grav\Plugin\Botwarden\BotwardenApiController;
use Grav\Plugin\Botwarden\BotwardenDatabase;
use Grav\Plugin\Botwarden\HttpClient;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\Attributes\RunInSeparateProcess;
use PHPUnit\Framework\TestCase;
use SQLite3;

final class AbuseReportingTest extends TestCase
{
    private string $directory;
    private SQLite3 $db;
    private AbuseReportQueue $queue;
    private int $now = 1800000000;

    protected function setUp(): void
    {
        (new \ReflectionProperty(BotwardenDatabase::class, 'instance'))->setValue(null, null);
        $this->directory = sys_get_temp_dir() . '/botwarden_reports_' . bin2hex(random_bytes(8));
        mkdir($this->directory, 0700);
        $this->db = BotwardenDatabase::getInstance($this->directory . '/botwarden');
        $this->queue = new AbuseReportQueue($this->db, fn (): int => $this->now);
    }

    protected function tearDown(): void
    {
        $this->db->close();
        (new \ReflectionProperty(BotwardenDatabase::class, 'instance'))->setValue(null, null);
        foreach (glob($this->directory . '/botwarden/botwarden.sqlite*') as $path) unlink($path);
        rmdir($this->directory . '/botwarden'); rmdir($this->directory);
    }

    private function enqueue(string $path = '/fixture'): void
    {
        BotwardenDatabase::enqueueReport($this->db, '198.51.100.7', $path);
        $this->db->exec('UPDATE report_queue SET queued_at = ' . $this->now);
    }

    private function client(int $status, array $detail = [], string $body = ''): AbuseIpDbClient
    {
        return new AbuseIpDbClient(['api_key' => 'SECRET'], static fn () => [
            'status' => $status, 'body' => $body, 'diagnostics' => $detail]);
    }

    private function meta(string $key): ?string { return BotwardenDatabase::getMeta($this->db, 'reports_' . $key); }

    public static function responses(): iterable
    {
        yield 'success' => [200, 'delivered', [], ''];
        yield 'daily rate limit' => [429, 'rate_limited', [], ''];
        yield 'per-IP rate limit' => [429, 'rate_limited', [], '{"errors":[{"status":429,"source":{"parameter":"ip"}}]}'];
        yield 'timeout' => [0, 'temporary', ['curl_error' => 28], ''];
        yield 'DNS' => [0, 'temporary', ['curl_error' => 6], ''];
        yield 'outage' => [503, 'temporary', [], ''];
        yield 'bad gateway' => [502, 'temporary', [], ''];
        yield 'authentication' => [401, 'authentication', [], 'SECRET'];
        yield 'permission' => [403, 'authentication', [], 'SECRET'];
        yield 'configuration' => [404, 'configuration', [], 'SECRET'];
        yield 'invalid IP' => [422, 'rejected', [], '{"errors":[{"source":{"parameter":"ip"}}]}'];
        yield 'invalid category' => [422, 'configuration', [], '{"errors":[{"source":{"parameter":"categories"}}]}'];
        yield 'report failure' => [400, 'report_failure', [], ''];
    }

    #[DataProvider('responses')]
    public function testProviderClassification(int $status, string $state, array $detail, string $body): void
    {
        $outcome = $this->client($status, $detail, $body)->reportIp('198.51.100.7', '/fixture');
        $this->assertSame($state, $outcome['state']);
        $this->assertStringNotContainsString('SECRET', json_encode($outcome));
    }

    public function testEmptyQueueAndSuccessfulDelivery(): void
    {
        $never = static function () { throw new \LogicException('Unexpected request'); };
        $this->assertSame('idle', $this->queue->flush($never)['state']);
        $this->assertNull($this->meta('last_success'));
        $this->enqueue();
        $result = $this->queue->flush(function ($ip, $path, $category, $timeout): array {
            $this->assertSame(21, $category); $this->assertSame(3, $timeout);
            return $this->client(200)->reportIp($ip, $path);
        });
        $this->assertSame(1, $result['sent']); $this->assertSame(0, $result['pending']);
        $this->assertSame('1', $this->meta('sent')); $this->assertSame((string)$this->now, $this->meta('last_success'));
        $this->assertSame('healthy', $this->queue->state());
    }

    public static function globalFailures(): iterable
    {
        foreach ([429, 503, 401, 403, 404, 0] as $status) yield (string)$status => [$status];
    }

    #[DataProvider('globalFailures')]
    public function testProviderWideFailuresNeverConsumeReportRetries(int $status): void
    {
        $this->enqueue();
        $client = $this->client($status, $status === 0 ? ['curl_error' => 28] : []);
        for ($i = 0; $i < 6; ++$i) {
            $result = $this->queue->flush($client->reportIp(...));
            $this->assertSame('degraded', $result['state']);
            $this->assertSame(1, $result['deferred']); $this->assertSame(1, $result['pending']);
            $this->assertSame(0, $this->db->querySingle('SELECT attempts FROM report_queue'));
            $this->assertSame((string)($i + 1), $this->meta('failed'));
            $this->now = $result['retry_after'];
        }
        $this->assertNull($this->meta('dropped'));
    }

    public function testProviderRetryInstructionsAndRedaction(): void
    {
        $this->enqueue();
        $client = $this->client(429, ['headers' => ['retry-after' => '7200', 'authorization' => 'SECRET',
            'x-request-id' => 'SECRET', 'server' => 'SECRET'], 'body' => 'SECRET', 'curl_error' => 0, 'total_ms' => 2]);
        $result = $this->queue->flush($client->reportIp(...));
        $this->assertSame($this->now + 7200, $result['retry_after']);
        $this->assertStringNotContainsString('SECRET', json_encode($result));
        $this->assertStringNotContainsString('SECRET', json_encode($this->queue->diagnostics()));
        $this->assertStringNotContainsString('SECRET', $this->meta('last_error'));
        $this->now = $result['retry_after'];
        $retry = gmdate('D, d M Y H:i:s', $this->now + 10000) . ' GMT';
        $result = $this->queue->flush($this->client(503, ['headers' => ['retry-after' => $retry]])->reportIp(...));
        $this->assertSame($this->now + 10000, $result['retry_after']);
        $this->now = $result['retry_after'];
        $result = $this->queue->flush($this->client(429, ['headers' => ['x-ratelimit-reset' => (string)($this->now + 15000)]])->reportIp(...));
        $this->assertSame($this->now + 15000, $result['retry_after']);
    }

    public function testUnusableRetryInformationUsesBoundedFallback(): void
    {
        $this->enqueue();
        $result = $this->queue->flush($this->client(503, ['headers' => ['retry-after' => 'SECRET']])->reportIp(...));
        $this->assertSame($this->now + 300, $result['retry_after']);
        $this->assertStringNotContainsString('SECRET', json_encode($result));
    }

    public function testBackoffAndExpiryDoNotRecoverButSuccessfulDeliveryDoes(): void
    {
        $this->enqueue();
        $result = $this->queue->flush($this->client(503)->reportIp(...));
        $this->assertCount(1, $result['events']);
        $result = $this->queue->flush(static function () { throw new \LogicException('Backoff sent'); });
        $this->assertSame('backoff', $result['state']); $this->assertSame([], $result['events']);
        $this->assertSame('degraded: temporary', $result['delivery_state']);
        $this->now += 604800;
        $result = $this->queue->flush(static function () { throw new \LogicException('Expired report sent'); });
        $this->assertSame(1, $result['expired']); $this->assertSame(0, $result['pending']);
        $this->assertSame('degraded: temporary', $result['delivery_state']); $this->assertSame([], $result['events']);
        $this->assertNull($this->meta('last_success'));
        $this->enqueue();
        $result = $this->queue->flush($this->client(200)->reportIp(...));
        $this->assertCount(1, $result['events']);
        $this->assertStringContainsString('recovered', $result['events'][0]['message']);
        $this->assertSame('healthy', $result['delivery_state']);
        $this->assertNotNull($this->meta('last_failure')); $this->assertNotEmpty($this->meta('last_error'));
        $this->assertSame('0', $this->meta('failure_streak'));
    }

    public function testExistingQueueAndBackoffSurviveUpgradeWithoutImpliedRecovery(): void
    {
        $this->enqueue(); $this->db->exec('UPDATE report_queue SET attempts = 3');
        BotwardenDatabase::setMeta($this->db, 'reports_retry_after', (string)($this->now + 7200));
        $result = $this->queue->flush(static function () { throw new \LogicException('Existing backoff ignored'); });
        $this->assertSame('backoff', $result['state']);
        $this->assertSame('degraded: awaiting confirmed submission', $result['delivery_state']);
        $this->assertSame(3, $this->db->querySingle('SELECT attempts FROM report_queue'));
        $this->now += 604800;
        $result = $this->queue->flush(static function () { throw new \LogicException('Expired report sent'); });
        $this->assertSame(1, $result['expired']);
        $this->assertSame('degraded: awaiting confirmed submission', $result['delivery_state']);
        $this->assertSame([], $result['events']);
    }

    public function testContinuingFailureWarningsAreHourly(): void
    {
        $this->enqueue(); $warnings = [];
        foreach ([300, 600, 1200, 2400, 3600] as $delay) {
            $result = $this->queue->flush($this->client(503)->reportIp(...));
            $warnings = array_merge($warnings, $result['events']);
            $this->assertSame($this->now + $delay, $result['retry_after']);
            $this->now += $delay;
        }
        $this->assertCount(2, $warnings);
    }

    public function testInvalidReportDoesNotBlockTheNextValidReport(): void
    {
        $this->enqueue('/invalid'); $this->enqueue('/valid');
        $result = $this->queue->flush(fn ($ip, $path) => $this->client($path === '/invalid' ? 422 : 200)->reportIp($ip, $path));
        $this->assertSame(1, $result['rejected']); $this->assertSame(1, $result['sent']);
        $this->assertSame(0, $result['deferred']); $this->assertSame(0, $result['pending']);
        $this->assertSame('1', $this->meta('dropped')); $this->assertSame('1', $this->meta('rejected'));
    }

    public function testReportSpecificRetryExhaustionIsNotCalledDeferred(): void
    {
        $this->enqueue('/bad');
        for ($i = 0; $i < 4; ++$i) {
            $result = $this->queue->flush($this->client(400)->reportIp(...));
            $this->assertSame(1, $result['deferred']); $this->now = $result['retry_after'];
        }
        $this->enqueue('/valid');
        $result = $this->queue->flush(fn ($ip, $path) => $this->client($path === '/bad' ? 400 : 200)->reportIp($ip, $path));
        $this->assertSame(1, $result['exhausted']); $this->assertSame(0, $result['deferred']);
        $this->assertSame(1, $result['sent']); $this->assertSame('1', $this->meta('exhausted'));
        $this->assertSame('1', $this->meta('dropped')); $this->assertSame('5', $this->meta('failed'));
    }

    public function testLeaseAllowsOneFlusherWhileEnqueueAndMaintenanceRemainSafe(): void
    {
        $this->enqueue();
        $otherDb = new SQLite3($this->directory . '/botwarden/botwarden.sqlite'); $otherDb->enableExceptions(true);
        try {
            $other = new AbuseReportQueue($otherDb, fn (): int => $this->now);
            $calls = 0;
            $result = $this->queue->flush(function () use ($other, $otherDb, &$calls): array {
                $this->assertSame('busy', $other->flush(static function () { throw new \LogicException('Concurrent request'); })['state']);
                $this->assertSame(0, BotwardenDatabase::expireReports($otherDb, $this->now + 1));
                if ($calls++ === 0) {
                    BotwardenDatabase::enqueueReport($otherDb, '198.51.100.8', '/during-send');
                    $otherDb->exec('UPDATE report_queue SET queued_at = ' . $this->now);
                }
                return ['state' => 'delivered'];
            });
            $this->assertSame(2, $result['sent']);
        } finally { $otherDb->close(); }
    }

    public function testLateWorkerCannotAcknowledgeOrReleaseReplacementLease(): void
    {
        $this->enqueue();
        try {
            $this->queue->flush(function (): array {
                BotwardenDatabase::setMeta($this->db, 'reports_flush_owner', 'replacement');
                return ['state' => 'delivered'];
            });
            $this->fail('Expected fencing failure');
        } catch (\RuntimeException $error) { $this->assertStringContainsString('lease changed', $error->getMessage()); }
        $this->assertSame(1, $this->queue->pending()); $this->assertNull($this->meta('sent'));
        $this->assertSame('replacement', $this->meta('flush_owner'));
    }

    public static function atomicFailures(): iterable
    {
        yield 'acknowledgement' => ['sent', 200];
        yield 'failure health' => ['last_failure', 503];
        yield 'rejection' => ['rejected', 422];
        yield 'retry exhaustion' => ['exhausted', 400];
    }

    #[DataProvider('atomicFailures')]
    public function testFailedPersistenceRollsBackQueueAndCounters(string $key, int $status): void
    {
        $this->enqueue();
        $this->db->exec('UPDATE report_queue SET attempts = 4');
        $this->db->exec("CREATE TRIGGER fail_metadata BEFORE INSERT ON metadata WHEN NEW.key = 'reports_" . $key
            . "' BEGIN SELECT RAISE(ABORT, 'synthetic persistence failure'); END");
        try { $this->queue->flush($this->client($status)->reportIp(...)); $this->fail('Persistence error suppressed'); }
        catch (\SQLite3Exception $error) {}
        $this->assertSame(1, $this->queue->pending());
        $this->assertSame(4, $this->db->querySingle('SELECT attempts FROM report_queue'));
        foreach (['failed', 'sent', 'dropped', 'rejected', 'exhausted', 'last_attempt'] as $counter) $this->assertNull($this->meta($counter));
        $this->assertSame('0', $this->meta('flush_until'));
    }

    public function testExpirationCounterFailureRollsBackDeletion(): void
    {
        $this->enqueue(); $this->db->exec('UPDATE report_queue SET queued_at = 1');
        $this->db->exec("CREATE TRIGGER fail_expire BEFORE INSERT ON metadata WHEN NEW.key = 'reports_expired'
            BEGIN SELECT RAISE(ABORT, 'synthetic expiration failure'); END");
        try { BotwardenDatabase::expireReports($this->db); $this->fail('Persistence error suppressed'); }
        catch (\SQLite3Exception $error) {}
        $this->assertSame(1, $this->queue->pending()); $this->assertNull($this->meta('expired'));
    }

    public function testInternalProgrammingErrorsPropagateAndReleaseLease(): void
    {
        $this->enqueue();
        $client = new AbuseIpDbClient(['api_key' => 'SECRET'], static function () { throw new \LogicException('Synthetic programming error'); });
        try { $this->queue->flush($client->reportIp(...)); $this->fail('Internal error suppressed'); }
        catch (\LogicException $error) {}
        $this->assertSame(1, $this->queue->pending()); $this->assertNull($this->meta('failed'));
        $this->assertSame('0', $this->meta('flush_until'));
    }

    public function testMissingCredentialsArePersistentAndActionable(): void
    {
        $this->enqueue();
        $result = $this->queue->flush((new AbuseIpDbClient([]))->reportIp(...));
        $this->assertSame('degraded: configuration', $result['delivery_state']);
        $this->assertStringContainsString('Plugin settings', $this->meta('last_error'));
        $this->assertSame(0, $this->db->querySingle('SELECT attempts FROM report_queue'));
    }

    public function testFlushBudgetLeavesUnattemptedReportsIntact(): void
    {
        for ($i = 0; $i < 201; ++$i) $this->enqueue('/' . $i);
        $result = $this->queue->flush($this->client(200)->reportIp(...));
        $this->assertSame(200, $result['sent']); $this->assertSame(1, $result['pending']);
        $this->assertSame(0, $this->db->querySingle('SELECT attempts FROM report_queue'));
    }

    public function testExpiredLeasePreventsAcknowledgement(): void
    {
        $this->enqueue();
        try {
            $this->queue->flush(function (): array { $this->now += 61; return ['state' => 'delivered']; });
            $this->fail('Expired worker acknowledged report');
        } catch (\RuntimeException $error) { $this->assertStringContainsString('lease changed', $error->getMessage()); }
        $this->assertSame(1, $this->queue->pending()); $this->assertNull($this->meta('sent'));
    }

    public function testStandaloneExhaustionRollbackPreservesAttemptsAndDroppedCounter(): void
    {
        $this->enqueue(); $this->db->exec('UPDATE report_queue SET attempts = 4');
        $this->db->exec("CREATE TRIGGER fail_exhausted BEFORE INSERT ON metadata WHEN NEW.key = 'reports_exhausted'
            BEGIN SELECT RAISE(ABORT, 'synthetic failure'); END");
        $id = (int)$this->db->querySingle('SELECT id FROM report_queue');
        try { BotwardenDatabase::failReport($this->db, $id); $this->fail('Persistence failure suppressed'); }
        catch (\SQLite3Exception $error) {}
        $this->assertSame(4, $this->db->querySingle('SELECT attempts FROM report_queue'));
        $this->assertNull($this->meta('dropped'));
    }

    #[RunInSeparateProcess]
    public function testActualTransportFailureBecomesDeferredDelivery(): void
    {
        require __DIR__ . '/fixtures/AbuseReportingTransport.php';
        $this->enqueue();
        $result = $this->queue->flush((new AbuseIpDbClient(['api_key' => 'SECRET']))->reportIp(...));
        $this->assertSame('degraded', $result['state']); $this->assertSame(1, $result['deferred']);
        $this->assertSame(28.0, $this->queue->diagnostics()['curl_error']);
    }

    public static function internalTransportFailures(): iterable
    {
        yield 'initialization' => ['initialization', \RuntimeException::class];
        yield 'programming' => ['programming', \LogicException::class];
    }

    #[DataProvider('internalTransportFailures')]
    #[RunInSeparateProcess]
    public function testActualTransportInternalFailuresPropagate(string $mode, string $exception): void
    {
        require __DIR__ . '/fixtures/AbuseReportingTransport.php';
        $GLOBALS['abuse_transport_mode'] = $mode;
        $this->enqueue();
        try { $this->queue->flush((new AbuseIpDbClient(['api_key' => 'SECRET']))->reportIp(...)); $this->fail('Internal failure suppressed'); }
        catch (\Throwable $error) { $this->assertInstanceOf($exception, $error); }
        $this->assertNull($this->meta('failed')); $this->assertSame(1, $this->queue->pending());
    }

    public function testSchedulerReturnsNormallyForDeliveryFailureButThrowsOnDatabaseFailure(): void
    {
        $grav = Grav::instance(); $saved = $grav->getArrayCopy();
        $grav['config'] = new class { public function get($key): array { return ['enable_reporting' => true, 'abuseipdb' => []]; } };
        $grav['locator'] = new class($this->directory) {
            public function __construct(private string $directory) {}
            public function findResource(...$args): string { return $this->directory; }
        };
        $grav['log'] = new class { public function warning($message): void {} public function info($message): void {} };
        $this->enqueue();
        ob_start();
        try {
            BotwardenPlugin::taskFlushReports();
            $output = ob_get_contents();
            $this->assertStringContainsString('degraded', $output);
            $this->assertStringContainsString('deferred 1', $output);
            BotwardenDatabase::setMeta($this->db, 'reports_retry_after', '0');
            $this->db->exec("CREATE TRIGGER fail_attempt BEFORE INSERT ON metadata WHEN NEW.key = 'reports_last_attempt'
                BEGIN SELECT RAISE(ABORT, 'synthetic scheduler failure'); END");
            $this->expectException(\SQLite3Exception::class);
            BotwardenPlugin::taskFlushReports();
        } finally { ob_end_clean(); $grav->exchangeArray($saved); }
    }

    #[RunInSeparateProcess]
    public function testDashboardExposesPersistentHealthWithoutFalseRecovery(): void
    {
        $this->enqueue(); $this->queue->flush($this->client(401)->reportIp(...));
        class_alias((new class {})::class, 'Grav\\Plugin\\Api\\Controllers\\AbstractApiController');
        $method = new \ReflectionMethod(BotwardenApiController::class, 'integrationStatus');
        $controller = (new \ReflectionClass(BotwardenApiController::class))->newInstanceWithoutConstructor();
        $status = $method->invoke($controller, ['enable_reporting' => true, 'abuseipdb' => ['api_key' => 'SECRET']], $this->db);
        $this->assertSame('degraded: authentication', $status['report_reporting']);
        $this->assertSame(1, $status['delivery']['reports_pending']);
        $this->assertSame(1, $status['delivery']['reports_failed']);
        $this->assertStringContainsString('Plugin settings', $status['report_error']);
        $this->assertStringNotContainsString('SECRET', json_encode($status));
    }
}
