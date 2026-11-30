<?php
declare(strict_types=1);

/**
 * ============================================================================
 * File: api/notify.php
 * Project: Kivern & Kundai Funeral Services — Policy Application Backend
 *
 * Purpose:
 *   Sends a fast, concise email notification to the business owner's Gmail
 *   inbox whenever a new policy application is saved in Supabase.
 *
 * Delivery Strategy:
 *   1. Primary: PHPMailer over authenticated SMTP (recommended for Gmail using
 *      an App Password on port 587 STARTTLS or 465 SMTPS).
 *   2. Fallback: PHP's built-in `mail()` function if Composer / PHPMailer is
 *      not installed on the server.
 *
 * Privacy & Security (OWASP):
 *   - Data Minimization in Email: Standard email is not end-to-end encrypted.
 *     This alert intentionally omits the full National ID number, residential
 *     address, and dependent PII, instructing the owner to look up full
 *     details in Supabase or Google Sheets using the Reference ID.
 *   - Header Injection Protection: Strips CR/LF characters from subject and
 *     header fields before passing them to mail transport.
 *   - Soft Failure: Never throws uncaught exceptions or halts API responses;
 *     failures are logged to `app_errors.log` via `kk_log_internal_error()`.
 *
 * Maintainer Guide:
 *   - To enable Gmail SMTP, install PHPMailer (`composer require phpmailer/phpmailer`)
 *     in the project root (or `api/`) and set `GMAIL_NOTIFY_ENABLED=true`,
 *     `OWNER_GMAIL_ADDRESS`, `SMTP_USER`, and `SMTP_PASS` (16-char Google App
 *     Password) in your `.env` file outside the web root.
 * ============================================================================
 */

require_once __DIR__ . '/security.php';

// Load Composer autoloader if available (checks project root first, then /api)
$composerPaths = [
    dirname(__DIR__) . '/vendor/autoload.php',
    __DIR__ . '/vendor/autoload.php',
];
foreach ($composerPaths as $autoloadPath) {
    if (is_file($autoloadPath)) {
        require_once $autoloadPath;
        break;
    }
}

/**
 * Strips carriage returns and line feeds to prevent email header injection.
 */
function kk_sanitize_mail_header(string $value): string
{
    return trim(str_replace(["\r", "\n", "\0"], ' ', $value));
}

/**
 * Masks a National ID so only the last 3 characters are shown in alerts
 * (e.g. "63-123456-A-63" -> "***-63").
 */
function kk_mask_national_id(string $nationalId): string
{
    $clean = trim($nationalId);
    $len = mb_strlen($clean, 'UTF-8');
    if ($len <= 3) {
        return '***';
    }
    return '***' . mb_substr($clean, -3, null, 'UTF-8');
}

/**
 * Sends an application alert email to the configured owner Gmail address.
 *
 * @param array<string, mixed> $config Configuration array from `api/config.php`
 * @param array<string, mixed> $validatedData Normalized application data from `api/validator.php`
 * @param string $referenceCode Unique policy reference code from `api/supabase.php`
 * @return bool True if the notification was handed off to SMTP/mail(), false otherwise
 */
function kk_send_owner_gmail_alert(array $config, array $validatedData, string $referenceCode): bool
{
    $mailCfg = $config['mail'] ?? [];
    if (empty($mailCfg['enabled'])) {
        return false;
    }

    $ownerEmail = kk_sanitize_mail_header((string) ($mailCfg['owner_email'] ?? ''));
    if ($ownerEmail === '' || !filter_var($ownerEmail, FILTER_VALIDATE_EMAIL)) {
        kk_log_internal_error($config, 'Gmail alert skipped: OWNER_GMAIL_ADDRESS is missing or invalid.');
        return false;
    }

    $fromEmail = kk_sanitize_mail_header((string) ($mailCfg['from_email'] ?? ''));
    if ($fromEmail === '' || !filter_var($fromEmail, FILTER_VALIDATE_EMAIL)) {
        $smtpUser = kk_sanitize_mail_header((string) ($mailCfg['smtp_user'] ?? ''));
        $fromEmail = filter_var($smtpUser, FILTER_VALIDATE_EMAIL) ? $smtpUser : $ownerEmail;
    }
    $fromName = kk_sanitize_mail_header((string) ($mailCfg['from_name'] ?? 'Kivern & Kundai Funeral Services'));

    // Build concise summary fields (intentionally avoiding full National ID / address)
    $applicantName = trim(($validatedData['proposer_firstname'] ?? '') . ' ' . ($validatedData['proposer_surname'] ?? ''));
    $planName = (string) ($validatedData['plan_name'] ?? 'Selected Plan');
    $monthlyTotal = (string) ($validatedData['monthly_total_usd'] ?? '0.00');
    $familyUnits = (int) ($validatedData['family_units'] ?? 1);
    $coveredMembers = (int) ($validatedData['covered_members_count'] ?? 5);
    $dependentsCount = is_array($validatedData['dependents'] ?? null) ? count($validatedData['dependents']) : 0;
    $phone = (string) ($validatedData['proposer_phone'] ?? 'N/A');
    $paymentMode = (string) ($validatedData['payment_mode'] ?? 'N/A');
    $maskedId = kk_mask_national_id((string) ($validatedData['proposer_national_id'] ?? ''));
    $submittedAt = gmdate('Y-m-d H:i') . ' UTC';

    $subject = kk_sanitize_mail_header(
        "New Policy Application [{$referenceCode}] - {$applicantName} ({$planName})"
    );

    $bodyLines = [
        'KIVERN & KUNDAI FUNERAL SERVICES',
        'New Online Policy Application Received',
        '--------------------------------------------------',
        "Reference ID:      {$referenceCode}",
        "Applicant Name:    {$applicantName}",
        "National ID:       {$maskedId} (full ID stored in Supabase/Sheet)",
        "Phone Number:      {$phone}",
        "Selected Plan:     {$planName}",
        "Monthly Total:     \${$monthlyTotal} USD ({$familyUnits} unit(s), up to {$coveredMembers} members)",
        "Payment Mode:      {$paymentMode}",
        "Dependents Listed: {$dependentsCount}",
        "Submitted At:      {$submittedAt}",
        '--------------------------------------------------',
        'Please review the full record in your Policy Applications Google Sheet or Supabase dashboard.',
    ];
    $plainBody = implode("\r\n", $bodyLines);

    // Path A: PHPMailer via authenticated SMTP (preferred for Gmail reliability)
    if (class_exists(\PHPMailer\PHPMailer\PHPMailer::class)) {
        try {
            $mailer = new \PHPMailer\PHPMailer\PHPMailer(true);
            $mailer->CharSet = 'UTF-8';
            $mailer->isSMTP();
            $mailer->Host = (string) ($mailCfg['smtp_host'] ?? 'smtp.gmail.com');
            $mailer->Port = (int) ($mailCfg['smtp_port'] ?? 587);
            $mailer->Timeout = 10;

            $smtpUser = (string) ($mailCfg['smtp_user'] ?? '');
            $smtpPass = (string) ($mailCfg['smtp_pass'] ?? '');
            if ($smtpUser !== '' && $smtpPass !== '') {
                $mailer->SMTPAuth = true;
                $mailer->Username = $smtpUser;
                $mailer->Password = $smtpPass;
                $mailer->SMTPSecure = ($mailer->Port === 465)
                    ? \PHPMailer\PHPMailer\PHPMailer::ENCRYPTION_SMTPS
                    : \PHPMailer\PHPMailer\PHPMailer::ENCRYPTION_STARTTLS;
            }

            $mailer->setFrom($fromEmail, $fromName);
            $mailer->addAddress($ownerEmail);
            $mailer->Subject = $subject;
            $mailer->Body = $plainBody;
            $mailer->isHTML(false);

            return $mailer->send();
        } catch (\Throwable $e) {
            kk_log_internal_error($config, "PHPMailer alert failed for {$referenceCode}: " . $e->getMessage());
            return false;
        }
    }

    // Path B: Native PHP mail() fallback when PHPMailer is not installed
    $headers = [
        'MIME-Version: 1.0',
        'Content-Type: text/plain; charset=UTF-8',
        "From: {$fromName} <{$fromEmail}>",
        "Reply-To: {$fromEmail}",
        'X-Mailer: PHP/' . PHP_VERSION,
    ];

    $sent = @mail($ownerEmail, $subject, $plainBody, implode("\r\n", $headers));
    if (!$sent) {
        kk_log_internal_error($config, "Native mail() alert failed for {$referenceCode}.");
    }

    return $sent;
}
