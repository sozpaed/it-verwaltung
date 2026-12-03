<?php

declare(strict_types=1);

require_once dirname(__DIR__) . '/src/license-secrets.php';

function expectLicenseSecret(bool $condition, string $message): void
{
    if (!$condition) {
        throw new RuntimeException($message);
    }
}

function expectLicenseSecretException(string $class, callable $action): void
{
    try {
        $action();
    } catch (Throwable $exception) {
        if (get_class($exception) !== $class) {
            throw $exception;
        }
        return;
    }
    throw new RuntimeException('Die erwartete Ausnahme ist ausgeblieben.');
}

$key = random_bytes(32);
$licenseKey = 'ABCD-EFGH-1234';
$encrypted = encryptLicenseSecret($licenseKey, 42, 1, $key);
expectLicenseSecret(decryptLicenseSecret($encrypted, 42, 1, $key) === $licenseKey,
    'Der verschlüsselte Lizenzschlüssel ließ sich nicht wiederherstellen.');
expectLicenseSecret($encrypted !== encryptLicenseSecret($licenseKey, 42, 1, $key),
    'Die Verschlüsselung verwendete keinen neuen Nonce.');
expectLicenseSecretException(RuntimeException::class, fn () => decryptLicenseSecret($encrypted, 43, 1, $key));
expectLicenseSecretException(RuntimeException::class, fn () => decryptLicenseSecret($encrypted, 42, 2, $key));
expectLicenseSecretException(RuntimeException::class, fn () => decryptLicenseSecret($encrypted, 42, 1, random_bytes(32)));
expectLicenseSecretException(RuntimeException::class, fn () => decryptLicenseSecret('invalid', 42, 1, $key));
$modified = base64_decode($encrypted, true);
$modified[29] = chr(ord($modified[29]) ^ 1);
expectLicenseSecretException(RuntimeException::class,
    fn () => decryptLicenseSecret(base64_encode($modified), 42, 1, $key));
expectLicenseSecretException(InvalidArgumentException::class, fn () => encryptLicenseSecret('', 42, 1, $key));
expectLicenseSecretException(InvalidArgumentException::class, fn () => encryptLicenseSecret(str_repeat('x', 4097), 42, 1, $key));
expectLicenseSecretException(InvalidArgumentException::class, fn () => encryptLicenseSecret("key\0value", 42, 1, $key));
expectLicenseSecretException(InvalidArgumentException::class, fn () => encryptLicenseSecret($licenseKey, 0, 1, $key));
expectLicenseSecretException(InvalidArgumentException::class, fn () => encryptLicenseSecret($licenseKey, 42, 1, 'short'));
$contextBound = encryptLicenseSecret($licenseKey, 42, 1, $key, 501);
expectLicenseSecret(decryptLicenseSecret($contextBound, 42, 1, $key, 501) === $licenseKey,
    'Der verschlüsselte Lizenzschlüssel ist nicht an seinen Lizenzbestand gebunden.');
expectLicenseSecretException(RuntimeException::class,
    fn () => decryptLicenseSecret($contextBound, 42, 1, $key, 502));
expectLicenseSecretException(InvalidArgumentException::class,
    fn () => encryptLicenseSecret($licenseKey, 42, 1, $key, 0));

$previousVersion = getenv('ITDOKU_LICENSE_KEY_ACTIVE_VERSION');
$previousKey = getenv('ITDOKU_LICENSE_KEY_V1');
$previousKeyV2 = getenv('ITDOKU_LICENSE_KEY_V2');
$previousKeyV3 = getenv('ITDOKU_LICENSE_KEY_V3');
try {
    putenv('ITDOKU_LICENSE_KEY_ACTIVE_VERSION=1');
    putenv('ITDOKU_LICENSE_KEY_V1=' . bin2hex($key));
    $environmentKeyV2 = random_bytes(32);
    putenv('ITDOKU_LICENSE_KEY_V2=' . bin2hex($environmentKeyV2));
    $environmentEncryptedV1 = encryptLicenseSecretWithConfiguration($licenseKey, 42);
    expectLicenseSecret($environmentEncryptedV1['version'] === 1
        && decryptLicenseSecretWithConfiguration($environmentEncryptedV1['ciphertext'], 42, 1) === $licenseKey,
        'Der erste Umgebungs-Schlüssel ließ sich nicht verwenden.');
    $contextEncrypted = encryptLicenseSecretWithConfiguration($licenseKey, 42, 501);
    expectLicenseSecret(decryptLicenseSecretWithConfiguration(
        $contextEncrypted['ciphertext'], 42, $contextEncrypted['version'], 501
    ) === $licenseKey, 'Die Lizenzbestandbindung mit Umgebungs-Schlüsseln ist ungültig.');

    putenv('ITDOKU_LICENSE_KEY_ACTIVE_VERSION=2');
    $environmentEncryptedV2 = encryptLicenseSecretWithConfiguration($licenseKey, 42);
    expectLicenseSecret($environmentEncryptedV2['version'] === 2
        && decryptLicenseSecretWithConfiguration($environmentEncryptedV2['ciphertext'], 42, 2) === $licenseKey
        && decryptLicenseSecretWithConfiguration($environmentEncryptedV1['ciphertext'], 42, 1) === $licenseKey,
        'Die Schlüsselversionierung unterstützt keine Rotation.');
    putenv('ITDOKU_LICENSE_KEY_V3=');
    putenv('ITDOKU_LICENSE_KEY_ACTIVE_VERSION=3');
    expectLicenseSecretException(RuntimeException::class, fn () => activeLicenseEncryptionKeyVersion());
    putenv('ITDOKU_LICENSE_KEY_ACTIVE_VERSION=invalid');
    expectLicenseSecretException(RuntimeException::class, fn () => activeLicenseEncryptionKeyVersion());
} finally {
    $previousVersion === false
        ? putenv('ITDOKU_LICENSE_KEY_ACTIVE_VERSION')
        : putenv('ITDOKU_LICENSE_KEY_ACTIVE_VERSION=' . $previousVersion);
    $previousKey === false
        ? putenv('ITDOKU_LICENSE_KEY_V1')
        : putenv('ITDOKU_LICENSE_KEY_V1=' . $previousKey);
    $previousKeyV2 === false
        ? putenv('ITDOKU_LICENSE_KEY_V2')
        : putenv('ITDOKU_LICENSE_KEY_V2=' . $previousKeyV2);
    $previousKeyV3 === false
        ? putenv('ITDOKU_LICENSE_KEY_V3')
        : putenv('ITDOKU_LICENSE_KEY_V3=' . $previousKeyV3);
}

echo "Lizenzschlüsselverschlüsselung erfolgreich getestet.\n";
