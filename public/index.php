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
    $licenseCatalogAvailable = licenseCatalogAvailable($db);
    $licenseKeyStorageAvailable = licenseKeyStorageAvailable($db);
    $licenseDeviceAssignmentsAvailable = licenseDeviceAssignmentsAvailable($db);
    $licenseUserAssignmentsAvailable = licenseUserAssignmentsAvailable($db);
    $licenseConcurrentUsageAvailable = licenseConcurrentUsageAvailable($db);
    $inventoryHistoryAvailable = inventoryHistoryAvailable($db);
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
$twoFactorComplete = ($_SESSION['two_factor_complete'] ?? false) === true;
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
        if (in_array($action, ['save_device', 'complete_inventory_label'], true)) {
            if (!$inventoryAccessPermissionsAvailable) {
                http_response_code(503);
                exit('Inventarberechtigungen sind noch nicht eingerichtet. Bitte zuerst die Migration ausführen.');
            }
            if (!$canEditInventory) {
                http_response_code(403);
                exit('Für diese Aktion ist das Inventar-Änderungsrecht erforderlich.');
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
                'can_manage_licenses', 'can_view_license_keys',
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
            $newAccountId = auditTransaction($db, fn () => createUser(
                $db, $_POST['new_username'] ?? null, $password,
                isset($_POST['can_manage_users']), false,
                isset($_POST['can_manage_inventory_settings']),
                is_string($_POST['two_factor_profile'] ?? null) ? $_POST['two_factor_profile'] : '',
                isset($_POST['can_read_inventory']),
                isset($_POST['can_edit_inventory']),
                isset($_POST['can_manage_licenses']),
                isset($_POST['can_view_license_keys'])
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
        $licenseAction = str_starts_with($action, 'save_license_') || str_starts_with($action, 'append_license_')
            || str_starts_with($action, 'archive_license_') || str_ends_with($action, '_license_key')
            || str_ends_with($action, '_license_device') || str_ends_with($action, '_license_user')
            || str_ends_with($action, '_license_import');
        error_log(($licenseAction ? 'Lizenzverwaltung: ' : '')
            . $exception->getMessage());
        $error = $exception->getCode() === '23000'
            ? ($action === 'save_inventory_room'
                ? 'Raumname oder Raumkürzel ist bereits vergeben.'
                : (in_array($action, ['save_inventory_setting', 'delete_inventory_setting'], true)
                ? 'Die Inventareinstellung ist bereits vorhanden oder wird noch verwendet.'
                : ($action === 'confirm_license_import'
                ? 'Der Lizenzimport verletzt eine Datenbankregel; es wurde nichts übernommen.'
                : ($action === 'save_license_product'
                ? 'Dieses Softwareprodukt mit diesem Herausgeber ist bereits vorhanden.'
                : (in_array($action, ['save_license_pool', 'append_license_period', 'archive_license_pool'], true)
                ? 'Der Lizenzbestand oder die Laufzeit ist bereits vorhanden oder verletzt eine Datenbankregel.'
                : ($action === 'create_user' ? 'Das Benutzerkonto konnte nicht angelegt werden; der Benutzername ist möglicherweise bereits vergeben.'
                    : 'Speichern nicht möglich. Bitte insbesondere die Inventarnummer prüfen.'))))))
            : 'Datenbankfehler. Bitte das Serverprotokoll prüfen.';
        http_response_code(400);
    } catch (RuntimeException $exception) {
        $licenseAction = str_starts_with($action, 'save_license_')
            || str_starts_with($action, 'append_license_')
            || str_starts_with($action, 'archive_license_')
            || str_ends_with($action, '_license_key')
            || str_ends_with($action, '_license_device') || str_ends_with($action, '_license_user')
            || str_ends_with($action, '_license_import');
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
    && $settingKind === null;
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
}
$showDashboard = $id === null && !isset($_GET['geraete']) && !isset($_GET['neu'])
    && !isset($_GET['profil']) && !isset($_GET['konten']) && !isset($_GET['protokoll'])
    && !isset($_GET['inventareinstellungen']) && !isset($_GET['raeume']) && !isset($_GET['etiketten'])
    && !isset($_GET['lizenzen']) && $settingKind === null;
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
$licenseImportPreview = null;
$licenseImportNonce = '';
if ($user !== null) {
    if ($device && $licenseCatalogAvailable && $licenseDeviceAssignmentsAvailable) {
        try {
            $deviceLicenseRows = deviceLicenseAssignments($db, (int) $device['id']);
        } catch (PDOException|RuntimeException $exception) {
            error_log('Geräte-Lizenzzuordnungen: ' . $exception->getMessage());
            http_response_code(503);
            exit('Die Geräte-Lizenzzuordnungen sind nicht verfügbar. Bitte das Serverprotokoll prüfen.');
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
                header('Content-Type: text/csv; charset=UTF-8');
                header('Content-Disposition: attachment; filename="lizenzbestaende.csv"');
                echo $csv;
                exit;
            }
            $poolIds = array_map(static fn (array $pool): int => (int) $pool['id'], $licensePoolRows);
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
        } catch (InvalidArgumentException $exception) {
            http_response_code(400);
            exit('Ungültiger Suchbegriff.');
        }
        $where = '';
        $parameters = [];
        if ($inventorySearch !== '') {
            $pattern = '%' . str_replace(['!', '%', '_'], ['!!', '!%', '!_'], $inventorySearch) . '%';
            $conditions = [
                "d.inventory_number LIKE ? ESCAPE '!'",
                "d.serial_number LIKE ? ESCAPE '!'",
                "d.product_name LIKE ? ESCAPE '!'",
                "d.model LIKE ? ESCAPE '!'",
            ];
            $parameters = array_fill(0, count($conditions), $pattern);
            if ($inventoryHistoryAvailable) {
                $conditions[] = "EXISTS (SELECT 1 FROM inventory_identities i
                    INNER JOIN inventory_number_history h ON h.identity_id = i.id
                    WHERE i.device_id = d.id AND h.inventory_number LIKE ? ESCAPE '!')";
                $parameters[] = $pattern;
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
            $where = ' WHERE (' . implode(' OR ', $conditions) . ')';
        }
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
        $query = $db->prepare(
            'SELECT d.*, ' . $plannedJoins . '
             LEFT JOIN inventory_settings area ON area.id = d.inventory_area_id
             LEFT JOIN inventory_settings device_group ON device_group.id = d.inventory_group_id
             LEFT JOIN inventory_settings category ON category.id = d.inventory_category_id
             LEFT JOIN inventory_settings device_type ON device_type.id = category.type_id
             ' . $where . ' ORDER BY d.inventory_number'
        );
        $query->execute($parameters);
        $devices = $query->fetchAll();
    }
    if ($user['can_manage_users'] && isset($_GET['konten'])) {
        $inventoryPermissionFields = $inventoryAccessPermissionsAvailable
            ? 'can_read_inventory, can_edit_inventory'
            : '0 AS can_read_inventory, 0 AS can_edit_inventory';
        $licensePermissionFields = $licensePermissionsAvailable
            ? 'can_manage_licenses, can_view_license_keys'
            : '0 AS can_manage_licenses, 0 AS can_view_license_keys';
        $accounts = $db->query(
            'SELECT id, username, can_manage_users, can_manage_inventory_settings, ' . $inventoryPermissionFields . ',
                    ' . $licensePermissionFields . ',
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
<?php if ($canEditInventory): ?>
<a class="button" href="/?neu=1">Gerät anlegen</a>
<?php endif ?>
<?php if ($user['can_manage_users']): ?><a class="button" href="/?konten=1">Benutzerkonten</a><?php endif ?></nav>
<?php if ($user['can_manage_users']): ?><p><a class="button" href="/?protokoll=1">Sicherheitsprotokoll</a></p><?php endif ?>
<?php if ($canManageInventorySettings): ?><p><a class="button" href="/?inventareinstellungen=1">Inventareinstellungen</a></p><?php endif ?>
<?php if ($showDashboard): ?>
<h2>Dashboard</h2>
<p>Wähle einen Bereich aus.</p>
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
</div>
<p class="dashboard-future">Für später vorgesehen: persönliche Dashboard-Elemente und eine Übersicht der Ticketnachrichten. Diese Funktionen sind noch nicht verfügbar.</p>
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
<?php if ($canManageLicenses): ?>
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
<?php if ($licenseKeyStorageAvailable): ?>
<p>Schlüssel werden verschlüsselt gespeichert. Die Klartextanzeige erfordert das separate Schlüsselrecht und eine abgeschlossene 2FA. Trage keine Schlüssel in Notiz- oder Vertragsfelder ein.</p>
<?php else: ?>
<p class="error" role="status">Die verschlüsselte Schlüsselverwaltung ist noch nicht eingerichtet. Führe zuerst die dokumentierte Schlüsseltabellenmigration aus.</p>
<?php endif ?>
<?php if ($licenseKeyStorageAvailable && canViewLicenseKeys($user) && !$twoFactorComplete): ?>
<p role="status">Für die Klartextanzeige ist eine abgeschlossene 2FA erforderlich. <a href="/?profil=1">2FA im Profil einrichten</a>.</p>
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
<button>Suchen und filtern</button><button name="lizenzexport" value="1">Gefilterte Bestände als CSV exportieren</button>
<a href="/?lizenzen=1">Filter zurücksetzen</a></form>
<p>Der CSV-Export enthält Bestandsmetadaten und die neueste Laufzeit, aber keine Schlüssel, Zuordnungen oder Bemerkungen. Er ist keine Datensicherung.</p>
<h3>Lizenzbestände</h3>
<?php if ($licensePoolRows === []): ?><p>Keine Lizenzbestände gefunden.</p><?php else: ?>
<div class="table-wrap"><table><thead><tr><th>Produkt</th><th>Modell</th><th>Plätze</th><th>Status</th>
<th>Lieferant</th><th>Gültigkeit</th><th>Kaufpreis</th><th>Vertragsreferenz</th><th>Aktionen</th></tr></thead><tbody>
<?php foreach ($licensePoolRows as $pool): ?>
<?php $poolStatusLabel = licensePoolStatusLabel($pool); ?>
<?php $poolAssignments = $licenseAssignmentsByPool[(int) $pool['id']] ?? []; ?>
<?php $poolUserAssignments = $licenseUserAssignmentsByPool[(int) $pool['id']] ?? []; ?>
<?php $poolConcurrentUsage = $licenseConcurrentUsageByPool[(int) $pool['id']] ?? null; ?>
<tr><td><?= h($pool['product_name'] . ($pool['publisher'] !== '' ? ' – ' . $pool['publisher'] : '')) ?></td>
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
<div class="table-wrap"><table><thead><tr><th>Produkt</th><th>Herausgeber</th><th>Status</th>
<?php if ($canManageLicenses): ?><th>Verwaltung</th><?php endif ?></tr></thead><tbody>
<?php foreach ($licenseProductRows as $product): ?>
<tr><td><?= h($product['name']) ?></td><td><?= h($product['publisher']) ?></td><td><?= $product['active'] ? 'Aktiv' : 'Inaktiv' ?></td>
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
<label>2FA-Profil <select name="two_factor_profile"><option value="it_team">IT-Team</option><option value="read_only">Lesend</option></select></label>
<p>Neue Konten erhalten standardmäßig weder Inventarzugriff noch Lizenzrechte. Passwörter müssen 12 bis 72 Bytes lang sein.</p>
<button>Benutzerkonto anlegen</button></form>
<?php if (!$inventoryAccessPermissionsAvailable): ?>
<p class="error">Inventarberechtigungen sind nicht eingerichtet. Neue Konten erhalten keinen Inventarzugriff; Rechte können erst nach der Migration vergeben werden.</p>
<?php endif ?>
<?php if (!$licensePermissionsAvailable): ?>
<p class="error">Lizenzberechtigungen sind nicht eingerichtet. Rechte können erst nach der vorgesehenen Migration vergeben werden.</p>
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
<?php if ($showInventory): ?>
<?php $overviewFields = [
    'Bereich / Raum' => 'area_name', 'Typ' => 'type_name', 'Gruppe' => 'group_name', 'Kategorie' => 'category',
    'Status' => 'status_name',
    'Zusätzliche Bezeichnung' => 'designation', 'Produktname' => 'product_name',
    'Seriennummer' => 'serial_number', 'Modell' => 'model', 'Hersteller' => 'manufacturer', 'Standort' => 'location',
    'Kaufdatum' => 'purchase_date', 'Kaufpreis' => 'purchase_price', 'Grafikkarte' => 'graphics_card',
    'Prozessor' => 'processor', 'Speicher' => 'storage_capacity', 'RAM' => 'ram', 'OS' => 'operating_system',
    'Bemerkung' => 'notes', 'Zustand' => 'device_condition',
]; ?>
<h2>Geräteübersicht</h2>
<form method="get" action="/">
<input type="hidden" name="geraete" value="1">
<label>Suche nach Inventarnummer, Seriennummer, Produktname oder Modell
<input type="search" name="suche" maxlength="150" value="<?= h($inventorySearch) ?>"></label>
<button>Suchen</button><a href="/?geraete=1">Suche zurücksetzen</a>
</form>
<?php if ($inventoryHistoryAvailable): ?><p>Auch frühere Inventarnummern werden berücksichtigt.</p><?php endif ?>
<table><thead><tr><th>Inventarnummer</th>
<?php foreach ($overviewFields as $label => $key): ?><th><?= h($label) ?></th><?php endforeach ?></tr></thead><tbody>
<?php foreach ($devices as $row): ?><tr><td><a class="button" href="/?id=<?= (int) $row['id'] ?>"><?= h($row['inventory_number']) ?></a></td>
<?php foreach ($overviewFields as $key): $value = (string) ($row[$key] ?? ''); ?>
<td><?= h($value === '' ? '–' : ($key === 'purchase_price' ? str_replace('.', ',', $value) : $value)) ?></td>
<?php endforeach ?></tr><?php endforeach ?>
</tbody></table><?php if (!$devices): ?><p><?= $inventorySearch === '' ? 'Noch keine Geräte erfasst.' : 'Keine passenden Geräte gefunden.' ?></p><?php endif ?>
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
