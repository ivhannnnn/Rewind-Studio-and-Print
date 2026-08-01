<?php
/**
 * mail_helpers.php — shared outgoing-mail helper.
 *
 * Wraps PHPMailer so callers don't repeat the SMTP boilerplate, and adds a
 * "dev mode" fallback: if SMTP_USERNAME/SMTP_PASSWORD are still the
 * placeholder values from config.php (i.e. nobody has configured real
 * Gmail credentials yet — the common case on a fresh localhost/XAMPP
 * install), we skip the actual send instead of throwing an auth error.
 * The action that triggered the email (contact form, admin reply, etc.)
 * still completes and is saved to the database either way; only the
 * "email was actually delivered" part is skipped.
 *
 * Once real SMTP_USERNAME / SMTP_PASSWORD values are set (env vars or
 * config.php), sending switches on automatically — no code change needed.
 */

require_once __DIR__ . '/config.php';

if (!function_exists('studio_mail_is_configured')) {
    function studio_mail_is_configured(): bool {
        $placeholderUser = 'your_email@gmail.com';
        $placeholderPass = 'your_app_password';

        return SMTP_USERNAME !== ''
            && SMTP_PASSWORD !== ''
            && SMTP_USERNAME !== $placeholderUser
            && SMTP_PASSWORD !== $placeholderPass;
    }
}

if (!function_exists('send_studio_email')) {
    /**
     * @return array{sent: bool, skipped: bool, error: ?string}
     *   sent    — true if the email was actually handed off to SMTP successfully
     *   skipped — true if sending was skipped because SMTP isn't configured yet
     *   error   — PHPMailer's error message, if sending was attempted and failed
     */
    function send_studio_email(string $toEmail, string $toName, string $subject, string $htmlBody, string $altBody): array {
        if (!studio_mail_is_configured()) {
            error_log(
                "[dev mode] Email NOT sent — SMTP_USERNAME/SMTP_PASSWORD still look like placeholders in config.php.\n" .
                "Would have sent to: {$toEmail} <{$toName}>\nSubject: {$subject}\n{$altBody}"
            );
            return ['sent' => false, 'skipped' => true, 'error' => null];
        }

        require_once __DIR__ . '/PHPMailer/src/PHPMailer.php';
        require_once __DIR__ . '/PHPMailer/src/SMTP.php';
        require_once __DIR__ . '/PHPMailer/src/Exception.php';

        $mail = new PHPMailer\PHPMailer\PHPMailer(true);
        try {
            $mail->isSMTP();
            $mail->Host       = SMTP_HOST;
            $mail->SMTPAuth   = true;
            $mail->Username   = SMTP_USERNAME;
            $mail->Password   = SMTP_PASSWORD;
            $mail->SMTPSecure = PHPMailer\PHPMailer\PHPMailer::ENCRYPTION_STARTTLS;
            $mail->Port       = SMTP_PORT;

            $mail->setFrom(SMTP_FROM_EMAIL, SMTP_FROM_NAME);
            $mail->addAddress($toEmail, $toName);
            $mail->Subject = $subject;
            $mail->isHTML(true);
            $mail->Body    = $htmlBody;
            $mail->AltBody = $altBody;
            $mail->send();

            return ['sent' => true, 'skipped' => false, 'error' => null];
        } catch (\Exception $e) {
            error_log("send_studio_email() PHPMailer error: " . $mail->ErrorInfo);
            return ['sent' => false, 'skipped' => false, 'error' => $mail->ErrorInfo];
        }
    }
}
