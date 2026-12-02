<?php

declare(strict_types=1);

function totpEncodeSecret(string $bytes): string
{
    $alphabet = 'ABCDEFGHIJKLMNOPQRSTUVWXYZ234567';
    $buffer = 0;
    $bits = 0;
    $encoded = '';
    foreach (unpack('C*', $bytes) as $byte) {
        $buffer = ($buffer << 8) | $byte;
        $bits += 8;
        while ($bits >= 5) {
            $bits -= 5;
            $encoded .= $alphabet[($buffer >> $bits) & 31];
        }
        $buffer &= (1 << $bits) - 1;
    }
    if ($bits > 0) {
        $encoded .= $alphabet[($buffer << (5 - $bits)) & 31];
    }
    return $encoded;
}

function totpDecodeSecret(string $secret): string
{
    if ($secret === '' || !preg_match('/\A[A-Z2-7]+\z/', $secret)) {
        throw new InvalidArgumentException('Ungültiger TOTP-Schlüssel.');
    }
    $alphabet = 'ABCDEFGHIJKLMNOPQRSTUVWXYZ234567';
    $buffer = 0;
    $bits = 0;
    $decoded = '';
    foreach (str_split($secret) as $character) {
        $position = strpos($alphabet, $character);
        if ($position === false) {
            throw new InvalidArgumentException('Ungültiger TOTP-Schlüssel.');
        }
        $buffer = ($buffer << 5) | $position;
        $bits += 5;
        if ($bits >= 8) {
            $bits -= 8;
            $decoded .= chr(($buffer >> $bits) & 255);
        }
        $buffer &= (1 << $bits) - 1;
    }
    if ($bits >= 5 || $buffer !== 0 || totpEncodeSecret($decoded) !== $secret) {
        throw new InvalidArgumentException('Ungültiger TOTP-Schlüssel.');
    }
    return $decoded;
}

function totpGenerateSecret(): string
{
    return totpEncodeSecret(random_bytes(20));
}

function totpCodeForCounter(string $secret, int $counter): string
{
    if ($counter < 0) {
        throw new InvalidArgumentException('Ungültiger TOTP-Zeitschritt.');
    }
    $binaryCounter = pack('N2', intdiv($counter, 4294967296), $counter % 4294967296);
    $hash = hash_hmac('sha1', $binaryCounter, totpDecodeSecret($secret), true);
    $offset = ord($hash[19]) & 15;
    $value = unpack('N', substr($hash, $offset, 4))[1] & 0x7fffffff;
    return sprintf('%06d', $value % 1000000);
}

function totpMatchingCounter(string $secret, string $code, int $timestamp, ?int $lastCounter): ?int
{
    if (!preg_match('/\A[0-9]{6}\z/', $code) || $timestamp < 0) {
        return null;
    }
    $counter = intdiv($timestamp, 30);
    foreach ([$counter, $counter - 1, $counter + 1] as $candidate) {
        if ($candidate < 0 || ($lastCounter !== null && $candidate <= $lastCounter)) {
            continue;
        }
        if (hash_equals(totpCodeForCounter($secret, $candidate), $code)) {
            return $candidate;
        }
    }
    return null;
}

function totpEncryptSecret(string $secret, string $key, int $userId): string
{
    if (strlen($key) !== 32 || $userId <= 0) {
        throw new InvalidArgumentException('Ungültige Schlüsselkonfiguration.');
    }
    totpDecodeSecret($secret);
    $nonce = random_bytes(12);
    $tag = '';
    $ciphertext = openssl_encrypt(
        $secret,
        'aes-256-gcm',
        $key,
        OPENSSL_RAW_DATA,
        $nonce,
        $tag,
        'itdoku-totp-v1:' . $userId,
        16
    );
    if ($ciphertext === false || strlen($tag) !== 16) {
        throw new RuntimeException('TOTP-Schlüssel konnte nicht verschlüsselt werden.');
    }
    return base64_encode("\x01" . $nonce . $tag . $ciphertext);
}

function totpDecryptSecret(string $encrypted, string $key, int $userId): string
{
    if (strlen($key) !== 32 || $userId <= 0) {
        throw new InvalidArgumentException('Ungültige Schlüsselkonfiguration.');
    }
    $data = base64_decode($encrypted, true);
    if ($data === false || strlen($data) < 30 || $data[0] !== "\x01") {
        throw new RuntimeException('TOTP-Schlüssel konnte nicht entschlüsselt werden.');
    }
    $secret = openssl_decrypt(
        substr($data, 29),
        'aes-256-gcm',
        $key,
        OPENSSL_RAW_DATA,
        substr($data, 1, 12),
        substr($data, 13, 16),
        'itdoku-totp-v1:' . $userId
    );
    if ($secret === false) {
        throw new RuntimeException('TOTP-Schlüssel konnte nicht entschlüsselt werden.');
    }
    totpDecodeSecret($secret);
    return $secret;
}
