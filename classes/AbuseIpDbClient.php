<?php
namespace Grav\Plugin\Botwarden;

/** AbuseIPDB bulk list and deferred reports. Network failures never return an empty success. */
final class AbuseIpDbClient
{
    public int $lastReportStatus = 0;
    private $reportTransport;
    public function __construct(private array $config, ?callable $reportTransport = null)
    {
        $this->reportTransport = $reportTransport;
    }

    /** @return string[] */
    public function fetchBulkBlacklist(int $limit = 10000): array
    {
        if (empty($this->config['api_key'])) {
            throw new \RuntimeException('AbuseIPDB API key is not configured');
        }
        $response = HttpClient::request(
            'GET',
            'https://api.abuseipdb.com/api/v2/blacklist?limit=' . max(1, min($limit, 500000)),
            ['Key: ' . $this->config['api_key'], 'Accept: text/plain']
        );
        return self::parseBlacklist(HttpClient::requireSuccess($response, 'AbuseIPDB'));
    }

    /** Strict validation before changing persistent data. */
    public static function parseBlacklist(string $body): array
    {
        $ips = [];
        foreach (preg_split('/\r\n|\r|\n/', $body) ?: [] as $line) {
            $line = trim($line);
            if ($line === '' || $line[0] === '#') continue;
            if (strlen($line) > 50 || !filter_var($line, FILTER_VALIDATE_IP)) {
                throw new \RuntimeException('AbuseIPDB returned malformed blacklist content');
            }
            $ips[$line] = $line;
        }
        if (!$ips) {
            throw new \RuntimeException('AbuseIPDB returned an empty blacklist; existing list preserved');
        }
        return array_values($ips);
    }

    /** Structured delivery outcome; internal exceptions deliberately propagate. */
    public function reportIp(string $ip, string $path, int $category = 21, int $timeout = 3): array
    {
        $this->lastReportStatus = 0;
        if (trim((string)($this->config['api_key'] ?? '')) === '') {
            return ['state' => 'configuration', 'diagnostics' => []];
        }
        $diagnostics = [];
        try {
            $send = $this->reportTransport ?? HttpClient::request(...);
            $response = $send('POST', 'https://api.abuseipdb.com/api/v2/report',
                ['Key: ' . $this->config['api_key'], 'Accept: application/json', 'Content-Type: application/x-www-form-urlencoded'],
                http_build_query(['ip' => $ip, 'categories' => (string)$category,
                    'comment' => 'Blocked by botWarden. Path: ' . substr($path, 0, 500)]),
                max(1, min(3, $timeout)), true);
            $diagnostics = $response['diagnostics'] ?? HttpClient::diagnostics();
        } catch (\RuntimeException $error) {
            $diagnostics = HttpClient::diagnostics();
            // Only a completed transport failure is an external delivery failure.
            // Missing extensions, initialization errors and programming errors remain scheduler failures.
            if ($this->reportTransport !== null || empty($diagnostics['curl_error'])) throw $error;
            return ['state' => 'temporary', 'diagnostics' => self::safeDiagnostics($diagnostics)];
        }
        $status = $this->lastReportStatus = $response['status'];
        $diagnostics['status'] = $status;
        $state = match (true) {
            $status === 200 => 'delivered',
            $status === 429 => 'rate_limited',
            $status === 0 && !empty($diagnostics['curl_error']), $status === 408, $status === 425, $status >= 500 => 'temporary',
            $status === 401, $status === 403 => 'authentication',
            $status === 422 => 'rejected',
            $status === 400 => 'report_failure',
            default => 'configuration',
        };
        if ($status === 422) {
            $errors = json_decode($response['body'], true)['errors'] ?? [];
            foreach (is_array($errors) ? $errors : [] as $error) {
                // The category is plugin configuration, not a property of an individual queued report.
                if (($error['source']['parameter'] ?? '') === 'categories') $state = 'configuration';
            }
        }
        return ['state' => $state, 'diagnostics' => self::safeDiagnostics($diagnostics)];
    }

    public static function safeDiagnostics(array $detail): array
    {
        // Allow only numeric transport metrics and parseable provider retry information.
        // No response text or arbitrary header values can echo credentials or request data.
        $safe = ['headers' => []];
        foreach (['status', 'curl_error', 'dns_ms', 'connect_ms', 'tls_ms', 'first_byte_ms', 'total_ms'] as $key) {
            if (isset($detail[$key]) && is_numeric($detail[$key]) && is_finite((float)$detail[$key])) {
                $safe[$key] = max(0, (float)$detail[$key]);
            }
        }
        $retry = $detail['headers']['retry-after'] ?? '';
        if (is_string($retry) && strlen($retry) <= 64) {
            if (ctype_digit($retry) && strlen($retry) <= 10) $safe['headers']['retry-after'] = $retry;
            elseif (preg_match('/^[A-Z][a-z]{2}, \d{2} [A-Z][a-z]{2} \d{4} \d{2}:\d{2}:\d{2} GMT$/D', $retry) && strtotime($retry) !== false) {
                $safe['headers']['retry-after'] = $retry;
            }
        }
        $reset = $detail['headers']['x-ratelimit-reset'] ?? '';
        if (is_string($reset) && ctype_digit($reset) && strlen($reset) <= 10) $safe['headers']['x-ratelimit-reset'] = $reset;
        return $safe;
    }
}
