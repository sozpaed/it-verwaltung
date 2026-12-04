<?php

declare(strict_types=1);

require_once dirname(__DIR__) . '/src/database.php';
require_once dirname(__DIR__) . '/src/users.php';

function expectUser(bool $condition, string $message): void
{
    if (!$condition) {
        throw new RuntimeException($message);
    }
}

function expectUserException(string $class, callable $action): void
{
    try {
        $action();
    } catch (Throwable $exception) {
        expectUser(get_class($exception) === $class, 'Unerwarteter Ausnahmetyp: ' . get_class($exception));
        return;
    }
    throw new RuntimeException('Die erwartete Ausnahme ist ausgeblieben.');
}

$db = database();
$licensePermissionsAvailable = licensePermissionsAvailable($db);
$ticketPermissionsAvailable = ticketPermissionsAvailable($db);
$documentationPermissionsAvailable = documentationPermissionsAvailable($db);
$documentationGroupsAvailable = documentationGroupsAvailable($db);
$documentationAccessAvailable = documentationAccessAvailable($db);
$name = 'test-' . bin2hex(random_bytes(12));
$password = 'test-' . bin2hex(random_bytes(12));
$db->beginTransaction();
try {
    foreach ([['invalid name', $password], [$name, 'too-short']] as [$invalidName, $invalidPassword]) {
        try {
            createUser($db, $invalidName, $invalidPassword, false, false);
            throw new RuntimeException('Ungültige Kontodaten wurden akzeptiert.');
        } catch (InvalidArgumentException $exception) {
            // Expected validation failure.
        }
    }
    createUser($db, $name, $password, true, false);
    $query = $db->prepare('SELECT id, password_hash, can_manage_users, can_manage_handover FROM app_users WHERE username = ?');
    $query->execute([$name]);
    $user = $query->fetch();
    expectUser($user !== false && password_verify($password, $user['password_hash']), 'Passworthash ungültig.');
    expectUser((bool) $user['can_manage_users'] && !(bool) $user['can_manage_handover'], 'Berechtigungen nicht getrennt.');
    try {
        createUser($db, $name, $password, false, true);
        throw new RuntimeException('Doppelter Benutzername wurde akzeptiert.');
    } catch (PDOException $exception) {
        expectUser($exception->getCode() === '23000', 'Unerwarteter Datenbankfehler.');
    }
    $id = (int) $user['id'];
    expectUser(!canReadInventory([]) && !canEditInventory([]), 'Fehlende Inventarrechte wurden gewährt.');
    expectUser(canReadInventory(['can_read_inventory' => 1]), 'Inventar-Leserecht wird nicht erkannt.');
    expectUser(!canEditInventory(['can_read_inventory' => 1]), 'Leserecht gewährte unerlaubte Änderungen.');
    expectUser(!canEditInventory(['can_read_inventory' => 0, 'can_edit_inventory' => 1]),
        'Änderungsrecht ohne Leserecht wurde akzeptiert.');
    expectUser(canEditInventory(['can_read_inventory' => 1, 'can_edit_inventory' => 1]),
        'Inventar-Änderungsrecht wird nicht erkannt.');
    expectUser(!canManageLicenses([]) && !canViewLicenseKeys([]), 'Fehlende Lizenzrechte wurden gewährt.');
    expectUser(!canManageLicenses(['can_manage_users' => 1]) && !canViewLicenseKeys(['can_manage_users' => 1]),
        'Administratoren erhielten automatisch Lizenzrechte.');
    expectUser(canManageLicenses(['can_manage_licenses' => 1]), 'Lizenzverwaltungsrecht wird nicht erkannt.');
    expectUser(canViewLicenseKeys(['can_view_license_keys' => 1]), 'Schlüsselanzeigerecht wird nicht erkannt.');
    expectUser(!canManageTickets([]) && !canManageTickets(['can_manage_users' => 1]),
        'Fehlende Ticketrechte wurden gewährt.');
    expectUser(canManageTickets(['can_manage_tickets' => 1]), 'Ticketbearbeitungsrecht wird nicht erkannt.');
    expectUser(!canManageDocumentation([]) && !canReadRestrictedDocuments(['can_manage_users' => 1]),
        'Fehlende Dokumentationsrechte wurden gewährt.');
    expectUser(!restrictedDocumentationAccessAllowed(['can_read_restricted_documents' => 1], true, false),
        'Eingeschränkte Dokumente waren ohne 2FA zugänglich.');
    expectUser(!restrictedDocumentationAccessAllowed(['can_read_restricted_documents' => 1], false, true),
        'Eingeschränkte Dokumente waren ohne Zielgruppenmitgliedschaft zugänglich.');
    expectUser(restrictedDocumentationAccessAllowed(['can_read_restricted_documents' => 1], true, true),
        'Berechtigter Zugriff auf eingeschränkte Dokumente wurde abgewiesen.');
    if ($documentationAccessAvailable) {
        $documentationUserName = 'test-' . bin2hex(random_bytes(12));
        createUser($db, $documentationUserName, $password, false, false);
        $documentationUser = $db->prepare(
            'SELECT id, can_manage_documentation, can_read_restricted_documents
             FROM app_users WHERE username = ?'
        );
        $documentationUser->execute([$documentationUserName]);
        $documentationUserRow = $documentationUser->fetch();
        $documentationUserId = (int) $documentationUserRow['id'];
        expectUser(!(bool) $documentationUserRow['can_manage_documentation']
            && !(bool) $documentationUserRow['can_read_restricted_documents'],
            'Neue Konten erhielten automatisch Dokumentationsrechte.');
        expectUserException(RuntimeException::class, fn () =>
            setDocumentationPermissions($db, $documentationUserId, $documentationUserId, true, true));
        setDocumentationPermissions($db, $id, $documentationUserId, true, true);
        $documentationUser->execute([$documentationUserName]);
        $grantedDocumentation = $documentationUser->fetch();
        expectUser((bool) $grantedDocumentation['can_manage_documentation']
            && (bool) $grantedDocumentation['can_read_restricted_documents'],
            'Dokumentationsrechte wurden nicht getrennt vergeben.');
        setDocumentationPermissions($db, $id, $documentationUserId, false, false);
        $documentationUser->execute([$documentationUserName]);
        $revokedDocumentation = $documentationUser->fetch();
        expectUser(!(bool) $revokedDocumentation['can_manage_documentation']
            && !(bool) $revokedDocumentation['can_read_restricted_documents'],
            'Dokumentationsrechte wurden nicht entzogen.');
    } else {
        expectUserException(RuntimeException::class, fn () =>
            setDocumentationPermissions($db, $id, $id, true, false));
        echo "Dokumentationsberechtigungstests übersprungen: Migration noch nicht ausgeführt.\n";
    }
    if ($documentationAccessAvailable) {
        $groupUserName = 'test-' . bin2hex(random_bytes(12));
        createUser($db, $groupUserName, $password, false, false);
        $groupUsers = $db->prepare('SELECT id FROM app_users WHERE username = ?');
        $groupUsers->execute([$groupUserName]);
        $groupUserId = (int) $groupUsers->fetchColumn();
        expectUser(!in_array($groupUserId, documentationGroupMembers($db, 'it'), true),
            'Neue Konten erhielten automatisch eine IT-Dokumentationsmitgliedschaft.');
        expectUserException(RuntimeException::class, fn () =>
            setDocumentationGroupMembership($db, $groupUserId, $groupUserId, 'it', true));
        setDocumentationGroupMembership($db, $id, $groupUserId, 'it', true);
        expectUser(in_array($groupUserId, documentationGroupMembers($db, 'it'), true),
            'Die IT-Dokumentationsmitgliedschaft wurde nicht vergeben.');
        setDocumentationGroupMembership($db, $id, $groupUserId, 'it', false);
        expectUser(!in_array($groupUserId, documentationGroupMembers($db, 'it'), true),
            'Die IT-Dokumentationsmitgliedschaft wurde nicht entzogen.');
    } else {
        expectUserException(RuntimeException::class, fn () =>
            setDocumentationGroupMembership($db, $id, $id, 'it', true));
        echo "Dokumentationszielgruppentests übersprungen: Migration noch nicht ausgeführt.\n";
    }
    if ($ticketPermissionsAvailable) {
        $ticketUserName = 'test-' . bin2hex(random_bytes(12));
        createUser($db, $ticketUserName, $password, false, false);
        $ticketUser = $db->prepare('SELECT id, can_manage_tickets FROM app_users WHERE username = ?');
        $ticketUser->execute([$ticketUserName]);
        $ticketUserRow = $ticketUser->fetch();
        $ticketUserId = (int) $ticketUserRow['id'];
        expectUser(!(bool) $ticketUserRow['can_manage_tickets'], 'Neue Konten erhielten automatisch Ticketrechte.');
        expectUserException(RuntimeException::class, fn () => setTicketPermission($db, $ticketUserId, $id, true));
        setTicketPermission($db, $id, $ticketUserId, true);
        $ticketUser->execute([$ticketUserName]);
        expectUser((bool) $ticketUser->fetch()['can_manage_tickets'], 'Ticketrecht wurde nicht vergeben.');
        setTicketPermission($db, $id, $ticketUserId, false);
        $ticketUser->execute([$ticketUserName]);
        expectUser(!(bool) $ticketUser->fetch()['can_manage_tickets'], 'Ticketrecht wurde nicht entzogen.');
    } else {
        echo "Ticketberechtigungs-Datenbanktests übersprungen: Migration noch nicht ausgeführt.\n";
    }
    expectUser(licenseKeyAccessAllowed(['can_view_license_keys' => 1], true),
        'Berechtigter Zugriff mit abgeschlossener 2FA wurde abgewiesen.');
    expectUser(!licenseKeyAccessAllowed(['can_view_license_keys' => 1], false),
        'Schlüsselanzeige ohne abgeschlossene 2FA wurde zugelassen.');
    expectUser(!licenseKeyAccessAllowed(['can_manage_users' => 1], true),
        'Administratoren erhielten automatisch Schlüsselanzeigezugriff.');
    foreach ([[0, $id, true, false], [$id, -1, true, false], [(string) $id, $id, true, false], [$id, $id, 1, false]] as [$actorId, $userId, $manage, $viewKeys]) {
        expectUserException(InvalidArgumentException::class, fn() =>
            setLicensePermissions($db, $actorId, $userId, $manage, $viewKeys));
    }
    if ($licensePermissionsAvailable) {
        $licenseManagerName = 'test-' . bin2hex(random_bytes(12));
        $keyViewerName = 'test-' . bin2hex(random_bytes(12));
        createUser($db, $licenseManagerName, $password, false, false, false, null, false, false, true, false);
        createUser($db, $keyViewerName, $password, false, false, false, null, false, false, false, true);
        $licenseUsers = $db->prepare(
            'SELECT id, can_manage_licenses, can_view_license_keys FROM app_users WHERE username = ?'
        );
        $licenseUsers->execute([$licenseManagerName]);
        $licenseManager = $licenseUsers->fetch();
        $licenseUsers->execute([$keyViewerName]);
        $keyViewer = $licenseUsers->fetch();
        expectUser((bool) $licenseManager['can_manage_licenses'] && !(bool) $licenseManager['can_view_license_keys'],
            'Die Lizenzverwaltung gewährte automatisch Schlüsselanzeige.');
        expectUser(!(bool) $keyViewer['can_manage_licenses'] && (bool) $keyViewer['can_view_license_keys'],
            'Das separate Schlüsselanzeigerecht wurde nicht korrekt angelegt.');
        expectUserException(RuntimeException::class, fn() =>
            setLicensePermissions($db, (int) $keyViewer['id'], (int) $licenseManager['id'], true, true));
        setLicensePermissions($db, $id, (int) $licenseManager['id'], false, true);
        $licenseUsers->execute([$licenseManagerName]);
        $grantedKeyView = $licenseUsers->fetch();
        expectUser(!(bool) $grantedKeyView['can_manage_licenses'] && (bool) $grantedKeyView['can_view_license_keys'],
            'Lizenzrechte konnten nicht unabhängig geändert werden.');
        setLicensePermissions($db, $id, (int) $licenseManager['id'], false, false);
        $licenseUsers->execute([$licenseManagerName]);
        expectUser(!(bool) $licenseUsers->fetch()['can_view_license_keys'], 'Lizenz-Schlüsselanzeigerecht wurde nicht entzogen.');
    } else {
        expectUserException(RuntimeException::class, fn() => setLicensePermissions($db, $id, $id, true, false));
        echo "Lizenzberechtigungs-Datenbanktests übersprungen: Migration noch nicht ausgeführt.\n";
    }
    if (inventoryAccessPermissionsAvailable($db)) {
        $editorName = 'test-' . bin2hex(random_bytes(12));
        $readerName = 'test-' . bin2hex(random_bytes(12));
        createUser($db, $editorName, $password, false, false, false, null, false, true);
        createUser($db, $readerName, $password, false, false, false, null, true, false);
        $inventoryUsers = $db->prepare(
            'SELECT id, can_read_inventory, can_edit_inventory FROM app_users WHERE username = ?'
        );
        $inventoryUsers->execute([$editorName]);
        $editor = $inventoryUsers->fetch();
        $inventoryUsers->execute([$readerName]);
        $reader = $inventoryUsers->fetch();
        expectUser((bool) $editor['can_read_inventory'] && (bool) $editor['can_edit_inventory'],
            'Beim Anlegen schloss das Änderungsrecht das Leserecht nicht ein.');
        expectUser((bool) $reader['can_read_inventory'] && !(bool) $reader['can_edit_inventory'],
            'Das reine Leserecht wurde nicht korrekt angelegt.');
        expectUserException(RuntimeException::class, fn() =>
            setInventoryAccessPermissions($db, (int) $reader['id'], (int) $editor['id'], true, false));
        setInventoryAccessPermissions($db, $id, (int) $editor['id'], false, false);
        $inventoryUsers->execute([$editorName]);
        $revoked = $inventoryUsers->fetch();
        expectUser(!(bool) $revoked['can_read_inventory'] && !(bool) $revoked['can_edit_inventory'],
            'Inventarberechtigungen wurden nicht entzogen.');

        $departingName = 'test-' . bin2hex(random_bytes(12));
        createUser($db, $departingName, $password, false, true, true, null, true, true,
            $licensePermissionsAvailable, $licensePermissionsAvailable, $ticketPermissionsAvailable,
            $documentationAccessAvailable, $documentationAccessAvailable);
        $inventoryUsers->execute([$departingName]);
        $departing = $inventoryUsers->fetch();
        $departingId = (int) $departing['id'];
        if ($documentationAccessAvailable) {
            setDocumentationGroupMembership($db, $id, $departingId, 'it', true);
        }
        expectUserException(InvalidArgumentException::class, fn() => deactivateUserAccount($db, $id, $id));
        expectUserException(RuntimeException::class, fn() =>
            deactivateUserAccount($db, (int) $reader['id'], $departingId));
        deactivateUserAccount($db, $id, $departingId);
        $licenseColumns = $licensePermissionsAvailable
            ? ', can_manage_licenses, can_view_license_keys'
            : '';
        $ticketColumns = $ticketPermissionsAvailable ? ', can_manage_tickets' : '';
        $documentationColumns = $documentationPermissionsAvailable
            ? ', can_manage_documentation, can_read_restricted_documents'
            : '';
        $deactivated = $db->prepare(
            'SELECT active, can_manage_users, can_manage_handover, can_manage_inventory_settings,
                    can_read_inventory, can_edit_inventory' . $licenseColumns . $ticketColumns
                    . $documentationColumns . ', auth_version
             FROM app_users WHERE id = ?'
        );
        $deactivated->execute([$departingId]);
        $departing = $deactivated->fetch();
        expectUser(!(bool) $departing['active'] && !(bool) $departing['can_manage_users']
            && !(bool) $departing['can_manage_handover'] && !(bool) $departing['can_manage_inventory_settings']
            && !(bool) $departing['can_read_inventory'] && !(bool) $departing['can_edit_inventory']
            && (int) $departing['auth_version'] === 1,
            'Kontodeaktivierung entzog nicht alle Rechte oder invalidierte die Sitzung nicht.');
        if ($licensePermissionsAvailable) {
            expectUser(!(bool) $departing['can_manage_licenses'] && !(bool) $departing['can_view_license_keys'],
                'Kontodeaktivierung entzog die Lizenzrechte nicht.');
        }
        if ($ticketPermissionsAvailable) {
            expectUser(!(bool) $departing['can_manage_tickets'],
                'Kontodeaktivierung entzog das Ticketrecht nicht.');
        }
        if ($documentationPermissionsAvailable) {
            expectUser(!(bool) $departing['can_manage_documentation']
                && !(bool) $departing['can_read_restricted_documents'],
                'Kontodeaktivierung entzog die Dokumentationsrechte nicht.');
        }
        if ($documentationGroupsAvailable) {
            expectUser(!in_array($departingId, documentationGroupMembers($db, 'it'), true),
                'Kontodeaktivierung entfernte die Dokumentationsmitgliedschaft nicht.');
        }
        expectUserException(InvalidArgumentException::class, fn() =>
            deactivateUserAccount($db, $id, $departingId));
    }
    expectUser(canManageInventorySettings(['can_manage_users' => 1]), 'Administratoren fehlt der Einstellungszugriff.');
    expectUser(canManageInventorySettings(['can_manage_inventory_settings' => 1]), 'Das separate Recht wird nicht erkannt.');
    expectUser(!canManageInventorySettings(['can_manage_users' => '0', 'can_manage_inventory_settings' => '0']),
        'Unberechtigter Einstellungszugriff.');
    foreach ([[0, $id, true], [$id, -1, true], [(string) $id, $id, true], [$id, $id, 1]] as [$actorId, $userId, $allowed]) {
        expectUserException(InvalidArgumentException::class, fn() => setInventorySettingsPermission($db, $actorId, $userId, $allowed));
    }
    $columnCheck = $db->prepare(
        'SELECT COUNT(*) FROM information_schema.columns WHERE table_schema = DATABASE() AND table_name = ? AND column_name = ?'
    );
    $columnCheck->execute(['app_users', 'can_manage_inventory_settings']);
    if ((int) $columnCheck->fetchColumn() === 1) {
        $otherName = 'test-' . bin2hex(random_bytes(12));
        $disabledName = 'test-' . bin2hex(random_bytes(12));
        createUser($db, $otherName, $password, false, true, true);
        createUser($db, $disabledName, $password, true, false);
        $permissions = $db->prepare(
            'SELECT id, password_hash, can_manage_users, can_manage_handover, can_manage_inventory_settings, active
             FROM app_users WHERE username = ?'
        );
        $permissions->execute([$name]);
        $admin = $permissions->fetch();
        $permissions->execute([$otherName]);
        $other = $permissions->fetch();
        $permissions->execute([$disabledName]);
        $disabled = $permissions->fetch();
        expectUser(!(bool) $admin['can_manage_inventory_settings'] && (bool) $other['can_manage_inventory_settings'],
            'Das Recht wird beim Anlegen nicht korrekt gesetzt.');
        $otherId = (int) $other['id'];
        $disabledId = (int) $disabled['id'];
        $db->prepare('UPDATE app_users SET active = 0 WHERE id = ?')->execute([$disabledId]);
        expectUserException(RuntimeException::class, fn() => setInventorySettingsPermission($db, $otherId, $id, true));
        expectUserException(RuntimeException::class, fn() => setInventorySettingsPermission($db, $disabledId, $otherId, false));
        $missingId = PHP_INT_MAX;
        $missing = $db->prepare('SELECT 1 FROM app_users WHERE id = ?');
        $missing->execute([$missingId]);
        expectUser(!$missing->fetchColumn(), 'Die gewählte ID für den Negativtest ist bereits vergeben.');
        expectUserException(InvalidArgumentException::class, fn() => setInventorySettingsPermission($db, $id, $missingId, true));
        setInventorySettingsPermission($db, $id, $otherId, false);
        setInventorySettingsPermission($db, $id, $otherId, false);
        $permissions->execute([$otherName]);
        $revoked = $permissions->fetch();
        expectUser(!(bool) $revoked['can_manage_inventory_settings'], 'Das Recht wurde nicht entzogen.');
        foreach (['password_hash', 'can_manage_users', 'can_manage_handover', 'active'] as $field) {
            expectUser($revoked[$field] === $other[$field], 'Ein anderes Kontofeld wurde verändert: ' . $field);
        }
        setInventorySettingsPermission($db, $id, $otherId, true);
        $permissions->execute([$otherName]);
        $granted = $permissions->fetch();
        expectUser((bool) $granted['can_manage_inventory_settings'], 'Das Recht wurde nicht vergeben.');
        foreach (['password_hash', 'can_manage_users', 'can_manage_handover', 'active'] as $field) {
            expectUser($granted[$field] === $other[$field], 'Ein anderes Kontofeld wurde verändert: ' . $field);
        }
        $permissions->execute([$name]);
        expectUser(!(bool) $permissions->fetch()['can_manage_inventory_settings'], 'Unberechtigte Änderung wurde ausgeführt.');
        echo "Inventareinstellungs-Berechtigungen erfolgreich getestet.\n";
    } else {
        echo "Inventareinstellungs-Datenbanktests übersprungen: Spalte noch nicht vorhanden.\n";
    }
    $newPassword = 'new-' . bin2hex(random_bytes(12));
    foreach ([
        ['incorrect-password', $newPassword, $newPassword],
        [$password, $newPassword, 'different-password'],
        [$password, 'short', 'short'],
    ] as [$current, $new, $confirmation]) {
        try {
            changeOwnPassword($db, $id, $current, $new, $confirmation);
            throw new RuntimeException('Ungültige Passwortänderung wurde akzeptiert.');
        } catch (InvalidArgumentException $exception) {
            // Expected validation failure.
        }
    }
    $query->execute([$name]);
    $unchanged = $query->fetch();
    expectUser(password_verify($password, $unchanged['password_hash']), 'Das ursprüngliche Passwort wurde verändert.');
    $oldSession = hash('sha256', $user['password_hash']);
    $newHash = changeOwnPassword($db, $id, $password, $newPassword, $newPassword);
    $query->execute([$name]);
    $changed = $query->fetch();
    expectUser(password_verify($newPassword, $changed['password_hash']) && !password_verify($password, $changed['password_hash']),
        'Das neue Passwort wurde nicht übernommen.');
    expectUser(!passwordVersionMatches($changed['password_hash'], $oldSession), 'Eine alte Sitzung blieb gültig.');
    expectUser(passwordVersionMatches($changed['password_hash'], hash('sha256', $newHash)), 'Die aktuelle Sitzung ist ungültig.');
    expectUser(!passwordVersionMatches($changed['password_hash'], null), 'Eine Sitzung ohne Passwortversion wurde akzeptiert.');
    expectUser((bool) $changed['can_manage_users'] && !(bool) $changed['can_manage_handover'], 'Berechtigungen wurden verändert.');
    for ($i = 0; $i < 5; $i++) {
        try {
            changeOwnPassword($db, $id, 'incorrect-password', $password, $password);
            throw new RuntimeException('Falsches Passwort wurde akzeptiert.');
        } catch (InvalidArgumentException $exception) {
            expectUser($exception->getMessage() === 'Das bisherige Passwort ist ungültig.', 'Unerwartete Fehlermeldung.');
        }
    }
    try {
        changeOwnPassword($db, $id, $newPassword, $password, $password);
        throw new RuntimeException('Die Passwortänderung wurde nicht vorübergehend gesperrt.');
    } catch (InvalidArgumentException $exception) {
        expectUser(str_contains($exception->getMessage(), 'Zu viele Fehlversuche'), 'Falsche Sperrmeldung.');
    }
    $query->execute([$name]);
    expectUser(password_verify($newPassword, $query->fetch()['password_hash']), 'Das Passwort änderte sich trotz Sperre.');
    echo "Benutzerkontotests erfolgreich.\n";
} finally {
    $db->rollBack();
}
