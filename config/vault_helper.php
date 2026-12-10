<?php
define('BV_VAULT_SECRET', 'BellaVista_Executive_Vault_Key_2026!@#');

function bvEncryptVaultPassword(string $plainPassword): string {
    $key    = hash('sha256', BV_VAULT_SECRET, true);
    $iv     = random_bytes(16);
    $cipher = openssl_encrypt($plainPassword, 'AES-256-CBC', $key, OPENSSL_RAW_DATA, $iv);
    return base64_encode($iv . $cipher);
}

function bvDecryptVaultPassword(?string $storedVault): ?string {
    if (empty($storedVault)) {
        return null;
    }
    $raw = base64_decode($storedVault, true);
    if ($raw === false || strlen($raw) <= 16) {
        return null;
    }
    $key    = hash('sha256', BV_VAULT_SECRET, true);
    $iv     = substr($raw, 0, 16);
    $cipher = substr($raw, 16);
    $plain  = openssl_decrypt($cipher, 'AES-256-CBC', $key, OPENSSL_RAW_DATA, $iv);
    return ($plain === false) ? null : $plain;
}