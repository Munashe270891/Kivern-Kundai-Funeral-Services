<?php
declare(strict_types=1);

/**
 * ============================================================================
 * File: api/validator.php
 * Project: Kivern & Kundai Funeral Services — Policy Application Backend
 *
 * Purpose:
 *   Validates, normalizes, and sanitizes incoming JSON payloads from the policy
 *   application form, enforces business constraints (plan tiers, family units,
 *   dependent limits, dates, and field lengths), and calculates authoritative
 *   monthly totals, covered member counts, and food allowances on the server.
 *
 * Security & Architecture Notes (OWASP):
 *   - Never trust client-submitted pricing, allowances, or member counts; all
 *     financial and coverage figures are derived server-side from canonical
 *     plan definitions.
 *   - Reject malformed JSON, non-string/unexpected types, control characters,
 *     and whitespace-only strings.
 *   - Return normalized plain strings (without HTML entity encoding) so
 *     downstream sinks handle encoding appropriately for their context:
 *       * Supabase / PostgreSQL: parameterized values via JSON/REST
 *       * Gmail alerts: plain text or escaped HTML
 *       * Browser responses: JSON encoding
 *
 * Maintainer Guide:
 *   - If plan rates, food allowances, family unit limits, or allowed payment
 *     modes change in policy documents, update `kk_plan_catalog()` here AND
 *     keep `database/schema.sql` check constraints aligned.
 * ============================================================================
 */

/**
 * Canonical plan catalog defining authoritative rates and allowances per unit.
 * Each family unit covers up to 5 members.
 *
 * @return array<string, array{
 *     code: string,
 *     name: string,
 *     canonical_value: string,
 *     rate_usd: int,
 *     food_allowance_per_unit: int,
 *     members_per_unit: int
 * }>
 */
function kk_plan_catalog(): array
{
    return [
        'diamond' => [
            'code' => 'diamond',
            'name' => 'Kivern Diamond Plan',
            'canonical_value' => 'Kivern Diamond Plan ($5/pm)',
            'rate_usd' => 5,
            'food_allowance_per_unit' => 0,
            'members_per_unit' => 5,
        ],
        'family' => [
            'code' => 'family',
            'name' => 'Kundai Family Plan',
            'canonical_value' => 'Kundai Family Plan ($7/pm)',
            'rate_usd' => 7,
            'food_allowance_per_unit' => 50,
            'members_per_unit' => 5,
        ],
        'emerald' => [
            'code' => 'emerald',
            'name' => 'Kundai Emerald Plan',
            'canonical_value' => 'Kundai Emerald Plan ($9/pm)',
            'rate_usd' => 9,
            'food_allowance_per_unit' => 100,
            'members_per_unit' => 5,
        ],
    ];
}

/**
 * Allowed payment methods matching the frontend registration options and
 * database check constraints.
 *
 * @return list<string>
 */
function kk_allowed_payment_modes(): array
{
    return [
        'Monthly Cash at Office',
        'EcoCash / Mobile Money',
        'Bank Debit Order / Transfer',
    ];
}

/**
 * Allowed relationships for dependents in a policy application.
 *
 * @return list<string>
 */
function kk_allowed_relationships(): array
{
    return [
        'Spouse',
        'Child',
        'Parent',
        'Extended Family',
    ];
}

/**
 * Cleans a string input: removes ASCII control characters (except standard
 * spaces/newlines which are collapsed), trims leading/trailing whitespace, and
 * normalizes internal runs of whitespace.
 *
 * Note: Intentionally avoids htmlspecialchars() here so stored database rows
 * do not accumulate double-encoded entities like "&amp;".
 */
function kk_clean_text(mixed $value, int $maxLength): string
{
    if (!is_string($value)) {
        return '';
    }

    // Strip ASCII control characters (0x00-0x1F and DEL 0x7F)
    $withoutControl = preg_replace('/[\x00-\x1F\x7F]+/u', ' ', $value);
    $collapsed = preg_replace('/\s+/u', ' ', (string) $withoutControl);
    $trimmed = trim((string) $collapsed);

    if ($trimmed === '') {
        return '';
    }

    if (mb_strlen($trimmed, 'UTF-8') > $maxLength) {
        return mb_substr($trimmed, 0, $maxLength, 'UTF-8');
    }

    return $trimmed;
}

/**
 * Validates an ISO calendar date string in YYYY-MM-DD format and checks that
 * it falls within an allowed historical/current date range.
 *
 * @return array{valid: bool, value: string, error: string}
 */
function kk_validate_date_yyyy_mm_dd(mixed $rawDate, string $label): array
{
    if (!is_string($rawDate)) {
        return ['valid' => false, 'value' => '', 'error' => "{$label} must be a valid date."];
    }

    $dateStr = trim($rawDate);
    if (!preg_match('/^\d{4}-\d{2}-\d{2}$/', $dateStr)) {
        return ['valid' => false, 'value' => '', 'error' => "{$label} must use YYYY-MM-DD format."];
    }

    $dt = DateTimeImmutable::createFromFormat('!Y-m-d', $dateStr);
    $errors = DateTimeImmutable::getLastErrors();
    $hasWarningsOrErrors = is_array($errors) && (($errors['warning_count'] ?? 0) > 0 || ($errors['error_count'] ?? 0) > 0);

    if ($dt === false || $hasWarningsOrErrors || $dt->format('Y-m-d') !== $dateStr) {
        return ['valid' => false, 'value' => '', 'error' => "{$label} is not a real calendar date."];
    }

    $minDate = new DateTimeImmutable('1900-01-01');
    $today = new DateTimeImmutable('today');

    if ($dt < $minDate || $dt > $today) {
        return ['valid' => false, 'value' => '', 'error' => "{$label} must be between 1900-01-01 and today."];
    }

    return ['valid' => true, 'value' => $dateStr, 'error' => ''];
}

/**
 * Resolves a submitted plan identifier/label against the server catalog.
 * Accepts canonical labels (e.g. "Kundai Family Plan ($7/pm)") or plan codes
 * ("diamond", "family", "emerald").
 *
 * @return array{
 *     code: string,
 *     name: string,
 *     canonical_value: string,
 *     rate_usd: int,
 *     food_allowance_per_unit: int,
 *     members_per_unit: int
 * }|null
 */
function kk_resolve_plan(mixed $rawPlan): ?array
{
    if (!is_string($rawPlan)) {
        return null;
    }

    $normalized = strtolower(trim($rawPlan));
    if ($normalized === '') {
        return null;
    }

    $catalog = kk_plan_catalog();

    // Direct match by plan code or canonical label
    if (isset($catalog[$normalized])) {
        return $catalog[$normalized];
    }

    foreach ($catalog as $plan) {
        if (
            $normalized === strtolower($plan['canonical_value']) ||
            $normalized === strtolower($plan['name']) ||
            str_contains($normalized, $plan['code'])
        ) {
            return $plan;
        }
    }

    return null;
}

/**
 * Parses and validates the optional `family_units` field (1 to 10 units).
 * Defaults to 1 unit when omitted so direct modal submissions without an
 * explicit calculator unit count still succeed cleanly.
 *
 * @return array{valid: bool, units: int, error: string}
 */
function kk_validate_family_units(mixed $rawUnits): array
{
    if ($rawUnits === null || $rawUnits === '') {
        return ['valid' => true, 'units' => 1, 'error' => ''];
    }

    if (is_bool($rawUnits) || (!is_int($rawUnits) && !(is_string($rawUnits) && preg_match('/^\d+$/', trim($rawUnits))))) {
        return ['valid' => false, 'units' => 1, 'error' => 'Family units must be a whole number between 1 and 10.'];
    }

    $units = (int) $rawUnits;
    if ($units < 1 || $units > 10) {
        return ['valid' => false, 'units' => 1, 'error' => 'Family units must be between 1 and 10.'];
    }

    return ['valid' => true, 'units' => $units, 'error' => ''];
}

/**
 * Validates and normalizes up to 5 dependent records.
 *
 * @param mixed $rawDependents
 * @return array{
 *     valid: bool,
 *     dependents: list<array{
 *         dependent_order: int,
 *         full_name: string,
 *         relationship: string,
 *         date_of_birth: string,
 *         national_id: ?string
 *     }>,
 *     errors: list<string>
 * }
 */
function kk_validate_dependents(mixed $rawDependents): array
{
    if ($rawDependents === null) {
        return ['valid' => true, 'dependents' => [], 'errors' => []];
    }

    if (!is_array($rawDependents)) {
        return ['valid' => false, 'dependents' => [], 'errors' => ['Dependents must be provided as a list.']];
    }

    if (count($rawDependents) > 5) {
        return ['valid' => false, 'dependents' => [], 'errors' => ['A maximum of 5 dependents is allowed per application.']];
    }

    $allowedRelations = kk_allowed_relationships();
    $cleanDependents = [];
    $errors = [];
    $order = 0;

    foreach (array_values($rawDependents) as $index => $dep) {
        $humanNum = $index + 1;
        if (!is_array($dep)) {
            $errors[] = "Dependent #{$humanNum} format is invalid.";
            continue;
        }

        $fullName = kk_clean_text($dep['name'] ?? ($dep['full_name'] ?? ''), 120);
        if ($fullName === '' || mb_strlen($fullName, 'UTF-8') < 2) {
            $errors[] = "Dependent #{$humanNum} full name is required.";
        }

        $relationship = kk_clean_text($dep['relation'] ?? ($dep['relationship'] ?? ''), 30);
        if (!in_array($relationship, $allowedRelations, true)) {
            $errors[] = "Dependent #{$humanNum} has an invalid relationship.";
        }

        $dobCheck = kk_validate_date_yyyy_mm_dd($dep['dob'] ?? ($dep['date_of_birth'] ?? ''), "Dependent #{$humanNum} date of birth");
        if (!$dobCheck['valid']) {
            $errors[] = $dobCheck['error'];
        }

        $natIdRaw = kk_clean_text($dep['id'] ?? ($dep['national_id'] ?? ''), 30);
        if ($natIdRaw !== '' && mb_strlen($natIdRaw, 'UTF-8') < 5) {
            $errors[] = "Dependent #{$humanNum} National ID must be at least 5 characters when provided.";
        }
        $nationalId = $natIdRaw !== '' ? $natIdRaw : null;

        if (empty($errors)) {
            $order++;
            $cleanDependents[] = [
                'dependent_order' => $order,
                'full_name' => $fullName,
                'relationship' => $relationship,
                'date_of_birth' => $dobCheck['value'],
                'national_id' => $nationalId,
            ];
        }
    }

    if (!empty($errors)) {
        return ['valid' => false, 'dependents' => [], 'errors' => $errors];
    }

    return ['valid' => true, 'dependents' => $cleanDependents, 'errors' => []];
}

/**
 * Main entry point: validates raw decoded JSON payload and builds a normalized
 * application structure with server-calculated totals.
 *
 * @param mixed $payload
 * @return array{
 *     ok: bool,
 *     errors: list<string>,
 *     data?: array<string, mixed>
 * }
 */
function kk_validate_application_payload(mixed $payload): array
{
    if (!is_array($payload)) {
        return ['ok' => false, 'errors' => ['Invalid request payload format.']];
    }

    $errors = [];

    // 1. Plan selection
    $plan = kk_resolve_plan($payload['plan'] ?? '');
    if ($plan === null) {
        $errors[] = 'Please select a valid cover plan.';
    }

    // 2. Payment mode
    $paymentMode = kk_clean_text($payload['paymentMode'] ?? ($payload['payment_mode'] ?? ''), 60);
    if (!in_array($paymentMode, kk_allowed_payment_modes(), true)) {
        $errors[] = 'Please select a valid payment mode.';
    }

    // 3. Family units (1 to 10; defaults to 1)
    $unitsCheck = kk_validate_family_units($payload['familyUnits'] ?? ($payload['family_units'] ?? 1));
    if (!$unitsCheck['valid']) {
        $errors[] = $unitsCheck['error'];
    }

    // 4. Principal member (proposer) fields
    $surname = kk_clean_text($payload['surname'] ?? ($payload['proposer_surname'] ?? ''), 80);
    if ($surname === '' || mb_strlen($surname, 'UTF-8') < 1) {
        $errors[] = 'Principal member surname is required.';
    }

    $firstname = kk_clean_text($payload['firstname'] ?? ($payload['proposer_firstname'] ?? ''), 80);
    if ($firstname === '' || mb_strlen($firstname, 'UTF-8') < 1) {
        $errors[] = 'Principal member first name is required.';
    }

    $nationalId = kk_clean_text($payload['nationalId'] ?? ($payload['proposer_national_id'] ?? ''), 30);
    if ($nationalId === '' || mb_strlen($nationalId, 'UTF-8') < 5) {
        $errors[] = 'A valid National ID number is required (at least 5 characters).';
    }

    $dobCheck = kk_validate_date_yyyy_mm_dd($payload['dob'] ?? ($payload['proposer_dob'] ?? ''), 'Principal member date of birth');
    if (!$dobCheck['valid']) {
        $errors[] = $dobCheck['error'];
    }

    $phone = kk_clean_text($payload['phone'] ?? ($payload['proposer_phone'] ?? ''), 25);
    $phoneDigitsCount = preg_match_all('/\d/', $phone);
    if ($phone === '' || mb_strlen($phone, 'UTF-8') < 7 || $phoneDigitsCount < 7) {
        $errors[] = 'A valid mobile phone number is required.';
    }

    $address = kk_clean_text($payload['address'] ?? ($payload['proposer_address'] ?? ''), 250);
    if ($address === '' || mb_strlen($address, 'UTF-8') < 5) {
        $errors[] = 'Physical residential address is required (at least 5 characters).';
    }

    // 5. Dependents (up to 5)
    $depCheck = kk_validate_dependents($payload['dependents'] ?? []);
    if (!$depCheck['valid']) {
        $errors = array_merge($errors, $depCheck['errors']);
    }

    if (!empty($errors) || $plan === null) {
        return ['ok' => false, 'errors' => $errors];
    }

    // 6. Authoritative server-side calculations (ignores any client-sent totals)
    $units = $unitsCheck['units'];
    $monthlyTotalUsd = (float) ($plan['rate_usd'] * $units);
    $coveredMembersCount = (int) ($plan['members_per_unit'] * $units);
    $foodAllowanceUsd = (float) ($plan['food_allowance_per_unit'] * $units);

    return [
        'ok' => true,
        'errors' => [],
        'data' => [
            'plan_code' => $plan['code'],
            'plan_name' => $plan['name'],
            'plan_display' => $plan['canonical_value'],
            'payment_mode' => $paymentMode,
            'family_units' => $units,
            'covered_members_count' => $coveredMembersCount,
            'monthly_total_usd' => number_format($monthlyTotalUsd, 2, '.', ''),
            'monthly_total_float' => $monthlyTotalUsd,
            'food_allowance_usd' => number_format($foodAllowanceUsd, 2, '.', ''),
            'food_allowance_float' => $foodAllowanceUsd,
            'proposer_surname' => $surname,
            'proposer_firstname' => $firstname,
            'proposer_national_id' => $nationalId,
            'proposer_dob' => $dobCheck['value'],
            'proposer_phone' => $phone,
            'proposer_address' => $address,
            'dependents' => $depCheck['dependents'],
        ],
    ];
}
