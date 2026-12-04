<?php

declare(strict_types=1);

require_once __DIR__ . '/totp.php';
require_once __DIR__ . '/users.php';
require_once __DIR__ . '/audit.php';

function twoFactorRequired(array $account): bool
{
    return (bool) $account['can_manage_users'] || (bool) $account['profile_required'] || (bool) $account['totp_enrollment_required'];
}

function twoFactorAccount(PDO $database, int $userId, bool $lock = false): ?array
{
    $inventoryPermissionFields = inventoryAccessPermissionsAvailable($database)
        ? 'u.can_read_inventory, u.can_edit_inventory'
        : '0 AS can_read_inventory, 0 AS can_edit_inventory';
    $licensePermissionFields = licensePermissionsAvailable($database)
        ? 'u.can_manage_licenses, u.can_view_license_keys'
        : '0 AS can_manage_licenses, 0 AS can_view_license_keys';
    $ticketPermissionField = ticketPermissionsAvailable($database)
        ? 'u.can_manage_tickets'
        : '0 AS can_manage_tickets';
    $documentationPermissionFields = documentationPermissionsAvailable($database)
        ? 'u.can_manage_documentation, u.can_read_restricted_documents'
        : '0 AS can_manage_documentation, 0 AS can_read_restricted_documents';
    $sql = 'SELECT u.id, u.username, u.password_hash, u.can_manage_users, u.can_manage_handover,
                   u.can_manage_inventory_settings, ' . $inventoryPermissionFields . ', ' . $licensePermissionFields . ',
                   ' . $ticketPermissionField . ', ' . $documentationPermissionFields . ',
                   u.two_factor_profile, u.totp_secret, u.totp_last_counter, u.totp_enrollment_required,
                   u.auth_version, p.required AS profile_required
            FROM app_users u INNER JOIN two_factor_profiles p ON p.profile = u.two_factor_profile
            WHERE u.id = ? AND u.active = 1' . ($lock ? ' FOR UPDATE' : '');
    $query = $database->prepare($sql);
    $query->execute([$userId]);
    $account = $query->fetch();
    return $account === false ? null : $account;
}

function twoFactorSessionMatches(?array $account, mixed $passwordVersion, mixed $authVersion): bool
{
    return $account !== null
        && passwordVersionMatches($account['password_hash'], $passwordVersion)
        && is_int($authVersion)
        && (int) $account['auth_version'] === $authVersion;
}

function twoFactorRecoveryCodes(): array
{
    $codes = [];
    for ($i = 0; $i < 10; $i++) {
        $codes[] = implode('-', str_split(strtoupper(bin2hex(random_bytes(16))), 8));
    }
    return $codes;
}

function twoFactorRecoveryHash(string $code): ?string
{
    $normalized = strtoupper(trim($code));
    if (!preg_match('/\A[0-9A-F]{8}(?:-[0-9A-F]{8}){3}\z/', $normalized)) {
        return null;
    }
    return hash('sha256', str_replace('-', '', $normalized));
}

function twoFactorEnroll(PDO $database, int $userId, string $passwordVersion, int $authVersion, string $secret, string $code, string $key, int $timestamp): array
{
    $ownsTransaction = !$database->inTransaction();
    if ($ownsTransaction) {
        $database->beginTransaction();
    }
    try {
        $account = twoFactorAccount($database, $userId, true);
        if (!twoFactorSessionMatches($account, $passwordVersion, $authVersion) || $account['totp_secret'] !== null) {
            throw new RuntimeException('Das Konto wurde geändert. Bitte erneut anmelden.');
        }
        $counter = totpMatchingCounter($secret, $code, $timestamp, null);
        if ($counter === null) {
            throw new InvalidArgumentException('Der Authenticator-Code ist ungültig.');
        }
        $encrypted = totpEncryptSecret($secret, $key, $userId);
        $codes = twoFactorRecoveryCodes();
        $insert = $database->prepare('INSERT INTO two_factor_recovery_codes (user_id, code_hash) VALUES (?, ?)');
        foreach ($codes as $recoveryCode) {
            $insert->execute([$userId, twoFactorRecoveryHash($recoveryCode)]);
        }
        $update = $database->prepare('UPDATE app_users SET totp_secret = ?, totp_last_counter = ?, totp_enrollment_required = 0, auth_version = auth_version + 1 WHERE id = ?');
        $update->execute([$encrypted, $counter, $userId]);
        auditAppendEvent($database, $userId, 'two_factor_enrolled', [], $userId, 'user', (string) $userId);
        if ($ownsTransaction) {
            $database->commit();
        }
        return $codes;
    } finally {
        if ($ownsTransaction && $database->inTransaction()) {
            $database->rollBack();
        }
    }
}

function twoFactorAuthenticate(PDO $database, int $userId, string $passwordVersion, int $authVersion, string $code, string $key, int $timestamp): bool
{
    $database->beginTransaction();
    try {
        $account = twoFactorAccount($database, $userId, true);
        if (!twoFactorSessionMatches($account, $passwordVersion, $authVersion) || !is_string($account['totp_secret'])) {
            throw new RuntimeException('Das Konto wurde geändert. Bitte erneut anmelden.');
        }
        $attemptKey = '2fa:' . $userId;
        $database->prepare('DELETE FROM login_attempts WHERE username = ? AND attempted_at < NOW() - INTERVAL 15 MINUTE')->execute([$attemptKey]);
        $attempts = $database->prepare('SELECT COUNT(*) FROM login_attempts WHERE username = ? AND attempted_at >= NOW() - INTERVAL 15 MINUTE');
        $attempts->execute([$attemptKey]);
        if ((int) $attempts->fetchColumn() >= 5) {
            throw new InvalidArgumentException('Zu viele Fehlversuche. Bitte warte 15 Minuten und versuche es erneut.');
        }
        $secret = totpDecryptSecret($account['totp_secret'], $key, $userId);
        $lastCounter = $account['totp_last_counter'] === null ? null : (int) $account['totp_last_counter'];
        $counter = totpMatchingCounter($secret, $code, $timestamp, $lastCounter);
        $valid = false;
        $method = 'totp';
        if ($counter !== null) {
            $update = $database->prepare('UPDATE app_users SET totp_last_counter = ? WHERE id = ?');
            $update->execute([$counter, $userId]);
            $valid = true;
        } elseif (($hash = twoFactorRecoveryHash($code)) !== null) {
            $method = 'recovery';
            $delete = $database->prepare('DELETE FROM two_factor_recovery_codes WHERE user_id = ? AND code_hash = ?');
            $delete->execute([$userId, $hash]);
            $valid = $delete->rowCount() === 1;
        }
        if ($valid) {
            $database->prepare('DELETE FROM login_attempts WHERE username = ?')->execute([$attemptKey]);
        } else {
            $database->prepare('INSERT INTO login_attempts (username) VALUES (?)')->execute([$attemptKey]);
        }
        auditAppendEvent(
            $database,
            $userId,
            $valid ? 'two_factor_login_succeeded' : 'two_factor_login_failed',
            ['method' => $method],
            $userId,
            'user',
            (string) $userId
        );
        $database->commit();
        return $valid;
    } finally {
        if ($database->inTransaction()) {
            $database->rollBack();
        }
    }
}

function twoFactorReset(PDO $database, int $actorId, int $targetId, string $passwordVersion, int $authVersion): void
{
    if ($actorId === $targetId || $actorId <= 0 || $targetId <= 0) {
        throw new InvalidArgumentException('Das eigene Konto kann nicht zurückgesetzt werden.');
    }
    $database->beginTransaction();
    try {
        $ids = [$actorId, $targetId];
        sort($ids);
        $accounts = [];
        foreach ($ids as $id) {
            $accounts[$id] = twoFactorAccount($database, $id, true);
        }
        $actor = $accounts[$actorId];
        $target = $accounts[$targetId];
        if (!twoFactorSessionMatches($actor, $passwordVersion, $authVersion)
            || !$actor['can_manage_users'] || $actor['totp_secret'] === null) {
            throw new RuntimeException('Nur Administratoren mit eingerichteter 2FA dürfen diese Aktion ausführen.');
        }
        if ($target === null || $target['totp_secret'] === null) {
            throw new InvalidArgumentException('Das Konto ist inaktiv oder hat keine eingerichtete 2FA.');
        }
        $database->prepare('DELETE FROM two_factor_recovery_codes WHERE user_id = ?')->execute([$targetId]);
        $database->prepare('DELETE FROM login_attempts WHERE username = ?')->execute(['2fa:' . $targetId]);
        $database->prepare('UPDATE app_users SET totp_secret = NULL, totp_last_counter = NULL, totp_enrollment_required = 1, auth_version = auth_version + 1 WHERE id = ?')->execute([$targetId]);
        $database->prepare('INSERT INTO two_factor_reset_log (actor_id, target_id) VALUES (?, ?)')->execute([$actorId, $targetId]);
        auditAppendEvent($database, $actorId, 'two_factor_reset', [], $targetId, 'user', (string) $targetId);
        $database->commit();
    } finally {
        if ($database->inTransaction()) {
            $database->rollBack();
        }
    }
}
