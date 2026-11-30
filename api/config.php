<?php
declare(strict_types=1);

/**
 * Kivern & Kundai Funeral Services - Server Configuration & .env Loader
 */

function kk_load_env_file(string $envPath): void
{
    if (!is_file($envPath) || !is_readable($envPath)) {
        return;
    }

    $lines = file($envPath, FILE_IGNORE_NEW_LINES | FILE_SKIP_EMPTY_LINES);
    if ($lines === false) {
        return;
    }

    foreach ($lines as $line) {
        $trimmed = trim($line);
        if ($trimmed === '' || str_starts_with($trimmed, '#')) {
            continue;
        }

        if (str_starts_with($trimmed, 'export ')) {
            $trimmed = trim(substr($trimmed, 7));
        }

        $parts = explode('=', $trimmed, 2);
        if (count($parts) !== 2) {
            continue;
        }

        $key = trim($parts[0]);
        $val = trim($parts[1]);

        if (!preg_match('/^[A-Z0-9_]+$/', $key)) {
            continue;
        }

        if (
            (str_starts_with($val, '"') && str_ends_with($val, '"')) ||
            (str_starts_with($val, "'") && str_ends_with($val, "'"))
        ) {
            $val = substr($val, 1, -1);
        }

        if (getenv($key) === false && !array_key_exists($key, $_ENV)) {
            putenv($key . '=' . $val);
            $_ENV[$key] = $val;
        }
    }
}

function kk_env(string $key, string $default = ''): string
{
    if (array_key_exists($key, $_ENV) && is_string($_ENV[$key])) {
        return $_ENV[$key];
    }
    $val = getenv($key);
    return $val !== false ? $val : $default;
}

// Default: two levels above /api/ (outside public_html / web root), overrideable via KK_ENV_PATH
$defaultEnvPath = dirname(__DIR__, 2) . '/.env';
$configuredEnvPath = getenv('KK_ENV_PATH');
$envPath = ($configuredEnvPath !== false && $configuredEnvPath !== '') ? $configuredEnvPath : $defaultEnvPath;
kk_load_env_file($envPath);

// Non-public state/rate-limit/log directory (outside /api/ if possible, fallback to sys_get_temp_dir())
$defaultStorageDir = dirname(__DIR__, 2) . '/kk_storage';
$storageDir = kk_env('KK_STORAGE_DIR', $defaultStorageDir);
if (!is_dir($storageDir) && !@mkdir($storageDir, 0700, true) && !is_dir($storageDir)) {
    $storageDir = rtrim(sys_get_temp_dir(), '/\\') . '/kk_funeral_storage';
    if (!is_dir($storageDir)) {
        @mkdir($storageDir, 0700, true);
    }
}

return [
    'app_env' => kk_env('APP_ENV', 'production'),
    'allowed_origins' => array_values(array_filter(array_map(
        'trim',
        explode(',', kk_env('ALLOWED_ORIGINS', ''))
    ))),
    'storage_dir' => $storageDir,
    'rate_limit_max' => max(1, (int) kk_env('RATE_LIMIT_MAX', '10')),
    'rate_limit_window' => max(10, (int) kk_env('RATE_LIMIT_WINDOW_SEC', '600')),
    'ip_salt' => kk_env('IP_HASH_SALT', ''),

    'supabase' => [
        'url' => rtrim(kk_env('SUPABASE_URL', ''), '/'),
        'service_role_key' => kk_env('SUPABASE_SERVICE_ROLE_KEY', ''),
        'timeout_sec' => max(3, (int) kk_env('SUPABASE_TIMEOUT_SEC', '12')),
    ],

    'sheets' => [
        'enabled' => filter_var(kk_env('GOOGLE_SHEETS_ENABLED', 'false'), FILTER_VALIDATE_BOOL),
        'webhook_url' => kk_env('GOOGLE_SHEETS_WEBHOOK_URL', ''),
        'webhook_token' => kk_env('GOOGLE_SHEETS_WEBHOOK_TOKEN', ''),
        'timeout_sec' => max(3, (int) kk_env('GOOGLE_SHEETS_TIMEOUT_SEC', '10')),
    ],

    'mail' => [
        'enabled' => filter_var(kk_env('GMAIL_NOTIFY_ENABLED', 'false'), FILTER_VALIDATE_BOOL),
        'owner_email' => kk_env('OWNER_GMAIL_ADDRESS', ''),
        'from_email' => kk_env('MAIL_FROM_ADDRESS', ''),
        'from_name' => kk_env('MAIL_FROM_NAME', 'Kivern & Kundai Funeral Services'),
        'smtp_host' => kk_env('SMTP_HOST', 'smtp.gmail.com'),
        'smtp_port' => (int) kk_env('SMTP_PORT', '587'),
        'smtp_user' => kk_env('SMTP_USER', ''),
        'smtp_pass' => kk_env('SMTP_PASS', ''),
    ],
];
