<?php
ob_start();
require_once __DIR__ . '/../config/session.php';
startRoleSession('login');

$secret = 'BV_SECRET_CAPTCHA_KEY_2026';
$code   = '';

// Kunin ang code mula sa signed token kung ipinasa ng staff_login.php
$token = $_GET['token'] ?? '';
if ($token !== '' && strpos($token, '.') !== false) {
    [$payloadB64, $sig] = explode('.', $token, 2);
    if (hash_equals(hash_hmac('sha256', $payloadB64, $secret), $sig)) {
        $data = json_decode(base64_decode($payloadB64), true);
        if (is_array($data) && !empty($data['c']) && ($data['exp'] ?? 0) >= time()) {
            $code = (string)$data['c'];
        }
    }
}

// Fallback generator kung binuksan nang direkta ang captcha.php
if ($code === '') {
    $chars = 'ABCDEFGHJKLMNPQRSTUVWXYZ23456789';
    for ($i = 0; $i < 6; $i++) {
        $code .= $chars[random_int(0, strlen($chars) - 1)];
    }
}

$_SESSION['captcha'] = $code;
session_write_close();

$svg = '<svg xmlns="http://www.w3.org/2000/svg" width="160" height="50" viewBox="0 0 160 50" role="img" aria-label="CAPTCHA">';
$svg .= '<rect width="160" height="50" rx="8" fill="#F9F6F0"/>';

for ($i = 0; $i < 5; $i++) {
    $x1 = random_int(0, 160);
    $y1 = random_int(0, 50);
    $x2 = random_int(0, 160);
    $y2 = random_int(0, 50);
    $shade = random_int(150, 200);
    $svg .= '<line x1="' . $x1 . '" y1="' . $y1 . '" x2="' . $x2 . '" y2="' . $y2
        . '" stroke="rgb(' . $shade . ',' . $shade . ',' . $shade . ')" stroke-width="1"/>';
}

$svg .= '<text x="80" y="34" text-anchor="middle" font-family="monospace" font-size="24" '
    . 'font-weight="700" letter-spacing="5" fill="#1B3B2B">'
    . htmlspecialchars($code, ENT_XML1, 'UTF-8') . '</text></svg>';

if (ob_get_length()) {
    ob_clean();
}
header("Cache-Control: no-store, no-cache, must-revalidate, max-age=0");
header("Pragma: no-cache");
header("X-Content-Type-Options: nosniff");
header("Content-Type: image/svg+xml; charset=utf-8");
echo $svg;