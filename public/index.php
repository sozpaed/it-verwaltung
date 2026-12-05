<?php

declare(strict_types=1);

require_once dirname(__DIR__) . '/src/local.php';
requireLocalDevelopmentServer();

if (!is_file(dirname(__DIR__) . '/config.php')) {
    header('Location: /setup.php', true, 303);
    exit;
}
header('X-Content-Type-Options: nosniff');
header('X-Frame-Options: DENY');
header("Content-Security-Policy: default-src 'self'; base-uri 'none'; form-action 'self'; frame-ancestors 'none'");
header('Cache-Control: no-store');
ini_set('session.use_strict_mode', '1');
ini_set('session.use_only_cookies', '1');
session_name('itdoku_dev_session');
session_set_cookie_params(['httponly' => true, 'samesite' => 'Strict', 'path' => '/']);
session_start();

require_once dirname(__DIR__) . '/src/database.php';
require_once dirname(__DIR__) . '/src/inventory.php';
require_once dirname(__DIR__) . '/src/users.php';
require_once dirname(__DIR__) . '/src/two-factor.php';
require_once dirname(__DIR__) . '/src/totp-key.php';
require_once dirname(__DIR__) . '/src/audit.php';
require_once dirname(__DIR__) . '/src/licenses.php';
require_once dirname(__DIR__) . '/src/license-import.php';
require_once dirname(__DIR__) . '/src/tickets.php';
require_once dirname(__DIR__) . '/src/documentation.php';

function h(string $value): string
{
    return htmlspecialchars($value, ENT_QUOTES | ENT_SUBSTITUTE, 'UTF-8');
}

function redirectTo(string $url): never
{
    header('Location: ' . $url, true, 303);
    exit;
}

function regenerateAuthenticationSession(): void
{
    if (!session_regenerate_id(true)) {
        $_SESSION = [];
        session_destroy();
        http_response_code(500);
        exit('Die Sitzung konnte nicht abgesichert werden. Bitte erneut anmelden.');
    }
}

function licenseCapacityConfirmation(array $input): array
{
    if (!isset($input['confirm_over_limit'])) {
        return [null, null];
    }
    if ($input['confirm_over_limit'] !== '1') {
        throw new InvalidArgumentException('Ungültige Bestätigung der Platzüberschreitung.');
    }
    $count = filter_var($input['confirmed_count'] ?? null, FILTER_VALIDATE_INT,
        ['options' => ['min_range' => 0]]);
    $quantity = filter_var($input['confirmed_quantity'] ?? null, FILTER_VALIDATE_INT,
        ['options' => ['min_range' => 1]]);
    if ($count === false || $quantity === false) {
        throw new InvalidArgumentException('Ungültige Bestätigung der Platzüberschreitung.');
    }
    return [$count, $quantity];
}

try {
    $db = database();
    $inventoryAccessPermissionsAvailable = inventoryAccessPermissionsAvailable($db);
    $licensePermissionsAvailable = licensePermissionsAvailable($db);
    $ticketPermissionAvailable = ticketPermissionsAvailable($db);
    $ticketModuleAvailable = ticketsAvailable($db);
    $documentationPermissionAvailable = documentationPermissionsAvailable($db);
    $documentationGroupsAvailable = documentationGroupsAvailable($db);
    $documentationAccessAvailable = $documentationPermissionAvailable && $documentationGroupsAvailable;
    $documentationModuleAvailable = documentationModuleAvailable($db);
    $licenseCatalogAvailable = licenseCatalogAvailable($db);
    $licenseKeyStorageAvailable = licenseKeyStorageAvailable($db);
    $licenseDeviceAssignmentsAvailable = licenseDeviceAssignmentsAvailable($db);
    $licenseUserAssignmentsAvailable = licenseUserAssignmentsAvailable($db);
    $licenseConcurrentUsageAvailable = licenseConcurrentUsageAvailable($db);
    $licenseImportIdsAvailable = $licenseCatalogAvailable && licenseImportIdsAvailable($db);
    $licenseExpiryRemindersAvailable = $licenseCatalogAvailable && licenseExpiryRemindersAvailable($db);
    $inventoryHistoryAvailable = inventoryHistoryAvailable($db);
    $inventoryPurchaseFieldsAvailable = inventoryPurchaseFieldsAvailable($db);
    $inventoryDeletionMarkingAvailable = inventoryDeletionMarkingAvailable($db);
    $numberingLockAvailable = inventoryNumberingLockAvailable($db);
    $plannedDeviceColumnsAvailable = inventoryPlannedDeviceFieldsAvailable($db);
    $plannedDeviceSettingsAvailable = inventoryAdditionalSettingsAvailable($db);
    $plannedRoomSchemaAvailable = false;
    if ($plannedDeviceColumnsAvailable && $plannedDeviceSettingsAvailable) {
        try {
            $plannedRoomSchemaAvailable = inventoryRoomsAvailable($db);
        } catch (RuntimeException) {
            $plannedRoomSchemaAvailable = false;
        }
    }
    $plannedDeviceFieldsAvailable = $plannedDeviceColumnsAvailable
        && $plannedDeviceSettingsAvailable && $plannedRoomSchemaAvailable;
} catch (PDOException|RuntimeException $exception) {
    error_log($exception->getMessage());
    http_response_code(500);
    exit('Datenbankverbindung fehlgeschlagen. Bitte lokale Konfiguration prüfen.');
}

$now = time();
if (isset($_SESSION['started'], $_SESSION['activity'])
    && ($now - $_SESSION['started'] >= 28800 || $now - $_SESSION['activity'] >= 1800)) {
    $_SESSION = [];
    session_regenerate_id(true);
}
$_SESSION['csrf'] ??= bin2hex(random_bytes(32));
$user = null;
$pending = null;
try {
    if (isset($_SESSION['user_id'])) {
        $user = twoFactorAccount($db, (int) $_SESSION['user_id']);
        if (!twoFactorSessionMatches($user, $_SESSION['password_version'] ?? null, $_SESSION['auth_version'] ?? null)
            || ($user['totp_secret'] !== null && ($_SESSION['two_factor_complete'] ?? false) !== true)
            || ($user['can_manage_users'] && ($_SESSION['two_factor_complete'] ?? false) !== true)) {
            $user = null;
            $_SESSION = [];
            session_regenerate_id(true);
            $_SESSION['csrf'] = bin2hex(random_bytes(32));
        } else {
            $_SESSION['activity'] = $now;
        }
    } elseif (isset($_SESSION['pending_user_id'])) {
        $pending = twoFactorAccount($db, (int) $_SESSION['pending_user_id']);
        if (!twoFactorSessionMatches($pending, $_SESSION['password_version'] ?? null, $_SESSION['auth_version'] ?? null)
            || !isset($_SESSION['started']) || $now - $_SESSION['started'] >= 300) {
            $pending = null;
            $_SESSION = [];
            session_regenerate_id(true);
            $_SESSION['csrf'] = bin2hex(random_bytes(32));
        }
    }
} catch (PDOException $exception) {
    error_log('2FA-Datenbankfehler: ' . $exception->getMessage());
    http_response_code(500);
    exit('2FA-Datenbankstrukturen fehlen oder sind ungültig. Bitte Migration und Serverprotokoll prüfen.');
}

$canManageInventorySettings = $user !== null && canManageInventorySettings($user);
$canReadInventory = $inventoryAccessPermissionsAvailable && $user !== null && canReadInventory($user);
$canEditInventory = $inventoryAccessPermissionsAvailable && $user !== null && canEditInventory($user);
$canManageLicenses = $licensePermissionsAvailable && $user !== null && canManageLicenses($user);
$canManageTickets = $ticketPermissionAvailable && $ticketModuleAvailable
    && $user !== null && canManageTickets($user);
$twoFactorComplete = ($_SESSION['two_factor_complete'] ?? false) === true;
$documentationGroupMember = $documentationAccessAvailable && $user !== null
    && documentationGroupMember($db, (int) $user['id'], 'it');
$canReadDocumentation = $documentationModuleAvailable && $documentationGroupMember;
$canManageDocumentation = $canReadDocumentation && (bool) ($user['can_manage_documentation'] ?? false);
$canDisplayLicenseKeys = $user !== null && licenseKeyAccessAllowed($user, $twoFactorComplete);
$error = '';
$licenseAssignmentWarning = null;
$licenseConcurrentWarning = null;
if ($_SERVER['REQUEST_METHOD'] === 'POST') {
    if (!is_string($_POST['csrf'] ?? null) || !hash_equals($_SESSION['csrf'], $_POST['csrf'])) {
        http_response_code(400);
        exit('Das Formular ist abgelaufen. Bitte die Seite neu laden.');
    }
    $action = $_POST['action'] ?? '';
    if (!is_string($action)) {
        http_response_code(400);
        exit('Ungültige Aktion.');
    }
    try {
        if ($action === 'login' && $user === null && $pending === null) {
            $username = field($_POST, 'Benutzername', 100);
            $password = $_POST['password'] ?? null;
            if (!preg_match('/\A[a-zA-Z0-9._-]{1,100}\z/', $username) || !is_string($password)) {
                throw new InvalidArgumentException('Ungültige Anmeldedaten.');
            }
            $db->prepare('DELETE FROM login_attempts WHERE username = ? AND attempted_at < NOW() - INTERVAL 15 MINUTE')->execute([$username]);
            $count = $db->prepare('SELECT COUNT(*) FROM login_attempts WHERE username = ? AND attempted_at >= NOW() - INTERVAL 15 MINUTE');
            $count->execute([$username]);
            $query = $db->prepare('SELECT id, password_hash FROM app_users WHERE username = ? AND active = 1');
            $query->execute([$username]);
            $account = $query->fetch();
            $dummy = '$2y$10$IfUPGKIx2zLYHIOi454ZE.snvcuK0N7ZQeEB9.Zlk5AIulTZbLyYm';
            $valid = password_verify($password, $account['password_hash'] ?? $dummy);
            if ((int) $count->fetchColumn() >= 5 || !$account || !$valid) {
                auditTransaction(
                    $db,
                    function () use ($db, $username): void {
                        $db->prepare('INSERT INTO login_attempts (username) VALUES (?)')->execute([$username]);
                    },
                    static fn () => auditAppendEvent($db, null, 'login_failed', [
                        'attempt_ref' => auditAttemptReference($username),
                    ])
                );
                throw new InvalidArgumentException('Anmeldung fehlgeschlagen oder vorübergehend gesperrt.');
            }
            auditTransaction(
                $db,
                function () use ($db, $username): void {
                    $db->prepare('DELETE FROM login_attempts WHERE username = ?')->execute([$username]);
                },
                static fn () => auditAppendEvent($db, (int) $account['id'], 'password_accepted')
            );
            $verifiedHash = $account['password_hash'];
            $account = twoFactorAccount($db, (int) $account['id']);
            if ($account === null || !hash_equals($verifiedHash, $account['password_hash'])) {
                throw new RuntimeException('Das Konto wurde geändert. Bitte erneut anmelden.');
            }
            regenerateAuthenticationSession();
            $_SESSION = ['started' => $now, 'activity' => $now,
                'password_version' => hash('sha256', $account['password_hash']),
                'auth_version' => (int) $account['auth_version'],
                'csrf' => bin2hex(random_bytes(32))];
            if ($account['totp_secret'] !== null || twoFactorRequired($account)) {
                $_SESSION['pending_user_id'] = (int) $account['id'];
                if ($account['totp_secret'] === null) {
                    $key = loadTotpKeyFile(dirname(__DIR__) . '/storage/totp.key');
                    $_SESSION['enroll_secret'] = totpEncryptSecret(totpGenerateSecret(), $key, (int) $account['id']);
                }
            } else {
                $_SESSION['user_id'] = (int) $account['id'];
                $_SESSION['two_factor_complete'] = false;
                auditAppendEvent($db, (int) $account['id'], 'login_succeeded');
            }
            redirectTo('/');
        }
        if ($action === 'cancel_two_factor' && ($pending !== null || $user !== null)) {
            if ($pending !== null) {
                $_SESSION = [];
                session_destroy();
                redirectTo('/');
            }
            unset($_SESSION['enroll_secret']);
            redirectTo('/?profil=1');
        }
        if ($action === 'two_factor_verify' && $pending !== null && $pending['totp_secret'] !== null) {
            $code = $_POST['code'] ?? null;
            if (!is_string($code) || strlen($code) > 40) {
                $key = loadTotpKeyFile(dirname(__DIR__) . '/storage/totp.key');
                twoFactorAuthenticate($db, (int) $pending['id'], $_SESSION['password_version'], $_SESSION['auth_version'], '', $key, $now);
                throw new InvalidArgumentException('Ungültiger Code.');
            }
            $key = loadTotpKeyFile(dirname(__DIR__) . '/storage/totp.key');
            if (!twoFactorAuthenticate($db, (int) $pending['id'], $_SESSION['password_version'], $_SESSION['auth_version'], trim($code), $key, $now)) {
                throw new InvalidArgumentException('Der Code ist ungültig oder wurde bereits verwendet.');
            }
            regenerateAuthenticationSession();
            $_SESSION['user_id'] = (int) $pending['id'];
            $_SESSION['two_factor_complete'] = true;
            $_SESSION['started'] = $now;
            $_SESSION['activity'] = $now;
            $_SESSION['csrf'] = bin2hex(random_bytes(32));
            unset($_SESSION['pending_user_id']);
            redirectTo('/');
        }
        if ($action === 'two_factor_enroll' && ($pending !== null || $user !== null) && isset($_SESSION['enroll_secret'])) {
            $account = $pending ?? $user;
            $code = $_POST['code'] ?? null;
            if (!is_string($code)) {
                throw new InvalidArgumentException('Ungültiger Code.');
            }
            $key = loadTotpKeyFile(dirname(__DIR__) . '/storage/totp.key');
            $secret = totpDecryptSecret($_SESSION['enroll_secret'], $key, (int) $account['id']);
            $codes = twoFactorEnroll($db, (int) $account['id'], $_SESSION['password_version'], $_SESSION['auth_version'], $secret, trim($code), $key, $now);
            regenerateAuthenticationSession();
            $_SESSION['user_id'] = (int) $account['id'];
            $_SESSION['auth_version']++;
            $_SESSION['two_factor_complete'] = true;
            $_SESSION['started'] = $now;
            $_SESSION['activity'] = $now;
            $_SESSION['csrf'] = bin2hex(random_bytes(32));
            $_SESSION['recovery_codes'] = $codes;
            unset($_SESSION['pending_user_id'], $_SESSION['enroll_secret']);
            redirectTo('/?2fa_codes=1');
        }
        if ($user === null) {
            http_response_code(403);
            exit('Anmeldung erforderlich.');
        }
        if (in_array($action, [
            'save_license_product', 'save_license_pool', 'append_license_period', 'archive_license_pool',
            'store_license_key', 'revoke_license_key', 'assign_license_device', 'unassign_license_device',
            'assign_license_user', 'unassign_license_user',
            'save_license_concurrent_usage', 'clear_license_concurrent_usage',
            'preview_license_import', 'confirm_license_import', 'cancel_license_import',
            'save_license_expiry_reminder', 'clear_license_expiry_reminder',
        ], true)) {
            if (!$licensePermissionsAvailable) {
                http_response_code(503);
                exit('Lizenzberechtigungen sind noch nicht eingerichtet. Bitte zuerst die Migration ausführen.');
            }
            if (in_array($action, ['assign_license_device', 'unassign_license_device'], true)) {
                if (!$inventoryAccessPermissionsAvailable || !$licenseDeviceAssignmentsAvailable) {
                    http_response_code(503);
                    exit('Die Geräte-Lizenzzuordnungen sind noch nicht eingerichtet.');
                }
                if (!$canReadInventory) {
                    http_response_code(403);
                    exit('Für Geräte-Lizenzzuordnungen ist das Inventar-Leserecht erforderlich.');
                }
            }
            if (in_array($action, ['assign_license_user', 'unassign_license_user'], true)) {
                if (!$inventoryAccessPermissionsAvailable || !$licenseUserAssignmentsAvailable) {
                    http_response_code(503);
                    exit('Die Benutzer-Lizenzzuordnungen sind noch nicht eingerichtet.');
                }
                if (!$canReadInventory) {
                    http_response_code(403);
                    exit('Für Benutzer-Lizenzzuordnungen ist das Inventar-Leserecht erforderlich.');
                }
            }
            if (in_array($action, ['save_license_concurrent_usage', 'clear_license_concurrent_usage'], true)) {
                if (!$licenseConcurrentUsageAvailable || !$inventoryAccessPermissionsAvailable) {
                    http_response_code(503);
                    exit('Die Concurrent-Belegung ist noch nicht eingerichtet.');
                }
                if (!$canReadInventory) {
                    http_response_code(403);
                    exit('Für Concurrent-Belegung ist das Inventar-Leserecht erforderlich.');
                }
            }
            if (in_array($action, ['preview_license_import', 'confirm_license_import', 'cancel_license_import'], true)
                && !$canReadInventory) {
                http_response_code(403);
                exit('Für den Lizenzimport ist das Inventar-Leserecht erforderlich.');
            }
            if (in_array($action, ['save_license_expiry_reminder', 'clear_license_expiry_reminder'], true)) {
                if (!$licenseExpiryRemindersAvailable) {
                    http_response_code(503);
                    exit('Lizenzablaufhinweise sind noch nicht eingerichtet.');
                }
                if (!$canReadInventory) {
                    http_response_code(403);
                    exit('Für Lizenzablaufhinweise ist das Inventar-Leserecht erforderlich.');
                }
            }
            if (!$licenseCatalogAvailable) {
                http_response_code(503);
                exit('Die Lizenzdatenbank ist noch nicht eingerichtet.');
            }
            if (!$canManageLicenses) {
                http_response_code(403);
                exit('Für diese Aktion ist das Lizenzverwaltungsrecht erforderlich.');
            }
        }
        if (in_array($action, ['store_license_key', 'revoke_license_key', 'show_license_key'], true)
            && !$licenseKeyStorageAvailable) {
            http_response_code(503);
            exit('Die Lizenzschlüsseltabelle ist noch nicht eingerichtet.');
        }
        if (in_array($action, ['save_device', 'complete_inventory_label', 'set_device_deletion_mark'], true)) {
            if (!$inventoryAccessPermissionsAvailable) {
                http_response_code(503);
                exit('Inventarberechtigungen sind noch nicht eingerichtet. Bitte zuerst die Migration ausführen.');
            }
            if (!$canEditInventory) {
                http_response_code(403);
                exit('Für diese Aktion ist das Inventar-Änderungsrecht erforderlich.');
            }
            if ($action === 'set_device_deletion_mark' && !$inventoryDeletionMarkingAvailable) {
                http_response_code(503);
                exit('Die Löschvormerkung ist noch nicht eingerichtet.');
            }
        }
        if ($action === 'logout') {
            auditAppendEvent($db, (int) $user['id'], 'logout_succeeded');
            $_SESSION = [];
            session_destroy();
            redirectTo('/');
        }
        if ($action === 'begin_two_factor' && $user['totp_secret'] === null) {
            $key = loadTotpKeyFile(dirname(__DIR__) . '/storage/totp.key');
            $_SESSION['enroll_secret'] = totpEncryptSecret(totpGenerateSecret(), $key, (int) $user['id']);
            redirectTo('/?2fa=einrichten');
        }
        if (in_array($action, ['set_two_factor_profile', 'set_two_factor_required', 'reset_two_factor'], true)) {
            if (!$user['can_manage_users'] || ($_SESSION['two_factor_complete'] ?? false) !== true) {
                http_response_code(403);
                exit('Dafür ist die Zwei-Faktor-Anmeldung nötig.');
            }
            if ($action === 'reset_two_factor') {
                if (($_POST['identity_checked'] ?? null) !== '1') {
                    throw new InvalidArgumentException('Bitte die Identitätsprüfung bestätigen.');
                }
                twoFactorReset($db, (int) $user['id'], settingId($_POST['account_id'] ?? null, true), $_SESSION['password_version'], $_SESSION['auth_version']);
            } else {
                $profile = $_POST['two_factor_profile'] ?? null;
                if (!is_string($profile) || !in_array($profile, ['it_team', 'read_only'], true)) {
                    throw new InvalidArgumentException('Ungültiges 2FA-Profil.');
                }
                if ($action === 'set_two_factor_profile') {
                    $accountId = settingId($_POST['account_id'] ?? null, true);
                    auditTransaction($db, function () use ($db, $profile, $accountId): void {
                        $update = $db->prepare('UPDATE app_users SET two_factor_profile = ? WHERE id = ?');
                        $update->execute([$profile, $accountId]);
                        if ($update->rowCount() === 0) {
                            $exists = $db->prepare('SELECT 1 FROM app_users WHERE id = ?');
                            $exists->execute([$accountId]);
                            if (!$exists->fetchColumn()) {
                                throw new InvalidArgumentException('Das Benutzerkonto wurde nicht gefunden.');
                            }
                        }
                    }, static fn () => auditAppendEvent($db, (int) $user['id'], 'two_factor_profile_changed',
                        ['profile' => $profile], $accountId, 'user', (string) $accountId));
                } else {
                    if (isset($_POST['required']) && $_POST['required'] !== '1') {
                        throw new InvalidArgumentException('Ungültige Einstellung.');
                    }
                    $required = isset($_POST['required']);
                    auditTransaction($db, function () use ($db, $profile, $required): void {
                        $update = $db->prepare('UPDATE two_factor_profiles SET required = ? WHERE profile = ?');
                        $update->execute([$required ? 1 : 0, $profile]);
                        if ($update->rowCount() === 0) {
                            $exists = $db->prepare('SELECT 1 FROM two_factor_profiles WHERE profile = ?');
                            $exists->execute([$profile]);
                            if (!$exists->fetchColumn()) {
                                throw new RuntimeException('Das 2FA-Profil fehlt in der Datenbank.');
                            }
                        }
                    }, static fn () => auditAppendEvent($db, (int) $user['id'], 'two_factor_required_changed',
                        ['profile' => $profile, 'required' => $required]));
                }
            }
            redirectTo('/?konten=1');
        }
        if ($action === 'change_password') {
            $newHash = auditTransaction($db, fn () => changeOwnPassword(
                $db, (int) $user['id'], $_POST['current_password'] ?? null,
                $_POST['new_password'] ?? null, $_POST['confirm_password'] ?? null
            ), fn () => auditAppendEvent($db, (int) $user['id'], 'password_changed'));
            $_SESSION['password_version'] = hash('sha256', $newHash);
            if (!session_regenerate_id(true)) {
                $_SESSION = [];
                session_destroy();
                http_response_code(500);
                exit('Das Passwort wurde geändert. Bitte melde dich erneut an.');
            }
            $_SESSION['csrf'] = bin2hex(random_bytes(32));
            redirectTo('/?profil=1&passwort_geaendert=1');
        }
        if ($action === 'save_ticket_category') {
            if (!$ticketPermissionAvailable || !$ticketModuleAvailable) {
                http_response_code(503);
                exit('Das Ticketmodul ist noch nicht eingerichtet. Bitte zuerst die vorgesehene Migration ausführen.');
            }
            if (!$canManageTickets) {
                http_response_code(403);
                exit('Für interne Tickets ist das separate Ticketbearbeitungsrecht erforderlich.');
            }
            $created = auditTransaction(
                $db,
                fn () => saveTicketCategory($db, (int) $user['id'], $_POST),
                fn (bool $isNew) => auditAppendEvent(
                    $db, (int) $user['id'],
                    $isNew ? 'ticket_category_created' : 'ticket_category_updated',
                    [
                        'category' => $_POST['category_key'] ?? '',
                        'active' => isset($_POST['active']),
                    ],
                    null, 'ticket_category', (string) ($_POST['category_key'] ?? '')
                )
            );
            redirectTo('/?tickets=1&kategorie=' . ($created ? 'erstellt' : 'gespeichert'));
        }
        if ($action === 'create_ticket') {
            if (!$ticketPermissionAvailable || !$ticketModuleAvailable) {
                http_response_code(503);
                exit('Das Ticketmodul ist noch nicht eingerichtet. Bitte zuerst die vorgesehene Migration ausführen.');
            }
            if (!$canManageTickets) {
                http_response_code(403);
                exit('Für interne Tickets ist das separate Ticketbearbeitungsrecht erforderlich.');
            }
            $ticketId = auditTransaction(
                $db,
                fn () => createTicket($db, (int) $user['id'], $_POST),
                fn (int $id) => auditAppendEvent(
                    $db, (int) $user['id'], 'ticket_created',
                    ['category' => $_POST['category'] ?? '', 'priority' => $_POST['priority'] ?? ''],
                    $id, 'ticket', (string) $id
                )
            );
            redirectTo('/?tickets=1&erstellt=' . $ticketId);
        }
        if ($action === 'update_ticket') {
            if (!$ticketPermissionAvailable || !$ticketModuleAvailable) {
                http_response_code(503);
                exit('Das Ticketmodul ist noch nicht eingerichtet. Bitte zuerst die vorgesehene Migration ausführen.');
            }
            if (!$canManageTickets) {
                http_response_code(403);
                exit('Für interne Tickets ist das separate Ticketbearbeitungsrecht erforderlich.');
            }
            $exactTicketId = settingId($_POST['ticket_exact'] ?? null);
            if ($exactTicketId !== null && $exactTicketId !== settingId($_POST['ticket_id'] ?? null, true)) {
                throw new InvalidArgumentException('Ungültige Ticketansicht.');
            }
            $result = auditTransaction(
                $db,
                fn () => updateTicket($db, (int) $user['id'], $_POST),
                function (array $updated) use ($db, $user): void {
                    auditAppendEvent($db, (int) $user['id'], 'ticket_updated',
                        [
                            'status_from' => $updated['previous_status'],
                            'status_to' => $updated['status'],
                            'assignee_changed' => $updated['assignee_changed'],
                        ],
                        $updated['id'], 'ticket', (string) $updated['id']);
                    if ($updated['note_added']) {
                        auditAppendEvent($db, (int) $user['id'], 'ticket_note_added',
                            [], $updated['id'], 'ticket', (string) $updated['id']);
                    }
                }
            );
            redirectTo('/?tickets=1&ticket_edit=' . $result['id']
                . ($exactTicketId === null ? '' : '&ticket_exact=' . $exactTicketId)
                . '&aktualisiert=' . $result['id'] . '#ticket-details');
        }
        if (in_array($action, ['link_document_software_product', 'unlink_document_software_product'], true)) {
            if (!$documentationModuleAvailable || !$licenseCatalogAvailable || !documentationSoftwareProductLinksAvailable($db)) {
                http_response_code(503);
                exit('Dokument-Softwareproduktverknüpfungen sind noch nicht eingerichtet.');
            }
            if (!$canManageDocumentation || !$canReadInventory) {
                http_response_code(403);
                exit('Dokumentationsbearbeitungsrecht, IT-Gruppenmitgliedschaft und Inventar-Leserecht sind erforderlich.');
            }
            $documentId = settingId($_POST['document_id'] ?? null, true);
            $productId = settingId($_POST['product_id'] ?? null, true);
            $link = $action === 'link_document_software_product';
            auditTransaction(
                $db,
                fn () => documentationChangeSoftwareProductLink(
                    $db, $documentId, $productId, (int) $user['id'], $twoFactorComplete, $link
                ),
                fn () => auditAppendEvent(
                    $db, (int) $user['id'],
                    $link ? 'documentation_software_product_linked' : 'documentation_software_product_unlinked',
                    ['product_id' => $productId], $documentId, 'document', (string) $documentId
                )
            );
            redirectTo('/?dokumentation=1&dokument=' . $documentId . '&produktverknuepfung=1');
        }
        if (in_array($action, ['link_document_license_pool', 'unlink_document_license_pool'], true)) {
            if (!$documentationModuleAvailable || !$licenseCatalogAvailable || !documentationLicensePoolLinksAvailable($db)) {
                http_response_code(503);
                exit('Dokument-Lizenzverknüpfungen sind noch nicht eingerichtet.');
            }
            if (!$canManageDocumentation || !$canReadInventory) {
                http_response_code(403);
                exit('Dokumentationsbearbeitungsrecht, IT-Gruppenmitgliedschaft und Inventar-Leserecht sind erforderlich.');
            }
            $documentId = settingId($_POST['document_id'] ?? null, true);
            $poolId = settingId($_POST['pool_id'] ?? null, true);
            $link = $action === 'link_document_license_pool';
            auditTransaction(
                $db,
                fn () => documentationChangeLicensePoolLink(
                    $db, $documentId, $poolId, (int) $user['id'], $twoFactorComplete, $link
                ),
                fn () => auditAppendEvent(
                    $db, (int) $user['id'],
                    $link ? 'documentation_license_pool_linked' : 'documentation_license_pool_unlinked',
                    ['pool_id' => $poolId], $documentId, 'document', (string) $documentId
                )
            );
            redirectTo('/?dokumentation=1&dokument=' . $documentId . '&lizenzverknuepfung=1');
        }
        if (in_array($action, ['link_document_relation', 'unlink_document_relation'], true)) {
            if (!$documentationModuleAvailable || !documentationRelationsAvailable($db)) {
                http_response_code(503);
                exit('Dokumentverknüpfungen sind noch nicht eingerichtet.');
            }
            if (!$canManageDocumentation) {
                http_response_code(403);
                exit('Dokumentationsbearbeitungsrecht und IT-Gruppenmitgliedschaft sind erforderlich.');
            }
            $documentId = settingId($_POST['document_id'] ?? null, true);
            $relatedId = settingId($_POST['related_id'] ?? null, true);
            $link = $action === 'link_document_relation';
            auditTransaction(
                $db,
                fn () => documentationChangeRelation(
                    $db, $documentId, $relatedId, (int) $user['id'], $twoFactorComplete, $link
                ),
                fn () => auditAppendEvent(
                    $db, (int) $user['id'],
                    $link ? 'documentation_relation_linked' : 'documentation_relation_unlinked',
                    ['related_document_id' => $relatedId], $documentId, 'document', (string) $documentId
                )
            );
            redirectTo('/?dokumentation=1&dokument=' . $documentId . '&dokumentverknuepfung=1');
        }
        if (in_array($action, ['link_document_ticket', 'unlink_document_ticket'], true)) {
            if (!$documentationModuleAvailable || !$ticketModuleAvailable || !documentationTicketLinksAvailable($db)) {
                http_response_code(503);
                exit('Dokument-Ticketverknüpfungen sind noch nicht eingerichtet.');
            }
            if (!$canManageDocumentation || !$canManageTickets) {
                http_response_code(403);
                exit('Dokumentationsbearbeitungsrecht, IT-Gruppenmitgliedschaft und Ticketrecht sind erforderlich.');
            }
            $documentId = settingId($_POST['document_id'] ?? null, true);
            $ticketId = settingId($_POST['ticket_id'] ?? null, true);
            $link = $action === 'link_document_ticket';
            auditTransaction(
                $db,
                fn () => documentationChangeTicketLink(
                    $db, $documentId, $ticketId, (int) $user['id'], $twoFactorComplete, $link
                ),
                fn () => auditAppendEvent(
                    $db, (int) $user['id'],
                    $link ? 'documentation_ticket_linked' : 'documentation_ticket_unlinked',
                    ['ticket_id' => $ticketId], $documentId, 'document', (string) $documentId
                )
            );
            redirectTo('/?dokumentation=1&dokument=' . $documentId . '&ticketverknuepfung=1');
        }
        if (in_array($action, ['link_document_device', 'unlink_document_device'], true)) {
            if (!$documentationModuleAvailable || !documentationDeviceLinksAvailable($db)) {
                http_response_code(503);
                exit('Dokument-Geräteverknüpfungen sind noch nicht eingerichtet.');
            }
            if (!$canManageDocumentation || !$canReadInventory) {
                http_response_code(403);
                exit('Dokumentationsbearbeitungsrecht, IT-Gruppenmitgliedschaft und Inventar-Leserecht sind erforderlich.');
            }
            $documentId = settingId($_POST['document_id'] ?? null, true);
            $deviceId = settingId($_POST['device_id'] ?? null, true);
            $link = $action === 'link_document_device';
            auditTransaction(
                $db,
                fn () => documentationChangeDeviceLink(
                    $db, $documentId, $deviceId, (int) $user['id'], $twoFactorComplete, $link
                ),
                fn () => auditAppendEvent(
                    $db, (int) $user['id'],
                    $link ? 'documentation_device_linked' : 'documentation_device_unlinked',
                    ['device_id' => $deviceId], $documentId, 'document', (string) $documentId
                )
            );
            redirectTo('/?dokumentation=1&dokument=' . $documentId . '&geraeteverknuepfung=1');
        }
        if (in_array($action, ['archive_documentation', 'unarchive_documentation'], true)) {
            if (!$documentationModuleAvailable) {
                http_response_code(503);
                exit('Das Dokumentationsmodul ist noch nicht eingerichtet. Bitte zuerst die vorgesehene Migration ausführen.');
            }
            if (!$canManageDocumentation) {
                http_response_code(403);
                exit('Für diese Aktion sind Dokumentationsbearbeitungsrecht und IT-Gruppenmitgliedschaft erforderlich.');
            }
            $documentId = settingId($_POST['document_id'] ?? null, true);
            $archive = $action === 'archive_documentation';
            $result = auditTransaction(
                $db,
                fn () => documentationSetArchived(
                    $db, $documentId, (int) $user['id'], $twoFactorComplete, $archive
                ),
                fn (array $changed) => auditAppendEvent(
                    $db, (int) $user['id'],
                    $archive ? 'documentation_archived' : 'documentation_unarchived',
                    [], $changed['id'], 'document', (string) $changed['id']
                )
            );
            redirectTo('/?dokumentation=1&dokument=' . $result['id']
                . ($archive ? '&archiviert=1' : '&reaktiviert=1'));
        }
        if ($action === 'confirm_documentation_review') {
            if (!$documentationModuleAvailable) {
                http_response_code(503);
                exit('Das Dokumentationsmodul ist noch nicht eingerichtet. Bitte zuerst die vorgesehene Migration ausführen.');
            }
            $documentId = settingId($_POST['document_id'] ?? null, true);
            $result = auditTransaction(
                $db,
                fn () => documentationConfirmReview(
                    $db, $documentId, (int) $user['id'], $twoFactorComplete, $_POST
                ),
                fn (array $confirmed) => auditAppendEvent(
                    $db, (int) $user['id'], 'documentation_review_confirmed',
                    ['review_date' => $confirmed['next_review_on'], 'version' => $confirmed['version_number']],
                    $confirmed['id'], 'document', (string) $confirmed['id']
                )
            );
            redirectTo('/?dokumentation=1&dokument=' . $result['id'] . '&geprueft=1');
        }
        if (in_array($action, ['create_documentation', 'update_documentation', 'restore_documentation'], true)) {
            if (!$documentationModuleAvailable) {
                http_response_code(503);
                exit('Das Dokumentationsmodul ist noch nicht eingerichtet. Bitte zuerst die vorgesehene Migration ausführen.');
            }
            if (!$canManageDocumentation) {
                http_response_code(403);
                exit('Für diese Aktion sind Dokumentationsbearbeitungsrecht und IT-Gruppenmitgliedschaft erforderlich.');
            }
            if ($action === 'create_documentation') {
                $result = auditTransaction(
                    $db,
                    fn () => documentationCreate($db, (int) $user['id'], $twoFactorComplete, $_POST),
                    fn (array $created) => auditAppendEvent(
                        $db, (int) $user['id'], 'documentation_created',
                        ['document_type' => $created['document_type'], 'restricted' => $created['is_restricted']],
                        $created['id'], 'document', (string) $created['id']
                    )
                );
                redirectTo('/?dokumentation=1&dokument=' . $result['id'] . '&erstellt=1');
            }
            if ($action === 'update_documentation') {
                $documentId = settingId($_POST['document_id'] ?? null, true);
                $result = auditTransaction(
                    $db,
                    fn () => documentationUpdate(
                        $db, $documentId, (int) $user['id'], $twoFactorComplete, $_POST
                    ),
                    fn (array $updated) => auditAppendEvent(
                        $db, (int) $user['id'], 'documentation_updated',
                        ['document_type' => $updated['document_type'], 'restricted' => $updated['is_restricted'],
                            'version' => $updated['version_number']],
                        $updated['id'], 'document', (string) $updated['id']
                    )
                );
                redirectTo('/?dokumentation=1&dokument=' . $result['id'] . '&gespeichert=1');
            }
            $documentId = settingId($_POST['document_id'] ?? null, true);
            $versionNumber = settingId($_POST['version_number'] ?? null, true);
            $result = auditTransaction(
                $db,
                fn () => documentationRestoreVersion(
                    $db, $documentId, $versionNumber, (int) $user['id'], $twoFactorComplete
                ),
                fn (array $restored) => auditAppendEvent(
                    $db, (int) $user['id'], 'documentation_version_restored',
                    ['restored_version' => $restored['restored_version'], 'version' => $restored['version_number']],
                    $restored['id'], 'document', (string) $restored['id']
                )
            );
            redirectTo('/?dokumentation=1&dokument=' . $result['id'] . '&wiederhergestellt=1');
        }
        if ($action === 'create_user') {
            if (!$user['can_manage_users']) {
                http_response_code(403);
                exit('Diese Aktion ist nicht erlaubt.');
            }
            if (isset($_POST['can_manage_handover'])) {
                http_response_code(403);
                exit('Das Ausgaberecht ist in dieser Version nicht verfügbar.');
            }
            $password = $_POST['new_password'] ?? null;
            $confirmation = $_POST['confirm_password'] ?? null;
            if (!is_string($password) || !is_string($confirmation) || !hash_equals($password, $confirmation)) {
                throw new InvalidArgumentException('Die Passwörter stimmen nicht überein.');
            }
            foreach ([
                'can_manage_users', 'can_manage_inventory_settings', 'can_read_inventory', 'can_edit_inventory',
                'can_manage_licenses', 'can_view_license_keys', 'can_manage_tickets',
                'can_manage_documentation', 'can_read_restricted_documents',
            ] as $permission) {
                if (isset($_POST[$permission]) && $_POST[$permission] !== '1') {
                    throw new InvalidArgumentException('Ungültige Berechtigung.');
                }
            }
            if ((isset($_POST['can_read_inventory']) || isset($_POST['can_edit_inventory']))
                && !$inventoryAccessPermissionsAvailable) {
                http_response_code(503);
                exit('Inventarberechtigungen sind noch nicht eingerichtet. Bitte zuerst die Migration ausführen.');
            }
            if ((isset($_POST['can_manage_licenses']) || isset($_POST['can_view_license_keys']))
                && !$licensePermissionsAvailable) {
                http_response_code(503);
                exit('Lizenzberechtigungen sind noch nicht eingerichtet. Bitte zuerst die Migration ausführen.');
            }
            if (isset($_POST['can_manage_tickets']) && !$ticketPermissionAvailable) {
                http_response_code(503);
                exit('Ticketberechtigungen sind noch nicht eingerichtet. Bitte zuerst die Migration ausführen.');
            }
            if ((isset($_POST['can_manage_documentation']) || isset($_POST['can_read_restricted_documents']))
                && !$documentationAccessAvailable) {
                http_response_code(503);
                exit('Dokumentationsberechtigungen sind noch nicht eingerichtet. Bitte zuerst die Migration ausführen.');
            }
            $newAccountId = auditTransaction($db, fn () => createUser(
                $db, $_POST['new_username'] ?? null, $password,
                isset($_POST['can_manage_users']), false,
                isset($_POST['can_manage_inventory_settings']),
                is_string($_POST['two_factor_profile'] ?? null) ? $_POST['two_factor_profile'] : '',
                isset($_POST['can_read_inventory']),
                isset($_POST['can_edit_inventory']),
                isset($_POST['can_manage_licenses']),
                isset($_POST['can_view_license_keys']),
                isset($_POST['can_manage_tickets']),
                isset($_POST['can_manage_documentation']),
                isset($_POST['can_read_restricted_documents'])
            ), fn (int $id) => auditAppendEvent($db, (int) $user['id'], 'user_created', [
                'profile' => is_string($_POST['two_factor_profile'] ?? null) ? $_POST['two_factor_profile'] : 'it_team',
                'administrator' => isset($_POST['can_manage_users']),
                'handover_permission' => false,
                'inventory_settings_permission' => isset($_POST['can_manage_inventory_settings']),
                'inventory_read_permission' => isset($_POST['can_read_inventory']) || isset($_POST['can_edit_inventory']),
                'inventory_edit_permission' => isset($_POST['can_edit_inventory']),
                'module_rights' => array_values(array_filter([
                    isset($_POST['can_manage_licenses']) ? 'license_management' : null,
                    isset($_POST['can_view_license_keys']) ? 'license_key_display' : null,
                    isset($_POST['can_manage_tickets']) ? 'ticket_management' : null,
                    isset($_POST['can_manage_documentation']) ? 'documentation_management' : null,
                    isset($_POST['can_read_restricted_documents']) ? 'restricted_document_read' : null,
                ])),
            ], $id, 'user', (string) $id));
            redirectTo('/?konten=1&erstellt=1');
        }
        if ($action === 'deactivate_user') {
            if (!$user['can_manage_users'] || ($_SESSION['two_factor_complete'] ?? false) !== true) {
                http_response_code(403);
                exit('Diese Aktion ist Administratoren mit abgeschlossener Zwei-Faktor-Anmeldung vorbehalten.');
            }
            if (($_POST['confirm_deactivation'] ?? null) !== '1') {
                throw new InvalidArgumentException('Bitte die Kontodeaktivierung bestätigen.');
            }
            $accountId = settingId($_POST['account_id'] ?? null, true);
            auditTransaction(
                $db,
                fn () => deactivateUserAccount($db, (int) $user['id'], $accountId),
                fn () => auditAppendEvent($db, (int) $user['id'], 'user_deactivated',
                    [], $accountId, 'user', (string) $accountId)
            );
            redirectTo('/?konten=1&deaktiviert=1');
        }
        if ($action === 'set_inventory_access_permissions') {
            if (!$user['can_manage_users']) {
                http_response_code(403);
                exit('Diese Aktion ist nicht erlaubt.');
            }
            if (!$inventoryAccessPermissionsAvailable) {
                http_response_code(503);
                exit('Inventarberechtigungen sind noch nicht eingerichtet. Bitte zuerst die Migration ausführen.');
            }
            foreach (['can_read_inventory', 'can_edit_inventory'] as $permission) {
                if (isset($_POST[$permission]) && $_POST[$permission] !== '1') {
                    throw new InvalidArgumentException('Ungültige Berechtigung.');
                }
            }
            $accountId = settingId($_POST['account_id'] ?? null, true);
            $read = isset($_POST['can_read_inventory']);
            $edit = isset($_POST['can_edit_inventory']);
            auditTransaction(
                $db,
                fn () => setInventoryAccessPermissions($db, (int) $user['id'], $accountId, $read, $edit),
                fn () => auditAppendEvent($db, (int) $user['id'], 'permission_changed',
                    ['permission' => 'inventory_access', 'read' => $read || $edit, 'edit' => $edit],
                    $accountId, 'user', (string) $accountId)
            );
            redirectTo('/?konten=1');
        }
        if ($action === 'set_inventory_settings_permission') {
            if (!$user['can_manage_users']) {
                http_response_code(403);
                exit('Diese Aktion ist nicht erlaubt.');
            }
            if (isset($_POST['can_manage_inventory_settings']) && $_POST['can_manage_inventory_settings'] !== '1') {
                throw new InvalidArgumentException('Ungültige Berechtigung.');
            }
            $accountId = settingId($_POST['account_id'] ?? null, true);
            $allowed = isset($_POST['can_manage_inventory_settings']);
            auditTransaction($db, fn () => setInventorySettingsPermission($db, (int) $user['id'], $accountId, $allowed),
                fn () => auditAppendEvent($db, (int) $user['id'], 'permission_changed',
                    ['permission' => 'inventory_settings', 'allowed' => $allowed], $accountId, 'user', (string) $accountId));
            redirectTo('/?konten=1');
        }
        if ($action === 'set_ticket_permission') {
            if (!$user['can_manage_users'] || ($_SESSION['two_factor_complete'] ?? false) !== true) {
                http_response_code(403);
                exit('Diese Aktion ist Administratoren mit abgeschlossener Zwei-Faktor-Anmeldung vorbehalten.');
            }
            if (!$ticketPermissionAvailable) {
                http_response_code(503);
                exit('Ticketberechtigungen sind noch nicht eingerichtet. Bitte zuerst die Migration ausführen.');
            }
            if (isset($_POST['can_manage_tickets']) && $_POST['can_manage_tickets'] !== '1') {
                throw new InvalidArgumentException('Ungültige Berechtigung.');
            }
            $accountId = settingId($_POST['account_id'] ?? null, true);
            $allowed = isset($_POST['can_manage_tickets']);
            auditTransaction(
                $db,
                fn () => setTicketPermission($db, (int) $user['id'], $accountId, $allowed),
                fn () => auditAppendEvent($db, (int) $user['id'], 'permission_changed',
                    ['permission' => 'ticket_management', 'allowed' => $allowed],
                    $accountId, 'user', (string) $accountId)
            );
            redirectTo('/?konten=1');
        }
        if ($action === 'set_documentation_permissions') {
            if (!$user['can_manage_users'] || ($_SESSION['two_factor_complete'] ?? false) !== true) {
                http_response_code(403);
                exit('Diese Aktion ist Administratoren mit abgeschlossener Zwei-Faktor-Anmeldung vorbehalten.');
            }
            if (!$documentationAccessAvailable) {
                http_response_code(503);
                exit('Dokumentationsberechtigungen sind noch nicht eingerichtet. Bitte zuerst die Migration ausführen.');
            }
            foreach (['can_manage_documentation', 'can_read_restricted_documents'] as $permission) {
                if (isset($_POST[$permission]) && $_POST[$permission] !== '1') {
                    throw new InvalidArgumentException('Ungültige Berechtigung.');
                }
            }
            $accountId = settingId($_POST['account_id'] ?? null, true);
            $canManage = isset($_POST['can_manage_documentation']);
            $canReadRestricted = isset($_POST['can_read_restricted_documents']);
            auditTransaction(
                $db,
                fn () => setDocumentationPermissions($db, (int) $user['id'], $accountId, $canManage, $canReadRestricted),
                fn () => auditAppendEvent($db, (int) $user['id'], 'permission_changed',
                    ['permission' => 'documentation_module', 'manage' => $canManage, 'restricted_read' => $canReadRestricted],
                    $accountId, 'user', (string) $accountId)
            );
            redirectTo('/?konten=1');
        }
        if ($action === 'set_documentation_group_membership') {
            if (!$user['can_manage_users'] || ($_SESSION['two_factor_complete'] ?? false) !== true) {
                http_response_code(403);
                exit('Diese Aktion ist Administratoren mit abgeschlossener Zwei-Faktor-Anmeldung vorbehalten.');
            }
            if (!$documentationAccessAvailable) {
                http_response_code(503);
                exit('Dokumentationszielgruppen sind noch nicht eingerichtet. Bitte zuerst die Migration ausführen.');
            }
            if (isset($_POST['member']) && $_POST['member'] !== '1') {
                throw new InvalidArgumentException('Ungültige Gruppenmitgliedschaft.');
            }
            $accountId = settingId($_POST['account_id'] ?? null, true);
            $member = isset($_POST['member']);
            auditTransaction(
                $db,
                fn () => setDocumentationGroupMembership($db, (int) $user['id'], $accountId, 'it', $member),
                fn () => auditAppendEvent($db, (int) $user['id'], 'permission_changed',
                    ['permission' => 'documentation_group_it', 'allowed' => $member],
                    $accountId, 'user', (string) $accountId)
            );
            redirectTo('/?konten=1');
        }
        if ($action === 'set_license_permissions') {
            if (!$user['can_manage_users'] || ($_SESSION['two_factor_complete'] ?? false) !== true) {
                http_response_code(403);
                exit('Diese Aktion ist Administratoren mit abgeschlossener Zwei-Faktor-Anmeldung vorbehalten.');
            }
            if (!$licensePermissionsAvailable) {
                http_response_code(503);
                exit('Lizenzberechtigungen sind noch nicht eingerichtet. Bitte zuerst die Migration ausführen.');
            }
            foreach (['can_manage_licenses', 'can_view_license_keys'] as $permission) {
                if (isset($_POST[$permission]) && $_POST[$permission] !== '1') {
                    throw new InvalidArgumentException('Ungültige Berechtigung.');
                }
            }
            $accountId = settingId($_POST['account_id'] ?? null, true);
            $manage = isset($_POST['can_manage_licenses']);
            $viewKeys = isset($_POST['can_view_license_keys']);
            auditTransaction(
                $db,
                fn () => setLicensePermissions($db, (int) $user['id'], $accountId, $manage, $viewKeys),
                fn () => auditAppendEvent($db, (int) $user['id'], 'permission_changed',
                    ['permission' => 'license_module', 'manage' => $manage, 'display' => $viewKeys],
                    $accountId, 'user', (string) $accountId)
            );
            redirectTo('/?konten=1');
        }
        if ($action === 'save_license_product') {
            $productId = settingId($_POST['product_id'] ?? null);
            auditTransaction(
                $db,
                fn () => saveLicenseProduct($db, $_POST, (int) $user['id'], $productId),
                fn (int $id) => auditAppendEvent(
                    $db, (int) $user['id'],
                    $productId === null ? 'license_product_created' : 'license_product_updated',
                    [], null, 'software_product', (string) $id
                )
            );
            redirectTo('/?lizenzen=1&gespeichert=1');
        }
        if ($action === 'preview_license_import') {
            if (!$licenseImportIdsAvailable) {
                http_response_code(503);
                exit('Stabile Lizenz-Import-IDs sind noch nicht eingerichtet.');
            }
            unset($_SESSION['license_import_preview']);
            $files = [];
            foreach (['products_csv', 'pools_csv'] as $name) {
                $upload = $_FILES[$name] ?? null;
                if (!is_array($upload) || ($upload['error'] ?? null) !== UPLOAD_ERR_OK
                    || !is_string($upload['tmp_name'] ?? null) || !is_uploaded_file($upload['tmp_name'])
                    || !is_int($upload['size'] ?? null) || $upload['size'] > 524288) {
                    throw new InvalidArgumentException('Bitte beide CSV-Dateien mit höchstens 512 KiB auswählen.');
                }
                $content = file_get_contents($upload['tmp_name']);
                if ($content === false || strlen($content) !== $upload['size']) {
                    throw new RuntimeException('Die hochgeladene CSV-Datei konnte nicht vollständig gelesen werden.');
                }
                $files[$name] = $content;
            }
            $import = validateLicenseImport($files['products_csv'], $files['pools_csv']);
            validateLicenseImportProductIdentities($db, $import['products']);
            if ($db->query('SELECT id FROM software_products LIMIT 1')->fetch() !== false
                || $db->query('SELECT id FROM license_pools LIMIT 1')->fetch() !== false) {
                throw new InvalidArgumentException('Der Lizenzkatalog muss für den Erstimport leer sein.');
            }
            $_SESSION['license_import_preview'] = [
                'actor' => (int) $user['id'], 'created' => time(), 'nonce' => bin2hex(random_bytes(32)),
                'products' => $files['products_csv'], 'pools' => $files['pools_csv'],
            ];
            redirectTo('/?lizenzen=1&importvorschau=1');
        }
        if ($action === 'confirm_license_import') {
            if (!$licenseImportIdsAvailable) {
                http_response_code(503);
                exit('Stabile Lizenz-Import-IDs sind noch nicht eingerichtet.');
            }
            $preview = $_SESSION['license_import_preview'] ?? null;
            if (!is_array($preview) || ($preview['actor'] ?? null) !== (int) $user['id']
                || !is_int($preview['created'] ?? null) || time() - $preview['created'] > 1800
                || !is_string($preview['nonce'] ?? null) || !is_string($_POST['import_nonce'] ?? null)
                || !hash_equals($preview['nonce'], $_POST['import_nonce'])
                || !is_string($preview['products'] ?? null) || !is_string($preview['pools'] ?? null)) {
                unset($_SESSION['license_import_preview']);
                throw new InvalidArgumentException('Die Importvorschau ist abgelaufen. Bitte Dateien erneut prüfen.');
            }
            importInitialLicenseMetadata($db, (int) $user['id'], $preview['products'], $preview['pools']);
            unset($_SESSION['license_import_preview']);
            redirectTo('/?lizenzen=1&importiert=1');
        }
        if ($action === 'cancel_license_import') {
            unset($_SESSION['license_import_preview']);
            redirectTo('/?lizenzen=1');
        }
        if ($action === 'save_license_expiry_reminder') {
            $poolId = settingId($_POST['pool_id'] ?? null, true);
            auditTransaction(
                $db,
                fn () => saveLicenseExpiryReminder(
                    $db, (int) $user['id'], $poolId, $_POST['lead_days'] ?? null, $_POST['recipient_ids'] ?? null
                ),
                fn (array $saved) => auditAppendEvent(
                    $db, (int) $user['id'], 'license_expiry_reminder_saved',
                    ['lead_days' => $saved['lead_days'], 'recipient_count' => $saved['recipient_count']],
                    null, 'license_pool', (string) $poolId
                )
            );
            redirectTo('/?lizenzen=1&hinweis_gespeichert=1');
        }
        if ($action === 'clear_license_expiry_reminder') {
            if (($_POST['confirm_clear_reminder'] ?? null) !== '1') {
                throw new InvalidArgumentException('Bitte das Entfernen des Ablaufhinweises bestätigen.');
            }
            $poolId = settingId($_POST['pool_id'] ?? null, true);
            auditTransaction(
                $db,
                fn () => clearLicenseExpiryReminder($db, (int) $user['id'], $poolId),
                fn () => auditAppendEvent(
                    $db, (int) $user['id'], 'license_expiry_reminder_cleared',
                    [], null, 'license_pool', (string) $poolId
                )
            );
            redirectTo('/?lizenzen=1&hinweis_entfernt=1');
        }
        if ($action === 'save_license_pool') {
            $poolId = settingId($_POST['pool_id'] ?? null);
            auditTransaction(
                $db,
                fn () => saveLicensePool($db, $_POST, (int) $user['id'], $poolId),
                fn (int $id) => auditAppendEvent(
                    $db, (int) $user['id'],
                    $poolId === null ? 'license_pool_created' : 'license_pool_updated',
                    [], null, 'license_pool', (string) $id
                )
            );
            redirectTo('/?lizenzen=1&gespeichert=1');
        }
        if ($action === 'append_license_period') {
            $poolId = settingId($_POST['pool_id'] ?? null, true);
            auditTransaction(
                $db,
                fn () => appendLicensePeriod($db, (int) $user['id'], $poolId, $_POST),
                fn (int $id) => auditAppendEvent(
                    $db, (int) $user['id'], 'license_period_added',
                    [], null, 'license_period', (string) $id
                )
            );
            redirectTo('/?lizenzen=1&gespeichert=1');
        }
        if ($action === 'archive_license_pool') {
            if (($_POST['confirm_archive'] ?? null) !== '1') {
                throw new InvalidArgumentException('Bitte das Archivieren bestätigen.');
            }
            $poolId = settingId($_POST['pool_id'] ?? null, true);
            auditTransaction(
                $db,
                fn () => archiveLicensePool($db, (int) $user['id'], $poolId),
                fn () => auditAppendEvent(
                    $db, (int) $user['id'], 'license_pool_archived',
                    [], null, 'license_pool', (string) $poolId
                )
            );
            redirectTo('/?lizenzen=1&archiviert=1');
        }
        if ($action === 'assign_license_device') {
            $poolId = settingId($_POST['pool_id'] ?? null, true);
            $deviceId = settingId($_POST['device_id'] ?? null, true);
            [$confirmedCount, $confirmedQuantity] = licenseCapacityConfirmation($_POST);
            auditTransaction(
                $db,
                fn () => assignLicenseDevice(
                    $db, (int) $user['id'], $poolId, $deviceId, $confirmedCount, $confirmedQuantity
                ),
                fn (int $assignmentId) => auditAppendEvent(
                    $db, (int) $user['id'], 'license_device_assigned',
                    ['pool_id' => $poolId, 'device_id' => $deviceId], null, 'license_assignment', (string) $assignmentId
                )
            );
            redirectTo('/?lizenzen=1&zugeordnet=1');
        }
        if ($action === 'unassign_license_device') {
            if (($_POST['confirm_unassign'] ?? null) !== '1') {
                throw new InvalidArgumentException('Bitte das Entfernen der Zuordnung bestätigen.');
            }
            $poolId = settingId($_POST['pool_id'] ?? null, true);
            $assignmentId = settingId($_POST['assignment_id'] ?? null, true);
            auditTransaction(
                $db,
                fn () => unassignLicenseDevice($db, (int) $user['id'], $poolId, $assignmentId),
                fn () => auditAppendEvent(
                    $db, (int) $user['id'], 'license_device_unassigned',
                    ['pool_id' => $poolId], null, 'license_assignment', (string) $assignmentId
                )
            );
            redirectTo('/?lizenzen=1&zuordnung_entfernt=1');
        }
        if ($action === 'assign_license_user') {
            $poolId = settingId($_POST['pool_id'] ?? null, true);
            $userName = licenseUserName($_POST['user_name'] ?? null);
            [$confirmedCount, $confirmedQuantity] = licenseCapacityConfirmation($_POST);
            auditTransaction(
                $db,
                fn () => assignLicenseUser($db, (int) $user['id'], $poolId, $userName, $confirmedCount, $confirmedQuantity),
                fn (int $assignmentId) => auditAppendEvent(
                    $db, (int) $user['id'], 'license_user_assigned',
                    ['pool_id' => $poolId], null, 'license_user_assignment', (string) $assignmentId
                )
            );
            redirectTo('/?lizenzen=1&benutzer_zugeordnet=1');
        }
        if ($action === 'unassign_license_user') {
            if (($_POST['confirm_unassign'] ?? null) !== '1') {
                throw new InvalidArgumentException('Bitte das Entfernen der Zuordnung bestätigen.');
            }
            $poolId = settingId($_POST['pool_id'] ?? null, true);
            $assignmentId = settingId($_POST['assignment_id'] ?? null, true);
            auditTransaction(
                $db,
                fn () => unassignLicenseUser($db, (int) $user['id'], $poolId, $assignmentId),
                fn () => auditAppendEvent(
                    $db, (int) $user['id'], 'license_user_unassigned',
                    ['pool_id' => $poolId], null, 'license_user_assignment', (string) $assignmentId
                )
            );
            redirectTo('/?lizenzen=1&benutzer_zuordnung_entfernt=1');
        }
        if (in_array($action, ['save_license_concurrent_usage', 'clear_license_concurrent_usage'], true)) {
            $poolId = settingId($_POST['pool_id'] ?? null, true);
            $clear = $action === 'clear_license_concurrent_usage';
            $count = null;
            $confirmedPrevious = null;
            $confirmedQuantity = null;
            $confirmedRequested = null;
            if ($clear) {
                if (($_POST['confirm_clear'] ?? null) !== '1') {
                    throw new InvalidArgumentException('Bitte das Entfernen der Belegung bestätigen.');
                }
            } else {
                $countText = field($_POST, 'usage_count', 9);
                if (!preg_match('/\A(?:0|[1-9][0-9]{0,8})\z/', $countText)) {
                    throw new InvalidArgumentException('Ungültiger Belegungswert.');
                }
                $count = (int) $countText;
                if (isset($_POST['confirm_over_limit'])) {
                    if ($_POST['confirm_over_limit'] !== '1') {
                        throw new InvalidArgumentException('Ungültige Bestätigung der Platzüberschreitung.');
                    }
                    $confirmedPrevious = filter_var($_POST['confirmed_previous'] ?? null, FILTER_VALIDATE_INT,
                        ['options' => ['min_range' => -1, 'max_range' => 999999999]]);
                    $confirmedQuantity = filter_var($_POST['confirmed_quantity'] ?? null, FILTER_VALIDATE_INT,
                        ['options' => ['min_range' => 1]]);
                    $confirmedRequested = filter_var($_POST['confirmed_requested'] ?? null, FILTER_VALIDATE_INT,
                        ['options' => ['min_range' => 0, 'max_range' => 999999999]]);
                    if ($confirmedPrevious === false || $confirmedQuantity === false || $confirmedRequested === false) {
                        throw new InvalidArgumentException('Ungültige Bestätigung der Platzüberschreitung.');
                    }
                }
            }
            auditTransaction(
                $db,
                fn () => changeLicenseConcurrentUsage(
                    $db, (int) $user['id'], $poolId, $count, $confirmedPrevious, $confirmedQuantity, $confirmedRequested
                ),
                fn (?int $previous) => auditAppendEvent(
                    $db, (int) $user['id'], $clear ? 'license_concurrent_cleared' : 'license_concurrent_updated',
                    ['previous_count' => $previous, 'new_count' => $count], null, 'license_pool', (string) $poolId
                )
            );
            redirectTo('/?lizenzen=1&concurrent_gespeichert=1');
        }
        if ($action === 'store_license_key') {
            $poolId = settingId($_POST['pool_id'] ?? null, true);
            auditTransaction(
                $db,
                fn () => storeLicenseKey($db, (int) $user['id'], $poolId, $_POST['license_key'] ?? null),
                fn (int $id) => auditAppendEvent(
                    $db, (int) $user['id'], 'license_key_stored',
                    ['pool_id' => $poolId], null, 'license_key', (string) $id
                )
            );
            redirectTo('/?lizenzen=1&schluessel_gespeichert=1');
        }
        if ($action === 'revoke_license_key') {
            if (($_POST['confirm_revoke'] ?? null) !== '1') {
                throw new InvalidArgumentException('Bitte den Schlüsselwiderruf bestätigen.');
            }
            $poolId = settingId($_POST['pool_id'] ?? null, true);
            $keyId = settingId($_POST['key_id'] ?? null, true);
            auditTransaction(
                $db,
                fn () => revokeLicenseKey($db, (int) $user['id'], $poolId, $keyId),
                fn () => auditAppendEvent(
                    $db, (int) $user['id'], 'license_key_revoked',
                    ['pool_id' => $poolId], null, 'license_key', (string) $keyId
                )
            );
            redirectTo('/?lizenzen=1&schluessel_widerrufen=1');
        }
        if ($action === 'show_license_key') {
            if (!$licensePermissionsAvailable) {
                http_response_code(503);
                exit('Lizenzberechtigungen sind noch nicht eingerichtet. Bitte zuerst die Migration ausführen.');
            }
            if (!$licenseCatalogAvailable) {
                http_response_code(503);
                exit('Die Lizenzdatenbank ist noch nicht eingerichtet.');
            }
            if (!$inventoryAccessPermissionsAvailable) {
                http_response_code(503);
                exit('Inventarberechtigungen sind noch nicht eingerichtet. Bitte zuerst die Migration ausführen.');
            }
            if (!$canReadInventory) {
                http_response_code(403);
                exit('Für die Lizenzschlüsselanzeige ist das Inventar-Leserecht erforderlich.');
            }
            if (!$canDisplayLicenseKeys) {
                http_response_code(403);
                exit('Die Klartextanzeige erfordert das separate Schlüsselrecht und eine abgeschlossene 2FA.');
            }
            $keyId = settingId($_POST['key_id'] ?? null, true);
            $keyRecord = auditTransaction(
                $db,
                fn () => readLicenseKey($db, (int) $user['id'], $keyId, $twoFactorComplete),
                fn (array $secret) => auditAppendEvent(
                    $db, (int) $user['id'], 'license_key_viewed',
                    ['pool_id' => $secret['pool_id']], null, 'license_key', (string) $keyId
                )
            );
            $plaintext = $keyRecord['value'];
            unset($keyRecord);
            session_write_close();
            header('Content-Type: text/plain; charset=UTF-8');
            header('Content-Security-Policy: default-src \'none\'; frame-ancestors \'none\'');
            header('Cache-Control: no-store, private, max-age=0');
            header('Pragma: no-cache');
            header('Referrer-Policy: no-referrer');
            echo $plaintext;
            exit;
        }
        if ($action === 'search_license_key') {
            if (!$licenseCatalogAvailable || !$licenseKeyStorageAvailable) {
                http_response_code(503);
                exit('Die Lizenzschlüsseltabelle ist noch nicht eingerichtet.');
            }
            if (!$inventoryAccessPermissionsAvailable) {
                http_response_code(503);
                exit('Inventarberechtigungen sind noch nicht eingerichtet. Bitte zuerst die Migration ausführen.');
            }
            if (!$canReadInventory) {
                http_response_code(403);
                exit('Für die Lizenzschlüsselsuche ist das Inventar-Leserecht erforderlich.');
            }
            if (!$canDisplayLicenseKeys) {
                http_response_code(403);
                exit('Die exakte Schlüsselsuche erfordert das separate Schlüsselrecht und eine abgeschlossene 2FA.');
            }
            $poolIds = searchLicenseKeysExact(
                $db,
                (int) $user['id'],
                $_POST['license_key'] ?? null,
                $twoFactorComplete
            );
            $_SESSION['license_key_search_result'] = [
                'actor_id' => (int) $user['id'],
                'pool_ids' => $poolIds,
                'created_at' => time(),
            ];
            redirectTo('/?lizenzen=1&schluesselsuche=1');
        }
        if ($action === 'complete_inventory_label') {
            if (!inventoryPositionExpansionAvailable($db)) {
                http_response_code(503);
                exit('Die Etiketten-Wiedervorlage ist noch nicht eingerichtet. Bitte die Migrationshinweise beachten.');
            }
            $expansionId = settingId($_POST['expansion_id'] ?? null, true);
            $identityId = settingId($_POST['identity_id'] ?? null, true);
            auditTransaction($db, fn () => inventoryPositionLabelComplete($db, $expansionId, $identityId),
                fn () => auditAppendEvent($db, (int) $user['id'], 'inventory_label_completed',
                    ['expansion_id' => $expansionId, 'identity_id' => $identityId],
                    null, 'inventory_label', $expansionId . ':' . $identityId));
            redirectTo('/?etiketten=1');
        }
        if (in_array($action, ['save_inventory_room', 'set_inventory_room_active'], true)) {
            if (!$canManageInventorySettings) {
                http_response_code(403);
                exit('Diese Aktion ist nicht erlaubt.');
            }
            if (!inventoryRoomsAvailable($db)) {
                http_response_code(503);
                exit('Die Raumverwaltung ist noch nicht eingerichtet. Bitte die Migrationshinweise beachten.');
            }
            $roomId = settingId($_POST['room_id'] ?? null, $action === 'set_inventory_room_active');
            if ($action === 'save_inventory_room') {
                auditTransaction($db, fn () => saveInventoryRoom($db, $_POST, $roomId),
                    fn (int $id) => auditAppendEvent($db, (int) $user['id'],
                        $roomId === null ? 'inventory_room_created' : 'inventory_room_updated',
                        [], null, 'inventory_room', (string) $id));
            } else {
                $active = $_POST['active'] ?? null;
                if (!is_string($active) || !in_array($active, ['0', '1'], true)) {
                    throw new InvalidArgumentException('Ungültiger Raumstatus.');
                }
                auditTransaction($db, fn () => setInventoryRoomActive($db, $roomId, $active === '1'),
                    fn () => auditAppendEvent($db, (int) $user['id'], 'inventory_room_status_changed',
                        ['active' => $active === '1'], null, 'inventory_room', (string) $roomId));
            }
            redirectTo('/?raeume=1');
        }
        if (in_array($action, ['save_inventory_setting', 'delete_inventory_setting'], true)) {
            if (!$canManageInventorySettings) {
                http_response_code(403);
                exit('Diese Aktion ist nicht erlaubt.');
            }
            $kind = field($_POST, 'kind', 20);
            if (in_array($kind, additionalSettingKinds(), true) && !inventoryAdditionalSettingsAvailable($db)) {
                http_response_code(503);
                exit('Status-, Zustands- und Standorteinstellungen sind noch nicht eingerichtet. Bitte die Migrationshinweise beachten.');
            }
            $setting = settingId($_POST['setting_id'] ?? null, $action === 'delete_inventory_setting');
            $settingName = is_string($_POST['name'] ?? null) ? $_POST['name'] : '';
            if ($action === 'save_inventory_setting') {
                auditTransaction($db, fn () => saveInventorySetting($db, $kind, $_POST, $setting),
                    fn () => auditAppendEvent($db, (int) $user['id'],
                        $setting === null ? 'inventory_setting_created' : 'inventory_setting_updated',
                        ['kind' => $kind], null, 'inventory_setting', $setting === null ? $settingName : (string) $setting));
            } else {
                if (($_POST['confirm_delete'] ?? null) !== '1') {
                    throw new InvalidArgumentException('Bitte das Löschen bestätigen.');
                }
                auditTransaction($db, fn () => deleteInventorySetting($db, $kind, $setting),
                    fn () => auditAppendEvent($db, (int) $user['id'], 'inventory_setting_deleted',
                        ['kind' => $kind], null, 'inventory_setting', (string) $setting));
            }
            redirectTo('/?stammdaten=' . rawurlencode($kind));
        }
        $idValue = $_POST['id'] ?? '';
        $id = $idValue === '' ? null : filter_var($idValue, FILTER_VALIDATE_INT, ['options' => ['min_range' => 1]]);
        if ($id === false) {
            throw new InvalidArgumentException('Ungültige Geräte-ID.');
        }
        if ($action === 'set_device_deletion_mark') {
            if ($id === null || !in_array($_POST['previous_mark'] ?? null, ['0', '1'], true)
                || (isset($_POST['deletion_mark']) && $_POST['deletion_mark'] !== '1')) {
                throw new InvalidArgumentException('Ungültige Löschvormerkung.');
            }
            setDeviceDeletionMark($db, (int) $user['id'], (int) $id, $_POST['previous_mark'] === '1',
                isset($_POST['deletion_mark']));
            redirectTo('/?id=' . $id);
        }
        if ($action === 'save_device') {
            $isNew = $id === null;
            if ($isNew && $plannedDeviceColumnsAvailable && $plannedDeviceSettingsAvailable) {
                if (!$plannedDeviceFieldsAvailable) {
                    throw new RuntimeException('Die Raumverwaltung ist für die geplante Geräteanlage nicht verfügbar.');
                }
                $created = createConfiguredDeviceWithPlannedNumber($db, $_POST, (int) $user['id']);
                redirectTo('/?geraete=1');
            }
            if (!$isNew && $plannedDeviceFieldsAvailable) {
                $updated = updateConfiguredDeviceWithPlannedNumber($db, $_POST, (int) $id, (int) $user['id']);
                if ($updated['notice'] !== null) {
                    $_SESSION['inventory_notice'] = $updated['notice'];
                }
                redirectTo('/?id=' . $id);
            }
            $mode = $_POST['number_mode'] ?? 'manual';
            auditTransaction($db, function () use ($db, $id, $mode, $inventoryHistoryAvailable): array {
                inventoryNumberingLock($db);
                $existingDevice = null;
                if ($id !== null) {
                    $check = $db->prepare('SELECT * FROM devices WHERE id = ? FOR UPDATE');
                    $check->execute([$id]);
                    $existingDevice = $check->fetch();
                    if ($existingDevice === false) {
                        throw new InvalidArgumentException('Das Gerät existiert nicht.');
                    }
                }
                $deviceInput = configuredDeviceInput($db, $_POST, $existingDevice);
                if ($id !== null) {
                    saveDevice($db, $deviceInput, $id);
                    if ($inventoryHistoryAvailable) {
                        inventoryHistorySynchronize($db, $id, $existingDevice['inventory_number']);
                    }
                    $savedId = $id;
                } else {
                    if ($mode === 'automatic') {
                        $deviceInput['Inventarnummer'] = saveDeviceWithGeneratedNumber($db, $deviceInput, $inventoryHistoryAvailable);
                    } elseif ($mode === 'manual') {
                        saveDevice($db, $deviceInput, null);
                    } else {
                        throw new InvalidArgumentException('Ungültige Art der Inventarnummernvergabe.');
                    }
                    $savedId = (int) $db->lastInsertId();
                    if ($inventoryHistoryAvailable) {
                        inventoryHistoryRegister($db, $savedId);
                    }
                }
                return ['id' => $savedId, 'fields' => array_keys(deviceValues($deviceInput))];
            }, function (array $saved) use ($db, $user, $isNew): void {
                auditAppendEvent($db, (int) $user['id'], $isNew ? 'device_created' : 'device_updated',
                    ['changed_fields' => $saved['fields']], null, 'device', (string) $saved['id']);
            });
            redirectTo('/?geraete=1');
        }
        http_response_code(403);
        exit('Diese Aktion ist nicht erlaubt.');
    } catch (LicenseConcurrentCapacityException $exception) {
        $licenseConcurrentWarning = $exception;
        $error = 'Die gekaufte Platzzahl würde überschritten. Bitte die Belegung unten prüfen und bestätigen.';
        http_response_code(409);
    } catch (LicenseDeviceCapacityException|LicenseUserCapacityException $exception) {
        $licenseAssignmentWarning = $exception;
        $error = 'Die gekaufte Platzzahl würde überschritten. Bitte die Zuordnung unten prüfen und bestätigen.';
        http_response_code(409);
    } catch (LicenseKeyAccessDeniedException) {
        $error = 'Die Klartextanzeige erfordert das separate Schlüsselrecht und eine abgeschlossene 2FA.';
        http_response_code(403);
    } catch (InvalidArgumentException $exception) {
        $error = $exception->getMessage();
        http_response_code(400);
    } catch (PDOException $exception) {
        $licenseAction = in_array($action, ['save_license_expiry_reminder', 'clear_license_expiry_reminder'], true)
            || str_starts_with($action, 'save_license_') || str_starts_with($action, 'append_license_')
            || str_starts_with($action, 'archive_license_') || str_ends_with($action, '_license_key')
            || str_ends_with($action, '_license_device') || str_ends_with($action, '_license_user')
            || str_ends_with($action, '_license_import') || str_ends_with($action, '_license_reminder');
        error_log(($licenseAction ? 'Lizenzverwaltung: ' : '')
            . $exception->getMessage());
        if ($exception->getCode() === '23000') {
            $error = match (true) {
                $action === 'save_inventory_room' => 'Raumname oder Raumkürzel ist bereits vergeben.',
                in_array($action, ['save_inventory_setting', 'delete_inventory_setting'], true)
                    => 'Die Inventareinstellung ist bereits vorhanden oder wird noch verwendet.',
                $action === 'confirm_license_import'
                    => 'Der Lizenzimport verletzt eine Datenbankregel; es wurde nichts übernommen.',
                in_array($action, ['save_license_expiry_reminder', 'clear_license_expiry_reminder'], true)
                    => 'Der Ablaufhinweis verletzt eine Datenbankregel.',
                $action === 'save_license_product' => 'Dieses Softwareprodukt mit diesem Herausgeber ist bereits vorhanden.',
                in_array($action, ['save_license_pool', 'append_license_period', 'archive_license_pool'], true)
                    => 'Der Lizenzbestand oder die Laufzeit ist bereits vorhanden oder verletzt eine Datenbankregel.',
                $action === 'create_user'
                    => 'Das Benutzerkonto konnte nicht angelegt werden; der Benutzername ist möglicherweise bereits vergeben.',
                default => 'Speichern nicht möglich. Bitte insbesondere die Inventarnummer prüfen.',
            };
        } else {
            $error = 'Datenbankfehler. Bitte das Serverprotokoll prüfen.';
        }
        http_response_code(400);
    } catch (RuntimeException $exception) {
        if ($action === 'set_device_deletion_mark') {
            error_log('Löschvormerkung: ' . $exception->getMessage());
            http_response_code(500);
            exit('Die Löschvormerkung konnte nicht gespeichert werden. Bitte das Serverprotokoll prüfen.');
        }
        $licenseAction = in_array($action, ['save_license_expiry_reminder', 'clear_license_expiry_reminder'], true)
            || str_starts_with($action, 'save_license_')
            || str_starts_with($action, 'append_license_')
            || str_starts_with($action, 'archive_license_')
            || str_ends_with($action, '_license_key')
            || str_ends_with($action, '_license_device') || str_ends_with($action, '_license_user')
            || str_ends_with($action, '_license_import') || str_ends_with($action, '_license_reminder');
        $licenseKeyAction = str_ends_with($action, '_license_key');
        error_log(($licenseAction ? 'Lizenzverwaltung: ' : '2FA- oder Kontofehler: ')
            . $exception->getMessage());
        $error = $licenseKeyAction
            ? 'Lizenzschlüsselaktion nicht möglich. Bitte Schlüsselkonfiguration, Berechtigung und Serverprotokoll prüfen.'
            : ($licenseAction
            ? 'Lizenzaktion nicht möglich. Bitte Berechtigung, Datenbankmigration und Serverprotokoll prüfen.'
            : 'Aktion nicht möglich. Bitte Schlüsseldatei, Kontostatus und Serverprotokoll prüfen.');
        http_response_code(500);
    }
}

$enrollmentSecret = null;
if (($pending !== null && $pending['totp_secret'] === null) || ($user !== null && isset($_SESSION['enroll_secret']))) {
    try {
        $key = loadTotpKeyFile(dirname(__DIR__) . '/storage/totp.key');
        $accountId = (int) ($pending ?? $user)['id'];
        $_SESSION['enroll_secret'] ??= totpEncryptSecret(totpGenerateSecret(), $key, $accountId);
        $enrollmentSecret = totpDecryptSecret($_SESSION['enroll_secret'], $key, $accountId);
    } catch (RuntimeException $exception) {
        error_log('2FA-Einrichtung fehlgeschlagen: ' . $exception->getMessage());
        http_response_code(503);
        exit('2FA-Einrichtung nicht verfügbar. Bitte Schlüsseldatei und Serverprotokoll prüfen.');
    }
}
$recoveryCodes = $user !== null && isset($_SESSION['recovery_codes']) ? $_SESSION['recovery_codes'] : [];
unset($_SESSION['recovery_codes']);
$inventoryNotice = isset($_SESSION['inventory_notice']) && is_string($_SESSION['inventory_notice'])
    ? $_SESSION['inventory_notice'] : null;
unset($_SESSION['inventory_notice']);

$id = null;
if (array_key_exists('id', $_GET)) {
    $id = filter_var($_GET['id'], FILTER_VALIDATE_INT, ['options' => ['min_range' => 1]]);
    if ($id === false) {
        http_response_code(400);
        exit('Ungültige Geräte-ID.');
    }
}
$inventoryReadRequested = isset($_GET['geraete']) || $id !== null || isset($_GET['etiketten']);
$inventoryEditRequested = isset($_GET['neu']);
$licenseReadRequested = isset($_GET['lizenzen']);
if ($user !== null && ($inventoryReadRequested || $inventoryEditRequested)) {
    if (!$inventoryAccessPermissionsAvailable) {
        http_response_code(503);
        exit('Inventarberechtigungen sind noch nicht eingerichtet. Bitte zuerst die Migration ausführen.');
    }
    if (($inventoryReadRequested && !$canReadInventory)
        || ($inventoryEditRequested && !$canEditInventory)) {
        http_response_code(403);
        exit('Für diese Seite ist eine Inventarberechtigung erforderlich.');
    }
}
if ($user !== null && $licenseReadRequested) {
    if (!$inventoryAccessPermissionsAvailable) {
        http_response_code(503);
        exit('Inventarberechtigungen sind noch nicht eingerichtet. Bitte zuerst die Migration ausführen.');
    }
    if (!$canReadInventory) {
        http_response_code(403);
        exit('Für die Lizenzübersicht ist das Inventar-Leserecht erforderlich.');
    }
}
$device = null;
if ($user !== null && $id) {
    $areaExpression = $plannedDeviceFieldsAvailable ? 'COALESCE(area.name, room.name)' : 'area.name';
    $locationExpression = $plannedDeviceFieldsAvailable ? 'COALESCE(actual_location.name, d.location)' : 'd.location';
    $conditionExpression = $plannedDeviceFieldsAvailable
        ? 'COALESCE(device_condition.name, d.device_condition)' : 'd.device_condition';
    $statusExpression = $plannedDeviceFieldsAvailable ? 'status.name' : "''";
    $deviceSelect = "SELECT d.*, {$areaExpression} AS display_area, device_type.name AS type_name,
                            device_group.name AS group_name, category.name AS category_name,
                            {$statusExpression} AS status_name, {$locationExpression} AS display_location,
                            {$conditionExpression} AS display_condition";
    $deviceJoins = " FROM devices d
                     LEFT JOIN inventory_settings area ON area.id = d.inventory_area_id AND area.kind = 'area'
                     LEFT JOIN inventory_settings device_group ON device_group.id = d.inventory_group_id AND device_group.kind = 'group'
                     LEFT JOIN inventory_settings category ON category.id = d.inventory_category_id AND category.kind = 'category'
                     LEFT JOIN inventory_settings device_type ON device_type.id = category.type_id AND device_type.kind = 'type'";
    if ($plannedDeviceFieldsAvailable) {
        $deviceJoins .= " LEFT JOIN inventory_rooms room ON room.id = d.inventory_room_id
                          LEFT JOIN inventory_settings status ON status.id = d.inventory_status_id AND status.kind = 'status'
                          LEFT JOIN inventory_settings device_condition ON device_condition.id = d.inventory_condition_id AND device_condition.kind = 'condition'
                          LEFT JOIN inventory_settings actual_location ON actual_location.id = d.inventory_location_id AND actual_location.kind = 'location'";
    }
    $query = $db->prepare($deviceSelect . $deviceJoins . ' WHERE d.id = ?');
    $query->execute([$id]);
    $device = $query->fetch();
    if (!$device) {
        http_response_code(404);
        exit('Gerät nicht gefunden.');
    }
}
$devices = [];
$deletedInventoryNumbers = [];
$inventorySearch = '';
$inventoryFilters = ['area_room' => '', 'type_id' => null, 'batch' => '', 'location' => '', 'status_id' => null,
    'deletion_mark' => ''];
$inventoryFilterOptions = ['areas' => [], 'rooms' => [], 'types' => [], 'locations' => [], 'statuses' => []];
$inventoryHasFilters = false;
$accounts = [];
$profiles = [];
$adminCountWithTwoFactor = 0;
$auditRows = [];
$workplaces = [];
$settingKind = $_GET['stammdaten'] ?? null;
if ($settingKind !== null && (!is_string($settingKind) || !isset(settingKinds()[$settingKind]))) {
    http_response_code(400);
    exit('Ungültige Inventareinstellung.');
}
if ($user !== null && (isset($_GET['inventareinstellungen']) || isset($_GET['raeume']) || $settingKind !== null) && !$canManageInventorySettings) {
    http_response_code(403);
    exit('Diese Seite ist nicht erlaubt.');
}
$rooms = [];
$roomToEdit = null;
$roomSearch = '';
$roomsAvailable = false;
if ($user !== null && $canManageInventorySettings && isset($_GET['raeume'])) {
    try {
        $roomsAvailable = inventoryRoomsAvailable($db);
        $roomSearch = field($_GET, 'raumsuche', 100, false);
        if ($roomsAvailable) {
            $rooms = inventoryRooms($db, $roomSearch);
            if (isset($_GET['edit'])) {
                $roomId = settingId($_GET['edit'], true);
                $query = $db->prepare('SELECT * FROM inventory_rooms WHERE id = ?');
                $query->execute([$roomId]);
                $roomToEdit = $query->fetch();
                if ($roomToEdit === false) {
                    http_response_code(404);
                    exit('Raum nicht gefunden.');
                }
            }
        }
    } catch (InvalidArgumentException $exception) {
        http_response_code(400);
        exit('Ungültige Raumabfrage.');
    } catch (PDOException|RuntimeException $exception) {
        error_log('Raumverwaltung: ' . $exception->getMessage());
        http_response_code(503);
        exit('Die Raumverwaltung ist nicht verfügbar. Bitte das Serverprotokoll prüfen.');
    }
}
$settingLists = [];
$activeRooms = [];
$settingToEdit = null;
$additionalSettingsAvailable = true;
if ($user !== null && $plannedDeviceFieldsAvailable) {
    try {
        $activeRooms = array_values(array_filter(
            inventoryRooms($db, ''),
            static fn (array $room): bool => (bool) $room['active']
        ));
        if ($device !== null && $device['inventory_room_id'] !== null) {
            $currentRoom = $db->prepare('SELECT * FROM inventory_rooms WHERE id = ?');
            $currentRoom->execute([(int) $device['inventory_room_id']]);
            $currentRoom = $currentRoom->fetch(PDO::FETCH_ASSOC);
            if ($currentRoom !== false && !(bool) $currentRoom['active']) {
                $activeRooms[] = $currentRoom;
            }
        }
    } catch (PDOException|RuntimeException $exception) {
        error_log('Geplante Geräteanlage: ' . $exception->getMessage());
        http_response_code(503);
        exit('Die geplante Geräteanlage ist nicht verfügbar. Bitte Migration und Serverprotokoll prüfen.');
    }
}
if ($user !== null && isset($_GET['neu']) && $plannedDeviceColumnsAvailable
    && $plannedDeviceSettingsAvailable && !$plannedDeviceFieldsAvailable) {
    http_response_code(503);
    exit('Die geplante Geräteanlage benötigt eine vollständige Raumverwaltung. Bitte Migration und Serverprotokoll prüfen.');
}
if ($user !== null && $settingKind !== null && in_array($settingKind, additionalSettingKinds(), true)) {
    try {
        $additionalSettingsAvailable = inventoryAdditionalSettingsAvailable($db);
    } catch (PDOException|RuntimeException $exception) {
        error_log('Inventareinstellungen: ' . $exception->getMessage());
        http_response_code(503);
        exit('Die erweiterten Inventareinstellungen sind nicht verfügbar. Bitte das Serverprotokoll prüfen.');
    }
}
if ($user !== null && ($device || isset($_GET['neu']) || ($settingKind !== null && $canManageInventorySettings))) {
    $kindsToLoad = ['area', 'type', 'group', 'category'];
    if ($plannedDeviceFieldsAvailable) {
        array_push($kindsToLoad, 'status', 'condition', 'location');
    }
    if ($settingKind !== null && in_array($settingKind, additionalSettingKinds(), true) && $additionalSettingsAvailable) {
        $kindsToLoad[] = $settingKind;
    }
    foreach ($kindsToLoad as $kind) {
        $settingLists[$kind] = inventorySettings($db, $kind);
    }
}
if ($user !== null && $settingKind !== null && $additionalSettingsAvailable && isset($_GET['edit'])) {
    try {
        $settingToEdit = inventorySetting($db, $settingKind, settingId($_GET['edit'], true));
    } catch (InvalidArgumentException $exception) {
        http_response_code(404);
        exit('Inventareinstellung nicht gefunden.');
    }
}
$showInventory = isset($_GET['geraete']) && $id === null
    && !isset($_GET['neu']) && !isset($_GET['profil']) && !isset($_GET['konten']) && !isset($_GET['protokoll'])
    && !isset($_GET['inventareinstellungen']) && !isset($_GET['raeume']) && !isset($_GET['etiketten'])
    && !isset($_GET['lizenzen']) && $settingKind === null;
$showLicenses = $licenseReadRequested && $id === null && !isset($_GET['neu'])
    && !isset($_GET['profil']) && !isset($_GET['konten']) && !isset($_GET['protokoll'])
    && !isset($_GET['inventareinstellungen']) && !isset($_GET['raeume']) && !isset($_GET['etiketten'])
    && !isset($_GET['tickets']) && !isset($_GET['dokumentation']) && $settingKind === null;
$showTickets = isset($_GET['tickets']) && $id === null && !isset($_GET['neu'])
    && !isset($_GET['geraete']) && !isset($_GET['profil']) && !isset($_GET['konten']) && !isset($_GET['protokoll'])
    && !isset($_GET['inventareinstellungen']) && !isset($_GET['raeume']) && !isset($_GET['etiketten'])
    && !isset($_GET['lizenzen']) && !isset($_GET['dokumentation']) && $settingKind === null;
$showDocumentation = isset($_GET['dokumentation']) && $id === null && !isset($_GET['neu'])
    && !isset($_GET['geraete']) && !isset($_GET['profil']) && !isset($_GET['konten']) && !isset($_GET['protokoll'])
    && !isset($_GET['inventareinstellungen']) && !isset($_GET['raeume']) && !isset($_GET['etiketten'])
    && !isset($_GET['lizenzen']) && !isset($_GET['tickets']) && $settingKind === null;
if (isset($_GET['tickets'])) {
    if ($user === null) {
        http_response_code(403);
        exit('Anmeldung erforderlich.');
    }
    if (!$ticketPermissionAvailable || !$ticketModuleAvailable) {
        http_response_code(503);
        exit('Das Ticketmodul ist noch nicht eingerichtet. Bitte zuerst die vorgesehene Migration ausführen.');
    }
    if (!$canManageTickets) {
        http_response_code(403);
        exit('Für interne Tickets ist das separate Ticketbearbeitungsrecht erforderlich.');
    }
    if (!$showTickets) {
        http_response_code(400);
        exit('Ungültige Ticketansicht.');
    }
}
if (isset($_GET['dokumentation'])) {
    if ($user === null) {
        http_response_code(403);
        exit('Anmeldung erforderlich.');
    }
    if (!$documentationModuleAvailable) {
        http_response_code(503);
        exit('Das Dokumentationsmodul ist noch nicht eingerichtet. Bitte zuerst die vorgesehene Migration ausführen.');
    }
    if (!$showDocumentation) {
        http_response_code(400);
        exit('Ungültige Dokumentationsansicht.');
    }
    if (!$canReadDocumentation) {
        http_response_code(403);
        exit('Für die IT-Dokumentation ist eine IT-Gruppenmitgliedschaft erforderlich.');
    }
    if (isset($_GET['druck'])) {
        if ($_GET['druck'] !== '1' || !isset($_GET['dokument']) || isset($_GET['bearbeiten'])) {
            http_response_code(400);
            exit('Ungültige Druckansicht.');
        }
        if (!$twoFactorComplete) {
            http_response_code(403);
            exit('Für die Druck- und PDF-Ausgabe ist eine abgeschlossene 2FA erforderlich.');
        }
    }
}
if (isset($_GET['inventarexport'])) {
    if ($user === null) {
        http_response_code(403);
        exit('Anmeldung erforderlich.');
    }
    if (!$showInventory || isset($_GET['tickets']) || isset($_GET['dokumentation'])
        || $_GET['inventarexport'] !== '1') {
        http_response_code(400);
        exit('Ungültiger Inventarexport.');
    }
    if (!$canReadInventory || !$twoFactorComplete) {
        http_response_code(403);
        exit('Für den Inventarexport sind Inventar-Leserecht und eine abgeschlossene 2FA erforderlich.');
    }
}
if (isset($_GET['lizenzexport'])) {
    if ($user === null) {
        http_response_code(403);
        exit('Anmeldung erforderlich.');
    }
    if (!$showLicenses) {
        http_response_code(400);
        exit('Ungültiger Lizenzexport.');
    }
    if (!$licenseCatalogAvailable) {
        http_response_code(503);
        exit('Der Lizenzkatalog ist noch nicht eingerichtet.');
    }
    if (!$twoFactorComplete) {
        http_response_code(403);
        exit('Für den Lizenzexport ist eine abgeschlossene 2FA erforderlich.');
    }
}
$showDashboard = $id === null && !isset($_GET['geraete']) && !isset($_GET['neu'])
    && !isset($_GET['profil']) && !isset($_GET['konten']) && !isset($_GET['protokoll'])
    && !isset($_GET['inventareinstellungen']) && !isset($_GET['raeume']) && !isset($_GET['etiketten'])
    && !isset($_GET['lizenzen']) && !isset($_GET['tickets']) && !isset($_GET['dokumentation'])
    && $settingKind === null;
$labelRows = [];
$labelsAvailable = false;
$licenseSearch = '';
$licenseModelFilter = '';
$licenseStatusFilter = '';
$licenseOccupancyFilter = '';
$licenseExpiresFrom = null;
$licenseExpiresTo = null;
$licenseExpiresWithin = '';
$licenseProductRows = [];
$licensePoolRows = [];
$licensePeriodsByPool = [];
$licenseKeyRecordsByPool = [];
$licenseAssignmentsByPool = [];
$licenseUserAssignmentsByPool = [];
$licenseConcurrentUsageByPool = [];
$licenseAssignmentDevices = [];
$deviceLicenseRows = [];
$deviceTicketCount = null;
$licenseImportPreview = null;
$licenseImportNonce = '';
$licenseExpiryReminderSettingsByPool = [];
$licenseExpiryRecipientRows = [];
$licenseExpiryAlertRows = [];
$licenseKeySearchPoolIds = null;
$ticketRows = [];
$ticketDeviceRows = [];
$ticketAssigneeRows = [];
$ticketCategoryRows = [];
$ticketMessagesByTicket = [];
$ticketTotal = 0;
$ticketPageCount = 1;
$ticketFilterValues = [];
$ticketEditId = null;
$ticketDetails = null;
$documentationRows = [];
$documentationFilters = ['search' => '', 'document_type' => '', 'review' => '', 'status' => 'active'];
$documentationFilterError = null;
$documentationResponsibleRows = [];
$documentationReviewReminderRows = [];
$documentationDocument = null;
$documentationSelectedVersion = null;
$documentationVersions = [];
$documentationEditMode = false;
$documentationDeviceLinksAvailable = false;
$documentationDeviceLinks = [];
$documentationDeviceOptions = [];
$documentationLicensePoolLinksAvailable = false;
$documentationLicensePoolLinks = [];
$documentationLicensePoolOptions = [];
$documentationSoftwareProductLinksAvailable = false;
$documentationSoftwareProductLinks = [];
$documentationSoftwareProductOptions = [];
$productDocumentationLinksAvailable = false;
$productDocumentationByProduct = [];
$licenseDocumentationLinksAvailable = false;
$licenseDocumentationByPool = [];
$deviceDocumentationLinksAvailable = false;
$deviceDocumentationRows = [];
$documentationTicketLinksAvailable = false;
$documentationTicketLinks = [];
$documentationTicketOptions = [];
$ticketDocumentationLinksAvailable = false;
$ticketDocumentationRows = [];
$documentationRelationsAvailable = false;
$documentationRelatedRows = [];
$documentationRelatedOptions = [];
if ($showLicenses && $user !== null && array_key_exists('license_key_search_result', $_SESSION)) {
    $searchResult = $_SESSION['license_key_search_result'];
    unset($_SESSION['license_key_search_result']);
    if (is_array($searchResult)
        && ($searchResult['actor_id'] ?? null) === (int) $user['id']
        && is_int($searchResult['created_at'] ?? null)
        && $searchResult['created_at'] <= time()
        && time() - $searchResult['created_at'] <= 300
        && is_array($searchResult['pool_ids'] ?? null)
        && array_reduce($searchResult['pool_ids'], static fn (bool $valid, mixed $poolId): bool =>
            $valid && is_int($poolId) && $poolId > 0, true)) {
        $licenseKeySearchPoolIds = array_values(array_unique($searchResult['pool_ids']));
    }
}
if ($user !== null) {
    if ($showDashboard && $documentationModuleAvailable) {
        try {
            $documentationReviewReminderRows = documentationReviewReminders(
                $db, (int) $user['id'], $twoFactorComplete
            );
            foreach ($documentationReviewReminderRows as $reminder) {
                if ($reminder['is_restricted']) {
                    auditAppendEvent(
                        $db, (int) $user['id'], 'documentation_read',
                        ['source' => 'dashboard_review_reminder'],
                        (int) $reminder['id'], 'document', (string) $reminder['id']
                    );
                }
            }
        } catch (PDOException|RuntimeException $exception) {
            error_log('Dokumentationsprüfungen konnten nicht geladen werden: ' . $exception->getMessage());
            http_response_code(503);
            exit('Dokumentationsprüfungen sind nicht verfügbar. Bitte Migration und Serverprotokoll prüfen.');
        }
    }
    if ($showDocumentation) {
        try {
            try {
                $documentationFilters = documentationFilterValues($_GET);
            } catch (InvalidArgumentException $exception) {
                $documentationFilterError = $exception->getMessage();
                http_response_code(400);
            }
            if ($documentationFilterError === null) {
                $documentationRows = documentationRows(
                    $db,
                    (int) $user['id'],
                    $twoFactorComplete,
                    $documentationFilters
                );
            }
            if ($canManageDocumentation) {
                $documentationResponsibleRows = documentationResponsibleRows($db);
            }
            if (isset($_GET['dokument'], $_GET['bearbeiten'])) {
                throw new InvalidArgumentException('Ungültige Dokumentauswahl.');
            }
            $selectedDocumentId = null;
            if (isset($_GET['dokument'])) {
                $selectedDocumentId = settingId($_GET['dokument'], true);
            } elseif (isset($_GET['bearbeiten'])) {
                if (!$canManageDocumentation) {
                    http_response_code(403);
                    exit('Für die Bearbeitung ist das Dokumentationsrecht erforderlich.');
                }
                $selectedDocumentId = settingId($_GET['bearbeiten'], true);
                $documentationEditMode = true;
            }
            if ($selectedDocumentId !== null) {
                $documentationDocument = documentationGet(
                    $db, $selectedDocumentId, (int) $user['id'], $twoFactorComplete
                );
                if ($documentationEditMode && $documentationDocument['archived_at'] !== null) {
                    throw new InvalidArgumentException('Archivierte Dokumente können erst nach Wiederherstellung bearbeitet werden.');
                }
                if ($documentationDocument['is_restricted']) {
                    auditAppendEvent(
                        $db, (int) $user['id'], 'documentation_read',
                        ['source' => 'document_detail'],
                        $selectedDocumentId, 'document', (string) $selectedDocumentId
                    );
                }
                $documentationVersions = documentationVersions(
                    $db, $selectedDocumentId, (int) $user['id'], $twoFactorComplete
                );
                if (isset($_GET['version'])) {
                    if ($documentationEditMode) {
                        throw new InvalidArgumentException('Ungültige Dokumentfassung.');
                    }
                    $documentationSelectedVersion = documentationGetVersion(
                        $db,
                        $selectedDocumentId,
                        settingId($_GET['version'], true),
                        (int) $user['id'],
                        $twoFactorComplete
                    );
                    if ($documentationSelectedVersion['is_restricted']) {
                        auditAppendEvent(
                            $db, (int) $user['id'], 'documentation_version_read',
                            ['version' => $documentationSelectedVersion['version_number']],
                            $selectedDocumentId, 'document', (string) $selectedDocumentId
                        );
                    }
                }
                if (isset($_GET['druck'])) {
                    if ($documentationSelectedVersion === null) {
                        $documentationSelectedVersion = documentationGetVersion(
                            $db,
                            $selectedDocumentId,
                            (int) $documentationDocument['current_version'],
                            (int) $user['id'],
                            $twoFactorComplete
                        );
                        if ($documentationSelectedVersion['is_restricted']) {
                            auditAppendEvent(
                                $db, (int) $user['id'], 'documentation_version_read',
                                ['version' => $documentationSelectedVersion['version_number']],
                                $selectedDocumentId, 'document', (string) $selectedDocumentId
                            );
                        }
                    }
                    auditAppendEvent(
                        $db, (int) $user['id'], 'documentation_print_viewed',
                        ['version' => $documentationSelectedVersion['version_number']],
                        $selectedDocumentId, 'document', (string) $selectedDocumentId
                    );
                    require dirname(__DIR__) . '/src/documentation-print.php';
                    exit;
                }
                if (!$documentationEditMode && $canReadInventory) {
                    $documentationDeviceLinksAvailable = documentationDeviceLinksAvailable($db);
                    if ($documentationDeviceLinksAvailable) {
                        $documentationDeviceLinks = documentationDeviceLinks(
                            $db, $selectedDocumentId, (int) $user['id'], $twoFactorComplete
                        );
                        if ($canManageDocumentation && $documentationDocument['archived_at'] === null) {
                            $documentationDeviceOptions = documentationDeviceOptions($db, (int) $user['id']);
                        }
                    }
                    if ($licenseCatalogAvailable) {
                        $documentationLicensePoolLinksAvailable = documentationLicensePoolLinksAvailable($db);
                        if ($documentationLicensePoolLinksAvailable) {
                            $documentationLicensePoolLinks = documentationLicensePoolLinks(
                                $db, $selectedDocumentId, (int) $user['id'], $twoFactorComplete
                            );
                            if ($canManageDocumentation && $documentationDocument['archived_at'] === null) {
                                $documentationLicensePoolOptions = documentationLicensePoolOptions($db, (int) $user['id']);
                            }
                        }
                        $documentationSoftwareProductLinksAvailable = documentationSoftwareProductLinksAvailable($db);
                        if ($documentationSoftwareProductLinksAvailable) {
                            $documentationSoftwareProductLinks = documentationSoftwareProductLinks(
                                $db, $selectedDocumentId, (int) $user['id'], $twoFactorComplete
                            );
                            if ($canManageDocumentation && $documentationDocument['archived_at'] === null) {
                                $documentationSoftwareProductOptions = documentationSoftwareProductOptions($db, (int) $user['id']);
                            }
                        }
                    }
                }
                if (!$documentationEditMode && $canManageTickets) {
                    $documentationTicketLinksAvailable = documentationTicketLinksAvailable($db);
                    if ($documentationTicketLinksAvailable) {
                        $documentationTicketLinks = documentationTicketLinks(
                            $db, $selectedDocumentId, (int) $user['id'], $twoFactorComplete
                        );
                        if ($canManageDocumentation && $documentationDocument['archived_at'] === null) {
                            $documentationTicketOptions = documentationTicketOptions($db, (int) $user['id']);
                        }
                    }
                }
                if (!$documentationEditMode) {
                    $documentationRelationsAvailable = documentationRelationsAvailable($db);
                    if ($documentationRelationsAvailable) {
                        $documentationRelatedRows = documentationRelatedDocuments(
                            $db, $selectedDocumentId, (int) $user['id'], $twoFactorComplete
                        );
                        if ($canManageDocumentation && $documentationDocument['archived_at'] === null) {
                            $relatedIds = array_map('intval', array_column($documentationRelatedRows, 'id'));
                            $documentationRelatedOptions = array_filter(
                                documentationRows($db, (int) $user['id'], $twoFactorComplete, ['status' => 'active']),
                                static fn (array $item): bool => (int) $item['id'] !== $selectedDocumentId
                                    && !in_array((int) $item['id'], $relatedIds, true)
                            );
                        }
                        foreach (array_merge($documentationRelatedRows, $documentationRelatedOptions) as $relatedDocument) {
                            if ($relatedDocument['is_restricted']) {
                                auditAppendEvent(
                                    $db, (int) $user['id'], 'documentation_read',
                                    ['source' => 'document_related'],
                                    (int) $relatedDocument['id'], 'document', (string) $relatedDocument['id']
                                );
                            }
                        }
                    }
                }
            } elseif (isset($_GET['version'])) {
                throw new InvalidArgumentException('Ungültige Dokumentfassung.');
            } else {
                foreach ($documentationRows as $listedDocument) {
                    if ($listedDocument['is_restricted']) {
                        auditAppendEvent(
                            $db, (int) $user['id'], 'documentation_read',
                            ['source' => 'document_list'],
                            (int) $listedDocument['id'], 'document', (string) $listedDocument['id']
                        );
                    }
                }
            }
        } catch (InvalidArgumentException $exception) {
            http_response_code(404);
            exit('Dokument nicht gefunden.');
        } catch (PDOException|RuntimeException $exception) {
            error_log('IT-Dokumentation konnte nicht geladen werden: ' . $exception->getMessage());
            http_response_code(503);
            exit('Die IT-Dokumentation ist nicht verfügbar. Bitte Migration und Serverprotokoll prüfen.');
        }
    }
    if ($showTickets) {
        try {
            $ticketDeviceRows = ticketItems($db);
            $ticketAssigneeRows = ticketAssignees($db);
            $ticketCategoryRows = ticketCategories($db, true);
            $ticketFilterValues = ticketFilterValues(
                $_GET,
                array_keys($ticketCategoryRows),
                array_column($ticketAssigneeRows, 'id')
            );
            $ticketTotal = ticketCount($db, $ticketFilterValues);
            $ticketPageCount = max(1, (int) ceil($ticketTotal / TICKET_PAGE_SIZE));
            $ticketFilterValues['page'] = min($ticketFilterValues['page'], $ticketPageCount);
            $ticketRows = ticketRows($db, $ticketFilterValues);
            if (isset($_GET['ticket_edit'])) {
                $ticketEditId = settingId($_GET['ticket_edit'], true);
                foreach ($ticketRows as $ticketRow) {
                    if ((int) $ticketRow['id'] === $ticketEditId) {
                        $ticketDetails = $ticketRow;
                        break;
                    }
                }
                if ($ticketDetails === null) {
                    http_response_code(404);
                    exit('Das Ticket ist in der aktuellen Übersicht nicht vorhanden.');
                }
                if ($canReadDocumentation) {
                    $ticketDocumentationLinksAvailable = documentationTicketLinksAvailable($db);
                    if ($ticketDocumentationLinksAvailable) {
                        $ticketDocumentationRows = documentationForTicket(
                            $db, $ticketEditId, (int) $user['id'], $twoFactorComplete
                        );
                        foreach ($ticketDocumentationRows as $linkedDocument) {
                            if ($linkedDocument['is_restricted']) {
                                auditAppendEvent(
                                    $db, (int) $user['id'], 'documentation_read',
                                    ['source' => 'ticket_detail'],
                                    (int) $linkedDocument['id'], 'document', (string) $linkedDocument['id']
                                );
                            }
                        }
                    }
                }
            }
            $ticketIds = array_map(static fn (array $ticket): int => (int) $ticket['id'], $ticketRows);
            $ticketMessagesByTicket = ticketMessagesForTickets($db, $ticketIds);
        } catch (InvalidArgumentException $exception) {
            http_response_code(400);
            exit('Ungültiger Suchbegriff oder Ticketfilter.');
        } catch (PDOException|RuntimeException $exception) {
            error_log('Interne Tickets konnten nicht geladen werden: ' . $exception->getMessage());
            http_response_code(503);
            exit('Interne Tickets sind nicht verfügbar. Bitte Migration und Serverprotokoll prüfen.');
        }
    }
    if ($showDashboard && $licenseCatalogAvailable && $licenseExpiryRemindersAvailable) {
        try {
            $licenseExpiryAlertRows = licenseExpiryAlertsForUser($db, (int) $user['id']);
        } catch (PDOException|RuntimeException $exception) {
            error_log('Lizenzablaufhinweise: ' . $exception->getMessage());
            http_response_code(503);
            exit('Lizenzablaufhinweise sind nicht verfügbar. Bitte Migration und Serverprotokoll prüfen.');
        }
    }
    if ($device && $licenseCatalogAvailable && $licenseDeviceAssignmentsAvailable) {
        try {
            $deviceLicenseRows = deviceLicenseAssignments($db, (int) $device['id']);
        } catch (PDOException|RuntimeException $exception) {
            error_log('Geräte-Lizenzzuordnungen: ' . $exception->getMessage());
            http_response_code(503);
            exit('Die Geräte-Lizenzzuordnungen sind nicht verfügbar. Bitte das Serverprotokoll prüfen.');
        }
        if ($device && $inventoryDeletionMarkingAvailable && $canManageTickets) {
            try {
                $deviceTickets = $db->prepare('SELECT COUNT(*) FROM tickets WHERE device_id = ?');
                $deviceTickets->execute([(int) $device['id']]);
                $deviceTicketCount = (int) $deviceTickets->fetchColumn();
            } catch (PDOException $exception) {
                error_log('Geräte-Tickets: ' . $exception->getMessage());
                http_response_code(503);
                exit('Die verknüpften Tickets sind nicht verfügbar. Bitte das Serverprotokoll prüfen.');
            }
        }
    }
    if ($device && $canReadDocumentation) {
        try {
            $deviceDocumentationLinksAvailable = documentationDeviceLinksAvailable($db);
            if ($deviceDocumentationLinksAvailable) {
                $deviceDocumentationRows = documentationForDevice(
                    $db, (int) $device['id'], (int) $user['id'], $twoFactorComplete
                );
                foreach ($deviceDocumentationRows as $linkedDocument) {
                    if ($linkedDocument['is_restricted']) {
                        auditAppendEvent(
                            $db, (int) $user['id'], 'documentation_read',
                            ['source' => 'device_detail'],
                            (int) $linkedDocument['id'], 'document', (string) $linkedDocument['id']
                        );
                    }
                }
            }
        } catch (PDOException|RuntimeException $exception) {
            error_log('Geräte-Dokumentverknüpfungen: ' . $exception->getMessage());
            http_response_code(503);
            exit('Die Geräte-Dokumentverknüpfungen sind nicht verfügbar. Bitte das Serverprotokoll prüfen.');
        }
    }
    if (isset($_GET['etiketten'])) {
        try {
            $labelsAvailable = inventoryPositionExpansionAvailable($db);
            if ($labelsAvailable) {
                $labelRows = inventoryPositionLabels($db);
            }
        } catch (PDOException|RuntimeException $exception) {
            error_log('Etiketten-Wiedervorlage: ' . $exception->getMessage());
            http_response_code(503);
            exit('Die Etiketten-Wiedervorlage ist nicht verfügbar. Bitte das Serverprotokoll prüfen.');
        }
    }
    if (isset($_GET['protokoll'])) {
        if (!$user['can_manage_users'] || ($_SESSION['two_factor_complete'] ?? false) !== true) {
            http_response_code(403);
            exit('Das Sicherheitsprotokoll ist nur Administratoren mit abgeschlossener Zwei-Faktor-Anmeldung zugänglich.');
        }
        try {
            $auditRows = auditEvents($db);
        } catch (RuntimeException|PDOException $exception) {
            error_log('Sicherheitsprotokoll konnte nicht geprüft werden: ' . $exception->getMessage());
            http_response_code(503);
            exit('Das Sicherheitsprotokoll ist nicht verfügbar oder seine Integrität kann nicht bestätigt werden. Bitte Betriebsteam informieren.');
        }
    }
    if ($showLicenses && $licenseCatalogAvailable) {
        try {
            $preview = $_SESSION['license_import_preview'] ?? null;
            if (is_array($preview) && is_int($preview['created'] ?? null) && time() - $preview['created'] > 1800) {
                unset($_SESSION['license_import_preview']);
                $preview = null;
            }
            if ($canManageLicenses && isset($_GET['importvorschau']) && is_array($preview)
                && ($preview['actor'] ?? null) === (int) $user['id']
                && is_int($preview['created'] ?? null) && time() - $preview['created'] <= 1800
                && is_string($preview['nonce'] ?? null) && is_string($preview['products'] ?? null)
                && is_string($preview['pools'] ?? null)) {
                $licenseImportPreview = validateLicenseImport($preview['products'], $preview['pools']);
                $licenseImportNonce = $preview['nonce'];
            }
            $licenseSearch = field($_GET, 'suche', 150, false);
            $licenseModelFilter = field($_GET, 'modell', 20, false);
            $licenseStatusFilter = field($_GET, 'status', 20, false);
            $licenseOccupancyFilter = field($_GET, 'belegung', 20, false);
            $licenseExpiresFrom = dateField($_GET, 'ablauf_ab', false);
            $licenseExpiresTo = dateField($_GET, 'ablauf_bis', false);
            $licenseExpiresWithin = field($_GET, 'ablauf_in_tagen', 4, false);
            if ($licenseExpiresWithin !== '' && !preg_match('/\A(?:0|[1-9][0-9]{0,3})\z/', $licenseExpiresWithin)) {
                throw new InvalidArgumentException('Ungültiger Zeitraum für bald ablaufende Lizenzen.');
            }
            $licenseProductRows = licenseProducts($db);
            $licensePoolRows = filterLicensePools(
                licensePools($db, $licenseSearch), $licenseModelFilter, $licenseStatusFilter,
                null, $licenseExpiresFrom, $licenseExpiresTo,
                $licenseExpiresWithin === '' ? null : (int) $licenseExpiresWithin
            );
            $poolIds = array_map(static fn (array $pool): int => (int) $pool['id'], $licensePoolRows);
            if ($licenseDeviceAssignmentsAvailable) {
                foreach (licenseDeviceAssignments($db, $poolIds) as $assignment) {
                    $licenseAssignmentsByPool[(int) $assignment['license_pool_id']][] = $assignment;
                }
                if ($canManageLicenses) {
                    $licenseAssignmentDevices = $db->query(
                        'SELECT id, inventory_number, designation FROM devices ORDER BY inventory_number, id'
                    )->fetchAll();
                }
            }
            if ($licenseUserAssignmentsAvailable) {
                foreach (licenseUserAssignments($db, $poolIds) as $assignment) {
                    $licenseUserAssignmentsByPool[(int) $assignment['license_pool_id']][] = $assignment;
                }
            }
            if ($licenseConcurrentUsageAvailable) {
                $licenseConcurrentUsageByPool = licenseConcurrentUsage($db);
            }
            $licensePoolRows = filterLicensePoolsByOccupancy(
                $licensePoolRows,
                $licenseOccupancyFilter,
                $licenseDeviceAssignmentsAvailable ? $licenseAssignmentsByPool : null,
                $licenseUserAssignmentsAvailable ? $licenseUserAssignmentsByPool : null,
                $licenseConcurrentUsageAvailable ? $licenseConcurrentUsageByPool : null
            );
            if (isset($_GET['lizenzexport'])) {
                $csv = licenseMetadataCsv($licensePoolRows);
                auditAppendEvent($db, (int) $user['id'], 'license_metadata_exported');
                header('Content-Type: text/csv; charset=UTF-8');
                header('Content-Disposition: attachment; filename="lizenzbestaende.csv"');
                echo $csv;
                exit;
            }
            $poolIds = array_map(static fn (array $pool): int => (int) $pool['id'], $licensePoolRows);
            if ($canReadDocumentation) {
                $licenseDocumentationLinksAvailable = documentationLicensePoolLinksAvailable($db);
                if ($licenseDocumentationLinksAvailable) {
                    foreach (documentationForLicensePools($db, $poolIds, (int) $user['id'], $twoFactorComplete) as $linkedDocument) {
                        $licenseDocumentationByPool[(int) $linkedDocument['license_pool_id']][] = $linkedDocument;
                        if ($linkedDocument['is_restricted']) {
                            auditAppendEvent(
                                $db, (int) $user['id'], 'documentation_read',
                                ['source' => 'license_pool'],
                                (int) $linkedDocument['id'], 'document', (string) $linkedDocument['id']
                            );
                        }
                    }
                    $productDocumentationLinksAvailable = documentationSoftwareProductLinksAvailable($db);
                    if ($productDocumentationLinksAvailable) {
                        $productIds = array_map(static fn (array $product): int => (int) $product['id'], $licenseProductRows);
                        foreach (documentationForSoftwareProducts($db, $productIds, (int) $user['id'], $twoFactorComplete) as $linkedDocument) {
                            $productDocumentationByProduct[(int) $linkedDocument['software_product_id']][] = $linkedDocument;
                            if ($linkedDocument['is_restricted']) {
                                auditAppendEvent(
                                    $db, (int) $user['id'], 'documentation_read',
                                    ['source' => 'software_product'],
                                    (int) $linkedDocument['id'], 'document', (string) $linkedDocument['id']
                                );
                            }
                        }
                    }
                }
            }
            if ($licenseExpiryRemindersAvailable) {
                $licenseExpiryReminderSettingsByPool = licenseExpiryReminderSettings($db, $poolIds);
                if ($canManageLicenses) {
                    $licenseExpiryRecipientRows = licenseExpiryReminderRecipients($db);
                }
            }
            foreach (licensePeriods($db) as $period) {
                $licensePeriodsByPool[(int) $period['license_pool_id']][] = $period;
            }
            if ($licenseKeyStorageAvailable) {
                foreach (licenseKeyRecordsForPools($db, $poolIds) as $keyRecord) {
                    $licenseKeyRecordsByPool[(int) $keyRecord['license_pool_id']][] = $keyRecord;
                }
            }
        } catch (InvalidArgumentException $exception) {
            http_response_code(400);
            exit('Ungültiger Suchbegriff oder Lizenzfilter.');
        } catch (PDOException|RuntimeException $exception) {
            error_log('Lizenzübersicht: ' . $exception->getMessage());
            http_response_code(503);
            exit('Die Lizenzübersicht ist nicht verfügbar. Bitte Migration und Serverprotokoll prüfen.');
        }
    }
    if (isset($_GET['neu']) && $id === null) {
        $workplaces = $db->query(
            "SELECT inventory_number FROM devices
             WHERE inventory_number REGEXP 'PC(0[1-9]|[1-9][0-9])$' ORDER BY inventory_number"
        )->fetchAll(PDO::FETCH_COLUMN);
    }
    if ($showInventory) {
        try {
            $inventorySearch = field($_GET, 'suche', 150, false);
            $inventoryFilters = inventoryFilterValues($_GET);
            $inventoryHasFilters = $inventoryFilters['area_room'] !== '' || $inventoryFilters['type_id'] !== null
                || $inventoryFilters['batch'] !== '' || $inventoryFilters['location'] !== ''
                || $inventoryFilters['status_id'] !== null || $inventoryFilters['deletion_mark'] !== '';
            if (($inventoryFilters['area_room'] !== '' || $inventoryFilters['type_id'] !== null
                || $inventoryFilters['batch'] !== '' || $inventoryFilters['location'] !== ''
                || $inventoryFilters['status_id'] !== null) && !$plannedDeviceFieldsAvailable) {
                throw new InvalidArgumentException('Inventarfilter sind noch nicht eingerichtet.');
            }
            if ($inventoryFilters['deletion_mark'] !== '' && !$inventoryDeletionMarkingAvailable) {
                throw new InvalidArgumentException('Die Löschvormerkung ist noch nicht eingerichtet.');
            }
            if ($plannedDeviceFieldsAvailable) {
                $inventoryFilterOptions['areas'] = inventorySettings($db, 'area');
                $inventoryFilterOptions['rooms'] = inventoryRooms($db, '');
                $inventoryFilterOptions['types'] = inventorySettings($db, 'type');
                $inventoryFilterOptions['statuses'] = inventorySettings($db, 'status');
                $inventoryFilterOptions['locations'] = $db->query(
                    "SELECT DISTINCT COALESCE(actual_location.name, d.location) AS location
                     FROM devices d
                     LEFT JOIN inventory_settings actual_location ON actual_location.id = d.inventory_location_id
                     WHERE COALESCE(actual_location.name, d.location) <> '' ORDER BY location"
                )->fetchAll(PDO::FETCH_COLUMN);
                $areaRoomOptions = [];
                foreach ($inventoryFilterOptions['areas'] as $area) {
                    $areaRoomOptions[] = 'area:' . $area['id'];
                }
                foreach ($inventoryFilterOptions['rooms'] as $room) {
                    $areaRoomOptions[] = 'room:' . $room['id'];
                }
                if (($inventoryFilters['area_room'] !== '' && !in_array($inventoryFilters['area_room'], $areaRoomOptions, true))
                    || ($inventoryFilters['type_id'] !== null && !in_array(
                        $inventoryFilters['type_id'], array_map('intval', array_column($inventoryFilterOptions['types'], 'id')), true
                    ))
                    || ($inventoryFilters['status_id'] !== null && !in_array(
                        $inventoryFilters['status_id'], array_map('intval', array_column($inventoryFilterOptions['statuses'], 'id')), true
                    ))
                    || ($inventoryFilters['location'] !== '' && !in_array(
                        $inventoryFilters['location'], $inventoryFilterOptions['locations'], true
                    ))) {
                    throw new InvalidArgumentException('Ungültiger Inventarfilter.');
                }
            }
        } catch (InvalidArgumentException $exception) {
            http_response_code(400);
            exit('Ungültiger Suchbegriff oder Inventarfilter.');
        } catch (PDOException|RuntimeException $exception) {
            error_log('Inventarfilter: ' . $exception->getMessage());
            http_response_code(503);
            exit('Die Inventarfilter sind nicht verfügbar. Bitte Migration und Serverprotokoll prüfen.');
        }
        $conditions = [];
        $parameters = [];
        if ($inventorySearch !== '') {
            $pattern = '%' . str_replace(['!', '%', '_'], ['!!', '!%', '!_'], $inventorySearch) . '%';
            $searchConditions = [
                "d.inventory_number LIKE ? ESCAPE '!'",
                "d.serial_number LIKE ? ESCAPE '!'",
                "d.product_name LIKE ? ESCAPE '!'",
                "d.model LIKE ? ESCAPE '!'",
            ];
            $parameters = array_fill(0, count($searchConditions), $pattern);
            if ($inventoryHistoryAvailable) {
                $searchConditions[] = "EXISTS (SELECT 1 FROM inventory_identities i
                    INNER JOIN inventory_number_history h ON h.identity_id = i.id
                    WHERE i.device_id = d.id AND h.inventory_number LIKE ? ESCAPE '!')";
                $parameters[] = $pattern;
                if (!$inventoryHasFilters) {
                    $deleted = $db->prepare(
                        "SELECT h.inventory_number, i.deleted_at FROM inventory_identities i
                         INNER JOIN inventory_number_history h ON h.identity_id = i.id
                         WHERE i.device_id IS NULL AND i.deleted_at IS NOT NULL
                           AND h.inventory_number LIKE ? ESCAPE '!'
                         ORDER BY h.inventory_number"
                    );
                    $deleted->execute([$pattern]);
                    $deletedInventoryNumbers = $deleted->fetchAll();
                }
            }
            $conditions[] = '(' . implode(' OR ', $searchConditions) . ')';
        }
        if ($inventoryFilters['area_room'] !== '') {
            [$kind, $idText] = explode(':', $inventoryFilters['area_room'], 2);
            $conditions[] = $kind === 'area' ? 'd.inventory_area_id = ?' : 'd.inventory_room_id = ?';
            $parameters[] = (int) $idText;
        }
        if ($inventoryFilters['type_id'] !== null) {
            $conditions[] = 'device_type.id = ?';
            $parameters[] = $inventoryFilters['type_id'];
        }
        if ($inventoryFilters['batch'] !== '') {
            $conditions[] = 'd.inventory_batch = ?';
            $parameters[] = $inventoryFilters['batch'];
        }
        if ($inventoryFilters['location'] !== '') {
            $conditions[] = 'COALESCE(actual_location.name, d.location) = ?';
            $parameters[] = $inventoryFilters['location'];
        }
        if ($inventoryFilters['status_id'] !== null) {
            $conditions[] = 'd.inventory_status_id = ?';
            $parameters[] = $inventoryFilters['status_id'];
        }
        if ($inventoryFilters['deletion_mark'] !== '') {
            $conditions[] = 'd.deletion_marked = ?';
            $parameters[] = $inventoryFilters['deletion_mark'] === 'ja' ? 1 : 0;
        }
        $where = $conditions === [] ? '' : ' WHERE ' . implode(' AND ', $conditions);
        $plannedJoins = $plannedDeviceFieldsAvailable
            ? 'COALESCE(area.name, room.name) AS area_name, status.name AS status_name,
               COALESCE(actual_location.name, d.location) AS location,
               COALESCE(device_condition.name, d.device_condition) AS device_condition
               FROM devices d
               LEFT JOIN inventory_rooms room ON room.id = d.inventory_room_id
               LEFT JOIN inventory_settings status ON status.id = d.inventory_status_id
               LEFT JOIN inventory_settings device_condition ON device_condition.id = d.inventory_condition_id
               LEFT JOIN inventory_settings actual_location ON actual_location.id = d.inventory_location_id'
            : 'area.name AS area_name, \'\' AS status_name, d.location, d.device_condition
               FROM devices d';
        $deletionMarkSelect = $inventoryDeletionMarkingAvailable
            ? "CASE WHEN d.deletion_marked = 1 THEN 'Ja' ELSE 'Nein' END AS deletion_mark_display, " : '';
        $query = $db->prepare(
            'SELECT d.*, ' . $deletionMarkSelect . 'device_type.name AS type_name, device_group.name AS group_name, ' . $plannedJoins . '
             LEFT JOIN inventory_settings area ON area.id = d.inventory_area_id
             LEFT JOIN inventory_settings device_group ON device_group.id = d.inventory_group_id
             LEFT JOIN inventory_settings category ON category.id = d.inventory_category_id
             LEFT JOIN inventory_settings device_type ON device_type.id = category.type_id
             ' . $where . ' ORDER BY d.inventory_number'
        );
        $query->execute($parameters);
        $devices = $query->fetchAll();
        if (isset($_GET['inventarexport'])) {
            try {
                $csv = exportCsv($devices, array_flip(inventoryOverviewFields(
                    $inventoryPurchaseFieldsAvailable, $inventoryDeletionMarkingAvailable
                )));
                auditAppendEvent($db, (int) $user['id'], 'inventory_exported');
            } catch (PDOException|RuntimeException $exception) {
                error_log('Inventarexport: ' . $exception->getMessage());
                http_response_code(503);
                exit('Der Inventarexport ist nicht verfügbar. Bitte das Serverprotokoll prüfen.');
            }
            header('Content-Type: text/csv; charset=UTF-8');
            header('Content-Disposition: attachment; filename="geraete.csv"');
            echo $csv;
            exit;
        }
    }
    if ($user['can_manage_users'] && isset($_GET['konten'])) {
        $inventoryPermissionFields = $inventoryAccessPermissionsAvailable
            ? 'can_read_inventory, can_edit_inventory'
            : '0 AS can_read_inventory, 0 AS can_edit_inventory';
        $licensePermissionFields = $licensePermissionsAvailable
            ? 'can_manage_licenses, can_view_license_keys'
            : '0 AS can_manage_licenses, 0 AS can_view_license_keys';
        $ticketPermissionField = $ticketPermissionAvailable
            ? 'can_manage_tickets'
            : '0 AS can_manage_tickets';
        $documentationPermissionFields = $documentationAccessAvailable
            ? 'can_manage_documentation, can_read_restricted_documents'
            : '0 AS can_manage_documentation, 0 AS can_read_restricted_documents';
        $documentationGroupMemberIds = $documentationAccessAvailable
            ? documentationGroupMembers($db, 'it')
            : [];
        $accounts = $db->query(
            'SELECT id, username, can_manage_users, can_manage_inventory_settings, ' . $inventoryPermissionFields . ',
                    ' . $licensePermissionFields . ', ' . $ticketPermissionField . ', ' . $documentationPermissionFields . ',
                    active, two_factor_profile, totp_secret IS NOT NULL AS has_two_factor
             FROM app_users ORDER BY username'
        )->fetchAll();
        $profiles = $db->query('SELECT profile, required FROM two_factor_profiles ORDER BY profile')->fetchAll();
        $adminCountWithTwoFactor = (int) $db->query('SELECT COUNT(*) FROM app_users WHERE active = 1 AND can_manage_users = 1 AND totp_secret IS NOT NULL')->fetchColumn();
    }
}
$csrf = h($_SESSION['csrf']);
?>
<!doctype html>
<html lang="de"><head><meta charset="utf-8"><meta name="viewport" content="width=device-width, initial-scale=1">
<title>IT-Verwaltung – Entwicklung</title><link rel="stylesheet" href="/style.css"><script src="/inventory.js" defer></script>
<?php if ($enrollmentSecret !== null): ?><script src="/vendor/qrcode-generator.js" defer></script><script src="/totp-qr.js" defer></script><?php endif ?>
</head><body>
<main><header class="page-header"><div><h1>IT-Verwaltung</h1><p>Lokale Entwicklungsfassung – nur Testdaten</p></div>
<?php if ($user !== null): ?>
<nav class="header-actions" aria-label="Konto und Startseite">
<a class="button icon-button" href="/" aria-label="Zur Startseite" title="Zur Startseite">
<svg viewBox="0 0 24 24" aria-hidden="true"><path d="M3 11 12 3l9 8v9h-6v-6H9v6H3z"></path></svg></a>
<details class="account-menu"><summary class="button icon-button" aria-label="Profilmenü" title="Profilmenü">
<svg viewBox="0 0 24 24" aria-hidden="true"><circle cx="12" cy="8" r="4"></circle><path d="M4 21a8 8 0 0 1 16 0z"></path></svg></summary>
<div class="account-dropdown"><p><?= h($user['username']) ?></p><a class="button" href="/?profil=1">Profileinstellungen</a>
<form method="post"><input type="hidden" name="csrf" value="<?= $csrf ?>"><input type="hidden" name="action" value="logout"><button type="submit">Abmelden</button></form></div>
</details></nav><?php endif ?></header>
<?php if ($error !== ''): ?><p class="error" role="alert"><?= h($error) ?></p><?php endif ?>
<?php if ($inventoryNotice !== null): ?><p role="status"><?= h($inventoryNotice) ?></p><?php endif ?>
<?php if ($user !== null && !$inventoryAccessPermissionsAvailable): ?>
<p class="error">Inventarzugriffe sind bis zur Einrichtung der Inventarberechtigungen gesperrt. Bitte die vorgesehene Migration ausführen.</p>
<?php endif ?>
<?php if ($user !== null && !$inventoryHistoryAvailable): ?>
<p class="error">Die Inventarnummernhistorie ist noch nicht eingerichtet. Frühere Inventarnummern sind nicht gegen Wiedervergabe geschützt.</p>
<?php endif ?>
<?php if ($user !== null && !$numberingLockAvailable): ?>
<p class="error">Die Sperre für Inventarnummern ist noch nicht eingerichtet. Die geplante Erweiterung des Positionsblocks ist nicht verfügbar.</p>
<?php endif ?>
<?php if ($pending !== null || $enrollmentSecret !== null): ?>
<?php if ($enrollmentSecret !== null): ?>
<h2>Zwei-Faktor-Anmeldung einrichten</h2>
<p>Scanne den QR-Code mit einer Authenticator-App, etwa Microsoft Authenticator oder Aegis. Halte den Code und den Einrichtungsschlüssel geheim.</p>
<div class="totp-qr" data-totp-qr data-totp-secret="<?= h($enrollmentSecret) ?>" data-username="<?= h(($pending ?? $user)['username']) ?>" aria-live="polite">
Der QR-Code benötigt JavaScript. Alternativ den Schlüssel manuell eingeben.</div>
<p>Alternativ den Einrichtungsschlüssel manuell eingeben:</p>
<p><strong><?= h($enrollmentSecret) ?></strong></p>
<form method="post"><input type="hidden" name="csrf" value="<?= $csrf ?>"><input type="hidden" name="action" value="two_factor_enroll">
<label>Code aus der App <input name="code" inputmode="numeric" pattern="[0-9]{6}" maxlength="6" autocomplete="one-time-code" required></label>
<button>2FA einrichten</button></form>
<?php else: ?>
<h2>Zwei-Faktor-Anmeldung</h2><p>Gib einen Authenticator-Code oder einen einmaligen Wiederherstellungscode ein.</p>
<form method="post"><input type="hidden" name="csrf" value="<?= $csrf ?>"><input type="hidden" name="action" value="two_factor_verify">
<label>Code <input name="code" maxlength="40" autocomplete="one-time-code" required></label><button>Anmelden</button></form>
<?php endif ?>
<form method="post"><input type="hidden" name="csrf" value="<?= $csrf ?>"><input type="hidden" name="action" value="cancel_two_factor"><button>Abbrechen</button></form>
<?php elseif ($user === null): ?>
<h2>Anmelden</h2><form method="post"><input type="hidden" name="csrf" value="<?= $csrf ?>"><input type="hidden" name="action" value="login">
<label>Benutzername <input name="Benutzername" required autocomplete="username"></label>
<label>Passwort <input type="password" name="password" required autocomplete="current-password"></label>
<button>Anmelden</button></form>
<?php else: ?>
<?php if ($recoveryCodes): ?>
<section class="error" role="status"><h2>Wiederherstellungscodes</h2>
<p>Diese Codes werden nur einmal angezeigt. Bewahre sie sicher und getrennt vom Authenticator auf. Jeder Code ist einmal verwendbar.</p>
<ul><?php foreach ($recoveryCodes as $recoveryCode): ?><li><code><?= h($recoveryCode) ?></code></li><?php endforeach ?></ul></section>
<?php endif ?>
<?php if ($user['totp_secret'] === null): ?>
<p class="error">Zwei-Faktor-Anmeldung wird dringend empfohlen. Richte sie mit einer App wie Microsoft Authenticator oder Aegis ein:
<a href="/?profil=1">Zur Einrichtung</a>.</p><?php endif ?>
<nav class="page-actions" aria-label="Hauptnavigation"><a class="button" href="/">Dashboard</a>
<?php if ($canReadInventory): ?>
<a class="button" href="/?geraete=1">Geräteübersicht</a>
<a class="button" href="/?lizenzen=1">Lizenzübersicht</a>
<?php endif ?>
<?php if ($canManageTickets): ?><a class="button" href="/?tickets=1">Interne Tickets</a><?php endif ?>
<?php if ($canReadDocumentation): ?><a class="button" href="/?dokumentation=1">IT-Dokumentation</a><?php endif ?>
<?php if ($canEditInventory): ?>
<a class="button" href="/?neu=1">Gerät anlegen</a>
<?php endif ?>
<?php if ($user['can_manage_users']): ?><a class="button" href="/?konten=1">Benutzerkonten</a><?php endif ?></nav>
<?php if ($user['can_manage_users']): ?><p><a class="button" href="/?protokoll=1">Sicherheitsprotokoll</a></p><?php endif ?>
<?php if ($canManageInventorySettings): ?><p><a class="button" href="/?inventareinstellungen=1">Inventareinstellungen</a></p><?php endif ?>
<?php if ($showDashboard): ?>
<h2>Dashboard</h2>
<p>Wähle einen Bereich aus.</p>
<?php if ($licenseExpiryAlertRows !== []): ?>
<section class="error" role="status"><h3>Lizenzablaufhinweise</h3>
<ul><?php foreach ($licenseExpiryAlertRows as $alert): ?>
<?php $expiry = $alert['expires_on'] < (new DateTimeImmutable('today'))->format('Y-m-d')
    ? 'Abgelaufen am ' . $alert['expires_on']
    : ($alert['expires_on'] === (new DateTimeImmutable('today'))->format('Y-m-d')
        ? 'Läuft heute ab' : 'Läuft am ' . $alert['expires_on'] . ' ab'); ?>
<li><?= h($alert['product_name']) ?> — <?= h($expiry) ?>
(<a href="/?lizenzen=1&amp;suche=<?= h(rawurlencode($alert['product_name'])) ?>">Lizenzbestand öffnen</a>)</li>
<?php endforeach ?></ul><p>Diese Hinweise erscheinen im Dashboard; E-Mails werden nicht versendet.</p></section>
<?php endif ?>
<?php if ($documentationReviewReminderRows !== []): ?>
<section class="error" role="status"><h3>Dokumentenprüfungen</h3>
<ul><?php foreach ($documentationReviewReminderRows as $reminder): ?>
<?php $reviewLabel = $reminder['days_until'] < 0
    ? 'Überfällig seit ' . abs($reminder['days_until']) . ' Tagen'
    : ($reminder['days_until'] === 0 ? 'Heute fällig' : 'Fällig am ' . $reminder['next_review_on']); ?>
<li><a href="/?dokumentation=1&amp;dokument=<?= (int) $reminder['id'] ?>"><?= h($reminder['title']) ?></a>
— <?= h($reviewLabel) ?></li>
<?php endforeach ?></ul>
<p>Hinweise erscheinen ab 14 Tage vor dem Prüftermin und bleiben bei Überfälligkeit sichtbar.</p></section>
<?php endif ?>
<div class="dashboard-grid">
<?php if ($canReadInventory): ?>
<section class="dashboard-card"><h3>Geräteverwaltung</h3>
<p><?= $canEditInventory ? 'Geräte und Standorte verwalten.' : 'Geräte und Standorte einsehen.' ?></p>
<a class="button" href="/?geraete=1">Geräteübersicht öffnen</a>
<?php if ($canEditInventory): ?>
<a class="button" href="/?neu=1">Gerät anlegen</a>
<?php endif ?>
<a class="button" href="/?etiketten=1">Etiketten-Wiedervorlage</a></section>
<?php endif ?>
<?php if ($canReadInventory): ?>
<section class="dashboard-card"><h3>Softwarelizenzen</h3>
<p><?= $canManageLicenses ? 'Produkte, Lizenzbestände und Laufzeiten verwalten.' : 'Lizenzmetadaten einsehen.' ?></p>
<a class="button" href="/?lizenzen=1">Lizenzübersicht öffnen</a></section>
<?php endif ?>
<?php if ($user['can_manage_users']): ?>
<section class="dashboard-card"><h3>Benutzerkonten</h3>
<p>Konten anlegen und Berechtigungen vergeben.</p>
<a class="button" href="/?konten=1">Benutzerkonten öffnen</a></section>
<?php endif ?>
<?php if ($canManageTickets): ?>
<section class="dashboard-card"><h3>Interne Tickets</h3>
<p>Geräte- und Zubehörmeldungen intern erfassen und bearbeiten.</p>
<a class="button" href="/?tickets=1">Tickets öffnen</a></section>
<?php endif ?>
<?php if ($canReadDocumentation): ?>
<section class="dashboard-card"><h3>IT-Dokumentation</h3>
<p>Interne Arbeitsanweisungen sowie System- und Infrastrukturübersichten.</p>
<a class="button" href="/?dokumentation=1">Dokumentation öffnen</a></section>
<?php endif ?>
</div>
<p class="dashboard-future">Für später vorgesehen: persönliche Dashboard-Elemente und eine Übersicht der Ticketnachrichten. Diese Funktionen sind noch nicht verfügbar.</p>
<?php endif ?>
<?php if ($showTickets): ?>
<h2>Interne Tickets</h2>
<?php if (($ticketFilterValues['exact_id'] ?? null) !== null): ?>
<p>Ansicht für Ticket #<?= (int) $ticketFilterValues['exact_id'] ?>. <a href="/?tickets=1">Alle Tickets anzeigen</a></p>
<?php endif ?>
<?php if (isset($_GET['kategorie'])): ?><p role="status">Ticketkategorie wurde <?= $_GET['kategorie'] === 'erstellt' ? 'erstellt' : 'gespeichert' ?>.</p><?php endif ?>
<?php if (isset($_GET['erstellt'])): ?><p role="status">Ticket wurde erstellt.</p><?php endif ?>
<?php if (isset($_GET['aktualisiert'])): ?><p role="status">Ticket wurde aktualisiert.</p><?php endif ?>
<section><h3>Kategorien verwalten</h3>
<form method="post" action="/?tickets=1">
<input type="hidden" name="csrf" value="<?= $csrf ?>"><input type="hidden" name="action" value="save_ticket_category">
<label>Kategoriename (technisch) <input name="category_key" maxlength="30" pattern="[a-z][a-z0-9_]{1,29}" required></label>
<label>Anzeigename <input name="label" maxlength="60" required></label>
<label><input type="checkbox" name="active" value="1" checked> Aktiv</label>
<button>Kategorie anlegen</button></form>
<?php foreach ($ticketCategoryRows as $category): ?>
<form method="post" action="/?tickets=1">
<input type="hidden" name="csrf" value="<?= $csrf ?>"><input type="hidden" name="action" value="save_ticket_category">
<input type="hidden" name="category_key" value="<?= h($category['category_key']) ?>">
<strong><?= h($category['category_key']) ?></strong>
<label>Anzeigename <input name="label" maxlength="60" value="<?= h($category['label']) ?>" required></label>
<label><input type="checkbox" name="active" value="1" <?= $category['active'] ? 'checked' : '' ?>> Aktiv</label>
<button>Kategorie speichern</button></form>
<?php endforeach ?></section>
<form method="get" action="/">
<input type="hidden" name="tickets" value="1">
<label>Suche nach Ticketnummer, Betreff, Beschreibung oder Inventarnummer
<input type="search" name="ticket_suche" maxlength="150" value="<?= h($ticketFilterValues['search'] ?? '') ?>"></label>
<label>Status <select name="ticket_status"><option value="">Alle Status</option>
<?php foreach (TICKET_STATUSES as $key => $label): ?>
<option value="<?= h($key) ?>" <?= ($ticketFilterValues['status'] ?? '') === $key ? 'selected' : '' ?>><?= h($label) ?></option>
<?php endforeach ?></select></label>
<label>Kategorie <select name="ticket_category"><option value="">Alle Kategorien</option>
<?php foreach ($ticketCategoryRows as $category): ?>
<option value="<?= h($category['category_key']) ?>" <?= ($ticketFilterValues['category'] ?? '') === $category['category_key'] ? 'selected' : '' ?>>
<?= h($category['label'] . ($category['active'] ? '' : ' (inaktiv)')) ?></option>
<?php endforeach ?></select></label>
<label>Dringlichkeit <select name="ticket_priority"><option value="">Alle Stufen</option>
<?php foreach (['normal' => 'Normal', 'urgent' => 'Dringend'] as $key => $label): ?>
<option value="<?= h($key) ?>" <?= ($ticketFilterValues['priority'] ?? '') === $key ? 'selected' : '' ?>><?= h($label) ?></option>
<?php endforeach ?></select></label>
<label>Zuständig <select name="ticket_assignee"><option value="">Alle Personen</option>
<?php foreach ($ticketAssigneeRows as $assignee): ?>
<option value="<?= (int) $assignee['id'] ?>" <?= ($ticketFilterValues['assignee_id'] ?? null) === (int) $assignee['id'] ? 'selected' : '' ?>><?= h($assignee['username']) ?></option>
<?php endforeach ?></select></label>
<label>Gerät/Zubehör <select name="ticket_device"><option value="">Alle Inventarobjekte</option>
<?php foreach ($ticketDeviceRows as $item): ?>
<option value="<?= (int) $item['id'] ?>" <?= ($ticketFilterValues['device_id'] ?? null) === (int) $item['id'] ? 'selected' : '' ?>>
<?= h($item['inventory_number'] . ' – ' . $item['designation']) ?></option>
<?php endforeach ?></select></label>
<label>Erstellt ab <input type="date" name="ticket_created_from" value="<?= h($ticketFilterValues['created_from'] ?? '') ?>"></label>
<label>Erstellt bis <input type="date" name="ticket_created_to" value="<?= h($ticketFilterValues['created_to'] ?? '') ?>"></label>
<button>Suchen und filtern</button><a href="/?tickets=1">Filter zurücksetzen</a>
</form>
<section><h3>Neues Ticket</h3>
<?php if ($ticketDeviceRows === []): ?>
<p>Es sind keine Inventarobjekte vorhanden. Ein Ticket muss mit einem Gerät oder Zubehör verknüpft sein.</p>
<?php else: ?>
<form method="post" action="/?tickets=1">
<input type="hidden" name="csrf" value="<?= $csrf ?>"><input type="hidden" name="action" value="create_ticket">
<label>Gerät oder Zubehör
<select name="device_id" required><?php foreach ($ticketDeviceRows as $item): ?>
<option value="<?= (int) $item['id'] ?>"><?= h($item['inventory_number'] . ' – ' . $item['designation']) ?></option>
<?php endforeach ?></select></label>
<label>Kategorie <select name="category" required>
<?php foreach ($ticketCategoryRows as $category): ?><?php if ($category['active']): ?>
<option value="<?= h($category['category_key']) ?>"><?= h($category['label']) ?></option>
<?php endif ?><?php endforeach ?>
</select></label>
<label>Dringlichkeit <select name="priority"><option value="normal">Normal</option><option value="urgent">Dringend</option></select></label>
<p>„Dringend“ nur bei zeitkritischem IT-Bedarf wählen; das Formular ist keine Notfallmeldung.</p>
<label>Titel <input name="subject" maxlength="150" required></label>
<label>Beschreibung <textarea name="description" maxlength="10000" required></textarea></label>
<button>Ticket erstellen</button></form>
<?php endif ?></section>
<section><h3>Tickets</h3>
<p><?= $ticketTotal ?> Treffer – Seite <?= (int) $ticketFilterValues['page'] ?> von <?= $ticketPageCount ?>.</p>
<?php if ($ticketRows === []): ?><p>Keine Tickets passen zu den Suchkriterien.</p><?php endif ?>
<?php if ($ticketPageCount > 1): ?><nav class="page-actions" aria-label="Ticketseiten">
<?php if ($ticketFilterValues['page'] > 1): ?>
<a class="button" href="<?= h(ticketPageUrl($ticketFilterValues, $ticketFilterValues['page'] - 1)) ?>">Vorherige Seite</a>
<?php endif ?>
<?php if ($ticketFilterValues['page'] < $ticketPageCount): ?>
<a class="button" href="<?= h(ticketPageUrl($ticketFilterValues, $ticketFilterValues['page'] + 1)) ?>">Nächste Seite</a>
<?php endif ?></nav><?php endif ?>
<?php if ($ticketRows !== []): ?>
<table>
<thead><tr><th scope="col">ID</th><th scope="col">Gerätename</th><th scope="col">Status</th>
<th scope="col">Erstellungsdatum</th><th scope="col">Dringlichkeit</th><th scope="col">Aktion</th></tr></thead>
<tbody><?php foreach ($ticketRows as $ticket): ?>
<tr>
<td>#<?= (int) $ticket['id'] ?></td>
<td><?= h($ticket['designation'] ?? 'Inventarobjekt nicht mehr vorhanden') ?>
<br><small><?= h($ticket['inventory_number'] ?? $ticket['inventory_number_snapshot']) ?></small></td>
<td><?= h(TICKET_STATUSES[$ticket['status']] ?? $ticket['status']) ?></td>
<td><?= h((new DateTimeImmutable($ticket['created_at']))->format('d.m.Y')) ?></td>
<td><?= $ticket['priority'] === 'urgent' ? 'Dringend' : 'Normal' ?></td>
<td><a class="button icon-button"
href="<?= h(ticketPageUrl($ticketFilterValues, $ticketFilterValues['page'], (int) $ticket['id'])) ?>#ticket-details"
aria-label="<?= h('Ticket #' . (int) $ticket['id'] . (in_array($ticket['status'], TICKET_EDITABLE_STATUSES, true) ? ' bearbeiten' : ' ansehen')) ?>"
title="<?= in_array($ticket['status'], TICKET_EDITABLE_STATUSES, true) ? 'Ticket bearbeiten' : 'Ticket ansehen' ?>">
<?php if (in_array($ticket['status'], TICKET_EDITABLE_STATUSES, true)): ?>
<svg viewBox="0 0 24 24" aria-hidden="true"><path d="M3 17.25V21h3.75L17.81 9.94l-3.75-3.75L3 17.25zm17.71-10.04a1 1 0 0 0 0-1.42l-2.5-2.5a1 1 0 0 0-1.42 0l-1.83 1.83 3.75 3.75 2-1.66z"/></svg>
<?php else: ?>
<svg viewBox="0 0 24 24" aria-hidden="true"><path d="M12 5c-5 0-9.27 3.11-11 7 1.73 3.89 6 7 11 7s9.27-3.11 11-7c-1.73-3.89-6-7-11-7zm0 12a5 5 0 1 1 0-10 5 5 0 0 1 0 10zm0-2a3 3 0 1 0 0-6 3 3 0 0 0 0 6z"/></svg>
<?php endif ?></a></td>
</tr>
<?php endforeach ?></tbody></table>
<?php endif ?>
<?php if ($ticketDetails !== null): ?>
<?php $ticket = $ticketDetails; ?>
<article class="ticket-card" id="ticket-details">
<p><a href="<?= h(ticketPageUrl($ticketFilterValues, $ticketFilterValues['page'])) ?>">Zurück zur Ticketliste</a></p>
<h4>#<?= (int) $ticket['id'] ?> – <?= h($ticket['subject']) ?></h4>
<p><strong><?= h($ticket['inventory_number'] ?? $ticket['inventory_number_snapshot']) ?></strong>
<?= h($ticket['designation'] ?? 'Inventarobjekt nicht mehr vorhanden') ?> ·
<?= h($ticketCategoryRows[$ticket['category']]['label'] ?? $ticket['category']) ?> ·
<?= $ticket['priority'] === 'urgent' ? 'Dringend' : 'Normal' ?></p>
<p><?= nl2br(h($ticket['description'])) ?></p>
<p>Status: <?= h(TICKET_STATUSES[$ticket['status']] ?? $ticket['status']) ?> ·
Erstellt von <?= h($ticket['creator_name'] ?? 'Deaktiviertes Konto') ?> ·
Zuständig: <?= h($ticket['assignee_name'] ?? 'Nicht zugewiesen') ?></p>
<?php $ticketNotes = $ticketMessagesByTicket[(int) $ticket['id']] ?? []; ?>
<?php if ($ticketNotes !== []): ?><h5>Interne Notizen</h5><ul>
<?php foreach ($ticketNotes as $message): ?><li><strong><?= h($message['author_name'] ?? 'Deaktiviertes Konto') ?></strong>
<time><?= h($message['created_at']) ?></time><br><?= nl2br(h($message['body'])) ?></li><?php endforeach ?>
</ul><?php endif ?>
<?php if ($canReadDocumentation): ?>
<section><h5>Verknüpfte Dokumente</h5>
<?php if (!$ticketDocumentationLinksAvailable): ?>
<p>Ticketverknüpfungen sind noch nicht eingerichtet. Die Migration muss zuerst im Wartungsmodus ausgeführt werden.</p>
<?php elseif ($ticketDocumentationRows === []): ?>
<p>Keine zugänglichen Dokumente verknüpft.</p>
<?php else: ?>
<ul><?php foreach ($ticketDocumentationRows as $linkedDocument): ?>
<li><a href="/?dokumentation=1&amp;dokument=<?= (int) $linkedDocument['id'] ?>"><?= h($linkedDocument['title']) ?></a>
<?= $linkedDocument['archived_at'] !== null ? ' · Archiviert' : '' ?>
<?= $linkedDocument['is_restricted'] ? ' · Eingeschränkt' : '' ?></li>
<?php endforeach ?></ul><?php endif ?></section>
<?php endif ?>
<?php if (in_array($ticket['status'], TICKET_EDITABLE_STATUSES, true)): ?>
<form method="post" action="/?tickets=1">
<input type="hidden" name="csrf" value="<?= $csrf ?>"><input type="hidden" name="action" value="update_ticket">
<input type="hidden" name="ticket_id" value="<?= (int) $ticket['id'] ?>">
<?php if (($ticketFilterValues['exact_id'] ?? null) !== null): ?>
<input type="hidden" name="ticket_exact" value="<?= (int) $ticketFilterValues['exact_id'] ?>">
<?php endif ?>
<label>Status <select name="status"><?php foreach (TICKET_EDITABLE_STATUSES as $key): $label = TICKET_STATUSES[$key]; ?>
<option value="<?= h($key) ?>" <?= $ticket['status'] === $key ? 'selected' : '' ?>><?= h($label) ?></option>
<?php endforeach ?></select></label>
<label>Zuständig <select name="assignee_id"><option value="">Nicht zugewiesen</option>
<?php foreach ($ticketAssigneeRows as $assignee): ?><option value="<?= (int) $assignee['id'] ?>"
<?= (int) $ticket['assigned_to'] === (int) $assignee['id'] ? 'selected' : '' ?>><?= h($assignee['username']) ?></option><?php endforeach ?>
</select></label>
<label>Interne Notiz <textarea name="note" maxlength="4000"></textarea></label>
<button>Ticket aktualisieren</button></form>
<?php else: ?><p>Dieses Ticket ist deaktiviert oder archiviert und bleibt bis zur Klärung der Aufbewahrung unverändert.</p>
<?php endif ?>
</article>
<?php endif ?>
</section>
<?php endif ?>
<?php if ($showDocumentation): ?>
<h2>IT-Dokumentation</h2>
<?php if (isset($_GET['erstellt'])): ?><p role="status">Das Dokument wurde erstellt.</p><?php endif ?>
<?php if (isset($_GET['gespeichert'])): ?><p role="status">Eine neue Dokumentfassung wurde gespeichert.</p><?php endif ?>
<?php if (isset($_GET['wiederhergestellt'])): ?><p role="status">Die ausgewählte Fassung wurde als neue Version wiederhergestellt.</p><?php endif ?>
<?php if (isset($_GET['geprueft'])): ?><p role="status">Die Prüfung wurde bestätigt; der neue Prüftermin ist gespeichert.</p><?php endif ?>
<?php if (isset($_GET['geraeteverknuepfung'])): ?><p role="status">Die Geräteverknüpfung wurde aktualisiert.</p><?php endif ?>
<?php if (isset($_GET['ticketverknuepfung'])): ?><p role="status">Die Ticketverknüpfung wurde aktualisiert.</p><?php endif ?>
<?php if (isset($_GET['dokumentverknuepfung'])): ?><p role="status">Die Dokumentverknüpfung wurde aktualisiert.</p><?php endif ?>
<?php if (isset($_GET['archiviert'])): ?><p role="status">Das Dokument wurde archiviert. Fassungen und Verknüpfungen bleiben erhalten.</p><?php endif ?>
<?php if (isset($_GET['reaktiviert'])): ?><p role="status">Das Dokument wurde aus dem Archiv wiederhergestellt.</p><?php endif ?>
<?php if ($documentationDocument !== null): ?>
<p><a class="button" href="<?= $documentationDocument['archived_at'] !== null
    ? '/?dokumentation=1&amp;dokumentation_status=archived' : '/?dokumentation=1' ?>">Zur Dokumentenübersicht</a>
<?php if ($canManageDocumentation && !$documentationEditMode && $documentationDocument['archived_at'] === null): ?>
<a class="button" href="/?dokumentation=1&amp;bearbeiten=<?= (int) $documentationDocument['id'] ?>">Dokument bearbeiten</a>
<?php endif ?></p>
<?php if (!$documentationEditMode): ?>
<?php if ($documentationSelectedVersion !== null): ?>
<article><h3>Fassung <?= (int) $documentationSelectedVersion['version_number'] ?>:
<?= h($documentationSelectedVersion['title']) ?></h3>
<p><?= h((string) $documentationSelectedVersion['created_at']) ?>
 · <?= h($documentationSelectedVersion['author_name'] ?? 'Deaktiviertes Konto') ?>
 · <?= $documentationSelectedVersion['is_restricted'] ? 'Eingeschränkt' : 'IT-intern' ?></p>
<?php if ($twoFactorComplete): ?>
<p><a class="button" href="/?dokumentation=1&amp;dokument=<?= (int) $documentationDocument['id'] ?>&amp;version=<?= (int) $documentationSelectedVersion['version_number'] ?>&amp;druck=1">Fassung drucken / als PDF speichern</a></p>
<?php endif ?>
<pre><?= h($documentationSelectedVersion['markdown_content']) ?></pre></article>
<?php endif ?>
<article>
<h3><?= h($documentationDocument['title']) ?></h3>
<p><?= h(DOCUMENT_TYPES[$documentationDocument['document_type']] ?? $documentationDocument['document_type']) ?>
 · <?= $documentationDocument['is_restricted'] ? 'Eingeschränkt' : 'IT-intern' ?>
 · Verantwortlich: <?= h($documentationDocument['responsible_name'] ?? 'Nicht verfügbar') ?>
 · Nächste Prüfung: <?= h((string) $documentationDocument['next_review_on']) ?>
 · Version <?= (int) $documentationDocument['current_version'] ?></p>
<?php if ($twoFactorComplete): ?>
<p><a class="button" href="/?dokumentation=1&amp;dokument=<?= (int) $documentationDocument['id'] ?>&amp;druck=1">Aktuelle Fassung drucken / als PDF speichern</a></p>
<?php else: ?>
<p>Für die Druck- und PDF-Ausgabe ist eine abgeschlossene 2FA erforderlich.</p>
<?php endif ?>
<?php if ($documentationDocument['archived_at'] !== null): ?>
<p role="status">Archiviert am <?= h((new DateTimeImmutable($documentationDocument['archived_at']))->format('d.m.Y')) ?>. Das Dokument ist schreibgeschützt.</p>
<?php if ($canManageDocumentation): ?>
<form method="post" action="/?dokumentation=1&amp;dokument=<?= (int) $documentationDocument['id'] ?>">
<input type="hidden" name="csrf" value="<?= $csrf ?>"><input type="hidden" name="action" value="unarchive_documentation">
<input type="hidden" name="document_id" value="<?= (int) $documentationDocument['id'] ?>">
<button>Aus Archiv wiederherstellen</button></form>
<?php endif ?>
<?php elseif ($canManageDocumentation): ?>
<form method="post" action="/?dokumentation=1&amp;dokument=<?= (int) $documentationDocument['id'] ?>">
<input type="hidden" name="csrf" value="<?= $csrf ?>"><input type="hidden" name="action" value="archive_documentation">
<input type="hidden" name="document_id" value="<?= (int) $documentationDocument['id'] ?>">
<button>Dokument archivieren</button></form>
<?php endif ?>
<pre><?= h($documentationDocument['markdown_content']) ?></pre>
<?php if ($documentationDocument['archived_at'] === null
    && (int) $documentationDocument['responsible_id'] === (int) $user['id']): ?>
<form method="post" action="/?dokumentation=1&amp;dokument=<?= (int) $documentationDocument['id'] ?>">
<input type="hidden" name="csrf" value="<?= $csrf ?>"><input type="hidden" name="action" value="confirm_documentation_review">
<input type="hidden" name="document_id" value="<?= (int) $documentationDocument['id'] ?>">
<?php $suggestedReviewDate = (new DateTimeImmutable('today'))->modify('+12 months')->format('Y-m-d'); ?>
<label>Nächster Prüftermin
<input type="date" name="next_review_on" min="<?= h((new DateTimeImmutable('today'))->modify('+1 day')->format('Y-m-d')) ?>"
value="<?= h($suggestedReviewDate) ?>" required></label>
<p>Vorschlag: zwölf Monate ab heute. Du kannst den Termin an den Prüfzyklus anpassen.</p>
<button>Prüfung bestätigen</button></form>
<?php endif ?>
</article>
<?php if ($canReadInventory): ?>
<section><h3>Verknüpfte Geräte und Zubehör</h3>
<?php if (!$documentationDeviceLinksAvailable): ?>
<p>Geräteverknüpfungen sind noch nicht eingerichtet. Die Migration muss zuerst im Wartungsmodus ausgeführt werden.</p>
<?php else: ?>
<?php if ($documentationDeviceLinks === []): ?><p>Keine Inventarobjekte verknüpft.</p><?php else: ?>
<ul><?php foreach ($documentationDeviceLinks as $linkedDevice): ?>
<li><a href="/?id=<?= (int) $linkedDevice['id'] ?>"><?= h($linkedDevice['inventory_number']) ?></a>
<?= $linkedDevice['designation'] !== '' ? ' – ' . h($linkedDevice['designation']) : '' ?>
<?php if ($canManageDocumentation && $documentationDocument['archived_at'] === null): ?>
<form method="post" action="/?dokumentation=1&amp;dokument=<?= (int) $documentationDocument['id'] ?>">
<input type="hidden" name="csrf" value="<?= $csrf ?>"><input type="hidden" name="action" value="unlink_document_device">
<input type="hidden" name="document_id" value="<?= (int) $documentationDocument['id'] ?>">
<input type="hidden" name="device_id" value="<?= (int) $linkedDevice['id'] ?>">
<button>Verknüpfung entfernen</button></form>
<?php endif ?></li><?php endforeach ?></ul><?php endif ?>
<?php if ($canManageDocumentation && $documentationDocument['archived_at'] === null): ?>
<?php $linkedDeviceIds = array_map('intval', array_column($documentationDeviceLinks, 'id')); ?>
<?php $availableDevices = array_filter($documentationDeviceOptions, static fn (array $item): bool =>
    !in_array((int) $item['id'], $linkedDeviceIds, true)); ?>
<?php if ($availableDevices !== []): ?>
<form method="post" action="/?dokumentation=1&amp;dokument=<?= (int) $documentationDocument['id'] ?>">
<input type="hidden" name="csrf" value="<?= $csrf ?>"><input type="hidden" name="action" value="link_document_device">
<input type="hidden" name="document_id" value="<?= (int) $documentationDocument['id'] ?>">
<label>Gerät oder Zubehör <select name="device_id" required>
<option value="" selected disabled>Bitte auswählen</option>
<?php foreach ($availableDevices as $item): ?>
<option value="<?= (int) $item['id'] ?>"><?= h($item['inventory_number'] . ' – ' . $item['designation']) ?></option>
<?php endforeach ?></select></label>
<button>Gerät verknüpfen</button></form>
<?php endif ?>
<?php endif ?>
<?php endif ?></section>
<?php endif ?>
<?php if ($canReadInventory && $licenseCatalogAvailable): ?>
<section><h3>Verknüpfte Lizenzbestände</h3>
<?php if (!$documentationLicensePoolLinksAvailable): ?>
<p>Lizenzverknüpfungen sind noch nicht eingerichtet. Die Migration muss zuerst im Wartungsmodus ausgeführt werden.</p>
<?php else: ?>
<?php if ($documentationLicensePoolLinks === []): ?><p>Keine Lizenzbestände verknüpft.</p><?php else: ?>
<ul><?php foreach ($documentationLicensePoolLinks as $linkedPool): ?>
<li><a href="/?lizenzen=1#license-pool-<?= (int) $linkedPool['id'] ?>">#<?= (int) $linkedPool['id'] ?> –
<?= h($linkedPool['product_name'] . ($linkedPool['publisher'] !== '' ? ' – ' . $linkedPool['publisher'] : '')) ?></a>
 · <?= h(licenseModelLabels()[$linkedPool['license_model']] ?? $linkedPool['license_model']) ?>
<?= $linkedPool['status'] !== 'active' ? ' · ' . h(licenseStatusLabels()[$linkedPool['status']]) : '' ?>
<?php if ($canManageDocumentation && $documentationDocument['archived_at'] === null && $linkedPool['status'] !== 'archived'): ?>
<form method="post" action="/?dokumentation=1&amp;dokument=<?= (int) $documentationDocument['id'] ?>">
<input type="hidden" name="csrf" value="<?= $csrf ?>"><input type="hidden" name="action" value="unlink_document_license_pool">
<input type="hidden" name="document_id" value="<?= (int) $documentationDocument['id'] ?>">
<input type="hidden" name="pool_id" value="<?= (int) $linkedPool['id'] ?>">
<button>Verknüpfung entfernen</button></form>
<?php endif ?></li><?php endforeach ?></ul><?php endif ?>
<?php if ($canManageDocumentation && $documentationDocument['archived_at'] === null): ?>
<?php $linkedPoolIds = array_map('intval', array_column($documentationLicensePoolLinks, 'id')); ?>
<?php $availablePools = array_filter($documentationLicensePoolOptions, static fn (array $item): bool =>
    !in_array((int) $item['id'], $linkedPoolIds, true)); ?>
<?php if ($availablePools !== []): ?>
<form method="post" action="/?dokumentation=1&amp;dokument=<?= (int) $documentationDocument['id'] ?>">
<input type="hidden" name="csrf" value="<?= $csrf ?>"><input type="hidden" name="action" value="link_document_license_pool">
<input type="hidden" name="document_id" value="<?= (int) $documentationDocument['id'] ?>">
<label>Lizenzbestand <select name="pool_id" required><option value="" selected disabled>Bitte auswählen</option>
<?php foreach ($availablePools as $item): ?>
<option value="<?= (int) $item['id'] ?>">#<?= (int) $item['id'] ?> – <?= h($item['product_name'] . ($item['publisher'] !== '' ? ' – ' . $item['publisher'] : '')) ?>
 · <?= h(licenseModelLabels()[$item['license_model']] ?? $item['license_model']) ?>
<?= $item['status'] === 'disabled' ? ' · ' . h(licenseStatusLabels()['disabled']) : '' ?></option>
<?php endforeach ?></select></label>
<button>Lizenzbestand verknüpfen</button></form>
<?php endif ?><?php endif ?><?php endif ?></section>
<?php endif ?>
<?php if ($canReadInventory && $licenseCatalogAvailable): ?>
<section><h3>Verknüpfte Softwareprodukte</h3>
<?php if (!$documentationSoftwareProductLinksAvailable): ?>
<p>Softwareproduktverknüpfungen sind noch nicht eingerichtet. Die Migration muss zuerst im Wartungsmodus ausgeführt werden.</p>
<?php else: ?>
<?php if ($documentationSoftwareProductLinks === []): ?><p>Keine Softwareprodukte verknüpft.</p><?php else: ?>
<ul><?php foreach ($documentationSoftwareProductLinks as $linkedProduct): ?>
<li><a href="/?lizenzen=1#software-product-<?= (int) $linkedProduct['id'] ?>"><?= h($linkedProduct['name'] . ($linkedProduct['publisher'] !== '' ? ' – ' . $linkedProduct['publisher'] : '')) ?></a>
<?= !$linkedProduct['active'] ? ' · Inaktiv' : '' ?>
<?php if ($canManageDocumentation && $documentationDocument['archived_at'] === null): ?>
<form method="post" action="/?dokumentation=1&amp;dokument=<?= (int) $documentationDocument['id'] ?>">
<input type="hidden" name="csrf" value="<?= $csrf ?>"><input type="hidden" name="action" value="unlink_document_software_product">
<input type="hidden" name="document_id" value="<?= (int) $documentationDocument['id'] ?>">
<input type="hidden" name="product_id" value="<?= (int) $linkedProduct['id'] ?>">
<button>Verknüpfung entfernen</button></form>
<?php endif ?></li><?php endforeach ?></ul><?php endif ?>
<?php if ($canManageDocumentation && $documentationDocument['archived_at'] === null): ?>
<?php $linkedProductIds = array_map('intval', array_column($documentationSoftwareProductLinks, 'id')); ?>
<?php $availableProducts = array_filter($documentationSoftwareProductOptions, static fn (array $item): bool =>
    !in_array((int) $item['id'], $linkedProductIds, true)); ?>
<?php if ($availableProducts !== []): ?>
<form method="post" action="/?dokumentation=1&amp;dokument=<?= (int) $documentationDocument['id'] ?>">
<input type="hidden" name="csrf" value="<?= $csrf ?>"><input type="hidden" name="action" value="link_document_software_product">
<input type="hidden" name="document_id" value="<?= (int) $documentationDocument['id'] ?>">
<label>Softwareprodukt <select name="product_id" required><option value="" selected disabled>Bitte auswählen</option>
<?php foreach ($availableProducts as $item): ?>
<option value="<?= (int) $item['id'] ?>"><?= h($item['name'] . ($item['publisher'] !== '' ? ' – ' . $item['publisher'] : '')) ?>
<?= !$item['active'] ? ' · Inaktiv' : '' ?></option>
<?php endforeach ?></select></label>
<button>Softwareprodukt verknüpfen</button></form>
<?php endif ?><?php endif ?><?php endif ?></section>
<?php endif ?>
<?php if ($canManageTickets): ?>
<section><h3>Verknüpfte Tickets</h3>
<?php if (!$documentationTicketLinksAvailable): ?>
<p>Ticketverknüpfungen sind noch nicht eingerichtet. Die Migration muss zuerst im Wartungsmodus ausgeführt werden.</p>
<?php else: ?>
<?php if ($documentationTicketLinks === []): ?><p>Keine Tickets verknüpft.</p><?php else: ?>
<ul><?php foreach ($documentationTicketLinks as $linkedTicket): ?>
<li><a href="/?tickets=1&amp;ticket_exact=<?= (int) $linkedTicket['id'] ?>&amp;ticket_edit=<?= (int) $linkedTicket['id'] ?>#ticket-details">#<?= (int) $linkedTicket['id'] ?> – <?= h($linkedTicket['subject']) ?></a>
 · <?= h(TICKET_STATUSES[$linkedTicket['status']] ?? $linkedTicket['status']) ?>
<?php if ($canManageDocumentation && $documentationDocument['archived_at'] === null
    && in_array($linkedTicket['status'], TICKET_EDITABLE_STATUSES, true)): ?>
<form method="post" action="/?dokumentation=1&amp;dokument=<?= (int) $documentationDocument['id'] ?>">
<input type="hidden" name="csrf" value="<?= $csrf ?>"><input type="hidden" name="action" value="unlink_document_ticket">
<input type="hidden" name="document_id" value="<?= (int) $documentationDocument['id'] ?>">
<input type="hidden" name="ticket_id" value="<?= (int) $linkedTicket['id'] ?>">
<button>Verknüpfung entfernen</button></form>
<?php endif ?></li><?php endforeach ?></ul><?php endif ?>
<?php if ($canManageDocumentation && $documentationDocument['archived_at'] === null): ?>
<?php $linkedTicketIds = array_map('intval', array_column($documentationTicketLinks, 'id')); ?>
<?php $availableTickets = array_filter($documentationTicketOptions, static fn (array $item): bool =>
    !in_array((int) $item['id'], $linkedTicketIds, true)); ?>
<?php if ($availableTickets !== []): ?>
<form method="post" action="/?dokumentation=1&amp;dokument=<?= (int) $documentationDocument['id'] ?>">
<input type="hidden" name="csrf" value="<?= $csrf ?>"><input type="hidden" name="action" value="link_document_ticket">
<input type="hidden" name="document_id" value="<?= (int) $documentationDocument['id'] ?>">
<label>Ticket <select name="ticket_id" required><option value="" selected disabled>Bitte auswählen</option>
<?php foreach ($availableTickets as $item): ?>
<option value="<?= (int) $item['id'] ?>">#<?= (int) $item['id'] ?> – <?= h($item['subject']) ?></option>
<?php endforeach ?></select></label>
<button>Ticket verknüpfen</button></form>
<?php endif ?><?php endif ?><?php endif ?></section>
<?php endif ?>
<section><h3>Verknüpfte Dokumente</h3>
<?php if (!$documentationRelationsAvailable): ?>
<p>Dokumentverknüpfungen sind noch nicht eingerichtet. Die Migration muss zuerst im Wartungsmodus ausgeführt werden.</p>
<?php else: ?>
<?php if ($documentationRelatedRows === []): ?><p>Keine zugänglichen Dokumente verknüpft.</p><?php else: ?>
<ul><?php foreach ($documentationRelatedRows as $relatedDocument): ?>
<li><a href="/?dokumentation=1&amp;dokument=<?= (int) $relatedDocument['id'] ?>"><?= h($relatedDocument['title']) ?></a>
<?= $relatedDocument['archived_at'] !== null ? ' · Archiviert' : '' ?>
<?= $relatedDocument['is_restricted'] ? ' · Eingeschränkt' : '' ?>
<?php if ($canManageDocumentation && $documentationDocument['archived_at'] === null
    && $relatedDocument['archived_at'] === null): ?>
<form method="post" action="/?dokumentation=1&amp;dokument=<?= (int) $documentationDocument['id'] ?>">
<input type="hidden" name="csrf" value="<?= $csrf ?>"><input type="hidden" name="action" value="unlink_document_relation">
<input type="hidden" name="document_id" value="<?= (int) $documentationDocument['id'] ?>">
<input type="hidden" name="related_id" value="<?= (int) $relatedDocument['id'] ?>">
<button>Verknüpfung entfernen</button></form>
<?php endif ?></li><?php endforeach ?></ul><?php endif ?>
<?php if ($canManageDocumentation && $documentationDocument['archived_at'] === null && $documentationRelatedOptions !== []): ?>
<form method="post" action="/?dokumentation=1&amp;dokument=<?= (int) $documentationDocument['id'] ?>">
<input type="hidden" name="csrf" value="<?= $csrf ?>"><input type="hidden" name="action" value="link_document_relation">
<input type="hidden" name="document_id" value="<?= (int) $documentationDocument['id'] ?>">
<label>Dokument <select name="related_id" required><option value="" selected disabled>Bitte auswählen</option>
<?php foreach ($documentationRelatedOptions as $item): ?>
<option value="<?= (int) $item['id'] ?>"><?= h($item['title']) ?><?= $item['is_restricted'] ? ' · Eingeschränkt' : '' ?></option>
<?php endforeach ?></select></label>
<button>Dokument verknüpfen</button></form>
<?php endif ?><?php endif ?></section>
<?php else: ?>
<h3>Dokument bearbeiten</h3>
<?php endif ?>
<?php endif ?>
<?php if ($canManageDocumentation): ?>
<section><h3><?= $documentationEditMode ? 'Neue Dokumentfassung' : 'Dokument erstellen' ?></h3>
<form method="post" action="/?dokumentation=1<?= $documentationEditMode ? '&amp;dokument=' . (int) $documentationDocument['id'] : '' ?>">
<input type="hidden" name="csrf" value="<?= $csrf ?>">
<input type="hidden" name="action" value="<?= $documentationEditMode ? 'update_documentation' : 'create_documentation' ?>">
<?php if ($documentationEditMode): ?><input type="hidden" name="document_id" value="<?= (int) $documentationDocument['id'] ?>"><?php endif ?>
<label>Titel <input name="title" maxlength="180" required value="<?= h((string) ($documentationDocument['title'] ?? '')) ?>"></label>
<label>Dokumenttyp <select name="document_type" required>
<?php foreach (DOCUMENT_TYPES as $key => $label): ?>
<option value="<?= h($key) ?>" <?= ($documentationDocument['document_type'] ?? '') === $key ? 'selected' : '' ?>><?= h($label) ?></option>
<?php endforeach ?></select></label>
<?php
$initialResponsibleId = (int) ($documentationDocument['responsible_id'] ?? $user['id']);
$activeResponsibleIds = array_map('intval', array_column($documentationResponsibleRows, 'id'));
if (!in_array($initialResponsibleId, $activeResponsibleIds, true)) {
    $initialResponsibleId = 0;
}
?>
<label>Verantwortliche Person <select name="responsible_id" required>
<option value="" disabled <?= $initialResponsibleId === 0 ? 'selected' : '' ?>>Bitte auswählen</option>
<?php foreach ($documentationResponsibleRows as $responsible): ?>
<option value="<?= (int) $responsible['id'] ?>" <?= $initialResponsibleId === (int) $responsible['id'] ? 'selected' : '' ?>>
<?= h($responsible['username']) ?><?= $responsible['can_read_restricted_documents']
    ? ' (Leserecht für eingeschränkte Dokumente)' : '' ?></option>
<?php endforeach ?></select></label>
<label>Nächstes Prüfdatum <input type="date" name="next_review_on" required value="<?= h((string) ($documentationDocument['next_review_on'] ?? '')) ?>"></label>
<?php if (documentationCanRead($db, (int) $user['id'], true, $twoFactorComplete)): ?>
<label><input type="checkbox" name="is_restricted" value="1" <?= !empty($documentationDocument['is_restricted']) ? 'checked' : '' ?>>
Eingeschränkt (verantwortliche Person benötigt Leserecht; Zugriff erfordert Leserecht und abgeschlossene 2FA)</label>
<?php endif ?>
<label>Inhalt (Markdown) <textarea name="markdown_content" maxlength="100000" required><?= h((string) ($documentationDocument['markdown_content'] ?? '')) ?></textarea></label>
<button><?= $documentationEditMode ? 'Neue Version speichern' : 'Dokument erstellen' ?></button>
<?php if ($documentationEditMode): ?><a class="button" href="/?dokumentation=1&amp;dokument=<?= (int) $documentationDocument['id'] ?>">Abbrechen</a><?php endif ?>
</form></section>
<?php endif ?>
<?php if ($documentationDocument !== null && !$documentationEditMode): ?>
<section><h3>Versionsverlauf</h3>
<?php if ($documentationVersions === []): ?><p>Keine zugänglichen früheren Fassungen.</p><?php endif ?>
<?php foreach ($documentationVersions as $version): ?>
<article><h4>Version <?= (int) $version['version_number'] ?> – <?= h($version['title']) ?></h4>
<p><?= h((string) $version['created_at']) ?> · <?= h(DOCUMENT_TYPES[$version['document_type']] ?? $version['document_type']) ?>
 · <?= h($version['author_name'] ?? 'Deaktiviertes Konto') ?><?= $version['is_restricted'] ? ' · Eingeschränkt' : '' ?></p>
<a class="button" href="/?dokumentation=1&amp;dokument=<?= (int) $documentationDocument['id'] ?>&amp;version=<?= (int) $version['version_number'] ?>">
Fassung ansehen</a>
<?php if ($canManageDocumentation && $documentationDocument['archived_at'] === null
    && (int) $version['version_number'] !== (int) $documentationDocument['current_version']): ?>
<form method="post" action="/?dokumentation=1&amp;dokument=<?= (int) $documentationDocument['id'] ?>">
<input type="hidden" name="csrf" value="<?= $csrf ?>"><input type="hidden" name="action" value="restore_documentation">
<input type="hidden" name="document_id" value="<?= (int) $documentationDocument['id'] ?>">
<input type="hidden" name="version_number" value="<?= (int) $version['version_number'] ?>">
<button>Als neue Version wiederherstellen</button></form>
<?php endif ?></article>
<?php endforeach ?></section>
<?php endif ?>
<?php if ($documentationDocument === null): ?>
<?php if ($documentationFilterError !== null): ?>
<p class="error" role="alert"><?= h($documentationFilterError) ?></p>
<?php endif ?>
<form method="get" action="/">
<input type="hidden" name="dokumentation" value="1">
<label>Suche in Titel und Inhalt
<input name="dokumentation_suche" maxlength="150" value="<?= h($documentationFilters['search']) ?>"></label>
<label>Dokumenttyp <select name="dokumentation_typ">
<option value="">Alle Dokumenttypen</option>
<?php foreach (DOCUMENT_TYPES as $key => $label): ?>
<option value="<?= h($key) ?>" <?= $documentationFilters['document_type'] === $key ? 'selected' : '' ?>><?= h($label) ?></option>
<?php endforeach ?></select></label>
<label>Prüftermin <select name="dokumentation_pruefung">
<option value="">Alle Prüftermine</option>
<option value="due" <?= $documentationFilters['review'] === 'due' ? 'selected' : '' ?>>Überfällig oder heute fällig</option>
<option value="soon" <?= $documentationFilters['review'] === 'soon' ? 'selected' : '' ?>>Bald fällig (nächste 14 Tage)</option>
</select></label>
<label>Status <select name="dokumentation_status">
<option value="active" <?= $documentationFilters['status'] === 'active' ? 'selected' : '' ?>>Aktive Dokumente</option>
<option value="archived" <?= $documentationFilters['status'] === 'archived' ? 'selected' : '' ?>>Archivierte Dokumente</option>
<option value="all" <?= $documentationFilters['status'] === 'all' ? 'selected' : '' ?>>Alle Dokumente</option>
</select></label>
<p>Zielgruppe: IT</p>
<button>Dokumente suchen</button>
<a class="button" href="/?dokumentation=1">Filter zurücksetzen</a>
</form>
<section><h3><?= $documentationFilters['status'] === 'archived' ? 'Archivierte Dokumente' : 'Dokumente' ?></h3>
<?php if ($documentationRows === []): ?><p>Es sind keine zugänglichen Dokumente vorhanden.</p><?php else: ?>
<ul><?php foreach ($documentationRows as $document): ?>
<li><a href="/?dokumentation=1&amp;dokument=<?= (int) $document['id'] ?>"><?= h($document['title']) ?></a>
 · <?= h(DOCUMENT_TYPES[$document['document_type']] ?? $document['document_type']) ?>
<?= $document['archived_at'] !== null ? ' · Archiviert' : '' ?>
 · <?= $document['is_restricted'] ? 'Eingeschränkt' : 'IT-intern' ?>
 · Verantwortlich: <?= h($document['responsible_name'] ?? 'Nicht verfügbar') ?>
 · Prüfung bis <?= h((string) $document['next_review_on']) ?></li>
<?php endforeach ?></ul><?php endif ?></section>
<?php endif ?>
<?php endif ?>
<?php if ($showLicenses): ?>
<h2>Lizenzverwaltung</h2>
<?php if (isset($_GET['gespeichert'])): ?><p role="status">Die Lizenzdaten wurden gespeichert.</p><?php endif ?>
<?php if (isset($_GET['archiviert'])): ?><p role="status">Der Lizenzbestand wurde archiviert.</p><?php endif ?>
<?php if (isset($_GET['schluessel_gespeichert'])): ?><p role="status">Der Lizenzschlüssel wurde verschlüsselt gespeichert.</p><?php endif ?>
<?php if (isset($_GET['schluessel_widerrufen'])): ?><p role="status">Der Lizenzschlüssel wurde widerrufen.</p><?php endif ?>
<?php if (isset($_GET['zugeordnet'])): ?><p role="status">Das Gerät wurde dem Lizenzbestand zugeordnet.</p><?php endif ?>
<?php if (isset($_GET['zuordnung_entfernt'])): ?><p role="status">Die Gerätezuordnung wurde entfernt.</p><?php endif ?>
<?php if (isset($_GET['benutzer_zugeordnet'])): ?><p role="status">Die Benutzerkennung wurde dem Lizenzbestand zugeordnet.</p><?php endif ?>
<?php if (isset($_GET['benutzer_zuordnung_entfernt'])): ?><p role="status">Die Benutzerzuordnung wurde entfernt.</p><?php endif ?>
<?php if (isset($_GET['concurrent_gespeichert'])): ?><p role="status">Die Concurrent-Belegung wurde aktualisiert.</p><?php endif ?>
<?php if (!$licenseCatalogAvailable): ?>
<p class="error" role="status">Der Lizenzkatalog ist noch nicht eingerichtet. Die Tabellenmigration muss zuerst im Wartungsmodus ausgeführt werden.</p>
<?php else: ?>
<?php if (isset($_GET['importiert'])): ?><p role="status">Lizenzmetadaten wurden importiert.</p><?php endif ?>
<?php if (isset($_GET['hinweis_gespeichert'])): ?><p role="status">Ablaufhinweis gespeichert.</p><?php endif ?>
<?php if (isset($_GET['hinweis_entfernt'])): ?><p role="status">Ablaufhinweis entfernt.</p><?php endif ?>
<?php if ($canManageLicenses): ?>
<?php if (!$licenseImportIdsAvailable): ?>
<p class="error" role="status">Für den Erstimport fehlt die additive Migration stabiler Import-IDs.</p>
<?php else: ?>
<details><summary>Lizenzmetadaten-Erstimport</summary>
<p>Nur für einen leeren Lizenzkatalog. Zwei UTF-8-CSV-Dateien gemäß Anleitung, höchstens 250 Datensätze und 512 KiB je Datei. Keine Lizenzschlüssel importieren.</p>
<form method="post" action="/?lizenzen=1" enctype="multipart/form-data">
<input type="hidden" name="csrf" value="<?= $csrf ?>"><input type="hidden" name="action" value="preview_license_import">
<label>Produkte (CSV) <input type="file" name="products_csv" accept=".csv,text/csv" required></label>
<label>Lizenzbestände (CSV) <input type="file" name="pools_csv" accept=".csv,text/csv" required></label>
<button>Dateien prüfen und Vorschau anzeigen</button></form></details>
<?php if ($licenseImportPreview !== null): ?>
<section><h3>Importvorschau</h3><p>Bitte alle Angaben prüfen. Es wird nur in einen weiterhin leeren Lizenzkatalog importiert.</p>
<?php foreach (['products' => 'Produkte', 'pools' => 'Lizenzbestände'] as $kind => $label): ?>
<h4><?= h($label) ?></h4><div class="table-wrap"><table><thead><tr>
<?php foreach (array_keys($licenseImportPreview[$kind][0]) as $column): ?><th><?= h($column) ?></th><?php endforeach ?>
</tr></thead><tbody><?php foreach ($licenseImportPreview[$kind] as $row): ?><tr>
<?php foreach ($row as $value): ?><td><?= h($value) ?></td><?php endforeach ?></tr><?php endforeach ?>
</tbody></table></div><?php endforeach ?>
<form method="post" action="/?lizenzen=1&amp;importvorschau=1">
<input type="hidden" name="csrf" value="<?= $csrf ?>"><input type="hidden" name="action" value="confirm_license_import">
<input type="hidden" name="import_nonce" value="<?= h($licenseImportNonce) ?>">
<button>Erstimport verbindlich speichern</button></form>
<form method="post" action="/?lizenzen=1">
<input type="hidden" name="csrf" value="<?= $csrf ?>"><input type="hidden" name="action" value="cancel_license_import">
<button>Vorschau verwerfen</button></form></section>
<?php endif ?><?php endif ?>
<?php endif ?>
<?php if (!$licenseExpiryRemindersAvailable): ?>
<p class="error" role="status">Lizenzablaufhinweise sind noch nicht eingerichtet. Die additive Migration fehlt.</p>
<?php endif ?>
<?php if ($licenseKeyStorageAvailable): ?>
<p>Schlüssel werden verschlüsselt gespeichert. Die Klartextanzeige erfordert das separate Schlüsselrecht und eine abgeschlossene 2FA. Trage keine Schlüssel in Notiz- oder Vertragsfelder ein.</p>
<?php else: ?>
<p class="error" role="status">Die verschlüsselte Schlüsselverwaltung ist noch nicht eingerichtet. Führe zuerst die dokumentierte Schlüsseltabellenmigration aus.</p>
<?php endif ?>
<?php if ($licenseKeyStorageAvailable && canViewLicenseKeys($user) && !$twoFactorComplete): ?>
<p role="status">Für Klartextanzeige, exakte Schlüsselsuche und CSV-Export ist eine abgeschlossene 2FA erforderlich. <a href="/?profil=1">2FA im Profil einrichten</a>.</p>
<?php endif ?>
<?php if (!$licenseDeviceAssignmentsAvailable): ?>
<p class="error" role="status">Geräte-Lizenzzuordnungen sind noch nicht eingerichtet. Führe zuerst die dokumentierte Tabellenmigration aus.</p>
<?php endif ?>
<?php if (!$licenseUserAssignmentsAvailable): ?>
<p class="error" role="status">Benutzer-Lizenzzuordnungen sind noch nicht eingerichtet. Führe zuerst die dokumentierte Tabellenmigration aus.</p>
<?php endif ?>
<?php if (!$licenseConcurrentUsageAvailable): ?>
<p class="error" role="status">Die Concurrent-Belegung ist noch nicht eingerichtet. Führe zuerst die dokumentierte Tabellenmigration aus.</p>
<?php endif ?>
<?php if ($licenseConcurrentWarning !== null): ?>
<section role="alert"><h3>Concurrent-Platzüberschreitung bestätigen</h3>
<p>Lizenzbestand <?= $licenseConcurrentWarning->poolId ?>:
Die eingegebene Belegung <?= $licenseConcurrentWarning->requestedCount ?> überschreitet
die gekaufte Platzzahl <?= $licenseConcurrentWarning->quantity ?>.
Zuvor erfasst: <?= $licenseConcurrentWarning->previousCount < 0 ? 'unbekannt' : $licenseConcurrentWarning->previousCount ?>.</p>
<form method="post" action="/?lizenzen=1">
<input type="hidden" name="csrf" value="<?= $csrf ?>"><input type="hidden" name="action" value="save_license_concurrent_usage">
<input type="hidden" name="pool_id" value="<?= $licenseConcurrentWarning->poolId ?>">
<input type="hidden" name="usage_count" value="<?= $licenseConcurrentWarning->requestedCount ?>">
<input type="hidden" name="confirmed_previous" value="<?= $licenseConcurrentWarning->previousCount ?>">
<input type="hidden" name="confirmed_quantity" value="<?= $licenseConcurrentWarning->quantity ?>">
<input type="hidden" name="confirmed_requested" value="<?= $licenseConcurrentWarning->requestedCount ?>">
<button name="confirm_over_limit" value="1">Platzüberschreitung bestätigen und speichern</button>
<a href="/?lizenzen=1">Abbrechen</a></form></section>
<?php endif ?>
<?php if ($licenseAssignmentWarning !== null): ?>
<section role="alert">
<h3>Platzüberschreitung bestätigen</h3>
<?php foreach ($licensePoolRows as $warningPool): ?>
<?php if ((int) $warningPool['id'] === $licenseAssignmentWarning->poolId): ?>
<p>Lizenzbestand <?= (int) $warningPool['id'] ?>: <?= h($warningPool['product_name']) ?></p>
<?php break; endif ?><?php endforeach ?>
<?php $userWarning = $licenseAssignmentWarning instanceof LicenseUserCapacityException; ?>
<p>Für <?= h($userWarning ? $licenseAssignmentWarning->userName : $licenseAssignmentWarning->inventoryNumber) ?>
würde die Anzahl zugeordneter <?= $userWarning ? 'Benutzerkennungen' : 'Geräte' ?> von
<?= $licenseAssignmentWarning->assignedCount ?> auf <?= $licenseAssignmentWarning->assignedCount + 1 ?>
steigen. Gekauft sind <?= $licenseAssignmentWarning->quantity ?> Plätze.</p>
<form method="post" action="/?lizenzen=1">
<input type="hidden" name="csrf" value="<?= $csrf ?>"><input type="hidden" name="action" value="<?= $userWarning ? 'assign_license_user' : 'assign_license_device' ?>">
<input type="hidden" name="pool_id" value="<?= $licenseAssignmentWarning->poolId ?>">
<?php if ($userWarning): ?>
<input type="hidden" name="user_name" value="<?= h($licenseAssignmentWarning->userName) ?>">
<?php else: ?>
<input type="hidden" name="device_id" value="<?= $licenseAssignmentWarning->deviceId ?>">
<?php endif ?>
<input type="hidden" name="confirmed_count" value="<?= $licenseAssignmentWarning->assignedCount ?>">
<input type="hidden" name="confirmed_quantity" value="<?= $licenseAssignmentWarning->quantity ?>">
<button name="confirm_over_limit" value="1">Platzüberschreitung bestätigen und zuordnen</button>
<a href="/?lizenzen=1">Abbrechen</a></form></section>
<?php endif ?>
<form method="get" action="/">
<input type="hidden" name="lizenzen" value="1">
<label>Suche nach Produkt, Herausgeber, Lieferant, Vertragsreferenz<?= $licenseDeviceAssignmentsAvailable ? ', zugeordnetem Gerät (Inventarnummer oder Bezeichnung)' : '' ?><?= $licenseUserAssignmentsAvailable ? ' oder Benutzerkennung' : '' ?>
<input name="suche" maxlength="150" value="<?= h($licenseSearch) ?>"></label>
<label>Lizenzmodell <select name="modell">
<option value="">Alle Modelle</option>
<?php foreach (licenseModelLabels() as $model => $label): ?>
<option value="<?= h($model) ?>" <?= $licenseModelFilter === $model ? 'selected' : '' ?>><?= h($label) ?></option>
<?php endforeach ?></select></label>
<label>Status <select name="status">
<option value="">Alle Status</option>
<?php foreach (['active' => 'Aktiv', 'planned' => 'Geplant', 'expired' => 'Abgelaufen', 'disabled' => 'Stillgelegt', 'archived' => 'Archiviert'] as $statusValue => $statusLabel): ?>
<option value="<?= h($statusValue) ?>" <?= $licenseStatusFilter === $statusValue ? 'selected' : '' ?>><?= h($statusLabel) ?></option>
<?php endforeach ?></select></label>
<label>Ablauf ab <input type="date" name="ablauf_ab" value="<?= h($licenseExpiresFrom ?? '') ?>"></label>
<label>Ablauf bis <input type="date" name="ablauf_bis" value="<?= h($licenseExpiresTo ?? '') ?>"></label>
<label>Ablauf innerhalb von Tagen <input type="number" name="ablauf_in_tagen" min="0" max="9999" step="1" value="<?= h($licenseExpiresWithin) ?>"></label>
<p>Die Datumsfilter gelten für die neueste Laufzeit. „Ablauf innerhalb“ umfasst heute und den letzten angegebenen Tag, aber keine bereits abgelaufenen Bestände. Bestände ohne Ablaufdatum werden bei gesetztem Datumsfilter nicht angezeigt. Datumsfilter werden miteinander kombiniert.</p>
<label>Belegung <select name="belegung">
<option value="">Alle Belegungen</option>
<?php foreach (['free' => 'Freie Plätze', 'assigned' => 'Mindestens eine Zuordnung', 'over' => 'Platzanzahl überschritten'] as $value => $label): ?>
<option value="<?= h($value) ?>" <?= $licenseOccupancyFilter === $value ? 'selected' : '' ?>><?= h($label) ?></option>
<?php endforeach ?></select></label>
<p>Der Belegungsfilter berücksichtigt Geräte-, Benutzer- und Standortzuordnungen sowie erfasste Concurrent-Belegung. Standortlizenzen sind nur unter „Mindestens eine Zuordnung“ enthalten. Installationslizenzen und nicht erfasste Concurrent-Belegung werden nicht ausgewertet.</p>
<button>Suchen und filtern</button>
<?php if ($twoFactorComplete): ?><button name="lizenzexport" value="1">Gefilterte Bestände als CSV exportieren</button>
<?php else: ?><span>CSV-Export erst nach abgeschlossener 2FA verfügbar. <a href="/?profil=1">2FA einrichten</a>.</span><?php endif ?>
<a href="/?lizenzen=1">Filter zurücksetzen</a></form>
<p>Der CSV-Export erfordert eine abgeschlossene 2FA und wird protokolliert. Er enthält Bestandsmetadaten und die neueste Laufzeit, aber keine Schlüssel, Zuordnungen oder Bemerkungen; er ist keine Datensicherung.</p>
<?php if ($licenseKeyStorageAvailable && $canDisplayLicenseKeys): ?>
<form method="post" action="/?lizenzen=1">
<input type="hidden" name="csrf" value="<?= $csrf ?>"><input type="hidden" name="action" value="search_license_key">
<label>Lizenzschlüssel exakt suchen
<input type="password" name="license_key" maxlength="4096" autocomplete="off" autocapitalize="off" spellcheck="false" required></label>
<button>Exakt suchen</button></form>
<?php endif ?>
<?php if ($licenseKeySearchPoolIds !== null): ?>
<?php $matchingKeyPools = array_values(array_filter($licensePoolRows, static fn (array $pool): bool =>
    in_array((int) $pool['id'], $licenseKeySearchPoolIds, true))); ?>
<section role="status"><h3>Ergebnis der exakten Schlüsselsuche</h3>
<?php if ($licenseKeySearchPoolIds === []): ?>
<p>Kein aktiver Treffer gefunden. Der Schlüssel wurde nicht angezeigt.</p>
<?php elseif ($matchingKeyPools === []): ?>
<p>Der Treffer ist inzwischen nicht mehr verfügbar. Bitte erneut suchen.</p>
<?php else: ?>
<p>Passende Lizenzbestände; der Schlüssel wird nicht angezeigt.</p><ul>
<?php foreach ($matchingKeyPools as $matchingPool): ?>
<li><a href="#license-pool-<?= (int) $matchingPool['id'] ?>"><?= h($matchingPool['product_name']) ?>
(Bestand #<?= (int) $matchingPool['id'] ?>)</a></li>
<?php endforeach ?></ul>
<?php endif ?></section>
<?php endif ?>
<h3>Lizenzbestände</h3>
<?php if ($licensePoolRows === []): ?><p>Keine Lizenzbestände gefunden.</p><?php else: ?>
<div class="table-wrap"><table><thead><tr><th>Produkt</th><th>Modell</th><th>Plätze</th><th>Status</th>
<th>Lieferant</th><th>Gültigkeit</th><th>Kaufpreis</th><th>Vertragsreferenz</th><th>Aktionen</th></tr></thead><tbody>
<?php foreach ($licensePoolRows as $pool): ?>
<?php $poolStatusLabel = licensePoolStatusLabel($pool); ?>
<?php $poolAssignments = $licenseAssignmentsByPool[(int) $pool['id']] ?? []; ?>
<?php $poolUserAssignments = $licenseUserAssignmentsByPool[(int) $pool['id']] ?? []; ?>
<?php $poolConcurrentUsage = $licenseConcurrentUsageByPool[(int) $pool['id']] ?? null; ?>
<?php $poolReminder = $licenseExpiryReminderSettingsByPool[(int) $pool['id']] ?? null; ?>
<tr id="license-pool-<?= (int) $pool['id'] ?>"><td><?= h($pool['product_name'] . ($pool['publisher'] !== '' ? ' – ' . $pool['publisher'] : '')) ?></td>
<td><?= h(licenseModelLabels()[$pool['license_model']] ?? $pool['license_model']) ?></td>
<td><?= $pool['purchased_quantity'] === null ? 'Unbegrenzt' : h((string) $pool['purchased_quantity']) ?>
<?php if ($licenseDeviceAssignmentsAvailable && $pool['license_model'] === 'device'): ?>
<br><?= count($poolAssignments) ?> zugeordnet,
<?php $remaining = (int) $pool['purchased_quantity'] - count($poolAssignments); ?>
<?= $remaining >= 0 ? $remaining . ' frei' : abs($remaining) . ' überzählig' ?>
<?php elseif ($licenseUserAssignmentsAvailable && $pool['license_model'] === 'user'): ?>
<br><?= count($poolUserAssignments) ?> zugeordnet,
<?php $remaining = (int) $pool['purchased_quantity'] - count($poolUserAssignments); ?>
<?= $remaining >= 0 ? $remaining . ' frei' : abs($remaining) . ' überzählig' ?>
<?php elseif ($licenseConcurrentUsageAvailable && $pool['license_model'] === 'concurrent'): ?>
<?php if ($poolConcurrentUsage === null): ?><br>Belegung unbekannt<?php else: ?>
<br><?= (int) $poolConcurrentUsage['usage_count'] ?> manuell erfasst,
<?php $remaining = (int) $pool['purchased_quantity'] - (int) $poolConcurrentUsage['usage_count']; ?>
<?= $remaining >= 0 ? $remaining . ' frei' : abs($remaining) . ' überzählig' ?>
<?php endif ?>
<?php endif ?></td>
<td><?= h($poolStatusLabel) ?></td>
<td><?= h($pool['supplier']) ?></td>
<td><?php if ($pool['valid_from'] === null): ?>Keine Laufzeit erfasst<?php else: ?>
<?= h($pool['valid_from']) ?> – <?= h($pool['expires_on'] ?? 'ohne Ablaufdatum') ?>
<?php if ($pool['renewal_cycle'] !== null): ?>
(<?= h(['manual' => 'manuell', 'monthly' => 'monatlich', 'annual' => 'jährlich', 'other' => 'sonstiger'][$pool['renewal_cycle']] ?? $pool['renewal_cycle']) ?>)
<?php endif ?>
<?php endif ?></td>
<td><?= $pool['purchase_price'] === null ? '—' : h(number_format((float) $pool['purchase_price'], 2, ',', '.')) ?></td>
<td><?= h($pool['contract_reference']) ?></td><td>
<?php $poolPeriods = $licensePeriodsByPool[(int) $pool['id']] ?? []; ?>
<?php if ($canReadDocumentation): ?>
<details><summary>Verknüpfte Dokumente</summary>
<?php if (!$licenseDocumentationLinksAvailable): ?>
<p>Dokumentverknüpfungen sind noch nicht eingerichtet.</p>
<?php elseif (($licenseDocumentationByPool[(int) $pool['id']] ?? []) === []): ?>
<p>Keine zugänglichen Dokumente verknüpft.</p>
<?php else: ?><ul>
<?php foreach ($licenseDocumentationByPool[(int) $pool['id']] as $linkedDocument): ?>
<li><a href="/?dokumentation=1&amp;dokument=<?= (int) $linkedDocument['id'] ?>"><?= h($linkedDocument['title']) ?></a>
<?= $linkedDocument['archived_at'] !== null ? ' · Archiviert' : '' ?>
<?= $linkedDocument['is_restricted'] ? ' · Eingeschränkt' : '' ?></li>
<?php endforeach ?></ul><?php endif ?></details>
<?php endif ?>
<?php if ($licenseExpiryRemindersAvailable && $canManageLicenses): ?>
<details><summary>Ablaufhinweis<?= $poolReminder === null ? ' einrichten' : ' bearbeiten' ?></summary>
<p>Der Hinweis erscheint im Dashboard der ausgewählten aktiven Konten mit Inventar-Leserecht. Es wird keine E-Mail versendet.</p>
<?php if ($pool['status'] !== 'archived'): ?>
<form method="post" action="/?lizenzen=1">
<input type="hidden" name="csrf" value="<?= $csrf ?>"><input type="hidden" name="action" value="save_license_expiry_reminder">
<input type="hidden" name="pool_id" value="<?= (int) $pool['id'] ?>">
<label>Vorlaufzeit in Tagen <input type="number" name="lead_days" min="0" max="9999" step="1"
value="<?= h((string) ($poolReminder['lead_days'] ?? 30)) ?>" required></label>
<fieldset><legend>Empfänger</legend>
<?php if ($licenseExpiryRecipientRows === []): ?><p>Es gibt keine aktiven Konten mit Inventar-Leserecht.</p><?php endif ?>
<?php foreach ($licenseExpiryRecipientRows as $recipient): ?>
<label><input type="checkbox" name="recipient_ids[]" value="<?= (int) $recipient['id'] ?>"
<?= in_array((int) $recipient['id'], $poolReminder['recipients'] ?? [], true) ? 'checked' : '' ?>>
<?= h($recipient['username']) ?></label>
<?php endforeach ?></fieldset>
<button <?= $licenseExpiryRecipientRows === [] ? 'disabled' : '' ?>>Ablaufhinweis speichern</button></form>
<?php endif ?>
<?php if ($poolReminder !== null): ?>
<form method="post" action="/?lizenzen=1">
<input type="hidden" name="csrf" value="<?= $csrf ?>"><input type="hidden" name="action" value="clear_license_expiry_reminder">
<input type="hidden" name="pool_id" value="<?= (int) $pool['id'] ?>">
<label><input type="checkbox" name="confirm_clear_reminder" value="1" required> Ablaufhinweis entfernen bestätigen</label>
<button>Hinweis entfernen</button></form>
<?php endif ?></details>
<?php endif ?>
<?php if ($licenseConcurrentUsageAvailable && $pool['license_model'] === 'concurrent'): ?>
<details><summary>Manuelle Concurrent-Belegung</summary>
<p>Keine Live-Überwachung. <?= $poolConcurrentUsage === null ? 'Belegung nicht erfasst.' : 'Zuletzt erfasst: ' . h($poolConcurrentUsage['updated_at']) . ' (UTC).' ?></p>
<?php if ($canManageLicenses && $pool['status'] === 'active'): ?>
<form method="post" action="/?lizenzen=1">
<input type="hidden" name="csrf" value="<?= $csrf ?>"><input type="hidden" name="action" value="save_license_concurrent_usage">
<input type="hidden" name="pool_id" value="<?= (int) $pool['id'] ?>">
<label>Manuell erfasste Belegung <input type="number" name="usage_count" min="0" max="999999999" step="1" required
value="<?= $poolConcurrentUsage === null ? '' : (int) $poolConcurrentUsage['usage_count'] ?>"></label>
<button>Belegung speichern</button></form>
<?php endif ?>
<?php if ($canManageLicenses && $poolConcurrentUsage !== null): ?>
<form method="post" action="/?lizenzen=1">
<input type="hidden" name="csrf" value="<?= $csrf ?>"><input type="hidden" name="action" value="clear_license_concurrent_usage">
<input type="hidden" name="pool_id" value="<?= (int) $pool['id'] ?>">
<label><input type="checkbox" name="confirm_clear" value="1" required> Entfernen bestätigen</label>
<button>Belegung auf unbekannt setzen</button></form>
<?php endif ?></details>
<?php endif ?>
<?php if ($poolPeriods !== []): ?><details><summary>Laufzeitverlauf (<?= count($poolPeriods) ?>)</summary>
<ul><?php foreach ($poolPeriods as $period): ?><li><?= h($period['valid_from']) ?> – <?= h($period['expires_on'] ?? 'ohne Ablaufdatum') ?>
(<?= h(['manual' => 'manuell', 'monthly' => 'monatlich', 'annual' => 'jährlich', 'other' => 'sonstiger'][$period['renewal_cycle']] ?? $period['renewal_cycle']) ?>)</li><?php endforeach ?></ul></details><?php endif ?>
<?php if ($licenseDeviceAssignmentsAvailable && in_array($pool['license_model'], ['device', 'site'], true)): ?>
<details><summary>Gerätezuordnungen (<?= count($poolAssignments) ?>)</summary>
<?php if ($poolAssignments === []): ?><p>Keine Geräte zugeordnet.</p><?php else: ?>
<ul><?php foreach ($poolAssignments as $assignment): ?>
<li><a href="/?id=<?= (int) $assignment['device_id'] ?>"><?= h($assignment['inventory_number']) ?></a>
<?= $assignment['designation'] !== '' ? ' – ' . h($assignment['designation']) : '' ?>
<?php if ($canManageLicenses): ?>
<form method="post" action="/?lizenzen=1">
<input type="hidden" name="csrf" value="<?= $csrf ?>"><input type="hidden" name="action" value="unassign_license_device">
<input type="hidden" name="pool_id" value="<?= (int) $pool['id'] ?>">
<input type="hidden" name="assignment_id" value="<?= (int) $assignment['id'] ?>">
<label><input type="checkbox" name="confirm_unassign" value="1" required> Entfernen bestätigen</label>
<button>Zuordnung entfernen</button></form>
<?php endif ?></li><?php endforeach ?></ul><?php endif ?>
<?php if ($canManageLicenses && $pool['status'] === 'active'): ?>
<?php if ($licenseAssignmentDevices === []): ?><p>Es sind keine Geräte vorhanden.</p><?php else: ?>
<form method="post" action="/?lizenzen=1">
<input type="hidden" name="csrf" value="<?= $csrf ?>"><input type="hidden" name="action" value="assign_license_device">
<input type="hidden" name="pool_id" value="<?= (int) $pool['id'] ?>">
<label>Gerät <select name="device_id" required><option value="">Bitte auswählen</option>
<?php foreach ($licenseAssignmentDevices as $assignmentDevice): ?>
<option value="<?= (int) $assignmentDevice['id'] ?>"><?= h($assignmentDevice['inventory_number']
    . ($assignmentDevice['designation'] !== '' ? ' – ' . $assignmentDevice['designation'] : '')) ?></option>
<?php endforeach ?></select></label><button>Gerät zuordnen</button></form>
<?php endif ?><?php endif ?></details>
<?php endif ?>
<?php if ($licenseUserAssignmentsAvailable && $pool['license_model'] === 'user'): ?>
<details><summary>Benutzerzuordnungen (<?= count($poolUserAssignments) ?>)</summary>
<?php if ($poolUserAssignments === []): ?><p>Keine Benutzerkennungen zugeordnet.</p><?php else: ?>
<ul><?php foreach ($poolUserAssignments as $assignment): ?>
<li><?= h($assignment['user_name']) ?>
<?php if ($canManageLicenses): ?>
<form method="post" action="/?lizenzen=1">
<input type="hidden" name="csrf" value="<?= $csrf ?>"><input type="hidden" name="action" value="unassign_license_user">
<input type="hidden" name="pool_id" value="<?= (int) $pool['id'] ?>">
<input type="hidden" name="assignment_id" value="<?= (int) $assignment['id'] ?>">
<label><input type="checkbox" name="confirm_unassign" value="1" required> Entfernen bestätigen</label>
<button>Zuordnung entfernen</button></form>
<?php endif ?></li><?php endforeach ?></ul><?php endif ?>
<?php if ($canManageLicenses && $pool['status'] === 'active'): ?>
<form method="post" action="/?lizenzen=1">
<input type="hidden" name="csrf" value="<?= $csrf ?>"><input type="hidden" name="action" value="assign_license_user">
<input type="hidden" name="pool_id" value="<?= (int) $pool['id'] ?>">
<label>Schulischer Anmeldename <input name="user_name" maxlength="150" required></label>
<button>Benutzerkennung zuordnen</button></form>
<?php endif ?></details>
<?php endif ?>
<?php if ($licenseKeyStorageAvailable): ?>
<?php $poolKeyRecords = $licenseKeyRecordsByPool[(int) $pool['id']] ?? []; ?>
<?php $activeKeyCount = count(array_filter($poolKeyRecords, static fn (array $record): bool => $record['status'] === 'active')); ?>
<details><summary>Lizenzschlüssel (<?= $activeKeyCount ?> aktiv)</summary>
<?php if ($poolKeyRecords === []): ?><p>Keine Schlüssel hinterlegt.</p><?php else: ?>
<ul><?php foreach ($poolKeyRecords as $keyRecord): ?>
<li>Schlüssel, gespeichert am <?= h($keyRecord['created_at']) ?> –
<?= $keyRecord['status'] === 'active' ? 'aktiv' : 'widerrufen am ' . h($keyRecord['revoked_at'] ?? '') ?>
<?php if ($keyRecord['status'] === 'active' && $pool['status'] !== 'archived' && $canDisplayLicenseKeys): ?>
<form method="post" action="/?lizenzen=1">
<input type="hidden" name="csrf" value="<?= $csrf ?>"><input type="hidden" name="action" value="show_license_key">
<input type="hidden" name="key_id" value="<?= h((string) $keyRecord['id']) ?>">
<button>Schlüssel anzeigen</button></form>
<?php endif ?>
<?php if ($keyRecord['status'] === 'active' && $canManageLicenses): ?>
<form method="post" action="/?lizenzen=1">
<input type="hidden" name="csrf" value="<?= $csrf ?>"><input type="hidden" name="action" value="revoke_license_key">
<input type="hidden" name="pool_id" value="<?= h((string) $pool['id']) ?>">
<input type="hidden" name="key_id" value="<?= h((string) $keyRecord['id']) ?>">
<label><input type="checkbox" name="confirm_revoke" value="1" required> Widerruf bestätigen</label>
<button>Widerrufen</button></form>
<?php endif ?></li><?php endforeach ?></ul><?php endif ?>
<?php if ($canManageLicenses && $pool['status'] !== 'archived'): ?>
<form method="post" action="/?lizenzen=1" autocomplete="off">
<input type="hidden" name="csrf" value="<?= $csrf ?>"><input type="hidden" name="action" value="store_license_key">
<input type="hidden" name="pool_id" value="<?= h((string) $pool['id']) ?>">
<label>Lizenzschlüssel <input type="password" name="license_key" maxlength="4096" autocomplete="off" autocapitalize="off" spellcheck="false" required></label>
<button>Verschlüsselt speichern</button></form>
<?php endif ?></details>
<?php endif ?>
<?php if ($canManageLicenses): ?>
<?php if ($pool['status'] !== 'archived'): ?>
<details><summary>Bearbeiten</summary>
<form method="post" action="/?lizenzen=1">
<input type="hidden" name="csrf" value="<?= $csrf ?>"><input type="hidden" name="action" value="save_license_pool">
<input type="hidden" name="pool_id" value="<?= h((string) $pool['id']) ?>">
<label>Produkt <select name="product_id" required><?php foreach ($licenseProductRows as $product): ?>
<option value="<?= h((string) $product['id']) ?>" <?= (int) $product['id'] === (int) $pool['product_id'] ? 'selected' : '' ?>>
<?= h($product['name'] . ($product['publisher'] !== '' ? ' – ' . $product['publisher'] : '')) ?></option>
<?php endforeach ?></select></label>
<label>Lizenzmodell <select name="license_model" required>
<?php foreach (licenseModelLabels() as $model => $label): ?>
<option value="<?= h($model) ?>" <?= $pool['license_model'] === $model ? 'selected' : '' ?>><?= h($label) ?></option>
<?php endforeach ?></select></label>
<label>Gekaufte Platzzahl (bei Standortlizenz leer lassen)
<input name="purchased_quantity" inputmode="numeric" pattern="[1-9][0-9]{0,8}" value="<?= h($pool['purchased_quantity'] === null ? '' : (string) $pool['purchased_quantity']) ?>"></label>
<label>Lieferant <input name="supplier" maxlength="150" value="<?= h($pool['supplier']) ?>"></label>
<label>Kaufdatum <input type="date" name="purchase_date" value="<?= h($pool['purchase_date'] ?? '') ?>"></label>
<label>Kaufpreis <input name="purchase_price" inputmode="decimal" value="<?= h($pool['purchase_price'] ?? '') ?>"></label>
<label>Vertragsreferenz <input name="contract_reference" maxlength="100" value="<?= h($pool['contract_reference']) ?>"></label>
<label>Notizen <textarea name="license_notes" maxlength="2000"><?= h($pool['notes']) ?></textarea></label>
<label>Status <select name="status"><option value="active" <?= $pool['status'] === 'active' ? 'selected' : '' ?>>Aktiv</option>
<option value="disabled" <?= $pool['status'] === 'disabled' ? 'selected' : '' ?>>Stillgelegt</option></select></label>
<button>Lizenzbestand speichern</button></form></details>
<?php endif ?>
<?php if ($pool['status'] !== 'archived'): ?>
<details><summary>Laufzeit ergänzen</summary><form method="post" action="/?lizenzen=1">
<input type="hidden" name="csrf" value="<?= $csrf ?>"><input type="hidden" name="action" value="append_license_period">
<input type="hidden" name="pool_id" value="<?= h((string) $pool['id']) ?>">
<label>Gültig ab <input type="date" name="valid_from" required></label>
<label>Ablaufdatum <input type="date" name="expires_on"></label>
<label>Verlängerung <select name="renewal_cycle"><option value="manual">Manuell</option><option value="monthly">Monatlich</option>
<option value="annual">Jährlich</option><option value="other">Sonstiger Rhythmus</option></select></label>
<button>Laufzeit ergänzen</button></form></details>
<form method="post" action="/?lizenzen=1" class="delete-setting">
<input type="hidden" name="csrf" value="<?= $csrf ?>"><input type="hidden" name="action" value="archive_license_pool">
<input type="hidden" name="pool_id" value="<?= h((string) $pool['id']) ?>">
<label><input type="checkbox" name="confirm_archive" value="1" required> Archivieren bestätigen</label><button>Archivieren</button></form>
<?php endif ?>
<?php endif ?></td></tr>
<?php endforeach ?></tbody></table></div><?php endif ?>
<?php if ($canManageLicenses): ?>
<h3>Lizenzbestand erfassen</h3>
<?php $activeProducts = array_values(array_filter($licenseProductRows, static fn (array $product): bool => (bool) $product['active'])); ?>
<?php if ($activeProducts === []): ?><p>Lege zuerst ein aktives Softwareprodukt an.</p>
<?php else: ?><form method="post" action="/?lizenzen=1">
<input type="hidden" name="csrf" value="<?= $csrf ?>"><input type="hidden" name="action" value="save_license_pool">
<label>Softwareprodukt <select name="product_id" required><?php foreach ($activeProducts as $product): ?>
<option value="<?= h((string) $product['id']) ?>"><?= h($product['name'] . ($product['publisher'] !== '' ? ' – ' . $product['publisher'] : '')) ?></option>
<?php endforeach ?></select></label>
<label>Lizenzmodell <select name="license_model" required><?php foreach (licenseModelLabels() as $model => $label): ?>
<option value="<?= h($model) ?>"><?= h($label) ?></option><?php endforeach ?></select></label>
<label>Gekaufte Platzzahl (bei Standortlizenz leer lassen)
<input name="purchased_quantity" inputmode="numeric" pattern="[1-9][0-9]{0,8}"></label>
<label>Lieferant <input name="supplier" maxlength="150"></label>
<label>Kaufdatum <input type="date" name="purchase_date"></label>
<label>Kaufpreis <input name="purchase_price" inputmode="decimal"></label>
<label>Vertragsreferenz <input name="contract_reference" maxlength="100"></label>
<label>Notizen <textarea name="license_notes" maxlength="2000"></textarea></label>
<label>Status <select name="status"><option value="active">Aktiv</option><option value="disabled">Stillgelegt</option></select></label>
<button>Lizenzbestand erfassen</button></form><?php endif ?>
<h3>Softwareprodukte</h3>
<form method="post" action="/?lizenzen=1">
<input type="hidden" name="csrf" value="<?= $csrf ?>"><input type="hidden" name="action" value="save_license_product">
<label>Produktname <input name="product_name" maxlength="150" required></label>
<label>Herausgeber <input name="publisher" maxlength="150"></label>
<label>Notizen <textarea name="product_notes" maxlength="2000"></textarea></label>
<label><input type="checkbox" name="active" value="1" checked> Aktiv</label><button>Produkt anlegen</button></form>
<?php endif ?>
<?php if (!$canManageLicenses): ?><h3>Softwareprodukte</h3><?php endif ?>
<div class="table-wrap"><table><thead><tr><th>Produkt</th><th>Herausgeber</th><th>Status</th>
<?php if ($canReadDocumentation): ?><th>Dokumente</th><?php endif ?>
<?php if ($canManageLicenses): ?><th>Verwaltung</th><?php endif ?></tr></thead><tbody>
<?php foreach ($licenseProductRows as $product): ?>
<tr id="software-product-<?= (int) $product['id'] ?>"><td><?= h($product['name']) ?></td><td><?= h($product['publisher']) ?></td><td><?= $product['active'] ? 'Aktiv' : 'Inaktiv' ?></td>
<?php if ($canReadDocumentation): ?><td>
<?php if (!$productDocumentationLinksAvailable): ?>
<span>Dokumentverknüpfungen sind noch nicht eingerichtet.</span>
<?php elseif (($productDocumentationByProduct[(int) $product['id']] ?? []) === []): ?>
<span>Keine zugänglichen Dokumente.</span>
<?php else: ?><ul>
<?php foreach ($productDocumentationByProduct[(int) $product['id']] as $linkedDocument): ?>
<li><a href="/?dokumentation=1&amp;dokument=<?= (int) $linkedDocument['id'] ?>"><?= h($linkedDocument['title']) ?></a>
<?= $linkedDocument['archived_at'] !== null ? ' · Archiviert' : '' ?>
<?= $linkedDocument['is_restricted'] ? ' · Eingeschränkt' : '' ?></li>
<?php endforeach ?></ul><?php endif ?></td><?php endif ?>
<?php if ($canManageLicenses): ?><td><details><summary>Bearbeiten</summary><form method="post" action="/?lizenzen=1">
<input type="hidden" name="csrf" value="<?= $csrf ?>"><input type="hidden" name="action" value="save_license_product">
<input type="hidden" name="product_id" value="<?= h((string) $product['id']) ?>">
<label>Produktname <input name="product_name" maxlength="150" value="<?= h($product['name']) ?>" required></label>
<label>Herausgeber <input name="publisher" maxlength="150" value="<?= h($product['publisher']) ?>"></label>
<label>Notizen <textarea name="product_notes" maxlength="2000"><?= h($product['notes']) ?></textarea></label>
<label><input type="checkbox" name="active" value="1" <?= $product['active'] ? 'checked' : '' ?>> Aktiv</label><button>Produkt speichern</button>
</form></details></td><?php endif ?></tr>
<?php endforeach ?></tbody></table></div>
<?php endif ?>
<?php endif ?>
<?php if (isset($_GET['profil'])): ?>
<h2>Profileinstellungen</h2>
<h3>Zwei-Faktor-Anmeldung</h3>
<?php if ($user['totp_secret'] === null): ?>
<form method="post"><input type="hidden" name="csrf" value="<?= $csrf ?>"><input type="hidden" name="action" value="begin_two_factor"><button>2FA einrichten</button></form>
<?php else: ?><p>Die Zwei-Faktor-Anmeldung ist eingerichtet.</p><?php endif ?>
<?php if (isset($_GET['passwort_geaendert'])): ?><p role="status">Das Passwort wurde geändert.</p><?php endif ?>
<form method="post" action="/?profil=1">
<input type="hidden" name="csrf" value="<?= $csrf ?>"><input type="hidden" name="action" value="change_password">
<label>Bisheriges Passwort <input type="password" name="current_password" required autocomplete="current-password"></label>
<label>Neues Passwort <input type="password" name="new_password" required autocomplete="new-password"></label>
<label>Neues Passwort wiederholen <input type="password" name="confirm_password" required autocomplete="new-password"></label>
<p>Das neue Passwort muss 12 bis 72 Bytes lang sein.</p><button>Passwort ändern</button></form>
<?php endif ?>
<?php if ($user['can_manage_users'] && isset($_GET['konten'])): ?>
<h2>Benutzerkonten</h2>
<?php if (isset($_GET['erstellt'])): ?><p role="status">Benutzerkonto angelegt.</p><?php endif ?>
<?php if (isset($_GET['deaktiviert'])): ?><p role="status">Benutzerkonto deaktiviert; Berechtigungen entzogen und Sitzungen ungültig gemacht.</p><?php endif ?>
<form method="post" action="/?konten=1">
<input type="hidden" name="csrf" value="<?= $csrf ?>"><input type="hidden" name="action" value="create_user">
<label>Benutzername <input name="new_username" maxlength="100" required autocomplete="off"></label>
<label>Passwort <input type="password" name="new_password" required autocomplete="new-password"></label>
<label>Passwort wiederholen <input type="password" name="confirm_password" required autocomplete="new-password"></label>
<label><input type="checkbox" name="can_manage_users" value="1"> Benutzerkonten anlegen (Administration)</label>
<label><input type="checkbox" name="can_manage_inventory_settings" value="1"> Inventareinstellungen verwalten</label>
<?php if ($inventoryAccessPermissionsAvailable): ?>
<label><input type="checkbox" name="can_read_inventory" value="1"> Geräteübersicht und Gerätedetails ansehen</label>
<label><input type="checkbox" name="can_edit_inventory" value="1"> Geräte anlegen und bearbeiten (schließt Leserecht ein)</label>
<?php endif ?>
<?php if ($licensePermissionsAvailable): ?>
<label><input type="checkbox" name="can_manage_licenses" value="1"> Lizenzbestände verwalten</label>
<label><input type="checkbox" name="can_view_license_keys" value="1"> Lizenzschlüssel im Klartext ansehen</label>
<p>Die Klartextanzeige benötigt dieses separate Recht und eine abgeschlossene 2FA. Administratoren erhalten die Rechte nicht automatisch.</p>
<?php endif ?>
<?php if ($ticketPermissionAvailable): ?>
<label><input type="checkbox" name="can_manage_tickets" value="1"> Interne Tickets verwalten</label>
<?php endif ?>
<?php if ($documentationAccessAvailable): ?>
<label><input type="checkbox" name="can_manage_documentation" value="1"> IT-Dokumentation erstellen und bearbeiten</label>
<label><input type="checkbox" name="can_read_restricted_documents" value="1"> Eingeschränkte Dokumente lesen</label>
<p>Der Zugriff auf eingeschränkte Dokumente erfordert zusätzlich IT-Gruppenmitgliedschaft und abgeschlossene 2FA.</p>
<?php endif ?>
<label>2FA-Profil <select name="two_factor_profile"><option value="it_team">IT-Team</option><option value="read_only">Lesend</option></select></label>
<p>Neue Konten erhalten standardmäßig weder Inventarzugriff noch Lizenzrechte. Passwörter müssen 12 bis 72 Bytes lang sein.</p>
<button>Benutzerkonto anlegen</button></form>
<?php if (!$inventoryAccessPermissionsAvailable): ?>
<p class="error">Inventarberechtigungen sind nicht eingerichtet. Neue Konten erhalten keinen Inventarzugriff; Rechte können erst nach der Migration vergeben werden.</p>
<?php endif ?>
<?php if (!$licensePermissionsAvailable): ?>
<p class="error">Lizenzberechtigungen sind nicht eingerichtet. Rechte können erst nach der vorgesehenen Migration vergeben werden.</p>
<?php endif ?>
<?php if (!$ticketPermissionAvailable): ?>
<p class="error">Ticketberechtigungen sind nicht eingerichtet. Die Ticketmigration muss zuerst im Wartungsmodus ausgeführt werden.</p>
<?php endif ?>
<?php if (!$documentationAccessAvailable): ?>
<p class="error">Dokumentationsrechte und die IT-Zielgruppe sind noch nicht eingerichtet. Die Dokumentationsmigration muss zuerst im Wartungsmodus ausgeführt werden.</p>
<?php endif ?>
<?php if ($adminCountWithTwoFactor < 2): ?><p class="error">Für die Produktivfreigabe sind mindestens zwei aktive persönliche Administratorkonten mit 2FA erforderlich.</p><?php endif ?>
<h3>2FA-Pflicht nach Profil</h3><p>Profile vergeben keine fachlichen Rechte. Für Administratoren ist 2FA immer verpflichtend. Neue Pflichten gelten bei der nächsten Anmeldung.</p>
<?php foreach ($profiles as $profile): ?><form method="post">
<input type="hidden" name="csrf" value="<?= $csrf ?>"><input type="hidden" name="action" value="set_two_factor_required">
<input type="hidden" name="two_factor_profile" value="<?= h($profile['profile']) ?>">
<label><input type="checkbox" name="required" value="1" <?= $profile['required'] ? 'checked' : '' ?>> <?= $profile['profile'] === 'it_team' ? 'IT-Team' : 'Lesend' ?>: 2FA verpflichtend</label>
<button>Pflicht speichern</button></form><?php endforeach ?>
<table><thead><tr><th>Benutzername</th><th>Administration</th><th>Inventareinstellungen</th>
<?php if ($inventoryAccessPermissionsAvailable): ?><th>Inventarzugriff</th><?php endif ?>
<?php if ($licensePermissionsAvailable): ?><th>Lizenzrechte</th><?php endif ?>
<?php if ($ticketPermissionAvailable): ?><th>Ticketrecht</th><?php endif ?>
<?php if ($documentationAccessAvailable): ?><th>Dokumentationsrechte</th><th>Dokumentationszielgruppe</th><?php endif ?>
<th>2FA-Profil und Status</th><th>Status</th></tr></thead><tbody>
<?php foreach ($accounts as $account): ?><tr><td><?= h($account['username']) ?></td>
<td><?= $account['can_manage_users'] ? 'Ja' : 'Nein' ?></td><td>
<form method="post"><input type="hidden" name="csrf" value="<?= $csrf ?>"><input type="hidden" name="action" value="set_inventory_settings_permission">
<input type="hidden" name="account_id" value="<?= (int) $account['id'] ?>">
<label><input type="checkbox" name="can_manage_inventory_settings" value="1" <?= $account['can_manage_inventory_settings'] ? 'checked' : '' ?>> Separates Recht</label>
<?php if ($account['can_manage_users']): ?><p>Administration hat unabhängig davon Zugriff.</p><?php endif ?>
<button>Recht speichern</button></form></td>
<?php if ($inventoryAccessPermissionsAvailable): ?><td><form method="post">
<input type="hidden" name="csrf" value="<?= $csrf ?>"><input type="hidden" name="action" value="set_inventory_access_permissions">
<input type="hidden" name="account_id" value="<?= (int) $account['id'] ?>">
<label><input type="checkbox" name="can_read_inventory" value="1" <?= $account['can_read_inventory'] ? 'checked' : '' ?>> Leserecht</label>
<label><input type="checkbox" name="can_edit_inventory" value="1" <?= $account['can_edit_inventory'] ? 'checked' : '' ?>> Änderungsrecht</label>
<button>Recht speichern</button></form></td><?php endif ?>
<?php if ($licensePermissionsAvailable): ?><td><form method="post">
<input type="hidden" name="csrf" value="<?= $csrf ?>"><input type="hidden" name="action" value="set_license_permissions">
<input type="hidden" name="account_id" value="<?= (int) $account['id'] ?>">
<label><input type="checkbox" name="can_manage_licenses" value="1" <?= $account['can_manage_licenses'] ? 'checked' : '' ?>> Bestände verwalten</label>
<label><input type="checkbox" name="can_view_license_keys" value="1" <?= $account['can_view_license_keys'] ? 'checked' : '' ?>> Schlüssel im Klartext anzeigen</label>
<p>Klartextanzeige erfordert abgeschlossene 2FA; Administration gewährt kein automatisches Schlüsselrecht.</p>
<button>Rechte speichern</button></form></td><?php endif ?>
<?php if ($ticketPermissionAvailable): ?><td><form method="post">
<input type="hidden" name="csrf" value="<?= $csrf ?>"><input type="hidden" name="action" value="set_ticket_permission">
<input type="hidden" name="account_id" value="<?= (int) $account['id'] ?>">
<label><input type="checkbox" name="can_manage_tickets" value="1" <?= $account['can_manage_tickets'] ? 'checked' : '' ?>> Interne Tickets verwalten</label>
<button>Recht speichern</button></form></td><?php endif ?>
<?php if ($documentationAccessAvailable): ?><td><form method="post">
<input type="hidden" name="csrf" value="<?= $csrf ?>"><input type="hidden" name="action" value="set_documentation_permissions">
<input type="hidden" name="account_id" value="<?= (int) $account['id'] ?>">
<label><input type="checkbox" name="can_manage_documentation" value="1" <?= $account['can_manage_documentation'] ? 'checked' : '' ?>> Erstellen und bearbeiten</label>
<label><input type="checkbox" name="can_read_restricted_documents" value="1" <?= $account['can_read_restricted_documents'] ? 'checked' : '' ?>> Eingeschränkt lesen</label>
<p>Eingeschränkt lesen erfordert zusätzlich IT-Gruppenmitgliedschaft und abgeschlossene 2FA.</p>
<button>Rechte speichern</button></form></td>
<td><form method="post">
<input type="hidden" name="csrf" value="<?= $csrf ?>"><input type="hidden" name="action" value="set_documentation_group_membership">
<input type="hidden" name="account_id" value="<?= (int) $account['id'] ?>">
<label><input type="checkbox" name="member" value="1" <?= in_array((int) $account['id'], $documentationGroupMemberIds, true) ? 'checked' : '' ?>> Mitglied der Zielgruppe IT</label>
<button>Mitgliedschaft speichern</button></form></td><?php endif ?>
<td><form method="post"><input type="hidden" name="csrf" value="<?= $csrf ?>"><input type="hidden" name="action" value="set_two_factor_profile">
<input type="hidden" name="account_id" value="<?= (int) $account['id'] ?>">
<label>2FA-Profil <select name="two_factor_profile"><option value="it_team" <?= $account['two_factor_profile'] === 'it_team' ? 'selected' : '' ?>>IT-Team</option>
<option value="read_only" <?= $account['two_factor_profile'] === 'read_only' ? 'selected' : '' ?>>Lesend</option></select></label><button>Profil speichern</button></form>
<p><?= $account['has_two_factor'] ? '2FA eingerichtet' : '2FA nicht eingerichtet' ?></p>
<?php if ($account['has_two_factor'] && $account['active'] && (int) $account['id'] !== (int) $user['id']): ?>
<form method="post"><input type="hidden" name="csrf" value="<?= $csrf ?>"><input type="hidden" name="action" value="reset_two_factor">
<input type="hidden" name="account_id" value="<?= (int) $account['id'] ?>"><label><input type="checkbox" name="identity_checked" value="1" required> Identität persönlich geprüft</label>
<button>2FA zurücksetzen</button></form><?php endif ?></td>
<td><?= $account['active'] ? 'Aktiv' : 'Inaktiv' ?>
<?php if ($account['active'] && (int) $account['id'] !== (int) $user['id']): ?>
<form method="post">
<input type="hidden" name="csrf" value="<?= $csrf ?>"><input type="hidden" name="action" value="deactivate_user">
<input type="hidden" name="account_id" value="<?= (int) $account['id'] ?>">
<label><input type="checkbox" name="confirm_deactivation" value="1" required> Konto deaktivieren und Rechte entziehen</label>
<button>Deaktivieren</button></form>
<?php endif ?></td></tr><?php endforeach ?>
</tbody></table>
<?php endif ?>
<?php if (isset($_GET['protokoll']) && $user['can_manage_users']): ?>
<h2>Sicherheits- und Änderungsprotokoll</h2>
<p>Die letzten 100 Einträge. Die Integritätsprüfung umfasst die gesamte gespeicherte Ereigniskette.
Passwörter, Codes und Schlüssel werden nicht angezeigt.</p>
<?php if (!$auditRows): ?><p>Noch keine Ereignisse protokolliert.</p><?php else: ?>
<table><thead><tr><th>Zeit (UTC)</th><th>Ereignis</th><th>Auslösendes Konto</th><th>Betroffenes Konto</th><th>Objekt</th><th>Metadaten</th></tr></thead><tbody>
<?php foreach ($auditRows as $event): ?><tr>
<td><?= h($event['occurred_at']) ?></td>
<td><?= h(str_replace('_', ' ', $event['event_type'])) ?></td>
<td><?= $event['actor_id'] === null ? 'Unbekannt' : 'Konto ' . (int) $event['actor_id'] ?></td>
<td><?= $event['target_id'] === null ? '–' : 'Konto ' . (int) $event['target_id'] ?></td>
<td><?= h(($event['entity_type'] ?? '') . ($event['entity_id'] === null ? '' : ' ' . $event['entity_id'])) ?></td>
<td><code><?= h($event['details']) ?></code></td></tr><?php endforeach ?>
</tbody></table><?php endif ?>
<?php endif ?>
<?php if ($canManageInventorySettings && isset($_GET['inventareinstellungen'])): ?>
<h2>Inventareinstellungen</h2><p>Bereiche, Typen, Gruppen, Kategorien, Status, Zustände und Standorte verwalten.</p>
<nav class="page-actions" aria-label="Inventareinstellungen">
<a class="button" href="/?raeume=1">Räume</a>
<?php foreach (settingKinds() as $kind => $label): ?>
<a class="button" href="/?stammdaten=<?= h($kind) ?>"><?= h($label) ?></a>
<?php endforeach ?></nav>
<?php endif ?>
<?php if ($canManageInventorySettings && isset($_GET['raeume'])): ?>
<h2>Räume verwalten</h2>
<a class="button" href="/?inventareinstellungen=1">Zurück zu Inventareinstellungen</a>
<?php if (!$roomsAvailable): ?>
<p class="error">Die Raumverwaltung ist noch nicht eingerichtet. Bitte die Migrationshinweise beachten.</p>
<?php else:
    $roomSubmitted = $_SERVER['REQUEST_METHOD'] === 'POST' && ($_POST['action'] ?? '') === 'save_inventory_room' && $error !== '';
    $roomName = $roomSubmitted && is_string($_POST['name'] ?? null) ? $_POST['name'] : ($roomToEdit['name'] ?? '');
    $roomCode = $roomSubmitted && is_string($_POST['code'] ?? null) ? $_POST['code'] : ($roomToEdit['code'] ?? '');
?>
<p>Raumkürzel sind dauerhaft. Deaktivierte Räume bleiben erhalten und ihre Kürzel reserviert.</p>
<form method="post">
<input type="hidden" name="csrf" value="<?= $csrf ?>"><input type="hidden" name="action" value="save_inventory_room">
<input type="hidden" name="room_id" value="<?= $roomToEdit ? (int) $roomToEdit['id'] : '' ?>">
<label>Name <input name="name" maxlength="100" required value="<?= h($roomName) ?>"></label>
<label>Kürzel <input name="code" maxlength="3" required value="<?= h($roomCode) ?>" <?= $roomToEdit ? 'readonly' : '' ?>></label>
<p>Drei Buchstaben oder Ziffern, darunter mindestens eine Ziffer, zum Beispiel E01.</p>
<button><?= $roomToEdit ? 'Änderungen speichern' : 'Raum anlegen' ?></button>
<?php if ($roomToEdit): ?><a class="button" href="/?raeume=1">Abbrechen</a><?php endif ?>
</form>
<form method="get" action="/">
<input type="hidden" name="raeume" value="1">
<label>Raum suchen <input type="search" name="raumsuche" maxlength="100" value="<?= h($roomSearch) ?>"></label>
<button>Suchen</button><a href="/?raeume=1">Suche zurücksetzen</a>
</form>
<p>Die Suche berücksichtigt auch frühere Raumnamen.</p>
<table><thead><tr><th>Name</th><th>Kürzel</th><th>Status</th><th>Aktionen</th></tr></thead><tbody>
<?php foreach ($rooms as $room): ?><tr>
<td><?= h($room['name']) ?></td><td><?= h($room['code']) ?></td><td><?= $room['active'] ? 'Aktiv' : 'Deaktiviert' ?></td>
<td><a class="button" href="/?raeume=1&amp;edit=<?= (int) $room['id'] ?>">Bearbeiten</a>
<form method="post"><input type="hidden" name="csrf" value="<?= $csrf ?>">
<input type="hidden" name="action" value="set_inventory_room_active">
<input type="hidden" name="room_id" value="<?= (int) $room['id'] ?>">
<input type="hidden" name="active" value="<?= $room['active'] ? '0' : '1' ?>">
<button><?= $room['active'] ? 'Deaktivieren' : 'Wieder aktivieren' ?></button></form></td></tr>
<?php endforeach ?></tbody></table>
<?php if (!$rooms): ?><p>Keine passenden Räume gefunden.</p><?php endif ?>
<?php endif ?>
<?php endif ?>
<?php if ($canManageInventorySettings && $settingKind !== null):
    $label = settingKinds()[$settingKind];
    $submittedSetting = $_SERVER['REQUEST_METHOD'] === 'POST' && ($_POST['action'] ?? '') === 'save_inventory_setting' && $error !== '';
    $settingName = $submittedSetting && is_string($_POST['name'] ?? null) ? $_POST['name'] : ($settingToEdit['name'] ?? '');
    $settingCode = $submittedSetting && is_string($_POST['code'] ?? null) ? $_POST['code'] : ($settingToEdit['code'] ?? '');
    $settingType = $submittedSetting && is_string($_POST['type_id'] ?? null) ? $_POST['type_id'] : (string) ($settingToEdit['type_id'] ?? '');
?>
<h2><?= h($label) ?> verwalten</h2>
<a class="button" href="/?inventareinstellungen=1">Zurück zu Inventareinstellungen</a>
<?php if (!$additionalSettingsAvailable): ?>
<p class="error">Status-, Zustands- und Standorteinstellungen sind noch nicht eingerichtet. Bitte die Migrationshinweise beachten.</p>
<?php else: ?>
<?php if (in_array($settingKind, additionalSettingKinds(), true)): ?>
<p>Diese Einträge sind noch nicht mit Geräten verknüpft.</p>
<?php endif ?>
<form method="post">
<input type="hidden" name="csrf" value="<?= $csrf ?>"><input type="hidden" name="action" value="save_inventory_setting">
<input type="hidden" name="kind" value="<?= h($settingKind) ?>">
<input type="hidden" name="setting_id" value="<?= $settingToEdit ? (int) $settingToEdit['id'] : '' ?>">
<label>Name <input name="name" maxlength="100" required value="<?= h($settingName) ?>"></label>
<?php if ($settingKind === 'area' || $settingKind === 'type'): ?>
<label>Kürzel <input name="code" maxlength="<?= $settingKind === 'area' ? 12 : 2 ?>" required value="<?= h($settingCode) ?>"></label>
<p><?= $settingKind === 'area' ? '2 bis 12 Buchstaben oder Ziffern, z. B. LNB oder E01.' : 'Genau zwei Buchstaben, z. B. PC oder MO.' ?></p>
<?php elseif ($settingKind === 'category'): ?>
<label>Typ <select name="type_id" required><option value="">Bitte auswählen</option>
<?php foreach ($settingLists['type'] as $type): ?><option value="<?= (int) $type['id'] ?>" <?= $settingType === (string) $type['id'] ? 'selected' : '' ?>><?= h($type['name'] . ' (' . $type['code'] . ')') ?></option><?php endforeach ?>
</select></label>
<?php endif ?>
<button><?= $settingToEdit ? 'Änderungen speichern' : h($label) . ' anlegen' ?></button>
<?php if ($settingToEdit): ?><a class="button" href="/?stammdaten=<?= h($settingKind) ?>">Abbrechen</a><?php endif ?>
</form>
<table><thead><tr><th>Name</th><?php if ($settingKind === 'area' || $settingKind === 'type'): ?><th>Kürzel</th><?php endif ?>
<?php if ($settingKind === 'category'): ?><th>Typ</th><?php endif ?><th>Aktionen</th></tr></thead><tbody>
<?php foreach ($settingLists[$settingKind] as $setting): ?><tr><td><?= h($setting['name']) ?></td>
<?php if ($settingKind === 'area' || $settingKind === 'type'): ?><td><?= h($setting['code']) ?></td><?php endif ?>
<?php if ($settingKind === 'category'):
    $typeName = '';
    foreach ($settingLists['type'] as $type) {
        if ((int) $type['id'] === (int) $setting['type_id']) {
            $typeName = $type['name'] . ' (' . $type['code'] . ')';
            break;
        }
    }
?><td><?= h($typeName) ?></td><?php endif ?>
<td><div class="setting-actions">
<a class="button icon-button" href="/?stammdaten=<?= h($settingKind) ?>&amp;edit=<?= (int) $setting['id'] ?>"
   aria-label="<?= h($setting['name'] . ' bearbeiten') ?>" title="Bearbeiten">
<svg viewBox="0 0 24 24" aria-hidden="true"><path d="M3 17.25V21h3.75L17.81 9.94l-3.75-3.75L3 17.25zm17.71-10.04a1 1 0 0 0 0-1.42l-2.5-2.5a1 1 0 0 0-1.42 0l-1.83 1.83 3.75 3.75 2-1.66z"></path></svg></a>
<form method="post" class="delete-setting"><input type="hidden" name="csrf" value="<?= $csrf ?>"><input type="hidden" name="action" value="delete_inventory_setting">
<input type="hidden" name="kind" value="<?= h($settingKind) ?>"><input type="hidden" name="setting_id" value="<?= (int) $setting['id'] ?>">
<button type="button" class="icon-button open-delete-dialog" aria-label="<?= h($setting['name'] . ' löschen') ?>" title="Löschen">
<svg viewBox="0 0 24 24" aria-hidden="true"><path d="M6 19a2 2 0 0 0 2 2h8a2 2 0 0 0 2-2V7H6v12zM19 4h-3.5l-1-1h-5l-1 1H5v2h14V4z"></path></svg></button>
<dialog aria-labelledby="delete-title-<?= (int) $setting['id'] ?>">
<h3 id="delete-title-<?= (int) $setting['id'] ?>">Löschen bestätigen</h3>
<p><?= h($setting['name']) ?> wirklich löschen?</p>
<div class="page-actions">
<button type="submit" name="confirm_delete" value="1">Ja</button>
<button type="button" class="close-delete-dialog" autofocus>Nein</button>
</div></dialog></form></div></td></tr>
<?php endforeach ?></tbody></table>
<p>Verwendete Einträge können nicht gelöscht werden. Änderungen an Kürzeln ändern bestehende Inventarnummern nicht.</p>
<?php endif ?>
<?php endif ?>
<?php if ($device && !$canEditInventory): ?>
<h2>Gerätedetails</h2>
<?php
$deviceDetailFields = [
    'Inventarnummer' => 'inventory_number',
    'Bereich / Raum' => 'display_area',
    'Typ' => 'type_name',
    'Gruppe' => 'group_name',
    'Kategorie' => 'category_name',
    'Status' => 'status_name',
    'Zusätzliche Bezeichnung' => 'designation',
    'Produktname' => 'product_name',
    'Seriennummer' => 'serial_number',
    'Modell' => 'model',
    'Hersteller' => 'manufacturer',
    'Standort' => 'display_location',
    'Kaufdatum' => 'purchase_date',
    'Kaufpreis' => 'purchase_price',
    ...($inventoryPurchaseFieldsAvailable ? ['Händler' => 'dealer', 'Garantieende' => 'warranty_ends_on'] : []),
    'Grafikkarte' => 'graphics_card',
    'Prozessor' => 'processor',
    'Speicher' => 'storage_capacity',
    'RAM' => 'ram',
    'OS' => 'operating_system',
    'Bemerkung' => 'notes',
    'Zustand' => 'display_condition',
];
?>
<dl>
<?php foreach ($deviceDetailFields as $label => $key):
    $value = (string) ($device[$key] ?? '');
    if ($key === 'category_name' && $value === '') {
        $value = (string) $device['category'];
    }
    if ($key === 'purchase_price' && $value !== '') {
        $value = str_replace('.', ',', $value);
    }
?>
<dt><?= h($label) ?></dt><dd><?= h($value === '' ? '–' : $value) ?></dd>
<?php endforeach ?>
</dl>
<a class="button" href="/?geraete=1">Zur Geräteübersicht</a>
<?php elseif ($device || isset($_GET['neu'])): ?>
<h2><?= $device ? 'Gerät bearbeiten' : 'Gerät anlegen' ?></h2>
<p><?= !$device && !$plannedDeviceFieldsAvailable
        ? 'Die geplante automatische Nummernvergabe ist nach der erforderlichen Migration verfügbar.'
        : 'Die Inventarnummer wird automatisch nach der Inventarisierung vergeben.' ?>
Weitere Geräteangaben sind optional.
Den Kaufpreis inklusive Mehrwertsteuer ohne Währungszeichen mit höchstens zwei Nachkommastellen eingeben.</p>
<?php if (!$inventoryPurchaseFieldsAvailable): ?>
<p>Händler und Garantieende stehen erst nach der vorgesehenen Migration zur Verfügung.</p>
<?php endif ?>
<form method="post"><input type="hidden" name="csrf" value="<?= $csrf ?>"><input type="hidden" name="action" value="save_device">
<input type="hidden" name="id" value="<?= $device ? (int) $device['id'] : '' ?>">
<?php
$submittedDevice = $_SERVER['REQUEST_METHOD'] === 'POST' && ($_POST['action'] ?? '') === 'save_device' && $error !== '';
$selectedArea = $submittedDevice && is_string($_POST['area_id'] ?? null) ? $_POST['area_id'] : (string) ($device['inventory_area_id'] ?? '');
$selectedGroup = $submittedDevice && is_string($_POST['group_id'] ?? null) ? $_POST['group_id'] : (string) ($device['inventory_group_id'] ?? '');
$legacyCategory = $device && $device['inventory_category_id'] === null && $device['category'] !== '';
$selectedCategory = $submittedDevice && is_string($_POST['category_id'] ?? null)
    ? $_POST['category_id'] : ($legacyCategory ? 'legacy' : (string) ($device['inventory_category_id'] ?? ''));
$selectedType = '';
foreach ($settingLists['category'] as $category) {
    if ($selectedCategory === (string) $category['id']) {
        $selectedType = (string) $category['type_id'];
        break;
    }
}
$locationKind = $submittedDevice && in_array($_POST['location_kind'] ?? null, ['area', 'room'], true)
    ? $_POST['location_kind'] : (($device['inventory_room_id'] ?? null) !== null ? 'room' : 'area');
$selectedPlannedArea = $submittedDevice && is_string($_POST['area_id'] ?? null)
    ? $_POST['area_id'] : (string) ($device['inventory_area_id'] ?? '');
$selectedRoom = $submittedDevice && is_string($_POST['room_id'] ?? null)
    ? $_POST['room_id'] : (string) ($device['inventory_room_id'] ?? '');
$selectedStatus = $submittedDevice && is_string($_POST['status_id'] ?? null)
    ? $_POST['status_id'] : (string) ($device['inventory_status_id'] ?? '');
$selectedCondition = $submittedDevice && is_string($_POST['condition_id'] ?? null)
    ? $_POST['condition_id'] : (string) ($device['inventory_condition_id'] ?? '');
$selectedLocation = $submittedDevice && is_string($_POST['location_id'] ?? null)
    ? $_POST['location_id'] : (string) ($device['inventory_location_id'] ?? '');
$batchValue = $submittedDevice && is_string($_POST['Charge'] ?? null)
    ? $_POST['Charge'] : (string) ($device['inventory_batch'] ?? '');
$plannedAreas = array_filter($settingLists['area'] ?? [], static fn (array $area): bool =>
    is_string($area['code']) && preg_match('/\A[A-Z]{3}\z/', $area['code']) === 1);
?>
<?php if ($plannedDeviceFieldsAvailable): ?>
<?php if ($device): ?><p>Aktuelle Inventarnummer: <code><?= h($device['inventory_number']) ?></code></p><?php endif ?>
<fieldset><legend>Bereich oder Raum</legend>
<label><input type="radio" name="location_kind" value="area" <?= $locationKind === 'area' ? 'checked' : '' ?>> Bereich</label>
<label><input type="radio" name="location_kind" value="room" <?= $locationKind === 'room' ? 'checked' : '' ?>> Raum</label>
<label>Bereich <select name="area_id" id="device-area"><option value="">Bitte auswählen</option>
<?php foreach ($plannedAreas as $area): ?><option value="<?= (int) $area['id'] ?>" <?= $selectedPlannedArea === (string) $area['id'] ? 'selected' : '' ?>><?= h($area['name'] . ' (' . $area['code'] . ')') ?></option><?php endforeach ?>
</select></label>
<label>Raum <select name="room_id" id="device-room"><option value="">Bitte auswählen</option>
<?php foreach ($activeRooms as $room): ?><option value="<?= (int) $room['id'] ?>" <?= $selectedRoom === (string) $room['id'] ? 'selected' : '' ?>><?= h($room['name'] . ' (' . $room['code'] . ')' . (!(bool) $room['active'] ? ' – deaktiviert' : '')) ?></option><?php endforeach ?>
</select></label>
<p>Bereich und Raum sind alternativ. Bei einem Wechsel passt die Anwendung die Inventarnummer automatisch an.</p>
</fieldset>
<fieldset><legend>Inventarnummer</legend>
<p><?= $device
        ? 'Charge oder Kategorie können geändert werden; die Position bleibt möglichst erhalten. Bei einem Konflikt wird eine freie Position vergeben.'
        : 'Die Nummer wird automatisch aus Bereich oder Raum, Charge, Typ und der nächsten freien Position gebildet.' ?></p>
<label>Charge (01–99) <input name="Charge" inputmode="numeric" pattern="0[1-9]|[1-9][0-9]" maxlength="2"
    value="<?= h($batchValue) ?>" required></label></fieldset>
<?php elseif ($device): ?>
<label>Bereich <select name="area_id"><option value="">Bitte auswählen</option>
<?php foreach ($settingLists['area'] as $area): ?><option value="<?= (int) $area['id'] ?>" <?= $selectedArea === (string) $area['id'] ? 'selected' : '' ?>><?= h($area['name'] . ' (' . $area['code'] . ')') ?></option><?php endforeach ?>
</select></label>
<?php else: ?>
<fieldset><legend>Bereich oder Raum</legend>
<label><input type="radio" name="location_kind" value="area" <?= $locationKind === 'area' ? 'checked' : '' ?>> Bereich</label>
<label><input type="radio" name="location_kind" value="room" <?= $locationKind === 'room' ? 'checked' : '' ?>> Raum</label>
<label>Bereich <select name="area_id" id="device-area"><option value="">Bitte auswählen</option>
<?php foreach ($plannedAreas as $area): ?><option value="<?= (int) $area['id'] ?>" <?= $selectedPlannedArea === (string) $area['id'] ? 'selected' : '' ?>><?= h($area['name'] . ' (' . $area['code'] . ')') ?></option><?php endforeach ?>
</select></label>
<label>Raum <select name="room_id" id="device-room"><option value="">Bitte auswählen</option>
<?php foreach ($activeRooms as $room): ?><option value="<?= (int) $room['id'] ?>" <?= $selectedRoom === (string) $room['id'] ? 'selected' : '' ?>><?= h($room['name'] . ' (' . $room['code'] . ')') ?></option><?php endforeach ?>
</select></label>
<p>Durch Wechsel der Auswahl kann Bereich oder Raum geändert werden. Die jeweils andere Auswahl wird geleert und deaktiviert.</p>
</fieldset>
<?php endif ?>
<label>Typ <select id="device-type" disabled><option value="">Wird durch die Kategorie bestimmt</option>
<?php foreach ($settingLists['type'] as $type): ?><option value="<?= (int) $type['id'] ?>" <?= $selectedType === (string) $type['id'] ? 'selected' : '' ?>><?= h($type['name'] . ' (' . $type['code'] . ')') ?></option><?php endforeach ?>
</select></label>
<label>Gruppe <select name="group_id"><option value="">Keine Gruppe</option>
<?php foreach ($settingLists['group'] as $group): ?><option value="<?= (int) $group['id'] ?>" <?= $selectedGroup === (string) $group['id'] ? 'selected' : '' ?>><?= h($group['name']) ?></option><?php endforeach ?>
</select></label>
<label>Kategorie <select name="category_id" id="device-category"
    <?= $plannedDeviceFieldsAvailable ? 'required' : '' ?>><option value="">Bitte auswählen</option>
<?php if ($legacyCategory && !$plannedDeviceFieldsAvailable): ?><option value="legacy" <?= $selectedCategory === 'legacy' ? 'selected' : '' ?>><?= h($device['category'] . ' (bisheriger Wert)') ?></option><?php endif ?>
<?php foreach ($settingLists['category'] as $category): ?><option value="<?= (int) $category['id'] ?>" data-type-id="<?= (int) $category['type_id'] ?>" <?= $selectedCategory === (string) $category['id'] ? 'selected' : '' ?>><?= h($category['name']) ?></option><?php endforeach ?>
</select></label>
<?php
if (!$device && !$plannedDeviceFieldsAvailable):
    $mode = $submittedDevice && is_string($_POST['number_mode'] ?? null) ? $_POST['number_mode'] : 'automatic';
?>
<fieldset><legend>Inventarnummer vergeben</legend>
<label><input type="radio" name="number_mode" value="automatic" <?= $mode === 'automatic' ? 'checked' : '' ?>> Automatisch</label>
<label><input type="radio" name="number_mode" value="manual" <?= $mode === 'manual' ? 'checked' : '' ?>> Manuell</label>
<p>Für die automatische Vergabe Bereich und Kategorie auswählen; die Charge ist optional.
Für Zubehör kann die Inventarnummer eines vorhandenen PCs desselben Bereichs oder Raums und derselben Charge angegeben werden.
Das Feld „Inventarnummer“ wird nur bei manueller Vergabe berücksichtigt.</p>
<?php foreach (['Charge' => 3, 'Arbeitsplatz' => 100] as $name => $maximum):
    $value = $submittedDevice && is_string($_POST[$name] ?? null) ? $_POST[$name] : '';
?>
<label><?= h($name === 'Arbeitsplatz' ? 'Inventarnummer des zugehörigen PCs (optional)' : $name) ?>
<input name="<?= h($name) ?>" maxlength="<?= $maximum ?>" value="<?= h($value) ?>" <?= $name === 'Arbeitsplatz' ? 'list="workplaces"' : '' ?>></label>
<?php endforeach ?></fieldset>
<datalist id="workplaces"><?php foreach ($workplaces as $workplace): ?>
<option value="<?= h($workplace) ?>"></option><?php endforeach ?></datalist>
<?php endif;
$deviceFields = [
    ...(!$plannedDeviceFieldsAvailable ? ['Inventarnummer' => ['inventory_number', 100, 'text']] : []),
    'Bezeichnung' => ['designation', 150, 'text'],
    'Produktname' => ['product_name', 150, 'text'],
    'Seriennummer' => ['serial_number', 150, 'text'],
    'Modell' => ['model', 150, 'text'],
    'Hersteller' => ['manufacturer', 150, 'text'],
    ...(!$plannedDeviceFieldsAvailable ? ['Standort' => ['location', 150, 'text']] : []),
    'Kaufdatum' => ['purchase_date', 10, 'date'],
    'Kaufpreis' => ['purchase_price', 13, 'price'],
    ...($inventoryPurchaseFieldsAvailable
        ? ['Händler' => ['dealer', 150, 'text'], 'Garantieende' => ['warranty_ends_on', 10, 'date']] : []),
    'Grafikkarte' => ['graphics_card', 150, 'text'],
    'Prozessor' => ['processor', 150, 'text'],
    'Speicher' => ['storage_capacity', 150, 'text'],
    'RAM' => ['ram', 150, 'text'],
    'OS' => ['operating_system', 150, 'text'],
    'Bemerkung' => ['notes', 2000, 'textarea'],
    ...(!$plannedDeviceFieldsAvailable ? ['Zustand' => ['device_condition', 100, 'text']] : []),
];
foreach ($deviceFields as $label => [$key, $maximum, $type]):
    $fromPost = $submittedDevice && is_string($_POST[$label] ?? null);
    $value = (string) ($fromPost ? $_POST[$label] : ($device[$key] ?? ''));
    if ($type === 'price' && !$fromPost) {
        $value = str_replace('.', ',', $value);
    }
?>
<label><?= h($label === 'Bezeichnung' ? 'Zusätzliche Bezeichnung' : $label) ?>
<?php if ($type === 'textarea'): ?>
<textarea name="<?= h($label) ?>" maxlength="<?= $maximum ?>" rows="3"><?= h($value) ?></textarea>
<?php else: ?>
<input name="<?= h($label) ?>" type="<?= $type === 'date' ? 'date' : 'text' ?>" value="<?= h($value) ?>"
    <?= $type === 'price' ? 'inputmode="decimal"' : '' ?> <?= $type === 'date' ? '' : 'maxlength="' . $maximum . '"' ?>
    <?= $key === 'inventory_number' ? 'id="inventory-number"' : '' ?>
    <?= $key === 'inventory_number' && $device ? 'required' : '' ?>>
<?php endif ?></label>
<?php endforeach ?>
<?php if ($plannedDeviceFieldsAvailable):
    foreach ([
        'Status' => ['status_id', $settingLists['status'], $selectedStatus, true],
        'Zustand' => ['condition_id', $settingLists['condition'], $selectedCondition, false],
        'Tatsächlicher Standort' => ['location_id', $settingLists['location'], $selectedLocation, false],
    ] as $label => [$name, $options, $selected, $required]): ?>
<label><?= h($label) ?><select name="<?= h($name) ?>" <?= $required ? 'required' : '' ?>>
<option value=""><?= $required ? 'Bitte auswählen' : 'Keine Angabe' ?></option>
<?php foreach ($options as $option): ?><option value="<?= (int) $option['id'] ?>" <?= $selected === (string) $option['id'] ? 'selected' : '' ?>><?= h($option['name']) ?></option><?php endforeach ?>
</select></label>
<?php endforeach; endif ?>
<?php if ($device && $plannedDeviceFieldsAvailable
    && (($device['inventory_condition_id'] === null && $device['device_condition'] !== '')
        || ($device['inventory_location_id'] === null && $device['location'] !== ''))): ?>
<p>Bisherige Freitextangaben zu Zustand oder Standort bleiben erhalten, solange kein entsprechendes Stammdatum ausgewählt wird.</p>
<?php endif ?>
<button>Speichern</button></form>
<?php endif ?>
<?php if ($device): ?>
<section><h3>Löschvormerkung</h3>
<?php if (!$inventoryDeletionMarkingAvailable): ?>
<p>Die Löschvormerkung ist noch nicht eingerichtet. Die Migration muss zuerst im Wartungsmodus ausgeführt werden.</p>
<?php else: ?>
<p><?= (bool) $device['deletion_marked'] ? 'Dieses Gerät ist zur Löschung vorgemerkt.' : 'Dieses Gerät ist nicht zur Löschung vorgemerkt.' ?></p>
<p>Die Vormerkung löscht oder verschiebt nichts. Das Gerät bleibt aktiv; Tickets und Lizenzzuordnungen bleiben unverändert.</p>
<?php if ($deviceTicketCount !== null): ?>
<p>Verknüpfte Tickets: <?= $deviceTicketCount ?>. <a href="/?tickets=1&amp;ticket_device=<?= (int) $device['id'] ?>">Tickets anzeigen</a></p>
<?php else: ?><p>Verknüpfte Tickets können nur mit Ticketbearbeitungsrecht eingesehen werden oder sind noch nicht eingerichtet.</p><?php endif ?>
<?php if ($licenseCatalogAvailable && $licenseDeviceAssignmentsAvailable): ?>
<p>Aktive Lizenzzuordnungen: <?= count($deviceLicenseRows) ?>. Einzelheiten stehen unten.</p>
<?php else: ?><p>Lizenzzuordnungen sind noch nicht eingerichtet und können hier nicht geprüft werden.</p><?php endif ?>
<?php if ($canEditInventory): ?>
<form method="post" action="/?id=<?= (int) $device['id'] ?>">
<input type="hidden" name="csrf" value="<?= $csrf ?>"><input type="hidden" name="action" value="set_device_deletion_mark">
<input type="hidden" name="id" value="<?= (int) $device['id'] ?>">
<input type="hidden" name="previous_mark" value="<?= (bool) $device['deletion_marked'] ? '1' : '0' ?>">
<label><input type="checkbox" name="deletion_mark" value="1" <?= (bool) $device['deletion_marked'] ? 'checked' : '' ?>> Zur späteren Löschung vormerken</label>
<button>Vormerkung speichern</button></form>
<?php endif ?>
<?php endif ?></section>
<?php endif ?>
<?php if ($device && $licenseCatalogAvailable && $licenseDeviceAssignmentsAvailable): ?>
<h3>Zugeordnete Lizenzbestände</h3>
<?php if ($deviceLicenseRows === []): ?><p>Keine Lizenzbestände zugeordnet.</p><?php else: ?>
<ul><?php foreach ($deviceLicenseRows as $deviceLicense): ?>
<li><?= h($deviceLicense['product_name']
    . ($deviceLicense['publisher'] !== '' ? ' – ' . $deviceLicense['publisher'] : '')) ?>
(<?= h(licenseModelLabels()[$deviceLicense['license_model']]) ?>,
<?= h(licenseStatusLabels()[$deviceLicense['status']]) ?>)</li>
<?php endforeach ?></ul><?php endif ?>
<a href="/?lizenzen=1">Zur Lizenzübersicht</a>
<?php endif ?>
<?php if ($device && $canReadDocumentation): ?>
<section><h3>Verknüpfte Dokumente</h3>
<?php if (!$deviceDocumentationLinksAvailable): ?>
<p>Geräteverknüpfungen sind noch nicht eingerichtet. Die Migration muss zuerst im Wartungsmodus ausgeführt werden.</p>
<?php elseif ($deviceDocumentationRows === []): ?>
<p>Keine zugänglichen Dokumente verknüpft.</p>
<?php else: ?>
<ul><?php foreach ($deviceDocumentationRows as $linkedDocument): ?>
<li><a href="/?dokumentation=1&amp;dokument=<?= (int) $linkedDocument['id'] ?>"><?= h($linkedDocument['title']) ?></a>
<?= $linkedDocument['archived_at'] !== null ? ' · Archiviert' : '' ?>
<?= $linkedDocument['is_restricted'] ? ' · Eingeschränkt' : '' ?></li>
<?php endforeach ?></ul>
<?php endif ?></section>
<?php endif ?>
<?php if ($showInventory): ?>
<?php $overviewFields = array_slice(inventoryOverviewFields($inventoryPurchaseFieldsAvailable, $inventoryDeletionMarkingAvailable), 1, null, true); ?>
<h2>Geräteübersicht</h2>
<form method="get" action="/">
<input type="hidden" name="geraete" value="1">
<label>Suche nach Inventarnummer, Seriennummer, Produktname oder Modell
<input type="search" name="suche" maxlength="150" value="<?= h($inventorySearch) ?>"></label>
<?php if ($plannedDeviceFieldsAvailable): ?>
<label>Bereich oder Raum <select name="bereich_raum"><option value="">Alle Bereiche und Räume</option>
<?php foreach ($inventoryFilterOptions['areas'] as $area): $value = 'area:' . $area['id']; ?>
<option value="<?= h($value) ?>" <?= $inventoryFilters['area_room'] === $value ? 'selected' : '' ?>><?= h($area['name'] . ' (' . $area['code'] . ')') ?></option>
<?php endforeach ?>
<?php foreach ($inventoryFilterOptions['rooms'] as $room): $value = 'room:' . $room['id']; ?>
<option value="<?= h($value) ?>" <?= $inventoryFilters['area_room'] === $value ? 'selected' : '' ?>><?= h($room['name'] . ' (' . $room['code'] . ')' . (!$room['active'] ? ' · Inaktiv' : '')) ?></option>
<?php endforeach ?></select></label>
<label>Geräteart <select name="geraeteart"><option value="">Alle Gerätearten</option>
<?php foreach ($inventoryFilterOptions['types'] as $type): ?>
<option value="<?= (int) $type['id'] ?>" <?= $inventoryFilters['type_id'] === (int) $type['id'] ? 'selected' : '' ?>><?= h($type['name'] . ' (' . $type['code'] . ')') ?></option>
<?php endforeach ?></select></label>
<label>Charge <input name="charge" maxlength="2" pattern="0[1-9]|[1-9][0-9]" inputmode="numeric" value="<?= h($inventoryFilters['batch']) ?>" placeholder="01–99"></label>
<label>Tatsächlicher Standort <select name="standort"><option value="">Alle Standorte</option>
<?php foreach ($inventoryFilterOptions['locations'] as $location): ?>
<option value="<?= h($location) ?>" <?= $inventoryFilters['location'] === $location ? 'selected' : '' ?>><?= h($location) ?></option>
<?php endforeach ?></select></label>
<label>Status <select name="status"><option value="">Alle Status</option>
<?php foreach ($inventoryFilterOptions['statuses'] as $status): ?>
<option value="<?= (int) $status['id'] ?>" <?= $inventoryFilters['status_id'] === (int) $status['id'] ? 'selected' : '' ?>><?= h($status['name']) ?></option>
<?php endforeach ?></select></label>
<?php endif ?>
<?php if ($inventoryDeletionMarkingAvailable): ?>
<label>Löschvormerkung <select name="loeschvormerkung">
<option value="">Alle Geräte</option>
<option value="ja" <?= $inventoryFilters['deletion_mark'] === 'ja' ? 'selected' : '' ?>>Vorgemerkt</option>
<option value="nein" <?= $inventoryFilters['deletion_mark'] === 'nein' ? 'selected' : '' ?>>Nicht vorgemerkt</option>
</select></label>
<?php endif ?>
<button>Suchen und filtern</button>
<?php if ($twoFactorComplete): ?><button name="inventarexport" value="1">Gefilterte Geräte als CSV exportieren</button><?php endif ?>
<a href="/?geraete=1">Suche und Filter zurücksetzen</a>
</form>
<?php if (!$twoFactorComplete): ?><p>Für den CSV-Export ist eine abgeschlossene 2FA erforderlich.</p><?php endif ?>
<?php if (!$plannedDeviceFieldsAvailable): ?>
<p>Inventarfilter stehen nach Einrichtung der geplanten Gerätefelder und Raumverwaltung zur Verfügung.</p>
<?php else: ?>
<p>Filter nach Bereich, Raum, Geräteart, Charge und Status berücksichtigen die zugeordneten Stammdaten; ältere Geräte ohne Zuordnung erscheinen dabei nicht.</p>
<?php endif ?>
<?php if ($inventoryHistoryAvailable): ?><p>Auch frühere Inventarnummern werden berücksichtigt.</p><?php endif ?>
<?php if ($inventoryHasFilters && $inventorySearch !== '' && $inventoryHistoryAvailable): ?>
<p>Gelöschte Geräte erscheinen bei gesetzten Filtern nicht, da ihre früheren Merkmale nicht mehr gespeichert sind.</p>
<?php endif ?>
<table><thead><tr><th>Inventarnummer</th>
<?php foreach ($overviewFields as $label => $key): ?><th><?= h($label) ?></th><?php endforeach ?></tr></thead><tbody>
<?php foreach ($devices as $row): ?><tr><td><a class="button" href="/?id=<?= (int) $row['id'] ?>"><?= h($row['inventory_number']) ?></a></td>
<?php foreach ($overviewFields as $key): $value = (string) ($row[$key] ?? ''); ?>
<td><?= h($value === '' ? '–' : ($key === 'purchase_price' ? str_replace('.', ',', $value) : $value)) ?></td>
<?php endforeach ?></tr><?php endforeach ?>
</tbody></table><?php if (!$devices): ?><p><?= $inventorySearch === '' && !$inventoryHasFilters ? 'Noch keine Geräte erfasst.' : 'Keine passenden Geräte gefunden.' ?></p><?php endif ?>
<?php if ($deletedInventoryNumbers): ?>
<h3>Historie gelöschter Geräte</h3>
<table><thead><tr><th>Inventarnummer</th><th>Gelöscht am</th></tr></thead><tbody>
<?php foreach ($deletedInventoryNumbers as $deleted): ?>
<tr><td><?= h($deleted['inventory_number']) ?></td><td><?= h($deleted['deleted_at']) ?></td></tr>
<?php endforeach ?></tbody></table><?php endif ?>
<?php endif ?>
<?php if (isset($_GET['etiketten'])): ?>
<h2>Etiketten-Wiedervorlage</h2>
<p>Jeder Eintrag betrifft einen Erweiterungsschritt. Vergleiche bei älteren Einträgen die aktuelle Inventarnummer;
Einträge werden einzeln erledigt. Zeiten sind in UTC angegeben.</p>
<?php if (!$labelsAvailable): ?>
<p class="error">Die Etiketten-Wiedervorlage ist noch nicht eingerichtet. Bitte die Migrationshinweise beachten.</p>
<?php elseif (!$labelRows): ?>
<p>Keine Etiketteneinträge vorhanden.</p>
<?php else: ?>
<table><thead><tr><th>Erweiterung (UTC)</th><th>Bisherige Nummer</th><th>Nummer nach Erweiterung</th>
<th>Aktuelle Nummer</th><th>Status</th></tr></thead><tbody>
<?php foreach ($labelRows as $labelRow): ?><tr>
<td><?= h($labelRow['expanded_at']) ?></td><td><?= h($labelRow['previous_number']) ?></td>
<td><?= h($labelRow['new_number']) ?></td>
<td><?php if ($labelRow['device_id'] === null): ?>Gerät gelöscht<?php else: ?>
<a href="/?id=<?= (int) $labelRow['device_id'] ?>"><?= h($labelRow['current_number']) ?></a>
<?php if ($labelRow['current_number'] !== $labelRow['new_number']): ?><p>Die Nummer wurde inzwischen geändert.</p><?php endif ?>
<?php endif ?></td><td>
<?php if ($labelRow['relabeled_at'] !== null): ?>Erledigt am <?= h($labelRow['relabeled_at']) ?>
<?php elseif ($labelRow['device_id'] === null): ?>Offen – Gerät gelöscht, keine Etikettierung möglich
<?php elseif (!$canEditInventory): ?>Offen – Änderungsrecht erforderlich
<?php else: ?><form method="post" action="/?etiketten=1">
<input type="hidden" name="csrf" value="<?= $csrf ?>"><input type="hidden" name="action" value="complete_inventory_label">
<input type="hidden" name="expansion_id" value="<?= (int) $labelRow['expansion_id'] ?>">
<input type="hidden" name="identity_id" value="<?= (int) $labelRow['identity_id'] ?>">
<button aria-label="<?= h('Etikett für ' . $labelRow['new_number'] . ' als erledigt markieren') ?>">Als erledigt markieren</button></form><?php endif ?></td></tr>
<?php endforeach ?></tbody></table>
<?php endif ?>
<?php endif ?>
<?php endif ?></main></body></html>
