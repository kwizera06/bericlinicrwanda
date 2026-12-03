<?php
// includes/emailjs.php — send login OTP email through EmailJS REST API (server-side).
// Server-side so the code never reaches the browser; the private key lives in config.local.php (gitignored).
// EmailJS dashboard: Account → Security → enable "Allow EmailJS API for non-browser applications".

if (is_file(__DIR__ . '/../config.local.php')) require_once __DIR__ . '/../config.local.php';

// $templateId null = the OTP template (EMAILJS_TEMPLATE_ID); pass another id for other mails (e.g. invoice links)
function emailjs_send(array $params, ?string $templateId = null): bool {
    if (!defined('EMAILJS_PRIVATE_KEY') || EMAILJS_PRIVATE_KEY === '') {
        error_log('EmailJS: keys missing in system/config.local.php');
        return false;
    }
    $payload = json_encode([
        'service_id'      => defined('EMAILJS_SERVICE_ID') ? EMAILJS_SERVICE_ID : '',
        'template_id'     => $templateId ?: (defined('EMAILJS_TEMPLATE_ID') ? EMAILJS_TEMPLATE_ID : ''),
        'user_id'         => defined('EMAILJS_PUBLIC_KEY') ? EMAILJS_PUBLIC_KEY : '',
        'accessToken'     => EMAILJS_PRIVATE_KEY,
        'template_params' => $params,
    ]);

    if (function_exists('curl_init')) {
        $ch = curl_init('https://api.emailjs.com/api/v1.0/email/send');
        curl_setopt_array($ch, [
            CURLOPT_POST           => true,
            CURLOPT_RETURNTRANSFER => true,
            CURLOPT_CONNECTTIMEOUT => 1,
            CURLOPT_TIMEOUT        => 2,
            CURLOPT_HTTPHEADER     => ['Content-Type: application/json'],
            CURLOPT_POSTFIELDS     => $payload,
        ]);
        $body = curl_exec($ch);
        $code = curl_getinfo($ch, CURLINFO_HTTP_CODE);
        curl_close($ch);
        if ($code !== 200) error_log("EmailJS send failed ($code): $body");
        return $code === 200;
    }

    // Fallback when curl extension is not loaded in PHP
    try {
        $opts = [
            'http' => [
                'method'  => 'POST',
                'header'  => "Content-Type: application/json\r\n",
                'content' => $payload,
                'timeout' => 3,
                'ignore_errors' => true,
            ]
        ];
        $context = stream_context_create($opts);
        $res = @file_get_contents('https://api.emailjs.com/api/v1.0/email/send', false, $context);
        return $res !== false;
    } catch (Throwable $e) {
        error_log('EmailJS stream send error: ' . $e->getMessage());
        return false;
    }
}

// Template for emailed invoice links: EMAILJS_INVOICE_TEMPLATE_ID if the client defined it, else the shared template.
// Template variables: to_email, subject, message, link
function emailjs_invoice_template(): string {
    return defined('EMAILJS_INVOICE_TEMPLATE_ID') && EMAILJS_INVOICE_TEMPLATE_ID !== '' ? EMAILJS_INVOICE_TEMPLATE_ID : (defined('EMAILJS_TEMPLATE_ID') ? EMAILJS_TEMPLATE_ID : '');
}
