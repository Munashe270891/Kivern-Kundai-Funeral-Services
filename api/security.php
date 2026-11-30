<?php
declare(strict_types=1);

/**
 * Kivern & Kundai Funeral Services - OWASP Security & JSON Helpers
 */

function kk_send_json(int $statusCode, array $payload): never
{
    http_response_code($statusCode);
    header('Content-Type: application/json; charset=utf-8');
    header('X-Content-Type-Options: nosniff');
    header('Cache-Control: no-store, no-cache, must-revalidate');
    echo json_encode($payload, JSON_UNESCAPED_UNICODE | JSON_THROW_ON_ERROR);
    exit;
}

function kk_start_secure_session(array $config): void
{
    if (session_status() === PHP_SESSION_ACTIVE) {
        return;
    }

    $isHttps = (!empty($_SERVER['HTTPS']) && $_SERVER['HTTPS'] !== 'off')
        || (($_SERVER['SERVER_PORT'] ?? '') === '443')
        || (strtolower($_SERVER['HTTP_X_FORWARDED_PROTO'] ?? '') === 'https');

    session_set_cookie_params([
        'lifetime' => 0,
        'path' => '/',
        'domain' => '',
        'secure' => $isHttps,
        'httponly' => true,
        'samesite' => 'Strict',
    ]);

    session_start();
}

function kk_get_csrf_token(array $config): string
{
    kk_start_secure_session($config);
    if (empty($_SESSION['kk_csrf_token']) || !is_string($_SESSION['kk_csrf_token'])) {
        $_SESSION['kk_csrf_token'] = bin2hex(random_bytes(32));
    }
    return $_SESSION['kk_csrf_token'];
}

function kk_verify_csrf_token(array $config, ?string $submittedToken): bool
{
    kk_start_secure_session($config);
    $expected = $_SESSION['kk_csrf_token'] ?? '';
    if (!is_string($expected) || $expected === '' || !is_string($submittedToken) || $submittedToken === '') {
        return false;
    }
    return hash_equals($expected, $submittedToken);
}

function kk_verify_origin(array $config): bool
{
    $allowedOrigins = $config['allowed_origins'] ?? [];
    $origin = trim((string) ($_SERVER['HTTP_ORIGIN'] ?? ''));
    $referer = trim((string) ($_SERVER['HTTP_REFERER'] ?? ''));

    $candidate = '';
    if ($origin !== '') {
        $candidate = rtrim($origin, '/');
    } elseif ($referer !== '') {
        $parts = parse_url($referer);
        if (!empty($parts['scheme']) && !empty($parts['host'])) {
            $port = isset($parts['port']) ? ':' . $parts['port'] : '';
            $candidate = $parts['scheme'] . '://' . $parts['host'] . $port;
        }
    }

    if ($candidate === '') {
        // Same-origin non-CORS browser requests often omit Origin; allow if no allowlist blocks it
        return empty($allowedOrigins);
    }

    if (!empty($allowedOrigins)) {
        return in_array($candidate, $allowedOrigins, true);
    }

    $host = trim((string) ($_SERVER['HTTP_HOST'] ?? ''));
    if ($host === '') {
        return false;
    }

    $isHttps = (!empty($_SERVER['HTTPS']) && $_SERVER['HTTPS'] !== 'off')
        || (strtolower($_SERVER['HTTP_X_FORWARDED_PROTO'] ?? '') === 'https');
    $expectedOrigin = ($isHttps ? 'https://' : 'http://') . $host;

    return hash_equals(strtolower($expectedOrigin), strtolower($candidate));
}

function kk_is_honeypot_triggered(array $input, string $fieldName = 'company_website'): bool
{
    if (!array_key_exists($fieldName, $input)) {
        return false;
    }
    $val = $input[$fieldName];
    return is_string($val) && trim($val) !== '';
}

function kk_client_ip(): string
{
    $remoteAddr = trim((string) ($_SERVER['REMOTE_ADDR'] ?? '0.0.0.0'));
    return filter_var($remoteAddr, FILTER_VALIDATE_IP) ? $remoteAddr : '0.0.0.0';
}

function kk_hash_ip(string $ip, string $salt = ''): string
{
    return hash('sha256', $salt . '|' . $ip);
}

function kk_check_rate_limit(array $config, string $bucket = 'apply'): bool
{
    $storageDir = (string) ($config['storage_dir'] ?? '');
    if ($storageDir === '' || !is_dir($storageDir)) {
        return true;
    }

    $maxRequests = max(1, (int) ($config['rate_limit_max'] ?? 10));
    $windowSec = max(10, (int) ($config['rate_limit_window'] ?? 600));
    $ipHash = kk_hash_ip(kk_client_ip(), (string) ($config['ip_salt'] ?? ''));
    $filePath = rtrim($storageDir, '/\\') . '/rl_' . preg_replace('/[^a-zA-Z0-9_-]/', '', $bucket) . '_' . substr($ipHash, 0, 24) . '.json';

    $handle = @fopen($filePath, 'c+');
    if ($handle === false) {
        return true;
    }

    try {
        if (!flock($handle, LOCK_EX)) {
            return true;
        }

        $now = time();
        $raw = stream_get_contents($handle);
        $timestamps = [];
        if (is_string($raw) && $raw !== '') {
            $decoded = json_decode($raw, true);
            if (is_array($decoded)) {
                foreach ($decoded as $ts) {
                    if (is_int($ts) && ($now - $ts) < $windowSec) {
                        $timestamps[] = $ts;
                    }
                }
            }
        }

        if (count($timestamps) >= $maxRequests) {
            flock($handle, LOCK_UN);
            return false;
        }

        $timestamps[] = $now;
        ftruncate($handle, 0);
        rewind($handle);
        fwrite($handle, json_encode($timestamps, JSON_THROW_ON_ERROR));
        fflush($handle);
        flock($handle, LOCK_UN);
        return true;
    } finally {
        fclose($handle);
    }
}

function kk_log_internal_error(array $config, string $message): void
{
    $storageDir = (string) ($config['storage_dir'] ?? '');
    $entry = '[' . gmdate('c') . '] ' . $message . PHP_EOL;
    if ($storageDir !== '' && is_dir($storageDir)) {
        @file_put_contents(rtrim($storageDir, '/\\') . '/app_errors.log', $entry, FILE_APPEND | LOCK_EX);
    } else {
        error_log($message);
    }
}
