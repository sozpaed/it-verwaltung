<?php

declare(strict_types=1);

function validateUserCredentials(mixed $username, mixed $password): void
{
    if (!is_string($username) || !preg_match('/\A[a-zA-Z0-9._-]{1,100}\z/', $username)) {
        throw new InvalidArgumentException('Der Benutzername darf nur Buchstaben, Ziffern, Punkt, Unterstrich und Bindestrich enthalten.');
    }
    validatePassword($password);
}

function validatePassword(mixed $password): void
{
    if (!is_string($password) || strlen($password) < 12 || strlen($password) > 72) {
        throw new InvalidArgumentException('Das Passwort muss zwischen 12 und 72 Bytes lang sein.');
    }
}

function passwordVersionMatches(string $passwordHash, mixed $sessionVersion): bool
{
    return is_string($sessionVersion) && hash_equals(hash('sha256', $passwordHash), $sessionVersion);
}

function createUser(
    PDO $database,
    mixed $username,
    mixed $password,
    bool $canManageUsers,
    bool $canManageHandover,
    bool $canManageInventorySettings = false,
    ?string $twoFactorProfile = null,
    bool $canReadInventory = false,
    bool $canEditInventory = false,
    bool $canManageLicenses = false,
    bool $canViewLicenseKeys = false
): int
{
    validateUserCredentials($username, $password);
    if ($twoFactorProfile !== null && !in_array($twoFactorProfile, ['it_team', 'read_only'], true)) {
        throw new InvalidArgumentException('Ungültiges 2FA-Profil.');
    }
    if (($canManageLicenses || $canViewLicenseKeys) && !licensePermissionsAvailable($database)) {
        throw new RuntimeException('Die Migration für Lizenzberechtigungen wurde noch nicht ausgeführt.');
    }
    $canReadInventory = $canReadInventory || $canEditInventory;
    $columns = [
        'username', 'password_hash', 'can_manage_users', 'can_manage_handover',
    ];
    $values = [
        $username,
        password_hash($password, PASSWORD_DEFAULT),
        $canManageUsers ? 1 : 0,
        $canManageHandover ? 1 : 0,
    ];
    if ($canManageInventorySettings) {
        $columns[] = 'can_manage_inventory_settings';
        $values[] = 1;
    }
    if ($canReadInventory || $canEditInventory) {
        $columns[] = 'can_read_inventory';
        $columns[] = 'can_edit_inventory';
        $values[] = $canReadInventory ? 1 : 0;
        $values[] = $canEditInventory ? 1 : 0;
    }
    if ($canManageLicenses || $canViewLicenseKeys) {
        $columns[] = 'can_manage_licenses';
        $columns[] = 'can_view_license_keys';
        $values[] = $canManageLicenses ? 1 : 0;
        $values[] = $canViewLicenseKeys ? 1 : 0;
    }
    if ($twoFactorProfile !== null) {
        $columns[] = 'two_factor_profile';
        $values[] = $twoFactorProfile;
    }
    $placeholders = implode(', ', array_fill(0, count($columns), '?'));
    $statement = $database->prepare(
        'INSERT INTO app_users (' . implode(', ', $columns) . ') VALUES (' . $placeholders . ')'
    );
    $statement->execute($values);
    return (int) $database->lastInsertId();
}

function inventoryAccessPermissionsAvailable(PDO $database): bool
{
    $query = $database->query(
        "SELECT COUNT(*) FROM information_schema.columns
         WHERE table_schema = DATABASE() AND table_name = 'app_users'
           AND column_name IN ('can_read_inventory', 'can_edit_inventory')"
    );
    $count = (int) $query->fetchColumn();
    if ($count !== 0 && $count !== 2) {
        throw new RuntimeException('Das Schema für Inventarberechtigungen ist unvollständig.');
    }
    return $count === 2;
}

function licensePermissionsAvailable(PDO $database): bool
{
    $query = $database->query(
        "SELECT COUNT(*) FROM information_schema.columns
         WHERE table_schema = DATABASE() AND table_name = 'app_users'
           AND column_name IN ('can_manage_licenses', 'can_view_license_keys')"
    );
    $count = (int) $query->fetchColumn();
    if ($count !== 0 && $count !== 2) {
        throw new RuntimeException('Das Schema für Lizenzberechtigungen ist unvollständig.');
    }
    return $count === 2;
}

function canReadInventory(array $user): bool
{
    return (bool) ($user['can_read_inventory'] ?? false);
}

function canEditInventory(array $user): bool
{
    return canReadInventory($user) && (bool) ($user['can_edit_inventory'] ?? false);
}

function canManageLicenses(array $user): bool
{
    return (bool) ($user['can_manage_licenses'] ?? false);
}

function canViewLicenseKeys(array $user): bool
{
    return (bool) ($user['can_view_license_keys'] ?? false);
}

function licenseKeyAccessAllowed(array $user, bool $twoFactorComplete): bool
{
    return canViewLicenseKeys($user) && $twoFactorComplete;
}

function canManageInventorySettings(array $user): bool
{
    // The caller must supply an authenticated, active account from the database.
    return (bool) ($user['can_manage_users'] ?? false)
        || (bool) ($user['can_manage_inventory_settings'] ?? false);
}

function deactivateUserAccount(PDO $database, mixed $actorId, mixed $userId): void
{
    if (!is_int($actorId) || $actorId <= 0 || !is_int($userId) || $userId <= 0) {
        throw new InvalidArgumentException('Ungültige Kontodaten.');
    }
    if ($actorId === $userId) {
        throw new InvalidArgumentException('Das eigene Administratorkonto kann nicht deaktiviert werden.');
    }

    $ownsTransaction = !$database->inTransaction();
    if ($ownsTransaction) {
        $database->beginTransaction();
    }
    try {
        $administrators = $database->query(
            'SELECT id FROM app_users WHERE active = 1 AND can_manage_users = 1 FOR UPDATE'
        )->fetchAll(PDO::FETCH_COLUMN);
        $administratorIds = array_map('intval', $administrators);
        if (!in_array($actorId, $administratorIds, true)) {
            throw new RuntimeException('Nur aktive Administratoren dürfen Benutzerkonten deaktivieren.');
        }

        $targetQuery = $database->prepare(
            'SELECT active FROM app_users WHERE id = ? FOR UPDATE'
        );
        $targetQuery->execute([$userId]);
        $target = $targetQuery->fetch();
        if ($target === false) {
            throw new InvalidArgumentException('Das Benutzerkonto wurde nicht gefunden.');
        }
        if (!(bool) $target['active']) {
            throw new InvalidArgumentException('Das Benutzerkonto ist bereits deaktiviert.');
        }
        $assignments = [
            'active = 0',
            'can_manage_users = 0',
            'can_manage_handover = 0',
            'can_manage_inventory_settings = 0',
            'auth_version = auth_version + 1',
        ];
        if (inventoryAccessPermissionsAvailable($database)) {
            $assignments[] = 'can_read_inventory = 0';
            $assignments[] = 'can_edit_inventory = 0';
        }
        if (licensePermissionsAvailable($database)) {
            $assignments[] = 'can_manage_licenses = 0';
            $assignments[] = 'can_view_license_keys = 0';
        }
        $update = $database->prepare(
            'UPDATE app_users SET ' . implode(', ', $assignments) . ' WHERE id = ? AND active = 1'
        );
        $update->execute([$userId]);
        if ($update->rowCount() !== 1) {
            throw new RuntimeException('Das Benutzerkonto wurde zwischenzeitlich geändert.');
        }

        if ($ownsTransaction) {
            $database->commit();
        }
    } catch (Throwable $exception) {
        if ($ownsTransaction && $database->inTransaction()) {
            $database->rollBack();
        }
        throw $exception;
    }
}

function setInventoryAccessPermissions(PDO $database, mixed $actorId, mixed $userId, mixed $canRead, mixed $canEdit): void
{
    if (!is_int($actorId) || $actorId <= 0 || !is_int($userId) || $userId <= 0
        || !is_bool($canRead) || !is_bool($canEdit)) {
        throw new InvalidArgumentException('Ungültige Kontodaten oder Berechtigung.');
    }
    $canRead = $canRead || $canEdit;
    $update = $database->prepare(
        'UPDATE app_users AS target
         INNER JOIN app_users AS actor ON actor.id = ? AND actor.active = 1 AND actor.can_manage_users = 1
         SET target.can_read_inventory = ?, target.can_edit_inventory = ?
         WHERE target.id = ?'
    );
    try {
        $update->execute([$actorId, $canRead ? 1 : 0, $canEdit ? 1 : 0, $userId]);
    } catch (PDOException $exception) {
        if (($exception->errorInfo[1] ?? null) === 1054) {
            throw new RuntimeException('Die Migration für Inventarberechtigungen wurde noch nicht ausgeführt.', 0, $exception);
        }
        throw $exception;
    }
    if ($update->rowCount() !== 0) {
        return;
    }

    $actor = $database->prepare('SELECT 1 FROM app_users WHERE id = ? AND active = 1 AND can_manage_users = 1');
    $actor->execute([$actorId]);
    if (!$actor->fetchColumn()) {
        throw new RuntimeException('Nur aktive Administratoren dürfen Inventarberechtigungen ändern.');
    }
    $target = $database->prepare('SELECT 1 FROM app_users WHERE id = ?');
    $target->execute([$userId]);
    if (!$target->fetchColumn()) {
        throw new InvalidArgumentException('Das Benutzerkonto wurde nicht gefunden.');
    }
}

function setLicensePermissions(PDO $database, mixed $actorId, mixed $userId, mixed $canManage, mixed $canViewKeys): void
{
    if (!is_int($actorId) || $actorId <= 0 || !is_int($userId) || $userId <= 0
        || !is_bool($canManage) || !is_bool($canViewKeys)) {
        throw new InvalidArgumentException('Ungültige Kontodaten oder Berechtigung.');
    }
    if (!licensePermissionsAvailable($database)) {
        throw new RuntimeException('Die Migration für Lizenzberechtigungen wurde noch nicht ausgeführt.');
    }

    $update = $database->prepare(
        'UPDATE app_users AS target
         INNER JOIN app_users AS actor ON actor.id = ? AND actor.active = 1 AND actor.can_manage_users = 1
         SET target.can_manage_licenses = ?, target.can_view_license_keys = ?
         WHERE target.id = ?'
    );
    $update->execute([$actorId, $canManage ? 1 : 0, $canViewKeys ? 1 : 0, $userId]);
    if ($update->rowCount() !== 0) {
        return;
    }

    $actor = $database->prepare('SELECT 1 FROM app_users WHERE id = ? AND active = 1 AND can_manage_users = 1');
    $actor->execute([$actorId]);
    if (!$actor->fetchColumn()) {
        throw new RuntimeException('Nur aktive Administratoren dürfen Lizenzberechtigungen ändern.');
    }
    $target = $database->prepare('SELECT 1 FROM app_users WHERE id = ?');
    $target->execute([$userId]);
    if (!$target->fetchColumn()) {
        throw new InvalidArgumentException('Das Benutzerkonto wurde nicht gefunden.');
    }
}

function setInventorySettingsPermission(PDO $database, mixed $actorId, mixed $userId, mixed $allowed): void
{
    if (!is_int($actorId) || $actorId <= 0 || !is_int($userId) || $userId <= 0 || !is_bool($allowed)) {
        throw new InvalidArgumentException('Ungültige Kontodaten oder Berechtigung.');
    }

    $update = $database->prepare(
        'UPDATE app_users AS target
         INNER JOIN app_users AS actor ON actor.id = ? AND actor.active = 1 AND actor.can_manage_users = 1
         SET target.can_manage_inventory_settings = ?
         WHERE target.id = ?'
    );
    $update->execute([$actorId, $allowed ? 1 : 0, $userId]);
    if ($update->rowCount() !== 0) {
        return;
    }

    $actor = $database->prepare('SELECT 1 FROM app_users WHERE id = ? AND active = 1 AND can_manage_users = 1');
    $actor->execute([$actorId]);
    if (!$actor->fetchColumn()) {
        throw new RuntimeException('Nur aktive Administratoren dürfen diese Berechtigung ändern.');
    }
    $target = $database->prepare('SELECT 1 FROM app_users WHERE id = ?');
    $target->execute([$userId]);
    if (!$target->fetchColumn()) {
        throw new InvalidArgumentException('Das Benutzerkonto wurde nicht gefunden.');
    }
}

function changeOwnPassword(PDO $database, int $userId, mixed $current, mixed $new, mixed $confirmation): string
{
    if (!is_string($current) || strlen($current) > 72) {
        throw new InvalidArgumentException('Das bisherige Passwort ist ungültig.');
    }
    if (!is_string($new) || !is_string($confirmation) || !hash_equals($new, $confirmation)) {
        throw new InvalidArgumentException('Die neuen Passwörter stimmen nicht überein.');
    }
    validatePassword($new);
    $attemptKey = 'password-change:' . $userId;
    $attempts = $database->prepare(
        'SELECT COUNT(*) FROM login_attempts WHERE username = ? AND attempted_at >= NOW() - INTERVAL 15 MINUTE'
    );
    $attempts->execute([$attemptKey]);
    if ((int) $attempts->fetchColumn() >= 5) {
        throw new InvalidArgumentException('Zu viele Fehlversuche. Bitte warte 15 Minuten und versuche es erneut.');
    }
    $query = $database->prepare('SELECT password_hash FROM app_users WHERE id = ? AND active = 1');
    $query->execute([$userId]);
    $oldHash = $query->fetchColumn();
    if (!is_string($oldHash) || !password_verify($current, $oldHash)) {
        $database->prepare('INSERT INTO login_attempts (username) VALUES (?)')->execute([$attemptKey]);
        throw new InvalidArgumentException('Das bisherige Passwort ist ungültig.');
    }
    $database->prepare('DELETE FROM login_attempts WHERE username = ?')->execute([$attemptKey]);
    $newHash = password_hash($new, PASSWORD_DEFAULT);
    $update = $database->prepare(
        'UPDATE app_users SET password_hash = ? WHERE id = ? AND active = 1 AND BINARY password_hash = BINARY ?'
    );
    $update->execute([$newHash, $userId, $oldHash]);
    if ($update->rowCount() !== 1) {
        throw new InvalidArgumentException('Das Konto wurde zwischenzeitlich geändert. Bitte erneut anmelden.');
    }
    return $newHash;
}
