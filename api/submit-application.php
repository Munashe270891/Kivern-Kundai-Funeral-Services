<?php
declare(strict_types=1);

/**
 * ============================================================================
 * File: api/submit-application.php
 * Project: Kivern & Kundai Funeral Services — Policy Application Backend
 *
 * Purpose:
 *   Primary HTTP entry point for the online policy registration form.
 *   Supports two actions:
 *     1. `GET /api/submit-application.php`: Initializes a `SameSite=Strict`
 *        session and returns a fresh CSRF token so the frontend can submit
 *        authenticated POST requests.
 *     2. `POST /api/submit-application.php`: Enforces OWASP security controls,
 *        validates and recalculates application figures on the server, saves
 *        the authoritative record to Supabase, triggers best-effort Google
 *        Sheets + Gmail notifications, and returns HTTP `201 Created` with
 *        the generated policy reference ID.
 *
 * Request Lifecycle (POST):
 *   1. Method & Content-Type check (must be POST with `application/json`).
 *   2. Origin / Referer verification (`kk_verify_origin()`).
 *   3. IP-based sliding-window rate limit check (`kk_check_rate_limit()`).
 *   4. Payload size guard (rejects oversized bodies > 32 KB) & JSON decode.
 *   5. Honeypot bot trap check (`company_website` must remain empty).
 *   6. CSRF token check (`X-CSRF-Token` header or `csrf_token` JSON key).
 *   7. Input validation, sanitization, and authoritative server pricing
 *      (`kk_validate_application_payload()`).
 *   8. Primary persistence in Supabase (`kk_save_application_to_supabase()`).
 *   9. Best-effort external syncs:
 *        - Append summary row to Google Sheets (`kk_append_application_to_google_sheet()`).
 *        - Send owner Gmail alert (`kk_send_owner_gmail_alert()`).
 *        - Patch `sheets_synced` / `email_notified` flags in Supabase if either succeeded.
 *  10. Respond `201 Created` with `reference_code` and server-verified estimate.
 *
 * Maintainer Guide:
 *   - All responses are strictly JSON via `kk_send_json()`.
 *   - Never echo raw exceptions or stack traces to the client; internal errors
 *     are written to `app_errors.log` via `kk_log_internal_error()`.
 * ============================================================================
 */

$config = require __DIR__ . '/config.php';
require_once __DIR__ . '/security.php';
require_once __DIR__ . '/validator.php';
require_once __DIR__ . '/supabase.php';
require_once __DIR__ . '/sheets.php';
require_once __DIR__ . '/notify.php';

$method = strtoupper((string) ($_SERVER['REQUEST_METHOD'] ?? 'GET'));

// ----------------------------------------------------------------------------
// 1. GET: Issue CSRF token for same-origin browser sessions
// ----------------------------------------------------------------------------
if ($method === 'GET') {
    if (!kk_verify_origin($config)) {
        kk_send_json(403, [
            'ok' => false,
            'message' => 'Request origin is not permitted.',
        ]);
    }

    $token = kk_get_csrf_token($config);
    kk_send_json(200, [
        'ok' => true,
        'csrf_token' => $token,
    ]);
}

// ----------------------------------------------------------------------------
// 2. Enforce POST method for application submissions
// ----------------------------------------------------------------------------
if ($method !== 'POST') {
    header('Allow: GET, POST');
    kk_send_json(405, [
        'ok' => false,
        'message' => 'Method not allowed.',
    ]);
}

// ----------------------------------------------------------------------------
// 3. Origin, Rate-Limit, and Content-Type Guards (OWASP)
// ----------------------------------------------------------------------------
if (!kk_verify_origin($config)) {
    kk_send_json(403, [
        'ok' => false,
        'message' => 'Request origin is not permitted.',
    ]);
}

if (!kk_check_rate_limit($config, 'policy_submit')) {
    kk_send_json(429, [
        'ok' => false,
        'message' => 'Too many submissions from your connection. Please wait a few minutes and try again.',
    ]);
}

$contentType = strtolower(trim((string) ($_SERVER['CONTENT_TYPE'] ?? '')));
if (!str_contains($contentType, 'application/json')) {
    kk_send_json(415, [
        'ok' => false,
        'message' => 'Unsupported content type. Expected application/json.',
    ]);
}

// ----------------------------------------------------------------------------
// 4. Read & Parse Bounded JSON Body (Max 32 KB)
// ----------------------------------------------------------------------------
$rawBody = file_get_contents('php://input', false, null, 0, 32769);
if ($rawBody === false || $rawBody === '') {
    kk_send_json(400, [
        'ok' => false,
        'message' => 'Request body is empty.',
    ]);
}

if (strlen($rawBody) > 32768) {
    kk_send_json(413, [
        'ok' => false,
        'message' => 'Submitted payload is too large.',
    ]);
}

try {
    $payload = json_decode($rawBody, true, 16, JSON_THROW_ON_ERROR);
} catch (\Throwable) {
    kk_send_json(400, [
        'ok' => false,
        'message' => 'Malformed JSON payload.',
    ]);
}

if (!is_array($payload)) {
    kk_send_json(400, [
        'ok' => false,
        'message' => 'Invalid JSON object.',
    ]);
}

// ----------------------------------------------------------------------------
// 5. Honeypot Check (Silent rejection for automated spam bots)
// ----------------------------------------------------------------------------
if (kk_is_honeypot_triggered($payload, 'company_website')) {
    // Return a generic success-like response so bots do not adapt
    kk_send_json(200, [
        'ok' => true,
        'reference_code' => 'KK-RECEIVED',
        'message' => 'Application received.',
    ]);
}

// ----------------------------------------------------------------------------
// 6. CSRF Token Verification
// ----------------------------------------------------------------------------
$headerCsrf = trim((string) ($_SERVER['HTTP_X_CSRF_TOKEN'] ?? ''));
$bodyCsrf = is_string($payload['csrf_token'] ?? null) ? trim($payload['csrf_token']) : '';
$submittedCsrf = $headerCsrf !== '' ? $headerCsrf : $bodyCsrf;

if (!kk_verify_csrf_token($config, $submittedCsrf)) {
    kk_send_json(403, [
        'ok' => false,
        'message' => 'Security session expired. Please refresh the page and submit again.',
    ]);
}

// ----------------------------------------------------------------------------
// 7. Server-Side Validation & Authoritative Pricing Calculation
// ----------------------------------------------------------------------------
$validation = kk_validate_application_payload($payload);
if (!$validation['ok'] || empty($validation['data'])) {
    kk_send_json(422, [
        'ok' => false,
        'message' => 'Please review the highlighted application fields.',
        'errors' => $validation['errors'],
    ]);
}

$validatedData = $validation['data'];

// ----------------------------------------------------------------------------
// 8. Save Authoritative Record to Supabase (Main Database)
// ----------------------------------------------------------------------------
$saveResult = kk_save_application_to_supabase($config, $validatedData);
if (!$saveResult['ok'] || empty($saveResult['reference_code'])) {
    kk_send_json(502, [
        'ok' => false,
        'message' => $saveResult['error'] ?? 'Unable to record your application right now. Please try again shortly.',
    ]);
}

$referenceCode = (string) $saveResult['reference_code'];
$applicationId = (string) ($saveResult['application_id'] ?? '');

// ----------------------------------------------------------------------------
// 9. Best-Effort External Notifications (Google Sheets & Owner Gmail Alert)
//    Neither integration is allowed to fail an already-saved application.
// ----------------------------------------------------------------------------
$sheetsSynced = false;
$emailNotified = false;

try {
    $sheetsSynced = kk_append_application_to_google_sheet($config, $validatedData, $referenceCode);
} catch (\Throwable $e) {
    kk_log_internal_error($config, "Unexpected Sheets exception for {$referenceCode}: " . $e->getMessage());
}

try {
    $emailNotified = kk_send_owner_gmail_alert($config, $validatedData, $referenceCode);
} catch (\Throwable $e) {
    kk_log_internal_error($config, "Unexpected Gmail exception for {$referenceCode}: " . $e->getMessage());
}

// Update operational sync flags in Supabase when at least one integration succeeded
if ($applicationId !== '' && ($sheetsSynced || $emailNotified)) {
    $encodedId = rawurlencode($applicationId);
    $patchRes = kk_supabase_request(
        $config,
        'PATCH',
        "/rest/v1/policy_applications?id=eq.{$encodedId}",
        [
            'sheets_synced' => $sheetsSynced,
            'email_notified' => $emailNotified,
        ],
        ['Prefer: return=minimal']
    );

    if (!$patchRes['ok']) {
        kk_log_internal_error(
            $config,
            "Failed to update sync flags for {$referenceCode}: {$patchRes['error']}"
        );
    }
}

// ----------------------------------------------------------------------------
// 10. Return HTTP 201 Created with Authoritative Summary
// ----------------------------------------------------------------------------
kk_send_json(201, [
    'ok' => true,
    'reference_code' => $referenceCode,
    'message' => 'Your policy application has been submitted successfully.',
    'summary' => [
        'plan_name' => $validatedData['plan_name'],
        'family_units' => $validatedData['family_units'],
        'covered_members_count' => $validatedData['covered_members_count'],
        'monthly_total_usd' => $validatedData['monthly_total_usd'],
        'food_allowance_usd' => $validatedData['food_allowance_usd'],
        'payment_mode' => $validatedData['payment_mode'],
    ],
]);
