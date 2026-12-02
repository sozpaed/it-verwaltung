<?php

declare(strict_types=1);

require_once dirname(__DIR__) . '/src/two-factor.php';

$configPath = getenv('ITDOKU_2FA_TEST_CONFIG');
if (!is_string($configPath) || !is_file($configPath)) {
    throw new RuntimeException('ITDOKU_2FA_TEST_CONFIG muss auf die Konfiguration einer isolierten Testdatenbank zeigen.');
}
$config = json_decode((string) file_get_contents($configPath), true, 512, JSON_THROW_ON_ERROR);
if (!is_array($config) || !is_int($config['port'] ?? null) || $config['port'] < 1
    || $config['port'] > 65535 || $config['port'] === 3307 || !is_string($config['password'] ?? null)) {
    throw new RuntimeException('Ungültige isolierte Testdatenbankkonfiguration.');
}
$db = new PDO(
    'mysql:host=127.0.0.1;port=' . $config['port'] . ';dbname=itdoku_2fa_test;charset=utf8mb4',
    'itdoku_test',
    $config['password'],
    [PDO::ATTR_ERRMODE => PDO::ERRMODE_EXCEPTION, PDO::ATTR_DEFAULT_FETCH_MODE => PDO::FETCH_ASSOC, PDO::ATTR_EMULATE_PREPARES => false]
);
if ($db->query('SELECT DATABASE()')->fetchColumn() !== 'itdoku_2fa_test') {
    throw new RuntimeException('Unerwartete Testdatenbank.');
}

if (($argv[1] ?? '') === '--concurrency-worker') {
    $data = json_decode((string) stream_get_contents(STDIN), true, 512, JSON_THROW_ON_ERROR);
    $valid = twoFactorAuthenticate($db, $data['id'], $data['passwordVersion'], $data['authVersion'],
        $data['code'], hex2bin($data['key']), $data['timestamp']);
    echo $valid ? 'accepted' : 'rejected';
    exit;
}

function expectTwoFactor(bool $condition, string $message): void
{
    if (!$condition) {
        throw new RuntimeException($message);
    }
}

function expectTwoFactorException(string $class, callable $action): void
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

function expectSingleConcurrentAcceptance(array $data): void
{
    $payload = json_encode($data, JSON_THROW_ON_ERROR);
    $workers = [];
    for ($i = 0; $i < 2; $i++) {
        $process = proc_open([PHP_BINARY, __FILE__, '--concurrency-worker'], [
            0 => ['pipe', 'r'], 1 => ['pipe', 'w'], 2 => ['pipe', 'w'],
        ], $pipes);
        if (!is_resource($process)) {
            throw new RuntimeException('Paralleler Testprozess konnte nicht gestartet werden.');
        }
        fwrite($pipes[0], $payload);
        fclose($pipes[0]);
        $workers[] = [$process, $pipes];
    }
    $results = [];
    foreach ($workers as [$process, $pipes]) {
        $results[] = stream_get_contents($pipes[1]);
        $error = stream_get_contents($pipes[2]);
        fclose($pipes[1]);
        fclose($pipes[2]);
        if (proc_close($process) !== 0) {
            throw new RuntimeException('Paralleler Testprozess fehlgeschlagen: ' . $error);
        }
    }
    sort($results);
    expectTwoFactor($results === ['accepted', 'rejected'], 'Paralleles Replay wurde nicht verhindert.');
}

$ids = [];
$key = random_bytes(32);
$baseCounter = 2000000;
$timestamp = $baseCounter * 30;
$password = 'test-' . bin2hex(random_bytes(12));
try {
    $accounts = [];
    foreach ([true, false, false] as $admin) {
        $name = 'test-2fa-' . bin2hex(random_bytes(12));
        createUser($db, $name, $password, $admin, false, false, 'it_team');
        $id = (int) $db->lastInsertId();
        $ids[] = $id;
        $account = twoFactorAccount($db, $id);
        expectTwoFactor($account !== null, 'Testkonto fehlt.');
        expectTwoFactor(twoFactorRequired($account) === $admin, '2FA-Pflicht für Administrator oder Profil ist falsch.');
        do {
            $secret = totpGenerateSecret();
            $distinctCodes = [];
            for ($offset = -1; $offset <= 3; $offset++) {
                $distinctCodes[] = totpCodeForCounter($secret, $baseCounter + $offset);
            }
        } while (count(array_unique($distinctCodes)) !== count($distinctCodes));
        $version = hash('sha256', $account['password_hash']);
        $codes = twoFactorEnroll($db, $id, $version, 0, $secret, $distinctCodes[1], $key, $timestamp);
        $enrolled = twoFactorAccount($db, $id);
        expectTwoFactor(count($codes) === 10 && $enrolled['totp_secret'] !== $secret
            && totpDecryptSecret($enrolled['totp_secret'], $key, $id) === $secret, 'Einrichtung oder Verschlüsselung fehlgeschlagen.');
        expectTwoFactor(!twoFactorSessionMatches($enrolled, $version, 0)
            && twoFactorSessionMatches($enrolled, $version, 1), 'Sitzungsversion wurde nicht erneuert.');
        $accounts[] = ['id' => $id, 'secret' => $secret, 'version' => $version, 'codes' => $codes];
    }
    [$admin, $target, $race] = $accounts;
    $profileAccount = twoFactorAccount($db, $target['id']);
    $profileAccount['profile_required'] = 1;
    expectTwoFactor(twoFactorRequired($profileAccount), 'Aktivierte Profilpflicht wird nicht erkannt.');
    expectTwoFactor(!twoFactorAuthenticate($db, $target['id'], $target['version'], 1,
        totpCodeForCounter($target['secret'], $baseCounter), $key, $timestamp), 'Einrichtungscode erneut akzeptiert.');
    expectTwoFactor(twoFactorAuthenticate($db, $target['id'], $target['version'], 1,
        totpCodeForCounter($target['secret'], $baseCounter + 1), $key, $timestamp + 30), 'Gültiger Code abgewiesen.');
    expectTwoFactor(!twoFactorAuthenticate($db, $target['id'], $target['version'], 1,
        totpCodeForCounter($target['secret'], $baseCounter + 1), $key, $timestamp + 30), 'TOTP-Replay akzeptiert.');
    expectTwoFactor(twoFactorAuthenticate($db, $target['id'], $target['version'], 1,
        $target['codes'][0], $key, $timestamp + 30), 'Wiederherstellungscode abgewiesen.');
    expectTwoFactor(!twoFactorAuthenticate($db, $target['id'], $target['version'], 1,
        $target['codes'][0], $key, $timestamp + 30), 'Wiederherstellungscode erneut akzeptiert.');
    for ($i = 0; $i < 4; $i++) {
        expectTwoFactor(!twoFactorAuthenticate($db, $target['id'], $target['version'], 1, 'invalid', $key, $timestamp),
            'Ungültiger Code wurde akzeptiert.');
    }
    expectTwoFactorException(InvalidArgumentException::class, fn () => twoFactorAuthenticate(
        $db, $target['id'], $target['version'], 1, $target['codes'][1], $key, $timestamp
    ));

    $payload = [
        'id' => $race['id'], 'passwordVersion' => $race['version'], 'authVersion' => 1,
        'code' => totpCodeForCounter($race['secret'], $baseCounter + 1),
        'key' => bin2hex($key), 'timestamp' => $timestamp + 30,
    ];
    expectSingleConcurrentAcceptance($payload);
    $payload['code'] = $race['codes'][0];
    expectSingleConcurrentAcceptance($payload);
    expectTwoFactorException(InvalidArgumentException::class, fn () => twoFactorReset($db, $admin['id'], $admin['id'], $admin['version'], 1));
    expectTwoFactorException(RuntimeException::class, fn () => twoFactorReset($db, $target['id'], $admin['id'], $target['version'], 1));
    twoFactorReset($db, $admin['id'], $target['id'], $admin['version'], 1);
    $reset = twoFactorAccount($db, $target['id']);
    expectTwoFactor($reset['totp_secret'] === null && twoFactorRequired($reset) && !twoFactorSessionMatches($reset, $target['version'], 1),
        'Reset hat das Geheimnis oder die alte Sitzung nicht ungültig gemacht.');
    $remaining = $db->prepare('SELECT COUNT(*) FROM two_factor_recovery_codes WHERE user_id = ?');
    $remaining->execute([$target['id']]);
    expectTwoFactor((int) $remaining->fetchColumn() === 0, 'Wiederherstellungscodes blieben nach Reset gültig.');
    $attempts = $db->prepare('SELECT COUNT(*) FROM login_attempts WHERE username = ?');
    $attempts->execute(['2fa:' . $target['id']]);
    expectTwoFactor((int) $attempts->fetchColumn() === 0, '2FA-Sperre blieb nach Reset bestehen.');
    $log = $db->prepare('SELECT COUNT(*) FROM two_factor_reset_log WHERE actor_id = ? AND target_id = ?');
    $log->execute([$admin['id'], $target['id']]);
    expectTwoFactor((int) $log->fetchColumn() === 1, 'Reset wurde nicht protokolliert.');
    echo "2FA-Datenbanktests einschließlich parallelem Replay erfolgreich.\n";
} finally {
    foreach ($ids as $id) {
        $db->prepare('DELETE FROM two_factor_reset_log WHERE actor_id = ? OR target_id = ?')->execute([$id, $id]);
        $db->prepare('DELETE FROM two_factor_recovery_codes WHERE user_id = ?')->execute([$id]);
        $db->prepare('DELETE FROM login_attempts WHERE username = ?')->execute(['2fa:' . $id]);
        $db->prepare('DELETE FROM app_users WHERE id = ?')->execute([$id]);
    }
}
