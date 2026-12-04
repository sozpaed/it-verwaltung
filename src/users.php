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
    bool $canViewLicenseKeys = false,
    bool $canManageTickets = false,
    bool $canManageDocumentation = false,
    bool $canReadRestrictedDocuments = false
): int
{
    validateUserCredentials($username, $password);
    if ($twoFactorProfile !== null && !in_array($twoFactorProfile, ['it_team', 'read_only'], true)) {
        throw new InvalidArgumentException('Ungültiges 2FA-Profil.');
    }
    if (($canManageLicenses || $canViewLicenseKeys) && !licensePermissionsAvailable($database)) {
        throw new RuntimeException('Die Migration für Lizenzberechtigungen wurde noch nicht ausgeführt.');
    }
    if ($canManageTickets && !ticketPermissionsAvailable($database)) {
        throw new RuntimeException('Die Migration für Ticketberechtigungen wurde noch nicht ausgeführt.');
    }
    if (($canManageDocumentation || $canReadRestrictedDocuments)
        && !documentationAccessAvailable($database)) {
        throw new RuntimeException('Die Migration für Dokumentationsberechtigungen wurde noch nicht ausgeführt.');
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
    if ($canManageTickets) {
        $columns[] = 'can_manage_tickets';
        $values[] = 1;
    }
    if ($canManageDocumentation || $canReadRestrictedDocuments) {
        $columns[] = 'can_manage_documentation';
        $columns[] = 'can_read_restricted_documents';
        $values[] = $canManageDocumentation ? 1 : 0;
        $values[] = $canReadRestrictedDocuments ? 1 : 0;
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

function ticketPermissionsAvailable(PDO $database): bool
{
    $query = $database->query(
        "SELECT COUNT(*) FROM information_schema.columns
         WHERE table_schema = DATABASE() AND table_name = 'app_users'
           AND column_name = 'can_manage_tickets'"
    );
    $count = (int) $query->fetchColumn();
    if ($count !== 0 && $count !== 1) {
        throw new RuntimeException('Das Schema für Ticketberechtigungen ist unvollständig.');
    }
    return $count === 1;
}

function documentationPermissionsAvailable(PDO $database): bool
{
    $query = $database->query(
        "SELECT COUNT(*) FROM information_schema.columns
         WHERE table_schema = DATABASE() AND table_name = 'app_users'
           AND column_name IN ('can_manage_documentation', 'can_read_restricted_documents')"
    );
    $count = (int) $query->fetchColumn();
    if ($count !== 0 && $count !== 2) {
        throw new RuntimeException('Das Schema für Dokumentationsberechtigungen ist unvollständig.');
    }
    return $count === 2;
}

function documentationGroupsAvailable(PDO $database): bool
{
    $query = $database->query(
        "SELECT COUNT(*) FROM information_schema.tables
         WHERE table_schema = DATABASE()
           AND table_name IN ('documentation_groups', 'documentation_group_members')"
    );
    $count = (int) $query->fetchColumn();
    if ($count !== 0 && $count !== 2) {
        throw new RuntimeException('Das Schema für Dokumentationszielgruppen ist unvollständig.');
    }
    return $count === 2;
}

function documentationAccessAvailable(PDO $database): bool
{
    $permissionsAvailable = documentationPermissionsAvailable($database);
    $groupsAvailable = documentationGroupsAvailable($database);
    return $permissionsAvailable && $groupsAvailable;
}

function documentationHasActiveResponsibility(
    PDO $database,
    int $userId,
    bool $restrictedOnly = false
): bool {
    $tableQuery = $database->query(
        "SELECT COUNT(*) FROM information_schema.tables
         WHERE table_schema = DATABASE()
           AND table_name IN ('documents', 'document_versions', 'document_target_groups')"
    );
    $tableCount = (int) $tableQuery->fetchColumn();
    if ($tableCount !== 0 && $tableCount !== 3) {
        throw new RuntimeException('Das Schema für die IT-Dokumentation ist unvollständig.');
    }
    if ($tableCount === 0) {
        return false;
    }

    $restriction = $restrictedOnly ? ' AND is_restricted = 1' : '';
    $query = $database->prepare(
        'SELECT 1 FROM documents
         WHERE responsible_id = ? AND archived_at IS NULL' . $restriction . ' LIMIT 1'
    );
    $query->execute([$userId]);
    return (bool) $query->fetchColumn();
}

function documentationGroupMembers(PDO $database, string $groupKey = 'it'): array
{
    if (!documentationGroupsAvailable($database)) {
        throw new RuntimeException('Die Migration für Dokumentationszielgruppen wurde noch nicht ausgeführt.');
    }
    $query = $database->prepare(
        'SELECT user_id FROM documentation_group_members WHERE group_key = ?'
    );
    $query->execute([$groupKey]);
    return array_map('intval', $query->fetchAll(PDO::FETCH_COLUMN));
}

function documentationGroupMember(PDO $database, int $userId, string $groupKey = 'it'): bool
{
    if ($userId <= 0) {
        throw new InvalidArgumentException('Ungültiges Benutzerkonto.');
    }
    if (!documentationGroupsAvailable($database)) {
        throw new RuntimeException('Die Migration für Dokumentationszielgruppen wurde noch nicht ausgeführt.');
    }
    $query = $database->prepare(
        'SELECT 1 FROM documentation_group_members WHERE group_key = ? AND user_id = ?'
    );
    $query->execute([$groupKey, $userId]);
    return (bool) $query->fetchColumn();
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

function canManageTickets(array $user): bool
{
    return (bool) ($user['can_manage_tickets'] ?? false);
}

function canManageDocumentation(array $user): bool
{
    return (bool) ($user['can_manage_documentation'] ?? false);
}

function canReadRestrictedDocuments(array $user): bool
{
    return (bool) ($user['can_read_restricted_documents'] ?? false);
}

function licenseKeyAccessAllowed(array $user, bool $twoFactorComplete): bool
{
    return canViewLicenseKeys($user) && $twoFactorComplete;
}

function restrictedDocumentationAccessAllowed(
    array $user,
    bool $groupMember,
    bool $twoFactorComplete
): bool
{
    return $groupMember && canReadRestrictedDocuments($user) && $twoFactorComplete;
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
        if (documentationHasActiveResponsibility($database, $userId)) {
            throw new InvalidArgumentException('Vor der Deaktivierung müssen aktive Dokumente einer anderen verantwortlichen Person zugewiesen werden.');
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
        if (ticketPermissionsAvailable($database)) {
            $assignments[] = 'can_manage_tickets = 0';
        }
        if (documentationPermissionsAvailable($database)) {
            $assignments[] = 'can_manage_documentation = 0';
            $assignments[] = 'can_read_restricted_documents = 0';
        }
        $update = $database->prepare(
            'UPDATE app_users SET ' . implode(', ', $assignments) . ' WHERE id = ? AND active = 1'
        );
        $update->execute([$userId]);
        if ($update->rowCount() !== 1) {
            throw new RuntimeException('Das Benutzerkonto wurde zwischenzeitlich geändert.');
        }
        if (documentationGroupsAvailable($database)) {
            $removeMemberships = $database->prepare('DELETE FROM documentation_group_members WHERE user_id = ?');
            $removeMemberships->execute([$userId]);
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

function setTicketPermission(PDO $database, mixed $actorId, mixed $userId, mixed $allowed): void
{
    if (!is_int($actorId) || $actorId <= 0 || !is_int($userId) || $userId <= 0 || !is_bool($allowed)) {
        throw new InvalidArgumentException('Ungültige Kontodaten oder Berechtigung.');
    }
    if (!ticketPermissionsAvailable($database)) {
        throw new RuntimeException('Die Migration für Ticketberechtigungen wurde noch nicht ausgeführt.');
    }

    $update = $database->prepare(
        'UPDATE app_users AS target
         INNER JOIN app_users AS actor ON actor.id = ? AND actor.active = 1 AND actor.can_manage_users = 1
         SET target.can_manage_tickets = ?
         WHERE target.id = ?'
    );
    $update->execute([$actorId, $allowed ? 1 : 0, $userId]);
    if ($update->rowCount() !== 0) {
        return;
    }

    $actor = $database->prepare('SELECT 1 FROM app_users WHERE id = ? AND active = 1 AND can_manage_users = 1');
    $actor->execute([$actorId]);
    if (!$actor->fetchColumn()) {
        throw new RuntimeException('Nur aktive Administratoren dürfen Ticketberechtigungen ändern.');
    }
    $target = $database->prepare('SELECT 1 FROM app_users WHERE id = ?');
    $target->execute([$userId]);
    if (!$target->fetchColumn()) {
        throw new InvalidArgumentException('Das Benutzerkonto wurde nicht gefunden.');
    }
}

function setDocumentationPermissions(
    PDO $database,
    mixed $actorId,
    mixed $userId,
    mixed $canManage,
    mixed $canReadRestricted
): void {
    if (!is_int($actorId) || $actorId <= 0 || !is_int($userId) || $userId <= 0
        || !is_bool($canManage) || !is_bool($canReadRestricted)) {
        throw new InvalidArgumentException('Ungültige Kontodaten oder Berechtigung.');
    }
    if (!documentationAccessAvailable($database)) {
        throw new RuntimeException('Die Migration für Dokumentationsberechtigungen wurde noch nicht ausgeführt.');
    }
    $ownsTransaction = !$database->inTransaction();
    if ($ownsTransaction) {
        $database->beginTransaction();
    }
    try {
        $actorQuery = $database->prepare(
            'SELECT 1 FROM app_users WHERE id = ? AND active = 1 AND can_manage_users = 1 FOR UPDATE'
        );
        $actorQuery->execute([$actorId]);
        if (!$actorQuery->fetchColumn()) {
            throw new RuntimeException('Nur aktive Administratoren dürfen Dokumentationsberechtigungen ändern.');
        }
        $targetQuery = $database->prepare('SELECT 1 FROM app_users WHERE id = ? FOR UPDATE');
        $targetQuery->execute([$userId]);
        if (!$targetQuery->fetchColumn()) {
            throw new InvalidArgumentException('Das Benutzerkonto wurde nicht gefunden.');
        }
        if (!$canReadRestricted && documentationHasActiveResponsibility($database, $userId, true)) {
            throw new InvalidArgumentException('Vor dem Entzug des Leserechts müssen eingeschränkte Dokumente einer anderen verantwortlichen Person zugewiesen werden.');
        }

        $update = $database->prepare(
            'UPDATE app_users
             SET can_manage_documentation = ?, can_read_restricted_documents = ?
             WHERE id = ?'
        );
        $update->execute([$canManage ? 1 : 0, $canReadRestricted ? 1 : 0, $userId]);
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

function setDocumentationGroupMembership(
    PDO $database,
    mixed $actorId,
    mixed $userId,
    mixed $groupKey,
    mixed $allowed
): void {
    if (!is_int($actorId) || $actorId <= 0 || !is_int($userId) || $userId <= 0
        || !is_string($groupKey) || !preg_match('/\\A[a-z][a-z0-9_]{0,29}\\z/', $groupKey)
        || !is_bool($allowed)) {
        throw new InvalidArgumentException('Ungültige Kontodaten oder Zielgruppe.');
    }
    if (!documentationAccessAvailable($database)) {
        throw new RuntimeException('Die Migration für Dokumentationszielgruppen wurde noch nicht ausgeführt.');
    }

    $ownsTransaction = !$database->inTransaction();
    if ($ownsTransaction) {
        $database->beginTransaction();
    }
    try {
        $accounts = $database->prepare(
            'SELECT target.active FROM app_users AS actor
             INNER JOIN app_users AS target ON target.id = ?
             WHERE actor.id = ? AND actor.active = 1 AND actor.can_manage_users = 1
             FOR UPDATE'
        );
        $accounts->execute([$userId, $actorId]);
        $target = $accounts->fetchColumn();
        if ($target === false) {
            $actor = $database->prepare('SELECT 1 FROM app_users WHERE id = ? AND active = 1 AND can_manage_users = 1');
            $actor->execute([$actorId]);
            if (!$actor->fetchColumn()) {
                throw new RuntimeException('Nur aktive Administratoren dürfen Dokumentationszielgruppen ändern.');
            }
            throw new InvalidArgumentException('Das Benutzerkonto wurde nicht gefunden.');
        }
        if ($allowed && !(bool) $target) {
            throw new RuntimeException('Deaktivierte Konten können keiner Dokumentationszielgruppe zugeordnet werden.');
        }
        if (!$allowed && $groupKey === 'it' && documentationHasActiveResponsibility($database, $userId)) {
            throw new InvalidArgumentException('Vor dem Entzug der IT-Mitgliedschaft müssen aktive Dokumente einer anderen verantwortlichen Person zugewiesen werden.');
        }

        $group = $database->prepare('SELECT 1 FROM documentation_groups WHERE group_key = ?');
        $group->execute([$groupKey]);
        if (!$group->fetchColumn()) {
            throw new InvalidArgumentException('Die Dokumentationszielgruppe wurde nicht gefunden.');
        }
        if ($allowed) {
            $membership = $database->prepare(
                'SELECT 1 FROM documentation_group_members WHERE group_key = ? AND user_id = ?'
            );
            $membership->execute([$groupKey, $userId]);
            if (!$membership->fetchColumn()) {
                $insert = $database->prepare(
                    'INSERT INTO documentation_group_members (group_key, user_id) VALUES (?, ?)'
                );
                $insert->execute([$groupKey, $userId]);
            }
        } else {
            $delete = $database->prepare(
                'DELETE FROM documentation_group_members WHERE group_key = ? AND user_id = ?'
            );
            $delete->execute([$groupKey, $userId]);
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
