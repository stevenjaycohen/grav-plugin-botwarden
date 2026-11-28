<?php
namespace Grav\Plugin\Botwarden;

use SQLite3;
use Throwable;

/** AbuseIPDB delivery uses the Known Agents fenced lease and persistent health convention. */
final class AbuseReportQueue
{
    private $clock;

    public function __construct(private SQLite3 $db, ?callable $clock = null)
    {
        $db->enableExceptions(true);
        $this->clock = $clock ?? time(...);
    }

    public function pending(): int { return (int)$this->db->querySingle('SELECT COUNT(*) FROM report_queue'); }
    private function meta(string $key): ?string { return BotwardenDatabase::getMeta($this->db, 'reports_' . $key); }
    private function set(string $key, string|int $value): void { BotwardenDatabase::setMeta($this->db, 'reports_' . $key, (string)$value); }
    private function add(string $key, int $amount = 1): void { BotwardenDatabase::incrementMeta($this->db, 'reports_' . $key, $amount); }

    public function diagnostics(): array
    {
        $detail = json_decode($this->meta('last_diagnostics') ?? '{}', true);
        return AbuseIpDbClient::safeDiagnostics(is_array($detail) ? $detail : []);
    }

    public function state(): string
    {
        if ($state = $this->meta('state')) return $state;
        // Older versions persisted backoff without delivery health or a success timestamp.
        if ((int)$this->meta('retry_after') > 0) return 'degraded: awaiting confirmed submission';
        return $this->meta('last_success') ? 'healthy' : ($this->pending() ? 'queued for scheduled delivery' : 'waiting for reports');
    }

    /** $send returns a classified outcome. Internal exceptions propagate to the scheduler. */
    public function flush(callable $send): array
    {
        $result = ['state' => 'idle', 'sent' => 0, 'failed' => 0, 'deferred' => 0,
            'rejected' => 0, 'exhausted' => 0, 'expired' => 0, 'events' => []];
        $owner = bin2hex(random_bytes(16));
        $claimed = $this->transaction(function () use ($owner, &$result): bool {
            $now = ($this->clock)();
            if ((int)$this->meta('flush_until') > $now) { $result['state'] = 'busy'; return false; }
            $result['expired'] = BotwardenDatabase::expireReports($this->db, $now);
            if ((int)$this->meta('retry_after') > $now) { $result['state'] = 'backoff'; return false; }
            $this->set('flush_owner', $owner); $this->set('flush_until', $now + 60);
            return true;
        });
        if ($claimed) {
            $deadline = microtime(true) + 20;
            try {
                for ($attempt = 0; $attempt < 200 && ($remaining = (int)floor($deadline - microtime(true))) >= 1; ++$attempt) {
                    $rows = $this->transaction(function () use ($owner, &$result): array {
                        $this->requireOwner($owner);
                        $result['expired'] += BotwardenDatabase::expireReports($this->db, ($this->clock)(), $owner);
                        return BotwardenDatabase::getPendingReports($this->db, 1);
                    });
                    if (!$rows) break;
                    $row = $rows[0];
                    // No write lock is held while performing the bounded provider request.
                    $outcome = $send($row['ip'], $row['path'], 21, min(3, $remaining));
                    if (!is_array($outcome) || !in_array($outcome['state'] ?? '',
                        ['delivered', 'rate_limited', 'temporary', 'authentication', 'configuration', 'rejected', 'report_failure'], true)) {
                        throw new \UnexpectedValueException('Invalid AbuseIPDB delivery outcome');
                    }
                    $state = $outcome['state'];
                    $detail = AbuseIpDbClient::safeDiagnostics($outcome['diagnostics'] ?? []);
                    $this->transaction(function () use ($owner, $row, $state, $detail, &$result): void {
                        $this->requireOwner($owner);
                        $now = ($this->clock)();
                        $this->set('last_attempt', $now);
                        if ($state === 'delivered') {
                            $this->remove((int)$row['id']); $this->add('sent');
                            if ((int)$this->meta('failure_streak')) {
                                $result['events'][] = ['level' => 'info', 'message' => '[botWarden] AbuseIPDB report delivery recovered after '
                                    . max(0, $now - (int)$this->meta('outage_started')) . 's and '
                                    . $this->meta('failure_streak') . ' failed delivery attempt(s)'];
                            }
                            foreach (['failure_streak', 'retry_after', 'outage_started', 'last_warning'] as $key) $this->set($key, 0);
                            $this->set('last_success', $now); $this->set('state', 'healthy');
                            ++$result['sent']; $result['state'] = 'delivered';
                            return;
                        }
                        ++$result['failed']; $this->add('failed');
                        $streak = (int)$this->meta('failure_streak') + 1;
                        $this->set('failure_streak', $streak); $this->set('last_failure', $now);
                        $this->set('last_diagnostics', json_encode($detail, JSON_THROW_ON_ERROR));
                        $this->set('state', 'degraded: ' . $state);
                        $error = match ($state) {
                            'authentication' => 'Check the AbuseIPDB API key and reporting permissions in Plugin settings.',
                            'configuration' => 'Check the AbuseIPDB API key, account access and report configuration in Plugin settings.',
                            'rejected' => 'Provider rejected an invalid individual report; report dropped.',
                            'report_failure' => 'Provider could not process an individual report.',
                            'rate_limited' => 'Provider rate limit; queued reports retained.',
                            default => 'Temporary provider or network failure; queued reports retained.',
                        };
                        $error .= ' HTTP ' . (int)($detail['status'] ?? 0) . '; transport code ' . (int)($detail['curl_error'] ?? 0);
                        $this->set('last_error', $error);
                        if ($streak === 1) $this->set('outage_started', $now);
                        $dropped = false;
                        if ($state === 'rejected') {
                            $this->remove((int)$row['id']); $this->add('rejected'); $this->add('dropped');
                            ++$result['rejected']; $dropped = true;
                        } elseif ($state === 'report_failure') {
                            $dropped = BotwardenDatabase::failReport($this->db, (int)$row['id']);
                            if ($dropped) ++$result['exhausted'];
                        }
                        $delay = 0;
                        if (!$dropped) {
                            ++$result['deferred'];
                            $delay = min(3600, ($state === 'rate_limited' ? 3600 : 300) * (2 ** min(4, $streak - 1)));
                            $retry = $detail['headers']['retry-after'] ?? '';
                            if ($retry !== '') {
                                $seconds = ctype_digit($retry) ? (int)$retry : max(0, (strtotime($retry) ?: $now) - $now);
                                // Honor usable provider instructions; the queue's retention still applies.
                                if ($seconds > 0) $delay = $seconds;
                            }
                            $reset = (int)($detail['headers']['x-ratelimit-reset'] ?? 0);
                            if ($state === 'rate_limited' && $reset > $now) $delay = max($delay, $reset - $now);
                            $this->set('retry_after', $now + $delay);
                        }
                        if ($dropped) $this->set('retry_after', 0);
                        if ($streak === 1 || $now - (int)$this->meta('last_warning') >= 3600) {
                            $this->set('last_warning', $now);
                            $result['events'][] = ['level' => 'warning', 'message' => '[botWarden] AbuseIPDB report delivery failed: '
                                . $error . '; ' . $streak . ' failed delivery attempt(s), ' . $this->pending()
                                . ' reports retained; retry in ' . $delay . 's; diagnostics=' . json_encode($detail, JSON_THROW_ON_ERROR)];
                        }
                        $result['state'] = 'degraded';
                    });
                    // Permanently rejected/exhausted reports must not block later valid rows.
                    if ($result['deferred']) break;
                }
            } finally {
                $this->transaction(function () use ($owner): void {
                    if ($this->meta('flush_owner') === $owner) {
                        $this->set('flush_owner', ''); $this->set('flush_until', 0);
                    }
                });
            }
        }
        return $result + ['pending' => $this->pending(), 'retry_after' => (int)$this->meta('retry_after'), 'delivery_state' => $this->state()];
    }

    private function remove(int $id): void
    {
        BotwardenDatabase::deleteReport($this->db, $id);
        if ($this->db->changes() !== 1) throw new \RuntimeException('Queued report disappeared before acknowledgement');
    }

    private function requireOwner(string $owner): void
    {
        if ($this->meta('flush_owner') !== $owner || (int)$this->meta('flush_until') <= ($this->clock)()) {
            throw new \RuntimeException('AbuseIPDB delivery lease changed; reports retained');
        }
    }

    private function transaction(callable $operation): mixed
    {
        $this->db->busyTimeout(100); $active = false;
        try {
            $this->db->exec('BEGIN IMMEDIATE'); $active = true;
            $result = $operation(); $this->db->exec('COMMIT'); $active = false;
            return $result;
        } catch (Throwable $error) { if ($active) $this->db->exec('ROLLBACK'); throw $error; }
        finally { $this->db->busyTimeout(5000); }
    }
}
