<?php

declare(strict_types=1);

require_once dirname(__DIR__) . '/src/totp.php';
require_once dirname(__DIR__) . '/src/totp-key.php';

function expectTotp(bool $condition, string $message): void
{
    if (!$condition) {
        throw new RuntimeException($message);
    }
}

function expectTotpException(string $class, callable $action): void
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

$secret = totpEncodeSecret('12345678901234567890');
foreach ([
    59 => '287082',
    1111111109 => '081804',
    1111111111 => '050471',
    1234567890 => '005924',
    2000000000 => '279037',
    20000000000 => '353130',
] as $timestamp => $expected) {
    expectTotp(totpCodeForCounter($secret, intdiv($timestamp, 30)) === $expected, 'TOTP-Testvektor fehlgeschlagen.');
}
expectTotp(totpMatchingCounter($secret, '287082', 59, null) === 1, 'Gültiger Code wurde abgewiesen.');
expectTotp(totpMatchingCounter($secret, '287082', 60, null) === 1, 'Benachbarter Zeitschritt wurde abgewiesen.');
expectTotp(totpMatchingCounter($secret, '287082', 59, 1) === null, 'Erneute Verwendung wurde zugelassen.');
expectTotp(totpMatchingCounter($secret, 'invalid', 59, null) === null, 'Ungültiges Codeformat wurde akzeptiert.');
expectTotpException(InvalidArgumentException::class, fn () => totpDecodeSecret('INVALID!'));
expectTotpException(InvalidArgumentException::class, fn () => totpDecodeSecret('B'));

$generated = totpGenerateSecret();
expectTotp(strlen(totpDecodeSecret($generated)) === 20, 'Der generierte Schlüssel hat eine falsche Länge.');
$key = random_bytes(32);
$encrypted = totpEncryptSecret($generated, $key, 1);
expectTotp(totpDecryptSecret($encrypted, $key, 1) === $generated, 'Verschlüsselter Schlüssel konnte nicht gelesen werden.');
expectTotpException(RuntimeException::class, fn () => totpDecryptSecret($encrypted, $key, 2));
expectTotpException(RuntimeException::class, fn () => totpDecryptSecret($encrypted, random_bytes(32), 1));
$modified = base64_decode($encrypted, true);
$modified[29] = chr(ord($modified[29]) ^ 1);
expectTotpException(RuntimeException::class, fn () => totpDecryptSecret(base64_encode($modified), $key, 1));
expectTotpException(InvalidArgumentException::class, fn () => totpEncryptSecret($generated, 'short', 1));

$testDirectory = sys_get_temp_dir() . DIRECTORY_SEPARATOR . 'itdoku-totp-' . bin2hex(random_bytes(16));
if (!mkdir($testDirectory, 0700)) {
    throw new RuntimeException('Temporäres Testverzeichnis konnte nicht erstellt werden.');
}
$keyPath = $testDirectory . DIRECTORY_SEPARATOR . 'totp.key';
$invalidPath = $testDirectory . DIRECTORY_SEPARATOR . 'invalid.key';
try {
    expectTotpException(RuntimeException::class, fn () => loadTotpKeyFile($keyPath));
    expectTotpException(RuntimeException::class, fn () => createTotpKeyFile($testDirectory . DIRECTORY_SEPARATOR . 'missing' . DIRECTORY_SEPARATOR . 'totp.key'));
    createTotpKeyFile($keyPath);
    $fileKey = loadTotpKeyFile($keyPath);
    expectTotp(strlen($fileKey) === 32, 'Der gespeicherte Schlüssel hat eine falsche Länge.');
    $fileEncrypted = totpEncryptSecret($generated, $fileKey, 1);
    expectTotp(totpDecryptSecret($fileEncrypted, loadTotpKeyFile($keyPath), 1) === $generated,
        'Der gespeicherte Schlüssel kann nicht zur Wiederherstellung verwendet werden.');
    expectTotpException(RuntimeException::class, fn () => createTotpKeyFile($keyPath));
    expectTotp(hash_equals($fileKey, loadTotpKeyFile($keyPath)), 'Der bestehende Schlüssel wurde überschrieben.');
    foreach (['', str_repeat('g', 64), str_repeat('a', 63), str_repeat('a', 65)] as $invalid) {
        if (file_put_contents($invalidPath, $invalid) !== strlen($invalid)) {
            throw new RuntimeException('Ungültige Testdatei konnte nicht geschrieben werden.');
        }
        expectTotpException(RuntimeException::class, fn () => loadTotpKeyFile($invalidPath));
    }
} finally {
    if (file_exists($keyPath) && !unlink($keyPath)) {
        throw new RuntimeException('Temporäre Testschlüsseldatei konnte nicht entfernt werden.');
    }
    if (file_exists($invalidPath) && !unlink($invalidPath)) {
        throw new RuntimeException('Ungültige Testdatei konnte nicht entfernt werden.');
    }
    if (!rmdir($testDirectory)) {
        throw new RuntimeException('Temporäres Testverzeichnis konnte nicht entfernt werden.');
    }
}
echo "TOTP-Grundlagen erfolgreich getestet.\n";
