<?php

declare(strict_types=1);

require_once dirname(__DIR__) . '/src/audit.php';
require_once dirname(__DIR__) . '/src/users.php';

$configPath = getenv('ITDOKU_2FA_TEST_CONFIG');
if (!is_string($configPath) || !is_file($configPath)) {
    throw new RuntimeException('ITDOKU_2FA_TEST_CONFIG muss auf eine isolierte Testdatenbank zeigen.');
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
    [PDO::ATTR_ERRMODE => PDO::ERRMODE_EXCEPTION, PDO::ATTR_DEFAULT_FETCH_MODE => PDO::FETCH_ASSOC]
);
if ($db->query('SELECT DATABASE()')->fetchColumn() !== 'itdoku_2fa_test') {
    throw new RuntimeException('Unerwartete Testdatenbank.');
}

function expectAudit(bool $condition, string $message): void
{
    if (!$condition) {
        throw new RuntimeException($message);
    }
}

function expectAuditException(string $class, callable $action): void
{
    try {
        $action();
    } catch (Throwable $exception) {
        if (get_class($exception) !== $class) {
            throw $exception;
        }
        return;
    }
    throw new RuntimeException('Die erwartete Protokollausnahme ist ausgeblieben.');
}

$name = 'test-audit-' . bin2hex(random_bytes(12));
$password = 'test-' . bin2hex(random_bytes(12));
$id = createUser($db, $name, $password, true, false);
$details = ['attempt_ref' => str_repeat('a', 64), 'result' => 'invalid_credentials'];
$originalDetails = null;
$sequence = null;
try {
    expectAuditException(InvalidArgumentException::class, fn () => auditNormalizeDetails(['password' => 'must-not-log']));
    expectAuditException(InvalidArgumentException::class, fn () => auditAppendEvent($db, $id, 'unknown_event'));
    auditAppendEvent($db, null, 'login_failed', $details);
    $events = auditEvents($db);
    expectAudit($events !== [] && $events[0]['event_type'] === 'login_failed', 'Ereignis wurde nicht protokolliert.');
    expectAudit(!str_contains($events[0]['details'], 'password') && !str_contains($events[0]['details'], 'secret'),
        'Vertrauliche Protokolldaten wurden gespeichert.');

    $before = (int) $db->query('SELECT last_sequence FROM audit_log_state WHERE id = 1')->fetchColumn();
    expectAuditException(RuntimeException::class, fn () => auditTransaction(
        $db,
        function () use ($db, $id): void {
            $db->prepare('UPDATE app_users SET can_manage_handover = 1 WHERE id = ?')->execute([$id]);
        },
        function () use ($db, $id): void {
            auditAppendEvent($db, $id, 'permission_changed', ['permission' => 'handover', 'allowed' => true], $id, 'user', (string) $id);
            throw new RuntimeException('test rollback');
        }
    ));
    expectAudit((int) $db->query('SELECT can_manage_handover FROM app_users WHERE id = ' . $id)->fetchColumn() === 0,
        'Geschäftsänderung wurde trotz fehlgeschlagenem Protokoll nicht zurückgerollt.');
    expectAudit((int) $db->query('SELECT last_sequence FROM audit_log_state WHERE id = 1')->fetchColumn() === $before,
        'Audit-Ereignis wurde trotz Rollback gespeichert.');

    $row = $db->query('SELECT sequence, details FROM audit_events ORDER BY sequence DESC LIMIT 1')->fetch();
    $sequence = (int) $row['sequence'];
    $originalDetails = $row['details'];
    $db->prepare('UPDATE audit_events SET details = ? WHERE sequence = ?')->execute(['{"tampered":true}', $sequence]);
    expectAuditException(RuntimeException::class, fn () => auditEvents($db));
    expectAuditException(RuntimeException::class, fn () => auditAppendEvent($db, $id, 'password_changed'));
    $db->prepare('UPDATE audit_events SET details = ? WHERE sequence = ?')->execute([$originalDetails, $sequence]);
    auditEvents($db);
    echo "Audit-Protokolltests für HMAC-Kette, Rollback und Vertraulichkeit erfolgreich.\n";
} finally {
    if ($sequence !== null && is_string($originalDetails)) {
        $db->prepare('UPDATE audit_events SET details = ? WHERE sequence = ?')->execute([$originalDetails, $sequence]);
    }
    $db->prepare('DELETE FROM login_attempts WHERE username = ?')->execute(['2fa:' . $id]);
    $db->prepare('DELETE FROM two_factor_recovery_codes WHERE user_id = ?')->execute([$id]);
    $db->prepare('DELETE FROM two_factor_reset_log WHERE actor_id = ? OR target_id = ?')->execute([$id, $id]);
    $db->prepare('DELETE FROM app_users WHERE id = ?')->execute([$id]);
}
