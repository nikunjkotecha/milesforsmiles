<?php
declare(strict_types=1);

const FEE = 300;
const PAYMENT_UPI = 'jalpaonfone@okaxis';
const PAYMENT_QR = 'upi-qr-okaxis.webp';
const EARLY_YEARS_GRADES = ['nursery', 'lkg', 'ukg'];
const SENDER = 'milesforsmiles@cnsptaamanora.org';
const HOSTNAME = 'milesforsmiles.cnsptaamanora.org';
const ORIGIN = 'https://' . HOSTNAME;
const MAX_UPLOAD = 20 * 1024 * 1024;
const KEY_LENGTH = 32;
const CIPHER = 'aes-256-gcm';

ini_set('display_errors', '0');
header('Content-Type: application/json; charset=utf-8');
header('Cache-Control: private, no-store, max-age=0');
header('X-Content-Type-Options: nosniff');
header('Referrer-Policy: no-referrer');
header("Content-Security-Policy: default-src 'none'; frame-ancestors 'none'");
umask(0077);

final class FormError extends RuntimeException {
    public function __construct(string $message, public readonly int $status = 422) {
        parent::__construct($message);
    }
}

function respond(array $body, int $status = 200): never {
    http_response_code($status);
    echo json_encode($body, JSON_THROW_ON_ERROR | JSON_INVALID_UTF8_SUBSTITUTE);
    exit;
}

function audit(?PDO $db, string $requestId, string $event, string $outcome,
    int $status, ?string $reference = null): void {
    $entry = [
        'timestamp' => time(), 'request_id' => $requestId, 'event' => $event,
        'outcome' => $outcome, 'status' => $status, 'registration' => $reference,
    ];
    if ($db !== null) {
        try {
            $stmt = $db->prepare('INSERT INTO registration_audit
                (occurred_at, request_id, event, outcome, status, registration)
                VALUES (?, ?, ?, ?, ?, ?)');
            $stmt->execute(array_values($entry));
            return;
        } catch (Throwable) {
            // Preserve the registration response if the audit write fails.
        }
    }
    error_log('Miles registration audit ' . json_encode($entry, JSON_THROW_ON_ERROR));
}

function field(array $input, string $name, int $limit, bool $required = true): string {
    $value = $input[$name] ?? '';
    if (!is_string($value)) throw new FormError('Check the entered details.');
    $value = trim($value);
    if (($required && $value === '') || strlen($value) > $limit ||
        preg_match('/[\x00-\x08\x0B\x0C\x0E-\x1F\x7F]/', $value) ||
        preg_match('//u', $value) !== 1) {
        throw new FormError('Check the entered details and field lengths.');
    }
    return $value;
}

function phone(array $input, string $name): string {
    $value = preg_replace('/[ ().-]/', '', field($input, $name, 40));
    if (!preg_match('/^\+?[0-9]{7,15}$/D', $value)) throw new FormError('Enter a valid phone number for each contact.');
    return $value;
}

function choice(array $input, string $name, array $allowed): string {
    $value = field($input, $name, 24);
    if (!in_array($value, $allowed, true)) throw new FormError('Choose an available option for each field.');
    return $value;
}

function bloodGroup(array $member): string {
    $value = field($member, 'bloodGroup', 3, false);
    if (!in_array($value, ['', 'A+', 'A-', 'B+', 'B-', 'AB+', 'AB-', 'O+', 'O-'], true)) {
        throw new FormError('Choose an available blood group or leave it blank.');
    }
    return $value;
}

function email(array $input): string {
    $value = strtolower(field($input, 'email', 254));
    if (!filter_var($value, FILTER_VALIDATE_EMAIL)) throw new FormError('Enter a valid email address.');
    return $value;
}

function storage(): array {
    $public = realpath(__DIR__ . '/..');
    $private = dirname($public) . '/miles-registration-private';
    if (!is_dir($private) && !@mkdir($private, 0700) && !is_dir($private)) throw new RuntimeException('Storage initialization failed.');
    if (is_link($private) || realpath($private) !== $private) throw new RuntimeException('Unexpected storage location.');
    $lock = fopen($private . '/initialize.lock', 'c+b');
    if (!$lock || !flock($lock, LOCK_EX)) throw new RuntimeException('Storage lock unavailable.');
    try {
        $keyPath = $private . '/key.bin';
        if (!is_file($keyPath)) {
            // Refuse to generate a different key if an existing database was restored alone.
            if (is_file($private . '/registrations.sqlite')) throw new RuntimeException('Storage key unavailable.');
            $key = random_bytes(KEY_LENGTH);
            if (file_put_contents($keyPath . '.tmp', $key) !== strlen($key) ||
                !rename($keyPath . '.tmp', $keyPath)) throw new RuntimeException('Storage key initialization failed.');
        }
        $key = file_get_contents($keyPath);
        if (!is_string($key) || strlen($key) !== KEY_LENGTH) {
            throw new RuntimeException('Invalid storage key.');
        }
        $db = new PDO('sqlite:' . $private . '/registrations.sqlite', null, null, [
            PDO::ATTR_ERRMODE => PDO::ERRMODE_EXCEPTION,
        ]);
        $db->exec('PRAGMA busy_timeout=5000');
        $db->exec('PRAGMA journal_mode=WAL');
        $db->exec('CREATE TABLE IF NOT EXISTS registrations (
            reference TEXT PRIMARY KEY, submitted_at INTEGER NOT NULL, participant_count INTEGER NOT NULL,
            amount_inr INTEGER NOT NULL, payment_status TEXT NOT NULL DEFAULT "pending_review",
            consent_version TEXT NOT NULL, payload BLOB NOT NULL, proof BLOB NOT NULL, proof_key TEXT NOT NULL UNIQUE
        )');
        $columns = $db->query('PRAGMA table_info(registrations)')->fetchAll(PDO::FETCH_ASSOC);
        if (!in_array('email_key', array_column($columns, 'name'), true)) {
            $db->exec('ALTER TABLE registrations ADD COLUMN email_key TEXT');
        }
        $db->exec('CREATE INDEX IF NOT EXISTS registrations_email_key ON registrations(email_key)');
        $db->exec('CREATE TABLE IF NOT EXISTS registration_sequence (
            id INTEGER PRIMARY KEY CHECK (id = 1), last_number INTEGER NOT NULL
        )');
        $db->exec('CREATE TABLE IF NOT EXISTS limits (bucket TEXT PRIMARY KEY, count INTEGER NOT NULL, window INTEGER NOT NULL)');
        $db->exec('CREATE TABLE IF NOT EXISTS registration_audit (
            id INTEGER PRIMARY KEY, occurred_at INTEGER NOT NULL, request_id TEXT NOT NULL,
            event TEXT NOT NULL, outcome TEXT NOT NULL, status INTEGER NOT NULL, registration TEXT
        )');
        $db->exec("CREATE TABLE IF NOT EXISTS payment_extractions (
            reference TEXT PRIMARY KEY REFERENCES registrations(reference),
            amount_paise INTEGER CHECK (amount_paise >= 0),
            payment_date TEXT,
            payment_time TEXT,
            upi_reference TEXT,
            status TEXT NOT NULL CHECK (status IN ('extracted', 'needs_review')),
            processed_at INTEGER NOT NULL
        )");
        $db->exec('CREATE TABLE IF NOT EXISTS replaced_payment_proofs (
            proof_key TEXT PRIMARY KEY, reference TEXT NOT NULL
        )');
        return [$private, $db, $key];
    } finally {
        flock($lock, LOCK_UN);
        fclose($lock);
    }
}

function rate(PDO $db, string $bucket, int $seconds, int $max): void {
    if (random_int(1, 100) === 1) {
        $delete = $db->prepare('DELETE FROM limits WHERE window < ?');
        $delete->execute([time()]);
    }
    $stmt = $db->prepare('INSERT INTO limits(bucket,count,window) VALUES(?,1,?)
        ON CONFLICT(bucket) DO UPDATE SET
          count=CASE WHEN window<=? THEN 1 ELSE count+1 END,
          window=CASE WHEN window<=? THEN excluded.window ELSE window END
        RETURNING count');
    $now = time();
    $stmt->execute([$bucket, $now + $seconds, $now, $now]);
    if ((int) $stmt->fetchColumn() > $max) throw new FormError('Too many requests. Try again later.', 429);
}

function encrypted(string $message, string $key): string {
    $nonce = random_bytes(12);
    $ciphertext = openssl_encrypt($message, CIPHER, $key, OPENSSL_RAW_DATA, $nonce, $tag);
    if ($ciphertext === false || strlen($tag) !== 16) throw new RuntimeException('Encryption unavailable.');
    return $nonce . $tag . $ciphertext;
}

function participantNameKey(string $name): string {
    $name = preg_replace('/\s+/u', ' ', trim($name));
    return function_exists('mb_strtolower') ? mb_strtolower($name, 'UTF-8') : strtolower($name);
}

function existingParticipants(PDO $db, string $key, string $emailKey): array {
    $query = $db->prepare('SELECT reference, payload, email_key, payment_status FROM registrations WHERE email_key = ? OR email_key IS NULL ORDER BY submitted_at, reference');
    $query->execute([$emailKey]);
    $participants = [];
    foreach ($query as $row) {
        $sealed = $row['payload'];
        $json = openssl_decrypt(substr($sealed, 28), CIPHER, $key, OPENSSL_RAW_DATA,
            substr($sealed, 0, 12), substr($sealed, 12, 16));
        if ($json === false) throw new RuntimeException('Registration could not be read.');
        $record = json_decode($json, true, 16, JSON_THROW_ON_ERROR);
        if ($row['email_key'] === null &&
            !hash_equals($emailKey, hash_hmac('sha256', 'email:' . strtolower(trim($record['contact']['email'])), $key))) continue;
        foreach ($record['participants'] as $member) {
            $participants[] = ['name'=>$member['name'], 'distanceKm'=>$member['distanceKm'], 'reference'=>$row['reference'],
                'canReplaceProof'=>$row['payment_status'] === 'pending_review'];
        }
    }
    return $participants;
}

function assertNewParticipants(array $members, array $existing): void {
    $known = [];
    foreach ($existing as $member) $known[participantNameKey($member['name'])] = true;
    foreach ($members as $member) {
        $name = participantNameKey($member['name']);
        if (isset($known[$name])) throw new FormError(
            'A participant with this name is already listed or registered under this email. Add only new participants or email milesforsmiles@cnsptaamanora.org.', 409);
        $known[$name] = true;
    }
}

function registrationDraft(string $action, string $key, PDO $db): never {
    $id = field($_POST, 'draftId', 32);
    if (!preg_match('/^[0-9a-f]{32}$/D', $id)) throw new FormError('Invalid draft session.');
    $drafts = &$_SESSION['drafts'];
    $drafts ??= [];
    foreach ($drafts as $slot => $draft) {
        if ($draft['expires'] <= time()) unset($drafts[$slot]);
    }
    $draftKey = hash_hmac('sha256', 'draft:' . $id, $key, true);
    if ($action === 'loadDraft') {
        $sealed = $drafts[$id]['data'] ?? null;
        if (!is_string($sealed)) respond(['draft' => null]);
        $json = openssl_decrypt(substr($sealed, 28), CIPHER, $draftKey, OPENSSL_RAW_DATA,
            substr($sealed, 0, 12), substr($sealed, 12, 16));
        if ($json === false) throw new RuntimeException('Draft could not be read.');
        $draft = json_decode($json, true, 12, JSON_THROW_ON_ERROR);
        $emailKey = hash_hmac('sha256', 'email:' . strtolower(trim($draft['fields']['email'] ?? '')), $key);
        $verified = ($_SESSION['verified']['email'] ?? '') === $emailKey && ($_SESSION['verified']['expires'] ?? 0) >= time();
        respond(['draft' => $draft, 'verified' => $verified,
            'registered' => $verified ? existingParticipants($db, $key, $emailKey) : []]);
    }
    if ($action === 'clearDraft') {
        unset($drafts[$id]);
        $_SESSION['completedDraft'] = $id;
        respond(['saved' => false]);
    }
    if (($_SESSION['completedDraft'] ?? '') === $id) respond(['saved' => false]);
    $input = json_decode(field($_POST, 'draft', 196608), true, 12, JSON_THROW_ON_ERROR);
    if (!is_array($input) || !is_array($input['fields'] ?? null) || !is_array($input['members'] ?? null) ||
        !array_is_list($input['members']) || count($input['members']) > 100 ||
        !is_int($input['step'] ?? null) || $input['step'] < 0 || $input['step'] > 3 ||
        !is_int($input['revision'] ?? null)) throw new FormError('Invalid draft data.');
    if (($drafts[$id]['revision'] ?? 0) >= $input['revision']) respond(['saved' => true]);
    $fields = [];
    foreach (['contactName'=>300,'phone'=>40,'email'=>254,'referralChoice'=>80,'referralSource'=>400,'emergencyName'=>300,'relationship'=>180,'emergencyPhone'=>40,'upiReference'=>80] as $name => $limit) {
        $fields[$name] = field($input['fields'], $name, $limit, false);
    }
    foreach (['adultConfirmed','sameEmergencyContact','participation','waiver','firstAid','media','terms'] as $name) {
        $fields[$name] = ($input['fields'][$name] ?? false) === true;
    }
    $members = [];
    foreach ($input['members'] as $member) {
        if (!is_array($member)) throw new FormError('Invalid draft participant.');
        $row = [];
        foreach (['name'=>300,'participantType'=>8,'grade'=>12,'cns'=>3,'distance'=>1,'health'=>1500] as $name => $limit) {
            $row[$name] = field($member, $name, $limit, false);
        }
        $row['bloodGroup'] = bloodGroup($member);
        $members[] = $row;
    }
    if (!isset($drafts[$id]) && count($drafts) >= 4) {
        uasort($drafts, static fn(array $a, array $b): int => $a['expires'] <=> $b['expires']);
        unset($drafts[array_key_first($drafts)]);
    }
    $drafts[$id] = ['expires' => time() + 3600, 'revision' => $input['revision'],
        'data' => encrypted(json_encode(['fields'=>$fields, 'members'=>$members, 'step'=>$input['step']], JSON_THROW_ON_ERROR), $draftKey)];
    respond(['saved' => true]);
}

function validateTurnstile(string $token, string $secret): void {
    $request = curl_init('https://challenges.cloudflare.com/turnstile/v0/siteverify');
    if ($request === false) throw new RuntimeException('Security check unavailable.');
    curl_setopt_array($request, [
        CURLOPT_POST => true,
        CURLOPT_POSTFIELDS => http_build_query(['secret' => $secret, 'response' => $token]),
        CURLOPT_RETURNTRANSFER => true,
        CURLOPT_CONNECTTIMEOUT => 4,
        CURLOPT_TIMEOUT => 8,
        CURLOPT_FOLLOWLOCATION => false,
    ]);
    $result = curl_exec($request);
    if (curl_getinfo($request, CURLINFO_RESPONSE_CODE) !== 200 || !is_string($result)) {
        throw new FormError('Security check is unavailable. Try again shortly.', 503);
    }
    $verified = json_decode($result, true);
    if (($verified['success'] ?? false) !== true ||
        ($verified['hostname'] ?? '') !== HOSTNAME ||
        ($verified['action'] ?? '') !== 'family_registration') {
        throw new FormError('Complete the security check again and retry.', 403);
    }
}

function sendMail(string|array $recipients, string $subject, string $message, string $mailbox, string $token, ?string $html = null, array $attachments = []): void {
    $url = 'https://api.mail.hostinger.com/api/v1/mailboxes/' . rawurlencode($mailbox) . '/send';
    $request = curl_init($url);
    if ($request === false) throw new RuntimeException('Mail service unavailable.');
    curl_setopt_array($request, [
        CURLOPT_POST => true,
        CURLOPT_HTTPHEADER => ['Authorization: Bearer ' . $token, 'Content-Type: application/json', 'Accept: application/json'],
        CURLOPT_POSTFIELDS => json_encode([
            'to' => (array) $recipients,
            'displayName' => 'Miles for Smiles',
            'subject' => $subject,
            'text' => $message,
            ...($html === null ? [] : ['html' => $html]),
            ...($attachments === [] ? [] : ['attachments' => $attachments]),
        ], JSON_THROW_ON_ERROR),
        CURLOPT_RETURNTRANSFER => true,
        CURLOPT_CONNECTTIMEOUT => 5,
        CURLOPT_TIMEOUT => 12,
        CURLOPT_FOLLOWLOCATION => false,
    ]);
    curl_exec($request);
    if (curl_getinfo($request, CURLINFO_RESPONSE_CODE) !== 204) {
        throw new FormError('The email could not be sent. Please try again shortly.', 503);
    }
}

const MAIL_FOOTER = "Warm regards,\nMiles for Smiles Team\nCNS PTA and Chatrabhuj Narsee School\nIn partnership with Amanora Park Town\n" . ORIGIN;

function receiptHtml(string $greeting, string $intro, array $sections, string $faqUrl, string $help): string {
    $escape = static fn(string $value): string => htmlspecialchars($value, ENT_QUOTES | ENT_SUBSTITUTE, 'UTF-8');
    $html = '<!doctype html><html lang="en"><body style="margin:0;background:#fbf7ec;color:#102b48">'
        . '<div style="margin:0 auto;max-width:600px;padding:20px;font:16px/1.55 Arial,sans-serif;overflow-wrap:anywhere">'
        . '<div style="padding:18px 20px;background:#102b48;color:#ffffff;border-radius:12px">'
        . '<h1 style="margin:0;font-size:24px">Miles for Smiles</h1></div>'
        . '<p>' . $escape($greeting) . '</p><p>' . $escape($intro) . '</p>';
    $headingStyle = 'margin:0 0 8px;font-size:18px;line-height:1.3';
    foreach ($sections as $title => $rows) {
        $formattedRows = [];
        foreach ($rows as $row) {
            $line = $escape($row);
            $formattedRows[] = str_starts_with($row, 'Reporting at CNS:') || str_starts_with($row, 'Start time:')
                ? '<strong>' . $line . '</strong>' : $line;
        }
        $html .= '<div style="margin:16px 0;padding:14px 16px;background:#ffffff;border:1px solid #e5ddcd;border-radius:10px">'
            . '<h2 style="' . $headingStyle . '">' . $escape($title) . '</h2>'
            . implode('<br>', $formattedRows) . '</div>';
    }
    $html .= '<p><a href="' . $escape($faqUrl) . '" style="color:#194e77;font-weight:bold">Event FAQs</a></p>'
        . '<p>' . str_replace(SENDER, '<a href="mailto:' . SENDER . '" style="color:#194e77">' . SENDER . '</a>', $escape($help)) . '</p>'
        . '<p style="color:#4a5b6d">' . nl2br(str_replace(ORIGIN, '<a href="' . ORIGIN . '">' . ORIGIN . '</a>', $escape(MAIL_FOOTER))) . '</p>';
    return $html . '</div></body></html>';
}

function otpMessage(string $code): array {
    $greeting = 'Dear Participant,';
    $intro = 'Your Miles for Smiles verification code is:';
    $instructions = 'Enter this code on the registration form within 10 minutes. If you didn’t request it, you can ignore this email.';
    $text = implode("\n\n", [$greeting, $intro, $code, $instructions, MAIL_FOOTER]);
    $escape = static fn(string $value): string => htmlspecialchars($value, ENT_QUOTES | ENT_SUBSTITUTE, 'UTF-8');
    $html = '<!doctype html><html lang="en"><meta charset="utf-8"><meta name="viewport" content="width=device-width, initial-scale=1">'
        . '<body style="margin:0;background:#fbf7ec;color:#102b48">'
        . '<div style="margin:0 auto;max-width:600px;padding:20px;font:16px/1.55 Arial,sans-serif">'
        . '<h1 style="margin:0;padding:18px 20px;background:#102b48;color:#ffffff;border-radius:12px;font-size:24px">Miles for Smiles</h1>'
        . '<p>' . $escape($greeting) . '</p><p>' . $escape($intro) . '</p>'
        . '<p style="margin:16px 0;padding:12px 16px;background:#ffffff;border:1px solid #e5ddcd;border-radius:10px;font-size:32px"><strong>'
        . $escape($code) . '</strong></p>'
        . '<p>' . $escape($instructions) . '</p>'
        . '<p style="color:#4a5b6d">' . nl2br($escape(MAIL_FOOTER)) . '</p>'
        . '</div></body></html>';
    return [$text, $html];
}

function deliverReceiptEmail(PDO $db, string $key, string $reference, array $config, ?string $expectedRecipient, bool $replacement = false): void {
    $query = $db->prepare('SELECT payload, proof, amount_inr FROM registrations WHERE reference = ?');
    $query->execute([$reference]);
    $row = $query->fetch(PDO::FETCH_ASSOC);
    if (!$row) throw new RuntimeException('Registration receipt unavailable.');
    $sealed = $row['payload'];
    $json = openssl_decrypt(substr($sealed, 28), CIPHER, $key, OPENSSL_RAW_DATA,
        substr($sealed, 0, 12), substr($sealed, 12, 16));
    if ($json === false) throw new RuntimeException('Registration receipt unreadable.');
    $submission = json_decode($json, true, 16, JSON_THROW_ON_ERROR);
    $recipient = $submission['contact']['email'] ?? null;
    if (!is_string($recipient) || !filter_var($recipient, FILTER_VALIDATE_EMAIL) ||
        ($expectedRecipient !== null && $recipient !== $expectedRecipient)) {
        throw new RuntimeException('Registration recipient unavailable or mismatched.');
    }
    $sealedProof = $row['proof'];
    $proof = openssl_decrypt(substr($sealedProof, 28), CIPHER, $key, OPENSSL_RAW_DATA,
        substr($sealedProof, 0, 12), substr($sealedProof, 12, 16));
    if ($proof === false) throw new RuntimeException('Payment screenshot unreadable.');
    $hasProof = $proof !== '';

    $contact = $submission['contact'];
    $consent = $submission['consent'];
    $name = preg_replace('/\s+/u', ' ', $contact['name']);
    $yesNo = static fn(?bool $value): string => $value === null ? 'Not applicable' : ($value ? 'Yes' : 'No');
    $amount = number_format((int) $row['amount_inr']);
    $count = count($submission['participants']);
    $startTimes = [3 => '7:00 am', 2 => '7:10 am', 1 => '7:15 am'];
    $greeting = "Dear $name,";
    $intro = $replacement
        ? 'We’ve received your replacement payment screenshot. Your registration number stays the same.'
        : 'Thank you for registering for Miles for Smiles. We’ve received your submission.';
    $event = [
        "Registration number: $reference",
        'Event date: Saturday, 9 January 2027',
        'Venue: Chatrabhuj Narsee School (CNS), Amanora, Pune',
        'Reporting at CNS: 6:30 am IST',
    ];
    $primaryContact = [
        "Full name: $name",
        "Mobile number: {$contact['phone']}",
        "Email address: {$contact['email']}",
        'Confirmed age 18 or older: ' . $yesNo($contact['adultConfirmed'] ?? (($contact['age'] ?? 0) >= 18)),
    ];
    $memberLines = [];
    foreach ($submission['participants'] as $index => $member) {
        $memberName = preg_replace('/\s+/u', ' ', $member['name']);
        $type = $member['participantType'] ?? (($member['age'] ?? 0) >= 18 ? 'adult' : 'child');
        array_push($memberLines, ($index + 1) . ". $memberName", 'Participant type: ' . ucfirst($type));
        if ($type === 'child') {
            $grade = match ($member['grade'] ?? '') {
                '', 'adult' => null,
                'nursery' => 'Pre-school / Nursery',
                'lkg' => 'LKG',
                'ukg' => 'UKG',
                default => 'Grade ' . $member['grade'],
            };
            if ($grade !== null) $memberLines[] = "School grade: $grade";
            if (isset($member['cnsStudent'])) $memberLines[] = 'CNS student: ' . $yesNo($member['cnsStudent']);
        }
        $memberLines[] = "Route distance: {$member['distanceKm']} km";
        $startTime = $startTimes[$member['distanceKm']] ?? null;
        if ($startTime !== null) {
            $memberLines[] = "Start time: $startTime IST";
        }
        $memberLines[] = '';
    }
    $sections = [
        'Event details' => $event,
        'Primary contact' => $primaryContact,
        "Participants ($count)" => $memberLines,
        'Consent' => [
            'Permission to participate and parent or guardian confirmation: ' . $yesNo($consent['participation'] ?? null),
            'Fitness and risk acknowledgement: ' . $yesNo($consent['waiver'] ?? null),
            'First aid authorisation: ' . $yesNo($consent['firstAid'] ?? null),
            'Permission for CNS to use event photos or videos: ' . $yesNo($consent['media'] ?? null),
            'Terms and privacy policy acknowledged: ' . $yesNo($consent['terms'] ?? null),
        ],
        'Payment' => [
            "Total submitted: ₹$amount",
            $hasProof
                ? 'Payment screenshot: Attached to this email'
                : 'Please reply to this email with a screenshot of your successful UPI payment so we can verify your payment and confirm your participation.',
            ...(($submission['upiReference'] ?? '') !== '' ? ['UPI transaction reference: ' . $submission['upiReference']] : []),
            'Registration fees are non-refundable if a participant cancels or doesn’t attend. If the organisers cancel the event, they’ll decide whether refunds will be offered based on the circumstances and inform all registered participants.',
        ],
    ];
    $faqUrl = ORIGIN . '/#questions';
    $help = 'For questions, email ' . SENDER . ' and include your registration number.';
    $lines = [$greeting, '', $intro, ''];
    foreach ($sections as $heading => $rows) {
        array_push($lines, strtoupper($heading), ...$rows);
        $lines[] = '';
    }
    array_push($lines, "Event FAQs: $faqUrl", '', $help, '', MAIL_FOOTER);
    $subject = $replacement ? 'Miles for Smiles payment screenshot updated' : 'Miles for Smiles registration received';
    sendMail($recipient, "$subject | $reference", implode("\n", $lines),
        $config['mailbox_id'], $config['mail_api_token'],
        receiptHtml($greeting, $intro, $sections, $faqUrl, $help), $hasProof ? [[
            'filename' => "$reference-payment-screenshot.webp",
            'contentType' => 'image/webp',
            'content' => base64_encode($proof),
        ]] : []);
}

function tryReceiptEmail(PDO $db, string $key, string $recipient, array $config, string $requestId): void {
    $receipt = &$_SESSION['receipt'];
    if ($receipt['data']['emailSent'] || ($receipt['lastAttempt'] ?? 0) + 30 > time()) return;
    $receipt['lastAttempt'] = time();
    $reference = $receipt['data']['reference'];
    try {
        deliverReceiptEmail($db, $key, $reference, $config, $recipient);
        $receipt['data']['emailSent'] = true;
        audit($db, $requestId, 'receipt_email', 'sent', 200, $reference);
    } catch (Throwable $error) {
        audit($db, $requestId, 'receipt_email', 'failed', 503, $reference);
    }
}

function resendStoredReceipt(string $reference, ?string $expectedRecipient = null): void {
    if (!preg_match('/^MFS-[0-9]{4,12}$/D', $reference)) throw new InvalidArgumentException('Invalid registration number.');
    [$private, $db, $key] = storage();
    $config = json_decode(file_get_contents($private . '/config.json'), true, 16, JSON_THROW_ON_ERROR);
    $requestId = bin2hex(random_bytes(16));
    try {
        deliverReceiptEmail($db, $key, $reference, $config, $expectedRecipient);
        audit($db, $requestId, 'receipt_email', 'sent', 200, $reference);
    } catch (Throwable $error) {
        audit($db, $requestId, 'receipt_email', 'failed', 503, $reference);
        throw $error;
    }
}

function picture(array $file): string {
    if (($file['error'] ?? null) !== UPLOAD_ERR_OK || !is_string($file['tmp_name'] ?? null) ||
        !is_uploaded_file($file['tmp_name']) || ($file['size'] ?? 0) > MAX_UPLOAD) {
        throw new FormError('Upload a successful payment screenshot, up to 20 MB.');
    }
    $data = file_get_contents($file['tmp_name'], false, null, 0, MAX_UPLOAD + 1);
    if (!is_string($data) || strlen($data) > MAX_UPLOAD) throw new FormError('Choose an image up to 20 MB.');
    $size = @getimagesizefromstring($data);
    $mime = (new finfo(FILEINFO_MIME_TYPE))->buffer($data);
    if (!$size || $size['mime'] !== $mime || !in_array($mime, ['image/jpeg', 'image/png', 'image/webp'], true) ||
        $size[0] < 1 || $size[1] < 1 || $size[0] > 6000 || $size[1] > 6000 || $size[0] * $size[1] > 12000000) {
        throw new FormError('Choose a JPG, PNG or WebP screenshot with valid image dimensions.');
    }
    $image = @imagecreatefromstring($data);
    if (!$image) throw new FormError('The image could not be read. Choose another screenshot.');
    ob_start();
    try {
        if (!imagewebp($image, null, 88)) throw new RuntimeException('Image encoding failed.');
        $output = ob_get_contents();
        if (!is_string($output) || strlen($output) < 12 || strlen($output) > MAX_UPLOAD) {
            throw new FormError('Choose a smaller payment screenshot.');
        }
        return $output;
    } finally {
        ob_end_clean();
    }
}

function replacePaymentProof(PDO $db, string $key, string $emailKey, string $recipient, array $config, string $requestId): never {
    rate($db, 'replace-proof:email:' . $emailKey, 900, 5);
    $reference = field($_POST, 'reference', 16);
    if (!preg_match('/^MFS-[0-9]{4,12}$/D', $reference)) throw new FormError('Choose a registration.');
    $proof = picture($_FILES['payment'] ?? []);
    $proofKey = hash_hmac('sha256', $proof, $key);
    $upiReference = field($_POST, 'upiReference', 80, false);
    $db->exec('BEGIN IMMEDIATE');
    try {
        $query = $db->prepare('SELECT payload, payment_status, proof_key FROM registrations
            WHERE reference = ? AND (email_key = ? OR email_key IS NULL)');
        $query->execute([$reference, $emailKey]);
        $row = $query->fetch(PDO::FETCH_ASSOC);
        if (!$row) throw new FormError('Registration not found.', 404);
        $sealed = $row['payload'];
        $json = openssl_decrypt(substr($sealed, 28), CIPHER, $key, OPENSSL_RAW_DATA,
            substr($sealed, 0, 12), substr($sealed, 12, 16));
        if ($json === false) throw new RuntimeException('Registration could not be read.');
        $submission = json_decode($json, true, 16, JSON_THROW_ON_ERROR);
        if (strtolower(trim($submission['contact']['email'] ?? '')) !== $recipient) {
            throw new FormError('Registration not found.', 404);
        }
        if ($row['payment_status'] !== 'pending_review') {
            throw new FormError('This payment has already been reviewed. Contact the event team to update it.', 409);
        }
        $duplicate = $db->prepare('SELECT 1 FROM registrations WHERE proof_key = :key AND reference <> :reference
            UNION ALL SELECT 1 FROM replaced_payment_proofs WHERE proof_key = :key AND reference <> :reference');
        $duplicate->execute(['key'=>$proofKey, 'reference'=>$reference]);
        if ($duplicate->fetchColumn()) throw new FormError('This screenshot has already been submitted for another registration.', 409);
        $changed = $row['proof_key'] !== $proofKey || ($submission['upiReference'] ?? '') !== $upiReference;
        if ($changed) {
            if ($row['proof_key'] !== $proofKey && !str_starts_with($row['proof_key'], 'missing:')) {
                $remember = $db->prepare('INSERT OR IGNORE INTO replaced_payment_proofs (proof_key, reference) VALUES (?, ?)');
                $remember->execute([$row['proof_key'], $reference]);
            }
            $submission['upiReference'] = $upiReference;
            $update = $db->prepare('UPDATE registrations SET payload = ?, proof = ?, proof_key = ? WHERE reference = ?');
            $update->bindValue(1, encrypted(json_encode($submission, JSON_THROW_ON_ERROR), $key), PDO::PARAM_LOB);
            $update->bindValue(2, encrypted($proof, $key), PDO::PARAM_LOB);
            $update->bindValue(3, $proofKey);
            $update->bindValue(4, $reference);
            $update->execute();
            $clear = $db->prepare('DELETE FROM payment_extractions WHERE reference = ?');
            $clear->execute([$reference]);
        }
        $db->exec('COMMIT');
    } catch (Throwable $error) {
        $db->exec('ROLLBACK');
        throw $error;
    }
    audit($db, $requestId, 'replaceProof', $changed ? 'replaced_pending_review' : 'unchanged', 200, $reference);
    $emailSent = false;
    if ($changed) {
        try {
            deliverReceiptEmail($db, $key, $reference, $config, $recipient, true);
            $emailSent = true;
            audit($db, $requestId, 'proof_update_email', 'sent', 200, $reference);
        } catch (Throwable $error) {
            audit($db, $requestId, 'proof_update_email', 'failed', 503, $reference);
        }
    }
    respond(['changed' => $changed, 'emailSent' => $emailSent]);
}

function registration(array $input, string $email): array {
    $members = json_decode(field($input, 'participants', 196608), true, 16);
    if (!is_array($members) || !array_is_list($members) || count($members) < 1 || count($members) > 100) {
        throw new FormError('Add at least one participant. Contact the organisers for a group of more than 100.');
    }
    if (($input['adultConfirmed'] ?? null) !== 'on') throw new FormError('Confirm the primary contact is 18 or older.');
    $grades = array_merge(EARLY_YEARS_GRADES, array_map('strval', range(1, 12)));
    $participants = [];
    foreach ($members as $member) {
        if (!is_array($member)) throw new FormError('Check participant details.');
        $type = choice($member, 'participantType', ['adult', 'child']);
        $grade = $type === 'child' ? choice($member, 'grade', $grades) : null;
        $distance = (int) choice($member, 'distance', ['1','2','3']);
        if ($distance === 3 && $type === 'child' && (int) $grade < 3) {
            throw new FormError('The 3 km route is for Grade 3 and above, and adults.');
        }
        $participants[] = [
            'name' => field($member, 'name', 300), 'participantType' => $type, 'grade' => $grade,
            'cnsStudent' => $type === 'adult' ? null : choice($member, 'cns', ['yes','no']) === 'yes',
            'distanceKm' => $distance,
            'feeInr' => FEE,
            'bloodGroup' => bloodGroup($member),
            'health' => field($member, 'health', 1500, false),
        ];
    }
    $primaryName = field($input, 'contactName', 300);
    $primaryPhone = preg_replace('/[ ().-]/', '', field($input, 'phone', 40));
    if (!preg_match('/^(?:\+91)?[0-9]{10}$/D', $primaryPhone)) {
        throw new FormError('Enter a 10-digit mobile number, for example 98765 43210.');
    }
    $sameEmergencyContact = ($input['sameEmergencyContact'] ?? null) === 'on';
    $emergencyPhone = $sameEmergencyContact ? $primaryPhone : phone($input, 'emergencyPhone');
    $comparable = static fn(string $p): string => preg_replace('/^(?:\+?91)(?=[0-9]{10}$)/', '', $p);
    if (!$sameEmergencyContact && $comparable($primaryPhone) === $comparable($emergencyPhone)) {
        throw new FormError('Select Same as primary contact, or enter a different emergency phone number.');
    }
    $adultDistances = array_column(array_filter($participants,
        static fn(array $member): bool => $member['participantType'] === 'adult'), 'distanceKm');
    foreach ($participants as $member) {
        if ($member['participantType'] === 'child' && in_array($member['grade'], EARLY_YEARS_GRADES, true)
            && !in_array($member['distanceKm'], $adultDistances, true)) {
            throw new FormError('Add an accompanying parent or guardian for each early years distance before continuing.');
        }
    }
    foreach (['participation','waiver','firstAid','terms'] as $consent) {
        if (($input[$consent] ?? null) !== 'on') throw new FormError('Review and accept the required permissions and terms.');
    }
    $upiReference = field($input, 'upiReference', 80, false);
    if ($upiReference !== '' && !preg_match('/^[A-Za-z0-9][A-Za-z0-9 ._\/-]*$/D', $upiReference)) {
        throw new FormError('Enter the UPI reference shown in your app or leave it blank.');
    }
    $referralChoice = field($input, 'referralChoice', 80, false);
    if (!in_array($referralChoice, ['', 'CNS email / WhatsApp', 'School WhatsApp group', 'Runner’s High', 'Nivara Medical Centre', 'Friend', 'Other'], true)) {
        throw new FormError('Choose a referral option or leave it blank.');
    }
    $referralSource = in_array($referralChoice, ['', 'Other'], true)
        ? field($input, 'referralSource', 400, false)
        : $referralChoice;
    if ($referralChoice === 'Other' && $referralSource === '') $referralSource = 'Other';
    if (!preg_match('/^.{0,100}$/uD', $referralSource)) {
        throw new FormError('Keep the referral answer to 100 characters.');
    }
    return [
        'referralSource' => $referralSource,
        'upiReference' => $upiReference,
        'contact' => ['name' => $primaryName, 'adultConfirmed' => true,
            'email' => $email, 'phone' => $primaryPhone],
        'participants' => $participants,
        'emergency' => ['name' => $sameEmergencyContact ? $primaryName : field($input, 'emergencyName', 300),
            'relationship' => $sameEmergencyContact ? '' : field($input, 'relationship', 180, false), 'phone' => $emergencyPhone],
        'health' => field($input, 'health', 4500, false),
        'consent' => ['participation' => true, 'waiver' => true, 'firstAid' => true, 'terms' => true,
            'media' => choice($input, 'media', ['yes', 'no']) === 'yes'],
    ];
}

if (defined('MFS_RECEIPT_ADMIN') && MFS_RECEIPT_ADMIN === true) return;

$db = null;
$requestId = bin2hex(random_bytes(16));
$event = 'request';
header('X-Request-ID: ' . $requestId);

try {
    $method = $_SERVER['REQUEST_METHOD'] ?? '';
    if ($method !== 'GET' && $method !== 'POST') throw new FormError('Method not allowed.', 405);
    if ($method === 'POST' && ($_SERVER['HTTP_ORIGIN'] ?? '') !== ORIGIN) throw new FormError('Open the form on the event website.', 403);
    if (!extension_loaded('pdo_sqlite') || !extension_loaded('openssl') || !extension_loaded('gd') || !function_exists('imagewebp') || !extension_loaded('fileinfo')) {
        throw new RuntimeException('A required PHP extension is unavailable.');
    }
    [$private, $db, $key] = storage();
    $configPath = $private . '/config.json';
    $config = is_file($configPath) ? json_decode(file_get_contents($configPath), true, 16, JSON_THROW_ON_ERROR) : [];
    $turnstile = function_exists('curl_init') &&
        is_string($config['turnstile_site_key'] ?? null) && $config['turnstile_site_key'] !== '' &&
        is_string($config['turnstile_secret'] ?? null) && $config['turnstile_secret'] !== '';
    $mailReady = is_string($config['mailbox_id'] ?? null) && preg_match('/^AC[a-zA-Z0-9]+$/D', $config['mailbox_id']) &&
        is_string($config['mail_api_token'] ?? null) && preg_match('/^[!-~]+$/D', $config['mail_api_token']);
    $open = $turnstile && $mailReady && ($config['open'] ?? false) === true &&
        is_file(__DIR__ . '/' . PAYMENT_QR) &&
        is_string($config['payee'] ?? null) && trim($config['payee']) !== '';
    $otp = $turnstile && $mailReady;
    if (!$turnstile) {
        if ($method === 'GET') respond(['open' => false, 'otp' => false, 'fee' => FEE]);
        throw new FormError('Registration is in preview. Payments and submissions are disabled.', 503);
    }
    ini_set('session.use_strict_mode', '1');
    ini_set('session.use_only_cookies', '1');
    ini_set('session.save_path', $private);
    ini_set('session.gc_maxlifetime', '3600');
    session_name('MilesRegistration');
    session_set_cookie_params(['path' => '/form/', 'secure' => true, 'httponly' => true, 'samesite' => 'Strict']);
    if (!session_start()) throw new RuntimeException('Session initialization failed.');
    $_SESSION['csrf'] ??= bin2hex(random_bytes(32));
    if ($method === 'GET') {
        $status = ['open' => $open, 'otp' => $otp, 'fee' => FEE, 'turnstileSiteKey' => $config['turnstile_site_key'], 'csrf' => $_SESSION['csrf']];
        if ($open) {
            $status['upi'] = PAYMENT_UPI;
            $status['payee'] = $config['payee'];
            $status['qr'] = PAYMENT_QR;
        }
        respond($status);
    }
    if ((int) ($_SERVER['CONTENT_LENGTH'] ?? 0) > MAX_UPLOAD + 1024 * 1024) throw new FormError('The upload is too large.', 413);
    if (!hash_equals($_SESSION['csrf'], field($_POST, 'csrf', 64))) throw new FormError('Reload the page and try again.', 403);
    $action = choice($_POST, 'action', ['challenge','send','verify','register','receipt','replaceProof','saveDraft','loadDraft','clearDraft']);
    $event = $action;
    if (in_array($action, ['register','receipt','replaceProof'], true) && !$open) throw new FormError('Registration is in preview. Submissions are disabled.', 503);
    if (in_array($action, ['send','verify'], true) && !$otp) throw new FormError('Email verification is unavailable.', 503);
    if (in_array($action, ['saveDraft','loadDraft','clearDraft'], true)) registrationDraft($action, $key, $db);
    $recipient = email($_POST);
    $ip = hash_hmac('sha256', 'ip:' . ($_SERVER['REMOTE_ADDR'] ?? ''), $key);
    $emailKey = hash_hmac('sha256', 'email:' . $recipient, $key);
    if ($action === 'challenge' || $action === 'send') {
        if (($_SESSION['challenge']['email'] ?? '') !== $emailKey || ($_SESSION['challenge']['expires'] ?? 0) < time()) {
            rate($db, 'challenge:origin:' . $ip, 300, 100);
            $token = field($_POST, 'turnstile', 2048, false);
            if ($token === '') throw new FormError('Complete the security check and try again.', 403);
            validateTurnstile($token, $config['turnstile_secret']);
            $_SESSION['challenge'] = ['email' => $emailKey, 'expires' => time() + 900];
        }
        if ($action === 'challenge') {
            audit($db, $requestId, 'challenge', 'passed', 200);
            respond(['verified' => true]);
        }
    }
    if ($action === 'send') {
        if (($_SESSION['last_send'] ?? 0) + 60 > time()) throw new FormError('Wait one minute before requesting another code.', 429);
        $_SESSION['last_send'] = time();
        rate($db, 'send:email:' . $emailKey, 3600, 4);
        rate($db, 'send:origin:' . $ip, 300, 75);
        rate($db, 'send:global', 60, 40);
        unset($_SESSION['verified'], $_SESSION['otp'], $_SESSION['receipt']);
        $code = str_pad((string) random_int(0, 999999), 6, '0', STR_PAD_LEFT);
        [$text, $html] = otpMessage($code);
        sendMail($recipient, 'Your Miles for Smiles verification code', $text,
            $config['mailbox_id'], $config['mail_api_token'], $html);
        $_SESSION['otp'] = ['email' => $emailKey, 'hash' => hash_hmac('sha256', $emailKey . ':' . $code, $key),
            'expires' => time() + 600, 'attempts' => 0];
        audit($db, $requestId, 'send', 'sent', 200);
        respond(['sent' => true]);
    }
    if ($action === 'verify') {
        rate($db, 'verify:email:' . $emailKey, 900, 20);
        $otp = $_SESSION['otp'] ?? [];
        if (($otp['email'] ?? '') !== $emailKey || ($otp['expires'] ?? 0) < time() || ($otp['attempts'] ?? 5) >= 5) {
            throw new FormError('Request a fresh verification code.');
        }
        $_SESSION['otp']['attempts']++;
        $code = field($_POST, 'code', 6);
        if (!preg_match('/^[0-9]{6}$/D', $code) ||
            !hash_equals($otp['hash'], hash_hmac('sha256', $emailKey . ':' . $code, $key))) {
            throw new FormError('The code did not match. Check your email and try again.');
        }
        $registered = existingParticipants($db, $key, $emailKey);
        if (!session_regenerate_id(true)) throw new RuntimeException('Session renewal failed.');
        unset($_SESSION['otp']);
        $_SESSION['verified'] = ['email' => $emailKey, 'expires' => time() + 1800];
        audit($db, $requestId, 'verify', 'verified', 200);
        respond(['verified' => true, 'registered' => $registered]);
    }
    if ($action === 'replaceProof') {
        if (($_SESSION['verified']['email'] ?? '') !== $emailKey || ($_SESSION['verified']['expires'] ?? 0) < time()) {
            throw new FormError('Verify your email again before updating your screenshot.', 403);
        }
        replacePaymentProof($db, $key, $emailKey, $recipient, $config, $requestId);
    }
    if (($_SESSION['receipt']['email'] ?? '') === $emailKey) {
        tryReceiptEmail($db, $key, $recipient, $config, $requestId);
        respond($_SESSION['receipt']['data']);
    }
    if ($action === 'receipt') throw new FormError('There is no registration receipt in this session.', 404);
    if (($_SESSION['verified']['email'] ?? '') !== $emailKey || ($_SESSION['verified']['expires'] ?? 0) < time()) {
        throw new FormError('Verify your email again before submitting.', 403);
    }
    rate($db, 'register:email:' . $emailKey, 900, 15);
    $payload = registration($_POST, $recipient);
    $file = $_FILES['payment'] ?? ['error' => UPLOAD_ERR_NO_FILE];
    $proof = $file['error'] === UPLOAD_ERR_NO_FILE ? '' : picture($file);
    $proofKey = $proof === '' ? null : hash_hmac('sha256', $proof, $key);
    $count = count($payload['participants']);
    $amount = array_sum(array_column($payload['participants'], 'feeInr'));
    $encryptedPayload = encrypted(json_encode($payload, JSON_THROW_ON_ERROR), $key);
    $encryptedProof = encrypted($proof, $key);
    $db->exec('BEGIN IMMEDIATE');
    try {
        assertNewParticipants($payload['participants'], existingParticipants($db, $key, $emailKey));
        if ($proofKey !== null) {
            $replaced = $db->prepare('SELECT 1 FROM replaced_payment_proofs WHERE proof_key = ?');
            $replaced->execute([$proofKey]);
            if ($replaced->fetchColumn()) throw new FormError('This payment screenshot has already been submitted.', 409);
        }
        $db->exec('INSERT INTO registration_sequence (id, last_number) VALUES (1, 1)
            ON CONFLICT(id) DO UPDATE SET last_number = last_number + 1');
        $number = (int) $db->query('SELECT last_number FROM registration_sequence WHERE id = 1')->fetchColumn();
        $reference = sprintf('MFS-%04d', $number);
        $stmt = $db->prepare('INSERT INTO registrations
            (reference,submitted_at,participant_count,amount_inr,consent_version,payload,proof,proof_key,email_key)
            VALUES(?,?,?,?,?,?,?,?,?) ON CONFLICT(proof_key) DO NOTHING');
        $stmt->bindValue(1, $reference);
        $stmt->bindValue(2, time(), PDO::PARAM_INT);
        $stmt->bindValue(3, $count, PDO::PARAM_INT);
        $stmt->bindValue(4, $amount, PDO::PARAM_INT);
        $consentVersion = ($_POST['consentVersion'] ?? null) === '2026-12-14' ? '2026-12-14' : '2026-12-12';
        $stmt->bindValue(5, $consentVersion);
        $stmt->bindValue(6, $encryptedPayload, PDO::PARAM_LOB);
        $stmt->bindValue(7, $encryptedProof, PDO::PARAM_LOB);
        $stmt->bindValue(8, $proofKey ?? 'missing:' . $reference);
        $stmt->bindValue(9, $emailKey);
        $stmt->execute();
        if ($stmt->rowCount() !== 1) throw new FormError('This payment screenshot has already been submitted.', 409);
        $db->exec('COMMIT');
    } catch (Throwable $error) {
        $db->exec('ROLLBACK');
        throw $error;
    }
    unset($_SESSION['verified']);
    $completedDraft = $_POST['draftId'] ?? '';
    if (is_string($completedDraft) && preg_match('/^[0-9a-f]{32}$/D', $completedDraft)) {
        unset($_SESSION['drafts'][$completedDraft]);
        $_SESSION['completedDraft'] = $completedDraft;
    }
    $_SESSION['receipt'] = ['email' => $emailKey, 'data' => [
        'reference' => $reference, 'amount' => $amount, 'emailSent' => false,
    ]];
    audit($db, $requestId, 'register', 'received_pending_review', 201, $reference);
    tryReceiptEmail($db, $key, $recipient, $config, $requestId);
    respond($_SESSION['receipt']['data'], 201);
} catch (FormError $error) {
    $outcome = match ($error->status) {
        409 => 'duplicate',
        429 => 'rate_limited',
        default => 'rejected',
    };
    audit($db, $requestId, $event, $outcome, $error->status);
    respond(['error' => $error->getMessage()], $error->status);
} catch (Throwable $error) {
    audit($db, $requestId, $event, 'failed', 503);
    error_log('Miles registration service error ' . $requestId . ': ' . get_class($error));
    respond(['error' => 'Registration is temporarily unavailable. Please try again later.'], 503);
}
