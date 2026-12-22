<?php
declare(strict_types=1);

define('MFS_RECEIPT_ADMIN', true);
require dirname(__DIR__) . '/form/api.php';
header('X-Robots-Tag: noindex, nofollow');
header('X-Content-Type-Options: nosniff');
header('Cache-Control: private, no-store, max-age=0');

function donationAmount(string $value): int {
    if (!preg_match('/^([0-9]{1,9})(?:\.([0-9]{1,2}))?$/D', $value, $parts)) {
        throw new FormError('Enter a valid donation amount with up to two decimal places.');
    }
    $paise = (int) $parts[1] * 100 + (int) str_pad($parts[2] ?? '', 2, '0');
    if (!$paise) throw new FormError('Enter a donation amount greater than zero.');
    return $paise;
}

function deliverDonationReceipt(string $recipient, string $name, string $reference, int $paise,
    string $utr, string $proof, array $config): void {
    $amount = number_format($paise / 100, 2, '.', ',');
    $greeting = 'Dear ' . preg_replace('/\s+/u', ' ', $name) . ',';
    $intro = 'Thank you for supporting Miles for Smiles. We’ve received your donation submission.';
    $details = [
        "Donation reference: $reference",
        "Amount submitted: ₹$amount",
        'Payment screenshot: Attached to this email',
    ];
    if ($utr !== '') $details[] = "UPI transaction reference: $utr";
    $faqUrl = ORIGIN . '/#questions';
    $help = 'For questions, email ' . SENDER . ' and include your donation reference.';
    $plain = implode("\n", [$greeting, '', $intro, '', 'DONATION DETAILS', ...$details, '',
        "Event FAQs: $faqUrl", '', $help, '', MAIL_FOOTER]);
    sendMail($recipient, "Miles for Smiles donation received | $reference", $plain,
        $config['mailbox_id'], $config['mail_api_token'],
        receiptHtml($greeting, $intro, ['Donation details'=>$details], $faqUrl, $help), [[
            'filename'=>"$reference-payment-screenshot.webp",
            'contentType'=>'image/webp',
            'content'=>base64_encode($proof),
        ]]);
}

if (PHP_SAPI === 'cli' && defined('MFS_DONATION_CLI') && MFS_DONATION_CLI === true) return;

$db = null;
$requestId = bin2hex(random_bytes(16));
$action = 'request';

try {
    $method = $_SERVER['REQUEST_METHOD'] ?? '';
    if (!in_array($method, ['GET', 'POST'], true)) throw new FormError('Method not allowed.', 405);
    if ($method === 'POST' && ($_SERVER['HTTP_ORIGIN'] ?? '') !== ORIGIN) {
        throw new FormError('Open the form on the event website.', 403);
    }
    if ((int) ($_SERVER['CONTENT_LENGTH'] ?? 0) > 5 * 1024 * 1024) throw new FormError('Upload an image up to 4 MB.', 413);
    if (!function_exists('curl_init') || !function_exists('imagewebp') || !extension_loaded('fileinfo')) {
        throw new FormError('Donations are temporarily unavailable.', 503);
    }
    [$private, $db, $key] = storage();
    $config = json_decode(file_get_contents($private . '/config.json'), true, 16, JSON_THROW_ON_ERROR);
    foreach (['turnstile_site_key', 'turnstile_secret', 'payee', 'mailbox_id', 'mail_api_token'] as $setting) {
        if (!is_string($config[$setting] ?? null) || trim($config[$setting]) === '') {
            throw new FormError('Donations are temporarily unavailable.', 503);
        }
    }
    if (($config['open'] ?? false) !== true || !is_file(dirname(__DIR__) . '/form/' . PAYMENT_QR)) {
        throw new FormError('Donations are temporarily unavailable.', 503);
    }
    $db->exec("CREATE TABLE IF NOT EXISTS donations (
        reference TEXT PRIMARY KEY,
        submitted_at INTEGER NOT NULL,
        amount_paise INTEGER NOT NULL CHECK (amount_paise > 0),
        payload BLOB NOT NULL,
        proof BLOB NOT NULL,
        proof_key TEXT NOT NULL UNIQUE,
        payment_status TEXT NOT NULL DEFAULT 'pending_review'
    )");
    ini_set('session.use_strict_mode', '1');
    ini_set('session.use_only_cookies', '1');
    ini_set('session.save_path', $private);
    ini_set('session.gc_maxlifetime', '3600');
    session_name('MilesDonation');
    session_set_cookie_params(['path'=>'/donate/', 'secure'=>true, 'httponly'=>true, 'samesite'=>'Strict']);
    if (!session_start()) throw new RuntimeException('Session initialization failed.');
    $_SESSION['csrf'] ??= bin2hex(random_bytes(32));
    if ($method === 'GET') {
        respond(['csrf'=>$_SESSION['csrf'], 'turnstileSiteKey'=>$config['turnstile_site_key']]);
    }
    if (!hash_equals($_SESSION['csrf'], field($_POST, 'csrf', 64))) throw new FormError('Reload the page and try again.', 403);
    $action = choice($_POST, 'action', ['send','verify','submit']);
    $recipient = email($_POST);
    $emailKey = hash_hmac('sha256', 'email:' . $recipient, $key);

    if ($action === 'send') {
        if (($_SESSION['last_send'] ?? 0) + 60 > time()) throw new FormError('Wait one minute before requesting another code.', 429);
        $ip = hash_hmac('sha256', 'ip:' . ($_SERVER['REMOTE_ADDR'] ?? ''), $key);
        rate($db, 'challenge:origin:' . $ip, 300, 100);
        validateTurnstile(field($_POST, 'turnstile', 2048), $config['turnstile_secret']);
        rate($db, 'send:email:' . $emailKey, 3600, 4);
        rate($db, 'send:origin:' . $ip, 300, 75);
        rate($db, 'send:global', 60, 40);
        $_SESSION['last_send'] = time();
        unset($_SESSION['verified'], $_SESSION['otp'], $_SESSION['receipt']);
        $code = str_pad((string) random_int(0, 999999), 6, '0', STR_PAD_LEFT);
        [$plain, $html] = otpMessage($code);
        sendMail($recipient, 'Your Miles for Smiles donation verification code', $plain,
            $config['mailbox_id'], $config['mail_api_token'], $html);
        $_SESSION['otp'] = ['email'=>$emailKey, 'hash'=>hash_hmac('sha256', $emailKey . ':' . $code, $key),
            'expires'=>time() + 600, 'attempts'=>0];
        audit($db, $requestId, 'donation_send', 'sent', 200);
        respond(['sent'=>true]);
    }

    if ($action === 'verify') {
        rate($db, 'verify:email:' . $emailKey, 900, 20);
        $otp = $_SESSION['otp'] ?? [];
        if (($otp['email'] ?? '') !== $emailKey || ($otp['expires'] ?? 0) < time() || ($otp['attempts'] ?? 5) >= 5) {
            throw new FormError('Go back and request a fresh verification code.');
        }
        $_SESSION['otp']['attempts']++;
        $code = field($_POST, 'code', 6);
        if (!preg_match('/^[0-9]{6}$/D', $code) || !hash_equals($otp['hash'], hash_hmac('sha256', $emailKey . ':' . $code, $key))) {
            throw new FormError('The code did not match. Check your email and try again.');
        }
        if (!session_regenerate_id(true)) throw new RuntimeException('Session renewal failed.');
        unset($_SESSION['otp']);
        $_SESSION['verified'] = ['email'=>$emailKey, 'expires'=>time() + 3600];
        audit($db, $requestId, 'donation_verify', 'verified', 200);
        respond(['upi'=>PAYMENT_UPI, 'payee'=>$config['payee'], 'qr'=>'../form/' . PAYMENT_QR]);
    }

    $receipt = $_SESSION['receipt'] ?? [];
    if (($receipt['email'] ?? '') === $emailKey) respond($receipt['result']);
    if (($_SESSION['verified']['email'] ?? '') !== $emailKey || ($_SESSION['verified']['expires'] ?? 0) < time()) {
        throw new FormError('Verify your email before submitting a donation.', 403);
    }
    rate($db, 'donation:email:' . $emailKey, 900, 10);
    $name = field($_POST, 'name', 100);
    $mobile = field($_POST, 'phone', 24, false) === '' ? '' : phone($_POST, 'phone');
    $paise = donationAmount(field($_POST, 'amount', 12));
    $utr = field($_POST, 'utr', 12, false);
    if ($utr !== '' && !preg_match('/^[0-9]{12}$/D', $utr)) throw new FormError('Enter the 12-digit UPI reference or leave it blank.');
    if (($_POST['privacy'] ?? '') !== 'on') throw new FormError('Acknowledge the privacy notice before submitting.');
    $proof = picture($_FILES['proof'] ?? []);
    $proofKey = hash_hmac('sha256', $proof, $key);
    $reference = 'MFS-D-' . strtoupper(bin2hex(random_bytes(5)));
    $payload = encrypted(json_encode(['name'=>$name, 'email'=>$recipient, 'phone'=>$mobile, 'upiReference'=>$utr], JSON_THROW_ON_ERROR), $key);
    $sealedProof = encrypted($proof, $key);
    $stmt = $db->prepare('INSERT INTO donations(reference,submitted_at,amount_paise,payload,proof,proof_key)
        SELECT ?,?,?,?,?,? WHERE NOT EXISTS (SELECT 1 FROM registrations WHERE proof_key = ?)
        AND NOT EXISTS (SELECT 1 FROM replaced_payment_proofs WHERE proof_key = ?)
        ON CONFLICT(proof_key) DO NOTHING');
    $stmt->bindValue(1, $reference);
    $stmt->bindValue(2, time(), PDO::PARAM_INT);
    $stmt->bindValue(3, $paise, PDO::PARAM_INT);
    $stmt->bindValue(4, $payload, PDO::PARAM_LOB);
    $stmt->bindValue(5, $sealedProof, PDO::PARAM_LOB);
    $stmt->bindValue(6, $proofKey);
    $stmt->bindValue(7, $proofKey);
    $stmt->bindValue(8, $proofKey);
    $stmt->execute();
    if ($stmt->rowCount() !== 1) throw new FormError('This screenshot was already submitted.', 409);

    $result = ['reference'=>$reference, 'emailSent'=>false];
    $_SESSION['receipt'] = ['email'=>$emailKey, 'result'=>$result];
    unset($_SESSION['verified']);
    audit($db, $requestId, 'donation_submit', 'received_pending_review', 201, $reference);
    try {
        deliverDonationReceipt($recipient, $name, $reference, $paise, $utr, $proof, $config);
        $result['emailSent'] = true;
        $_SESSION['receipt']['result'] = $result;
        audit($db, $requestId, 'donation_email', 'sent', 200, $reference);
    } catch (Throwable) {
        audit($db, $requestId, 'donation_email', 'failed', 503, $reference);
    }
    respond($result, 201);
} catch (FormError $error) {
    audit($db, $requestId, 'donation_' . $action, 'rejected', $error->status);
    respond(['error'=>$error->getMessage()], $error->status);
} catch (Throwable) {
    audit($db, $requestId, 'donation_' . $action, 'failed', 500);
    respond(['error'=>'The donation form is temporarily unavailable. Please try again.'], 500);
}
