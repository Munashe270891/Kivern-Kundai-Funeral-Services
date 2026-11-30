<?php
declare(strict_types=1);

/**
 * ============================================================================
 * File: api/sheets.php
 * Project: Kivern & Kundai Funeral Services — Policy Application Backend
 *
 * Purpose:
 *   Appends a clean, human-readable summary row for each newly registered
 *   policy application to a Google Sheet so a non-technical business owner
 *   can view and manage applications in a familiar spreadsheet interface.
 *
 * How It Connects to Google Sheets:
 *   - Uses a Google Apps Script Web App webhook URL (`GOOGLE_SHEETS_WEBHOOK_URL`)
 *     configured in `.env`, authenticated with a shared secret token
 *     (`GOOGLE_SHEETS_WEBHOOK_TOKEN`) sent in the JSON payload.
 *   - Why a Webhook? Google Apps Script runs directly under the owner's Google
 *     account with ~15 lines of script (`SpreadsheetApp.getActiveSpreadsheet()`),
 *     requiring zero OAuth token refresh plumbing or Google Cloud service-account
 *     JSON key management on shared PHP hosting.
 *
 * Security & OWASP Notes:
 *   - Spreadsheet Formula Injection Defense: Any string cell starting with
 *     `=`, `+`, `-`, `@`, `\t`, or `\r` is prefixed with a leading single
 *     quote (`'`) so Google Sheets treats it strictly as plain text rather
 *     than an executable formula (important for international `+263...` phone
 *     numbers or user-entered addresses).
 *   - Enforces TLS certificate verification on outbound `cURL` requests.
 *   - Soft Failure: Logs errors internally and returns `false` without
 *     interrupting the applicant's response after Supabase has saved the record.
 *
 * Maintainer Guide (Minimal Google Apps Script Receiver):
 *   In the owner's Google Sheet -> Extensions -> Apps Script:
 *     function doPost(e) {
 *       var body = JSON.parse(e.postData.contents);
 *       if (body.token !== 'YOUR_SECRET_TOKEN') {
 *         return ContentService.createTextOutput(JSON.stringify({ok:false}))
 *           .setMimeType(ContentService.MimeType.JSON);
 *       }
 *       var sheet = SpreadsheetApp.getActiveSpreadsheet().getSheets()[0];
 *       sheet.appendRow(body.row);
 *       return ContentService.createTextOutput(JSON.stringify({ok:true}))
 *         .setMimeType(ContentService.MimeType.JSON);
 *     }
 *   Deploy as Web App -> Execute as: Me -> Who has access: Anyone.
 * ============================================================================
 */

require_once __DIR__ . '/security.php';

/**
 * Neutralizes spreadsheet formula injection by prefixing cells that begin with
 * formula trigger characters (`=`, `+`, `-`, `@`, tab, CR) with an apostrophe.
 */
function kk_escape_sheet_cell(string|int|float $value): string|int|float
{
    if (!is_string($value) || $value === '') {
        return $value;
    }

    $firstChar = $value[0];
    if (in_array($firstChar, ['=', '+', '-', '@', "\t", "\r"], true)) {
        return "'" . $value;
    }

    return $value;
}

/**
 * Formats dependent records into a compact single-cell summary string for
 * easy reading in Google Sheets (e.g. "1. Jane Doe (Spouse, DOB: 1990-05-12)").
 *
 * @param list<array<string, mixed>> $dependents
 */
function kk_format_dependents_summary(array $dependents): string
{
    if (empty($dependents)) {
        return 'None';
    }

    $parts = [];
    foreach ($dependents as $index => $dep) {
        $num = $index + 1;
        $name = (string) ($dep['full_name'] ?? '');
        $rel = (string) ($dep['relationship'] ?? '');
        $dob = (string) ($dep['date_of_birth'] ?? '');
        $id = !empty($dep['national_id']) ? ', ID: ' . $dep['national_id'] : '';
        $parts[] = "{$num}. {$name} ({$rel}, DOB: {$dob}{$id})";
    }

    return implode(' | ', $parts);
}

/**
 * Appends a summary row for a saved policy application to Google Sheets.
 *
 * @param array<string, mixed> $config Configuration array from `api/config.php`
 * @param array<string, mixed> $validatedData Normalized application data from `api/validator.php`
 * @param string $referenceCode Unique policy reference code from `api/supabase.php`
 * @return bool True if Google Sheets confirmed row append, false otherwise
 */
function kk_append_application_to_google_sheet(array $config, array $validatedData, string $referenceCode): bool
{
    $sheetsCfg = $config['sheets'] ?? [];
    if (empty($sheetsCfg['enabled'])) {
        return false;
    }

    $webhookUrl = trim((string) ($sheetsCfg['webhook_url'] ?? ''));
    $webhookToken = (string) ($sheetsCfg['webhook_token'] ?? '');
    $timeoutSec = max(3, (int) ($sheetsCfg['timeout_sec'] ?? 10));

    if ($webhookUrl === '' || !filter_var($webhookUrl, FILTER_VALIDATE_URL)) {
        kk_log_internal_error($config, 'Google Sheets sync skipped: GOOGLE_SHEETS_WEBHOOK_URL is missing or invalid.');
        return false;
    }

    if (!function_exists('curl_init')) {
        kk_log_internal_error($config, 'Google Sheets sync skipped: PHP cURL extension is unavailable.');
        return false;
    }

    $dependents = is_array($validatedData['dependents'] ?? null) ? $validatedData['dependents'] : [];
    $applicantName = trim(($validatedData['proposer_firstname'] ?? '') . ' ' . ($validatedData['proposer_surname'] ?? ''));

    // Ordered columns matching the owner's spreadsheet header row
    $rawRow = [
        gmdate('Y-m-d H:i:s') . ' UTC',                     // Col A: Timestamp
        $referenceCode,                                      // Col B: Reference ID
        $applicantName,                                      // Col C: Principal Member Name
        (string) ($validatedData['proposer_national_id'] ?? ''), // Col D: National ID
        (string) ($validatedData['proposer_dob'] ?? ''),     // Col E: Date of Birth
        (string) ($validatedData['proposer_phone'] ?? ''),   // Col F: Phone Number
        (string) ($validatedData['proposer_address'] ?? ''), // Col G: Residential Address
        (string) ($validatedData['plan_name'] ?? ''),        // Col H: Selected Plan
        (int) ($validatedData['family_units'] ?? 1),         // Col I: Family Units
        (int) ($validatedData['covered_members_count'] ?? 5),// Col J: Covered Members
        '$' . (string) ($validatedData['monthly_total_usd'] ?? '0.00'), // Col K: Monthly Premium
        '$' . (string) ($validatedData['food_allowance_usd'] ?? '0.00'),// Col L: Food Allowance
        (string) ($validatedData['payment_mode'] ?? ''),     // Col M: Payment Mode
        count($dependents),                                  // Col N: Dependents Count
        kk_format_dependents_summary($dependents),           // Col O: Dependents Details
        'Pending Review',                                    // Col P: Initial Status
    ];

    $safeRow = array_map('kk_escape_sheet_cell', $rawRow);

    $payload = json_encode([
        'token' => $webhookToken,
        'reference_code' => $referenceCode,
        'row' => $safeRow,
    ], JSON_UNESCAPED_UNICODE);

    if ($payload === false) {
        kk_log_internal_error($config, "Google Sheets JSON encoding failed for {$referenceCode}.");
        return false;
    }

    $ch = curl_init($webhookUrl);
    if ($ch === false) {
        kk_log_internal_error($config, "Google Sheets cURL init failed for {$referenceCode}.");
        return false;
    }

    // Apps Script web apps respond with a 302 redirect on POST; FOLLOWLOCATION
    // handles the redirect while preserving the response body.
    curl_setopt_array($ch, [
        CURLOPT_POST => true,
        CURLOPT_POSTFIELDS => $payload,
        CURLOPT_RETURNTRANSFER => true,
        CURLOPT_FOLLOWLOCATION => true,
        CURLOPT_MAXREDIRS => 3,
        CURLOPT_HTTPHEADER => [
            'Content-Type: application/json; charset=utf-8',
            'Accept: application/json',
        ],
        CURLOPT_TIMEOUT => $timeoutSec,
        CURLOPT_CONNECTTIMEOUT => min(5, $timeoutSec),
        CURLOPT_SSL_VERIFYPEER => true,
        CURLOPT_SSL_VERIFYHOST => 2,
    ]);

    $rawResponse = curl_exec($ch);
    $curlErrno = curl_errno($ch);
    $curlError = curl_error($ch);
    $httpCode = (int) curl_getinfo($ch, CURLINFO_RESPONSE_CODE);
    curl_close($ch);

    if ($curlErrno !== 0) {
        kk_log_internal_error(
            $config,
            "Google Sheets cURL error for {$referenceCode} ({$curlErrno}): {$curlError}"
        );
        return false;
    }

    if ($httpCode < 200 || $httpCode >= 300) {
        kk_log_internal_error(
            $config,
            "Google Sheets HTTP {$httpCode} for {$referenceCode}."
        );
        return false;
    }

    if (is_string($rawResponse) && trim($rawResponse) !== '') {
        $decoded = json_decode($rawResponse, true);
        if (is_array($decoded) && array_key_exists('ok', $decoded) && $decoded['ok'] !== true) {
            kk_log_internal_error(
                $config,
                "Google Sheets webhook rejected payload for {$referenceCode}."
            );
            return false;
        }
    }

    return true;
}
