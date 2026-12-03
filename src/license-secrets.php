<?php

declare(strict_types=1);

function licenseEncryptionKeySource(): string
{
    $path = dirname(__DIR__) . '/config.php';
    if (!is_file($path)) {
        return 'environment';
    }
    $configuration = require $path;
    if (!is_array($configuration)) {
        throw new RuntimeException('Die Lizenzschlüsselkonfiguration ist ungültig.');
    }
    $source = $configuration['LICENSE_KEY_SOURCE'] ?? 'environment';
    if (!is_string($source) || !in_array($source, ['environment', 'test_file'], true)) {
        throw new RuntimeException('Die Lizenzschlüsselquelle ist ungültig.');
    }
    if ($source === 'test_file' && !in_array(PHP_SAPI, ['cli', 'cli-server'], true)) {
        throw new RuntimeException('Die Test-Schlüsseldatei ist nur für lokale Tests vorgesehen.');
    }
    return $source;
}

function licenseTestFileConfiguration(): array
{
    $path = dirname(__DIR__) . '/storage/license-keys-test.json';
    if (is_link(dirname($path)) || is_link($path) || !is_file($path)) {
        throw new RuntimeException('Die Test-Schlüsseldatei fehlt oder ist ungültig.');
    }
    $contents = @file_get_contents($path, false, null, 0, 32769);
    if (!is_string($contents) || strlen($contents) > 32768) {
        throw new RuntimeException('Die Test-Schlüsseldatei kann nicht gelesen werden oder ist zu groß.');
    }
    try {
        $configuration = json_decode($contents, true, 16, JSON_THROW_ON_ERROR);
    } catch (JsonException) {
        throw new RuntimeException('Die Test-Schlüsseldatei enthält ungültiges JSON.');
    }
    if (!is_array($configuration) || !is_int($configuration['active_version'] ?? null)
        || $configuration['active_version'] < 1 || $configuration['active_version'] > 255
        || !is_array($configuration['keys'] ?? null)) {
        throw new RuntimeException('Die Test-Schlüsseldatei ist ungültig.');
    }
    return $configuration;
}

function activeLicenseEncryptionKeyVersion(): int
{
    $source = licenseEncryptionKeySource();
    $version = $source === 'test_file'
        ? (string) licenseTestFileConfiguration()['active_version']
        : getenv('ITDOKU_LICENSE_KEY_ACTIVE_VERSION');
    if (!is_string($version) || !preg_match('/\A[1-9][0-9]{0,2}\z/', $version) || (int) $version > 255) {
        throw new RuntimeException('Die aktive Version des Lizenzschlüssels ist nicht konfiguriert.');
    }

    licenseEncryptionKey((int) $version);
    return (int) $version;
}

function licenseEncryptionKey(int $version): string
{
    if ($version < 1 || $version > 255) {
        throw new InvalidArgumentException('Ungültige Lizenzschlüsselversion.');
    }
    $source = licenseEncryptionKeySource();
    $key = $source === 'test_file'
        ? (licenseTestFileConfiguration()['keys'][$version] ?? null)
        : getenv('ITDOKU_LICENSE_KEY_V' . $version);
    if (!is_string($key) || !preg_match('/\A[a-f0-9]{64}\z/', $key)) {
        throw new RuntimeException('Der Lizenzschlüssel ist nicht verfügbar oder ungültig.');
    }
    $decoded = hex2bin($key);
    if ($decoded === false) {
        throw new RuntimeException('Der Lizenzschlüssel ist nicht verfügbar oder ungültig.');
    }
    return $decoded;
}

function encryptLicenseSecret(
    string $plaintext,
    int $recordId,
    int $version,
    string $key,
    ?int $contextId = null
): string
{
    validateLicenseSecretContext($recordId, $version, $key, $contextId);
    if ($plaintext === '' || strlen($plaintext) > 4096 || str_contains($plaintext, "\0")) {
        throw new InvalidArgumentException('Der Lizenzschlüssel ist leer oder ungültig.');
    }

    $nonce = random_bytes(12);
    $tag = '';
    $ciphertext = openssl_encrypt(
        $plaintext,
        'aes-256-gcm',
        $key,
        OPENSSL_RAW_DATA,
        $nonce,
        $tag,
        licenseSecretAssociatedData($recordId, $version, $contextId),
        16
    );
    if ($ciphertext === false || strlen($tag) !== 16) {
        throw new RuntimeException('Der Lizenzschlüssel konnte nicht verschlüsselt werden.');
    }
    return base64_encode("\x01" . $nonce . $tag . $ciphertext);
}

function decryptLicenseSecret(
    string $encrypted,
    int $recordId,
    int $version,
    string $key,
    ?int $contextId = null
): string
{
    validateLicenseSecretContext($recordId, $version, $key, $contextId);
    $data = base64_decode($encrypted, true);
    if ($data === false || strlen($data) < 30 || $data[0] !== "\x01") {
        throw new RuntimeException('Der Lizenzschlüssel konnte nicht entschlüsselt werden.');
    }
    $plaintext = openssl_decrypt(
        substr($data, 29),
        'aes-256-gcm',
        $key,
        OPENSSL_RAW_DATA,
        substr($data, 1, 12),
        substr($data, 13, 16),
        licenseSecretAssociatedData($recordId, $version, $contextId)
    );
    if ($plaintext === false || $plaintext === '' || strlen($plaintext) > 4096 || str_contains($plaintext, "\0")) {
        throw new RuntimeException('Der Lizenzschlüssel konnte nicht entschlüsselt werden.');
    }
    return $plaintext;
}

function encryptLicenseSecretWithConfiguration(
    string $plaintext,
    int $recordId,
    ?int $contextId = null
): array
{
    $version = activeLicenseEncryptionKeyVersion();
    return [
        'version' => $version,
        'ciphertext' => encryptLicenseSecret(
            $plaintext, $recordId, $version, licenseEncryptionKey($version), $contextId
        ),
    ];
}

function decryptLicenseSecretWithConfiguration(
    string $encrypted,
    int $recordId,
    int $version,
    ?int $contextId = null
): string
{
    return decryptLicenseSecret($encrypted, $recordId, $version, licenseEncryptionKey($version), $contextId);
}

function validateLicenseSecretContext(int $recordId, int $version, string $key, ?int $contextId): void
{
    if ($recordId <= 0 || $version < 1 || $version > 255 || strlen($key) !== 32
        || ($contextId !== null && $contextId <= 0)) {
        throw new InvalidArgumentException('Ungültige Lizenzschlüsselkonfiguration.');
    }
}

function licenseSecretAssociatedData(int $recordId, int $version, ?int $contextId = null): string
{
    return 'itdoku-license-key:v1:' . $version . ':' . $recordId
        . ($contextId === null ? '' : ':context:' . $contextId);
}
