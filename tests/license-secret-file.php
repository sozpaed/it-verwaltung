<?php

declare(strict_types=1);

if (($argv[1] ?? null) === '--isolated-child') {
    require_once dirname(__DIR__) . '/src/license-secrets.php';

    function expectFileKey(bool $condition, string $message): void
    {
        if (!$condition) {
            throw new RuntimeException($message);
        }
    }

    function expectFileKeyFailure(callable $action): void
    {
        try {
            $action();
        } catch (RuntimeException) {
            return;
        }
        throw new RuntimeException('Die erwartete Ausnahme ist ausgeblieben.');
    }

    function writeFileKeyConfiguration(string $path, array $configuration): void
    {
        $json = json_encode($configuration, JSON_THROW_ON_ERROR);
        if (file_put_contents($path, $json) !== strlen($json)) {
            throw new RuntimeException('Testkonfiguration konnte nicht geschrieben werden.');
        }
    }

    $path = dirname(__DIR__) . '/storage/license-keys-test.json';
    $key1 = bin2hex(random_bytes(32));
    $key2 = bin2hex(random_bytes(32));
    putenv('ITDOKU_LICENSE_KEY_ACTIVE_VERSION=1');
    putenv('ITDOKU_LICENSE_KEY_V1=' . bin2hex(random_bytes(32)));
    $config = ['active_version' => 1, 'keys' => ['1' => $key1, '2' => $key2]];
    writeFileKeyConfiguration($path, $config);
    $encrypted1 = encryptLicenseSecretWithConfiguration('test-value', 10, 20);
    expectFileKey($encrypted1['version'] === 1
        && decryptLicenseSecretWithConfiguration($encrypted1['ciphertext'], 10, 1, 20) === 'test-value',
        'Testdatei wurde nicht zum Verschlüsseln und Entschlüsseln verwendet.');
    expectFileKeyFailure(fn () => decryptLicenseSecretWithConfiguration($encrypted1['ciphertext'], 10, 1, 21));

    $config['active_version'] = 2;
    writeFileKeyConfiguration($path, $config);
    $encrypted2 = encryptLicenseSecretWithConfiguration('test-value-2', 11, 20);
    expectFileKey($encrypted2['version'] === 2
        && decryptLicenseSecretWithConfiguration($encrypted1['ciphertext'], 10, 1, 20) === 'test-value'
        && decryptLicenseSecretWithConfiguration($encrypted2['ciphertext'], 11, 2, 20) === 'test-value-2',
        'Aktive oder ältere Schlüsselversion ist nicht verfügbar.');

    unset($config['keys'][1]);
    writeFileKeyConfiguration($path, $config);
    expectFileKeyFailure(fn () => decryptLicenseSecretWithConfiguration($encrypted1['ciphertext'], 10, 1, 20));
    $config['keys'][2] = 'invalid';
    writeFileKeyConfiguration($path, $config);
    expectFileKeyFailure(fn () => encryptLicenseSecretWithConfiguration('test-value', 10, 20));
    $config['active_version'] = 256;
    writeFileKeyConfiguration($path, $config);
    expectFileKeyFailure(fn () => activeLicenseEncryptionKeyVersion());
    file_put_contents($path, '{invalid');
    expectFileKeyFailure(fn () => activeLicenseEncryptionKeyVersion());
    unlink($path);
    expectFileKeyFailure(fn () => encryptLicenseSecretWithConfiguration('test-value', 10, 20));

    file_put_contents(dirname(__DIR__) . '/config.php', "<?php return ['LICENSE_KEY_SOURCE' => 'invalid'];");
    expectFileKeyFailure(fn () => activeLicenseEncryptionKeyVersion());
    echo "Lokale Test-Schlüsseldatei erfolgreich geprüft.\n";
    exit;
}

$directory = sys_get_temp_dir() . DIRECTORY_SEPARATOR . 'itdoku-license-file-' . bin2hex(random_bytes(12));
if (!mkdir($directory, 0700)) {
    throw new RuntimeException('Isoliertes Testverzeichnis konnte nicht erstellt werden.');
}
try {
    if (!mkdir($directory . '/src', 0700) || !mkdir($directory . '/storage', 0700)
        || !mkdir($directory . '/tests', 0700)
        || !copy(dirname(__DIR__) . '/src/license-secrets.php', $directory . '/src/license-secrets.php')
        || !copy(__FILE__, $directory . '/tests/license-secret-file.php')
        || file_put_contents($directory . '/config.php', "<?php return ['LICENSE_KEY_SOURCE' => 'test_file'];") === false) {
        throw new RuntimeException('Isolierte Testkopie konnte nicht eingerichtet werden.');
    }
    $process = proc_open(
        [PHP_BINARY, $directory . '/tests/license-secret-file.php', '--isolated-child'],
        [0 => ['pipe', 'r'], 1 => ['pipe', 'w'], 2 => ['pipe', 'w']],
        $pipes
    );
    if (!is_resource($process)) {
        throw new RuntimeException('Isolierter Testprozess konnte nicht gestartet werden.');
    }
    fclose($pipes[0]);
    $stdout = stream_get_contents($pipes[1]);
    fclose($pipes[1]);
    $stderr = stream_get_contents($pipes[2]);
    fclose($pipes[2]);
    $exitCode = proc_close($process);
    if ($exitCode !== 0) {
        throw new RuntimeException("Isolierter Dateitest fehlgeschlagen:\n" . $stdout . $stderr);
    }
    echo $stdout;
} finally {
    foreach (['storage/license-keys-test.json', 'config.php', 'src/license-secrets.php',
        'tests/license-secret-file.php'] as $file) {
        if (is_file($directory . '/' . $file) && !unlink($directory . '/' . $file)) {
            throw new RuntimeException('Eine isolierte Testdatei konnte nicht entfernt werden.');
        }
    }
    foreach (['src', 'storage', 'tests'] as $folder) {
        if (is_dir($directory . '/' . $folder) && !rmdir($directory . '/' . $folder)) {
            throw new RuntimeException('Ein isoliertes Testverzeichnis konnte nicht entfernt werden.');
        }
    }
    if (!rmdir($directory)) {
        throw new RuntimeException('Das isolierte Testverzeichnis konnte nicht entfernt werden.');
    }
}
