<?php
declare(strict_types=1);

/**
 * ============================================================================
 * File: api/supabase.php
 * Project: Kivern & Kundai Funeral Services — Policy Application Backend
 *
 * Purpose:
 *   Persists validated policy applications and their associated dependents
 *   into Supabase (PostgreSQL) via the Supabase REST API (PostgREST) using
 *   the server-side `service_role` key.
 *
 * Transaction & Rollback Behavior:
 *   PostgREST inserts into separate tables (`policy_applications` and
 *   `policy_dependents`) over HTTP rather than sharing a single SQL transaction
 *   across requests. To avoid orphan applications when dependent inserts fail:
 *     1. Generate a unique human-readable `reference_code` (e.g., KK-20261130-A1B2C3).
 *     2. Insert into `/rest/v1/policy_applications` with `Prefer: return=representation`.
 *     3. Extract the newly created parent `id` (UUID).
 *     4. If there are dependents, insert them into `/rest/v1/policy_dependents`.
 *     5. If dependent insertion fails, delete the parent row (`DELETE /rest/v1/policy_applications?id=eq.<uuid>`)
 *        before returning a safe error so incomplete records are not left behind.
 *
 * Security & OWASP Notes:
 *   - Uses `service_role` only on the server; never expose this key to the browser.
 *   - Enforces TLS certificate verification (`CURLOPT_SSL_VERIFYPEER` & `CURLOPT_SSL_VERIFYHOST`).
 *   - Returns generic, non-sensitive error messages to callers while logging full
 *     diagnostic details internally via `kk_log_internal_error()`.
 * ============================================================================
 */

require_once __DIR__ . '/security.php';

/**
 * Generates a unique, readable policy reference code such as `KK-20261130-8F3A1C`.
 */
function kk_generate_reference_code(): string
{
    $datePart = gmdate('Ymd');
    $randomPart = strtoupper(bin2hex(random_bytes(3))); // 6 hex chars
    return "KK-{$datePart}-{$randomPart}";
}

/**
 * Low-level helper to execute an HTTP request against the Supabase REST API.
 *
 * @param array<string, mixed> $config
 * @param string $method HTTP method (GET, POST, PATCH, DELETE)
 * @param string $pathAndQuery Path starting with `/rest/v1/...`
 * @param array<string, mixed>|list<array<string, mixed>>|null $body
 * @param list<string> $extraHeaders
 * @return array{ok: bool, http_code: int, data: mixed, error: string}
 */
function kk_supabase_request(
    array $config,
    string $method,
    string $pathAndQuery,
    ?array $body = null,
    array $extraHeaders = []
): array {
    $supabaseCfg = $config['supabase'] ?? [];
    $baseUrl = rtrim((string) ($supabaseCfg['url'] ?? ''), '/');
    $serviceKey = (string) ($supabaseCfg['service_role_key'] ?? '');
    $timeoutSec = max(3, (int) ($supabaseCfg['timeout_sec'] ?? 12));

    if ($baseUrl === '' || $serviceKey === '') {
        return [
            'ok' => false,
            'http_code' => 0,
            'data' => null,
            'error' => 'Supabase configuration is incomplete.',
        ];
    }

    if (!function_exists('curl_init')) {
        return [
            'ok' => false,
            'http_code' => 0,
            'data' => null,
            'error' => 'PHP cURL extension is not available.',
        ];
    }

    $url = $baseUrl . $pathAndQuery;
    $headers = array_merge([
        'apikey: ' . $serviceKey,
        'Authorization: Bearer ' . $serviceKey,
        'Content-Type: application/json',
        'Accept: application/json',
    ], $extraHeaders);

    $ch = curl_init($url);
    if ($ch === false) {
        return [
            'ok' => false,
            'http_code' => 0,
            'data' => null,
            'error' => 'Failed to initialize cURL.',
        ];
    }

    $options = [
        CURLOPT_CUSTOMREQUEST => strtoupper($method),
        CURLOPT_RETURNTRANSFER => true,
        CURLOPT_HTTPHEADER => $headers,
        CURLOPT_TIMEOUT => $timeoutSec,
        CURLOPT_CONNECTTIMEOUT => min(5, $timeoutSec),
        CURLOPT_SSL_VERIFYPEER => true,
        CURLOPT_SSL_VERIFYHOST => 2,
    ];

    if ($body !== null) {
        $encoded = json_encode($body, JSON_UNESCAPED_UNICODE);
        if ($encoded === false) {
            curl_close($ch);
            return [
                'ok' => false,
                'http_code' => 0,
                'data' => null,
                'error' => 'Failed to encode JSON payload.',
            ];
        }
        $options[CURLOPT_POSTFIELDS] = $encoded;
    }

    curl_setopt_array($ch, $options);
    $rawResponse = curl_exec($ch);
    $curlErrno = curl_errno($ch);
    $curlError = curl_error($ch);
    $httpCode = (int) curl_getinfo($ch, CURLINFO_RESPONSE_CODE);
    curl_close($ch);

    if ($curlErrno !== 0) {
        return [
            'ok' => false,
            'http_code' => $httpCode,
            'data' => null,
            'error' => "cURL error ({$curlErrno}): {$curlError}",
        ];
    }

    $decoded = null;
    if (is_string($rawResponse) && trim($rawResponse) !== '') {
        $decoded = json_decode($rawResponse, true);
    }

    $isSuccess = $httpCode >= 200 && $httpCode < 300;
    if (!$isSuccess) {
        $detail = is_array($decoded) && isset($decoded['message'])
            ? (string) $decoded['message']
            : (is_string($rawResponse) ? substr(trim($rawResponse), 0, 300) : 'HTTP error');
        return [
            'ok' => false,
            'http_code' => $httpCode,
            'data' => $decoded,
            'error' => "Supabase HTTP {$httpCode}: {$detail}",
        ];
    }

    return [
        'ok' => true,
        'http_code' => $httpCode,
        'data' => $decoded,
        'error' => '',
    ];
}

/**
 * Deletes a parent application row by UUID (used to roll back partial inserts
 * if dependent insertion fails).
 */
function kk_supabase_delete_application(array $config, string $applicationId): void
{
    $encodedId = rawurlencode($applicationId);
    $res = kk_supabase_request(
        $config,
        'DELETE',
        "/rest/v1/policy_applications?id=eq.{$encodedId}",
        null,
        ['Prefer: return=minimal']
    );

    if (!$res['ok']) {
        kk_log_internal_error(
            $config,
            "Rollback failed for application {$applicationId}: {$res['error']}"
        );
    }
}

/**
 * Inserts a validated application and any dependents into Supabase.
 *
 * @param array<string, mixed> $config Server configuration from `api/config.php`
 * @param array<string, mixed> $validatedData Normalized output from `kk_validate_application_payload()`
 * @return array{
 *     ok: bool,
 *     reference_code?: string,
 *     application_id?: string,
 *     error?: string
 * }
 */
function kk_save_application_to_supabase(array $config, array $validatedData): array
{
    $referenceCode = kk_generate_reference_code();
    $ipHash = kk_hash_ip(kk_client_ip(), (string) ($config['ip_salt'] ?? ''));

    $applicationRow = [
        'reference_code' => $referenceCode,
        'plan_code' => $validatedData['plan_code'],
        'plan_name' => $validatedData['plan_name'],
        'payment_mode' => $validatedData['payment_mode'],
        'family_units' => $validatedData['family_units'],
        'covered_members_count' => $validatedData['covered_members_count'],
        'monthly_total_usd' => $validatedData['monthly_total_usd'],
        'food_allowance_usd' => $validatedData['food_allowance_usd'],
        'proposer_surname' => $validatedData['proposer_surname'],
        'proposer_firstname' => $validatedData['proposer_firstname'],
        'proposer_national_id' => $validatedData['proposer_national_id'],
        'proposer_dob' => $validatedData['proposer_dob'],
        'proposer_phone' => $validatedData['proposer_phone'],
        'proposer_address' => $validatedData['proposer_address'],
        'status' => 'pending',
        'sheets_synced' => false,
        'email_notified' => false,
        'client_ip_hash' => $ipHash,
    ];

    // Step 1: Insert parent application and retrieve generated `id`
    $appInsert = kk_supabase_request(
        $config,
        'POST',
        '/rest/v1/policy_applications',
        $applicationRow,
        ['Prefer: return=representation']
    );

    if (!$appInsert['ok'] || !is_array($appInsert['data']) || empty($appInsert['data'][0]['id'])) {
        kk_log_internal_error($config, 'Supabase application insert failed: ' . $appInsert['error']);
        return [
            'ok' => false,
            'error' => 'Could not save your application at this time. Please try again shortly.',
        ];
    }

    $applicationId = (string) $appInsert['data'][0]['id'];
    $dependents = $validatedData['dependents'] ?? [];

    // Step 2: Insert dependents (if any), rolling back parent on failure
    if (!empty($dependents)) {
        $dependentRows = [];
        foreach ($dependents as $dep) {
            $dependentRows[] = [
                'application_id' => $applicationId,
                'dependent_order' => $dep['dependent_order'],
                'full_name' => $dep['full_name'],
                'relationship' => $dep['relationship'],
                'date_of_birth' => $dep['date_of_birth'],
                'national_id' => $dep['national_id'],
            ];
        }

        $depInsert = kk_supabase_request(
            $config,
            'POST',
            '/rest/v1/policy_dependents',
            $dependentRows,
            ['Prefer: return=minimal']
        );

        if (!$depInsert['ok']) {
            kk_log_internal_error(
                $config,
                "Supabase dependent insert failed for application {$applicationId}: {$depInsert['error']}"
            );
            kk_supabase_delete_application($config, $applicationId);
            return [
                'ok' => false,
                'error' => 'Could not save dependent details. Please review your entries and try again.',
            ];
        }
    }

    return [
        'ok' => true,
        'reference_code' => $referenceCode,
        'application_id' => $applicationId,
    ];
}
