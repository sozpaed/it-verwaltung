<?php

declare(strict_types=1);

require_once dirname(__DIR__) . '/src/totp.php';
require_once dirname(__DIR__) . '/src/inventory.php';
require_once dirname(__DIR__) . '/src/documentation.php';

$configPath = getenv('ITDOKU_2FA_TEST_CONFIG');
$copyPath = getenv('ITDOKU_2FA_TEST_COPY');
$testPort = getenv('ITDOKU_2FA_TEST_PORT');
$testPort = $testPort === false ? '8000' : $testPort;
if (!ctype_digit($testPort) || (int) $testPort < 1 || (int) $testPort > 65535) {
    throw new RuntimeException('Ungültiger HTTP-Testport.');
}
if (!is_string($configPath) || !is_file($configPath) || !is_string($copyPath)
    || !is_file($copyPath . '/install.token') || !is_file($copyPath . '/storage/totp.key')) {
    throw new RuntimeException('Eine vorbereitete, isolierte Setup-Testkopie und Testdatenbank sind erforderlich.');
}
$config = json_decode((string) file_get_contents($configPath), true, 512, JSON_THROW_ON_ERROR);
if (!is_array($config) || !is_int($config['port'] ?? null) || $config['port'] === 3307
    || !is_string($config['password'] ?? null)) {
    throw new RuntimeException('Ungültige Testdatenbankkonfiguration.');
}
$db = new PDO(
    'mysql:host=127.0.0.1;port=' . $config['port'] . ';dbname=itdoku_2fa_test;charset=utf8mb4',
    'itdoku_test',
    $config['password'],
    [PDO::ATTR_ERRMODE => PDO::ERRMODE_EXCEPTION, PDO::ATTR_DEFAULT_FETCH_MODE => PDO::FETCH_ASSOC]
);
if ((int) $db->query('SELECT COUNT(*) FROM information_schema.tables WHERE table_schema = DATABASE()')->fetchColumn() !== 0) {
    throw new RuntimeException('Die isolierte Setup-Testdatenbank muss leer sein.');
}

function httpExpect(bool $condition, string $message): void
{
    if (!$condition) {
        throw new RuntimeException($message);
    }
}

function testRequest(string $path, string &$cookie, ?array $form = null): array
{
    global $testPort;
    $headers = ['Connection: close'];
    if ($cookie !== '') {
        $headers[] = 'Cookie: ' . $cookie;
    }
    if ($form !== null) {
        $headers[] = 'Content-Type: application/x-www-form-urlencoded';
    }
    $context = stream_context_create(['http' => [
        'method' => $form === null ? 'GET' : 'POST',
        'header' => implode("\r\n", $headers),
        'content' => $form === null ? '' : http_build_query($form),
        'ignore_errors' => true,
        'follow_location' => 0,
        'timeout' => 5,
    ]]);
    $body = file_get_contents('http://127.0.0.1:' . $testPort . $path, false, $context);
    if ($body === false || !isset($http_response_header[0])
        || !preg_match('/\AHTTP\/\S+ (\d{3})/', $http_response_header[0], $status)) {
        throw new RuntimeException('HTTP-Testserver antwortet nicht.');
    }
    foreach ($http_response_header as $header) {
        if (preg_match('/\ASet-Cookie:\s*([^;]+)/i', $header, $match)) {
            $cookie = $match[1];
        }
    }
    return [(int) $status[1], $body, $http_response_header];
}

function testLicenseUpload(string &$cookie, string $csrf, string $products, string $pools): array
{
    global $testPort;
    $boundary = 'test-' . bin2hex(random_bytes(12));
    $body = '';
    foreach (['csrf' => $csrf, 'action' => 'preview_license_import'] as $name => $value) {
        $body .= "--$boundary\r\nContent-Disposition: form-data; name=\"$name\"\r\n\r\n$value\r\n";
    }
    foreach (['products_csv' => $products, 'pools_csv' => $pools] as $name => $content) {
        $body .= "--$boundary\r\nContent-Disposition: form-data; name=\"$name\"; filename=\"test.csv\"\r\n"
            . "Content-Type: text/csv\r\n\r\n$content\r\n";
    }
    $body .= "--$boundary--\r\n";
    $headers = ['Connection: close', 'Content-Type: multipart/form-data; boundary=' . $boundary];
    if ($cookie !== '') {
        $headers[] = 'Cookie: ' . $cookie;
    }
    $context = stream_context_create(['http' => [
        'method' => 'POST', 'header' => implode("\r\n", $headers), 'content' => $body,
        'ignore_errors' => true, 'follow_location' => 0, 'timeout' => 5,
    ]]);
    $result = file_get_contents('http://127.0.0.1:' . $testPort . '/?lizenzen=1', false, $context);
    if ($result === false || !isset($http_response_header[0])
        || !preg_match('/\AHTTP\/\S+ (\d{3})/', $http_response_header[0], $status)) {
        throw new RuntimeException('HTTP-Testserver antwortet nicht.');
    }
    return [(int) $status[1], $result];
}

function testCsrf(string $html): string
{
    if (!preg_match('/name="csrf" value="([0-9a-f]{64})"/', $html, $match)) {
        throw new RuntimeException('CSRF-Token fehlt.');
    }
    return $match[1];
}

function testSecret(string $html): string
{
    if (!preg_match('/<strong>([A-Z2-7]{32})<\/strong>/', $html, $match)) {
        throw new RuntimeException('Einrichtungsschlüssel fehlt.');
    }
    return $match[1];
}

function expectQrMarkup(string $html, string $secret, string $accountAttribute): void
{
    httpExpect(str_contains($html, 'src="/vendor/qrcode-generator.js"')
        && str_contains($html, 'src="/totp-qr.js"')
        && str_contains($html, 'data-totp-secret="' . $secret . '"')
        && str_contains($html, $accountAttribute), 'QR-Einrichtung oder Kontozuordnung fehlt.');
}

function testRecoveryCodes(string $html): array
{
    preg_match_all('/<code>([0-9A-F]{8}(?:-[0-9A-F]{8}){3})<\/code>/', $html, $matches);
    httpExpect(count($matches[1]) === 10, 'Wiederherstellungscodes fehlen.');
    return $matches[1];
}

function testLogin(string &$cookie, string $username, string $password): array
{
    [$status, $html] = testRequest('/', $cookie);
    httpExpect($status === 200, 'Anmeldeseite nicht erreichbar.');
    [$status] = testRequest('/', $cookie, [
        'csrf' => testCsrf($html), 'action' => 'login', 'Benutzername' => $username, 'password' => $password,
    ]);
    httpExpect($status === 303, 'Passwortanmeldung fehlgeschlagen.');
    return testRequest('/?konten=1', $cookie);
}

$cookie = '';
[$status, $html] = testRequest('/setup.php', $cookie);
httpExpect($status === 200, 'Setup nicht erreichbar.');
$secret = testSecret($html);
expectQrMarkup($html, $secret, 'data-username-input="setup-username"');
$username = 'test-admin-' . bin2hex(random_bytes(6));
$password = 'test-password-' . bin2hex(random_bytes(8));
$setup = [
    'csrf' => testCsrf($html), 'token' => trim((string) file_get_contents($copyPath . '/install.token')),
    'db_password' => $config['password'], 'username' => $username, 'password' => $password,
    'confirmation' => $password, 'totp_code' => 'not-a-code',
];
[$status] = testRequest('/setup.php', $cookie, $setup);
httpExpect($status === 400 && (int) $db->query('SELECT COUNT(*) FROM information_schema.tables WHERE table_schema = DATABASE()')->fetchColumn() === 0,
    'Ungültiger Setup-Code wurde angenommen oder veränderte die Datenbank.');
$setup['totp_code'] = totpCodeForCounter($secret, intdiv(time(), 30));
[$status, $html] = testRequest('/setup.php', $cookie, $setup);
httpExpect($status === 200 && !is_file($copyPath . '/install.token'), 'Setup mit 2FA ist fehlgeschlagen.');
$recovery = testRecoveryCodes($html);
[$status] = testRequest('/setup.php', $cookie);
httpExpect($status === 404, 'Setup wurde nach Abschluss nicht gesperrt.');

$query = $db->prepare('SELECT id FROM app_users WHERE username = ?');
$query->execute([$username]);
$adminId = (int) $query->fetchColumn();
$probeCookie = '';
[$status, $probePage] = testRequest('/', $probeCookie);
[$status] = testRequest('/', $probeCookie, [
    'csrf' => testCsrf($probePage), 'action' => 'login', 'Benutzername' => 'missing-' . bin2hex(random_bytes(6)), 'password' => 'invalid',
]);
$probePage = testRequest('/', $probeCookie)[1];
[$status] = testRequest('/', $probeCookie, [
    'csrf' => testCsrf($probePage), 'action' => 'login', 'Benutzername' => '2fa:' . $adminId, 'password' => 'invalid',
]);
$probe = $db->prepare('SELECT COUNT(*) FROM login_attempts WHERE username = ?');
$probe->execute(['2fa:' . $adminId]);
httpExpect($status === 400 && (int) $probe->fetchColumn() === 0, 'Ein ungültiger Benutzername sperrte die 2FA-Prüfung.');

$cookie = '';
[$status, $html] = testLogin($cookie, $username, $password);
httpExpect($status === 200 && str_contains($html, 'Zwei-Faktor-Anmeldung') && !str_contains($html, '<h2>Benutzerkonten</h2>'),
    'Passwort allein gewährte Administratorzugriff.');
[$status] = testRequest('/', $cookie, [
    'csrf' => testCsrf($html), 'action' => 'create_user', 'new_username' => 'blocked',
]);
httpExpect($status === 403, 'Unvollständige Anmeldung erlaubte eine geschützte Aktion.');
[$status] = testRequest('/?konten=1', $cookie, [
    'csrf' => testCsrf($html), 'action' => 'set_license_permissions',
    'account_id' => (string) $adminId, 'can_view_license_keys' => '1',
]);
httpExpect($status === 403, 'Unvollständige Zwei-Faktor-Anmeldung erlaubte das Vergeben von Lizenzrechten.');
[$status, $html] = testRequest('/', $cookie, [
    'csrf' => testCsrf($html), 'action' => 'two_factor_verify', 'code' => 'invalid',
]);
httpExpect($status === 400, 'Ungültiger 2FA-Code wurde akzeptiert.');
[$status] = testRequest('/', $cookie, [
    'csrf' => testCsrf($html), 'action' => 'two_factor_verify', 'code' => $recovery[0],
]);
httpExpect($status === 303, 'Wiederherstellungscode wurde nicht akzeptiert.');
[$status, $adminPage] = testRequest('/?konten=1', $cookie);
httpExpect($status === 200 && str_contains($adminPage, '<h2>Benutzerkonten</h2>')
    && str_contains($adminPage, 'mindestens zwei aktive')
    && !str_contains($adminPage, 'can_manage_handover') && !str_contains($adminPage, 'Ausgaberecht'),
    'Administratorzugriff, Warnung oder Deaktivierung des Ausgaberechts fehlerhaft.');
[$status] = testRequest('/?konten=1', $cookie, [
    'csrf' => testCsrf($adminPage), 'action' => 'set_inventory_access_permissions',
    'account_id' => (string) $adminId, 'can_read_inventory' => '1', 'can_edit_inventory' => '1',
]);
$permissions = $db->prepare('SELECT can_read_inventory, can_edit_inventory FROM app_users WHERE id = ?');
$permissions->execute([$adminId]);
$adminPermissions = $permissions->fetch();
httpExpect($status === 303 && (bool) $adminPermissions['can_read_inventory'] && (bool) $adminPermissions['can_edit_inventory'],
    'Administrator kann sich Inventarberechtigungen nicht selbst zuweisen.');
[$status, $adminPage] = testRequest('/?konten=1', $cookie);
httpExpect($status === 200 && str_contains($adminPage, 'Inventarzugriff')
    && str_contains($adminPage, 'Geräteübersicht und Gerätedetails ansehen')
    && str_contains($adminPage, 'Lizenzrechte')
    && str_contains($adminPage, 'Lizenzschlüssel im Klartext ansehen'),
    'Die Inventar- oder Lizenzberechtigungen fehlen in der Benutzerverwaltung.');
[$status, $auditPage] = testRequest('/?protokoll=1', $cookie);
httpExpect($status === 200 && str_contains($auditPage, 'Sicherheits- und Änderungsprotokoll')
    && str_contains($auditPage, 'login failed') && str_contains($auditPage, 'two factor login succeeded')
    && !str_contains($auditPage, $password), 'Audit-Protokollseite oder vertrauliche Anmeldedatentrennung fehlerhaft.');

$db->exec('ALTER TABLE devices DROP COLUMN dealer, DROP COLUMN warranty_ends_on');
try {
    [$status, $legacyPurchaseForm] = testRequest('/?neu=1', $cookie);
    httpExpect($status === 200 && !str_contains($legacyPurchaseForm, 'name="Händler"')
        && str_contains($legacyPurchaseForm, 'Händler und Garantieende stehen erst nach'),
        'Fehlende Kaufangabenmigration wurde nicht korrekt angezeigt.');
    [$status, $legacyCsv] = testRequest('/?geraete=1&inventarexport=1', $cookie);
    httpExpect($status === 200 && !str_contains($legacyCsv, 'Garantieende'),
        'Inventarexport funktioniert ohne Kaufangabenmigration nicht.');
    $db->exec("ALTER TABLE devices ADD COLUMN dealer VARCHAR(150) NOT NULL DEFAULT ''");
    [$status] = testRequest('/?geraete=1', $cookie);
    httpExpect($status === 500, 'Ein unvollständiges Kaufangabenschema wurde nicht abgewiesen.');
} finally {
    if (!$db->query("SELECT COUNT(*) FROM information_schema.columns WHERE table_schema = DATABASE()
        AND table_name = 'devices' AND column_name = 'dealer'")->fetchColumn()) {
        $db->exec("ALTER TABLE devices ADD COLUMN dealer VARCHAR(150) NOT NULL DEFAULT ''");
    }
    $db->exec('ALTER TABLE devices ADD COLUMN warranty_ends_on DATE NULL');
}

$db->exec('ALTER TABLE inventory_settings MODIFY COLUMN kind ' . INVENTORY_SETTINGS_LEGACY_TYPE . ' NOT NULL');
try {
    [$status, $oldSettings] = testRequest('/?stammdaten=status', $cookie);
    httpExpect($status === 200 && str_contains($oldSettings, 'Status-, Zustands- und Standorteinstellungen sind noch nicht eingerichtet.')
        && !str_contains($oldSettings, 'name="action" value="save_inventory_setting"'),
        'Fehlende Erweiterung der Inventareinstellungen wurde nicht angezeigt.');
    [$status] = testRequest('/?stammdaten=status', $cookie, [
        'csrf' => testCsrf($adminPage), 'action' => 'save_inventory_setting', 'kind' => 'status', 'name' => 'Nicht angelegt',
    ]);
    httpExpect($status === 503, 'Eine neue Einstellungsart konnte ohne Migration gespeichert werden.');
    [$status, $oldDeviceForm] = testRequest('/?neu=1', $cookie);
    httpExpect($status === 200 && str_contains($oldDeviceForm, 'Gerät anlegen'),
        'Das alte Schema unterbrach die bisherige Geräteanlage.');
} finally {
    $db->exec('ALTER TABLE inventory_settings MODIFY COLUMN kind ' . INVENTORY_SETTINGS_EXTENDED_TYPE . ' NOT NULL');
}
[$status, $settingsPage] = testRequest('/?inventareinstellungen=1', $cookie);
httpExpect($status === 200 && str_contains($settingsPage, '?stammdaten=status')
    && str_contains($settingsPage, '?stammdaten=condition') && str_contains($settingsPage, '?stammdaten=location'),
    'Die neuen Inventareinstellungen sind nicht erreichbar.');
foreach (['status' => 'Status & Test', 'condition' => 'Zustand & Test', 'location' => 'Standort & Test'] as $kind => $name) {
    [$status] = testRequest('/?stammdaten=' . $kind, $cookie, [
        'csrf' => testCsrf($adminPage), 'action' => 'save_inventory_setting', 'kind' => $kind, 'name' => $name,
    ]);
    httpExpect($status === 303, 'Inventareinstellung konnte nicht angelegt werden: ' . $kind);
    $query = $db->prepare('SELECT id FROM inventory_settings WHERE kind = ? AND name = ?');
    $query->execute([$kind, $name]);
    $settingId = (int) $query->fetchColumn();
    [$status, $settingPage] = testRequest('/?stammdaten=' . $kind, $cookie);
    httpExpect($status === 200 && str_contains($settingPage, str_replace('&', '&amp;', $name)),
        'Inventareinstellung wurde nicht sicher angezeigt: ' . $kind);
    [$status] = testRequest('/?stammdaten=' . $kind, $cookie, [
        'csrf' => testCsrf($settingPage), 'action' => 'save_inventory_setting', 'kind' => $kind, 'name' => $name,
    ]);
    httpExpect($status === 400, 'Doppelte Inventareinstellung wurde angenommen: ' . $kind);
    [$status] = testRequest('/?stammdaten=' . $kind . '&edit=' . $settingId, $cookie, [
        'csrf' => testCsrf($settingPage), 'action' => 'save_inventory_setting', 'kind' => $kind,
        'setting_id' => (string) $settingId, 'name' => $name . ' neu',
    ]);
    $query->execute([$kind, $name . ' neu']);
    httpExpect($status === 303 && (int) $query->fetchColumn() === $settingId,
        'Inventareinstellung konnte nicht umbenannt werden: ' . $kind);
    [$status] = testRequest('/?stammdaten=' . $kind, $cookie, [
        'csrf' => testCsrf($settingPage), 'action' => 'delete_inventory_setting', 'kind' => $kind,
        'setting_id' => (string) $settingId, 'confirm_delete' => '1',
    ]);
    $query->execute([$kind, $name . ' neu']);
    httpExpect($status === 303 && $query->fetchColumn() === false,
        'Inventareinstellung konnte nicht gelöscht werden: ' . $kind);
}

$anonymous = '';
[$status, $anonymousPage] = testRequest('/?etiketten=1', $anonymous);
httpExpect($status === 200 && !str_contains($anonymousPage, '<h2>Etiketten-Wiedervorlage</h2>'),
    'Nicht angemeldeter Zugriff zeigte die Etikettenliste.');
[$status] = testRequest('/?etiketten=1', $anonymous, [
    'csrf' => testCsrf($anonymousPage), 'action' => 'complete_inventory_label', 'expansion_id' => '1', 'identity_id' => '1',
]);
httpExpect($status === 403, 'Nicht angemeldeter Zugriff konnte Etiketteneinträge bearbeiten.');
[$status, $labelPage] = testRequest('/?etiketten=1', $cookie);
httpExpect($status === 200 && str_contains($labelPage, 'Keine Etiketteneinträge vorhanden.'),
    'Leere Etiketten-Wiedervorlage fehlt.');
$db->exec('RENAME TABLE inventory_position_expansion_items TO test_hidden_position_items,
    inventory_position_expansions TO test_hidden_position_expansions, inventory_position_state TO test_hidden_position_state');
try {
    [$status, $missingLabels] = testRequest('/?etiketten=1', $cookie);
    httpExpect($status === 200 && str_contains($missingLabels, 'Die Etiketten-Wiedervorlage ist noch nicht eingerichtet.'),
        'Fehlende Erweiterungstabellen wurden nicht angezeigt.');
    [$status] = testRequest('/?etiketten=1', $cookie, [
        'csrf' => testCsrf($labelPage), 'action' => 'complete_inventory_label', 'expansion_id' => '1', 'identity_id' => '1',
    ]);
    httpExpect($status === 503, 'Etikett ohne Erweiterungstabellen konnte bearbeitet werden.');
} finally {
    $db->exec('RENAME TABLE test_hidden_position_state TO inventory_position_state,
        test_hidden_position_expansions TO inventory_position_expansions, test_hidden_position_items TO inventory_position_expansion_items');
}
$db->exec('RENAME TABLE inventory_position_expansion_items TO test_hidden_position_items');
try {
    [$status] = testRequest('/?etiketten=1', $cookie);
    httpExpect($status === 503, 'Unvollständiges Erweiterungsschema wurde nicht abgewiesen.');
} finally {
    $db->exec('RENAME TABLE test_hidden_position_items TO inventory_position_expansion_items');
}

$labelDevice = saveDevice($db, ['Inventarnummer' => 'LNB01PC001'], null);
$labelIdentity = inventoryHistoryRegister($db, $labelDevice);
$deletedDevice = saveDevice($db, ['Inventarnummer' => 'E0101MO001'], null);
$deletedIdentity = inventoryHistoryRegister($db, $deletedDevice);
$otherLabelDevice = saveDevice($db, ['Inventarnummer' => 'LNB01PC002'], null);
$otherLabelIdentity = inventoryHistoryRegister($db, $otherLabelDevice);
$firstExpansion = inventoryHistoryExpandPositions($db, $adminId)['id'];
$secondExpansion = inventoryHistoryExpandPositions($db, $adminId)['id'];
$db->beginTransaction();
inventoryNumberingLock($db);
$db->prepare('UPDATE inventory_number_history SET retired_at = UTC_TIMESTAMP(6) WHERE active_identity_id = ?')
    ->execute([$deletedIdentity]);
$db->prepare('UPDATE inventory_identities SET device_id = NULL, deleted_at = UTC_TIMESTAMP(6) WHERE id = ?')
    ->execute([$deletedIdentity]);
$db->prepare('DELETE FROM devices WHERE id = ?')->execute([$deletedDevice]);
$db->commit();
[$status, $labelPage] = testRequest('/?etiketten=1', $cookie);
httpExpect($status === 200 && str_contains($labelPage, 'LNB01PC001')
    && str_contains($labelPage, 'LNB01PC0001') && str_contains($labelPage, 'LNB01PC00001')
    && str_contains($labelPage, 'Die Nummer wurde inzwischen geändert.')
    && str_contains($labelPage, 'Offen – Gerät gelöscht, keine Etikettierung möglich')
    && substr_count($labelPage, 'name="action" value="complete_inventory_label"') === 4,
    'Erweiterungen, aktuelle Nummer oder gelöschtes Gerät werden nicht korrekt angezeigt.');
[$status] = testRequest('/?etiketten=1', $cookie, [
    'csrf' => 'invalid', 'action' => 'complete_inventory_label',
    'expansion_id' => (string) $firstExpansion, 'identity_id' => (string) $labelIdentity,
]);
httpExpect($status === 400, 'Etikettenänderung ohne gültigen CSRF-Schutz wurde akzeptiert.');
[$status] = testRequest('/?etiketten=1', $cookie, [
    'csrf' => testCsrf($labelPage), 'action' => 'complete_inventory_label',
    'expansion_id' => (string) $secondExpansion, 'identity_id' => (string) $deletedIdentity,
]);
httpExpect($status === 400, 'Ein gelöschtes Gerät konnte als etikettiert markiert werden.');
[$status] = testRequest('/?etiketten=1', $cookie, [
    'csrf' => testCsrf($labelPage), 'action' => 'complete_inventory_label',
    'expansion_id' => (string) $secondExpansion, 'identity_id' => (string) $labelIdentity,
]);
$item = $db->prepare('SELECT relabeled_at FROM inventory_position_expansion_items WHERE expansion_id = ? AND identity_id = ?');
$item->execute([$secondExpansion, $labelIdentity]);
$completedAt = $item->fetchColumn();
$item->execute([$firstExpansion, $labelIdentity]);
httpExpect($status === 303 && is_string($completedAt) && $item->fetchColumn() === null,
    'Einzelnes Erledigen änderte nicht den richtigen Erweiterungsschritt.');
$auditLabel = $db->prepare("SELECT COUNT(*) FROM audit_events WHERE event_type = 'inventory_label_completed' AND entity_id = ?");
$auditLabel->execute([$secondExpansion . ':' . $labelIdentity]);
httpExpect((int) $auditLabel->fetchColumn() === 1, 'Das Erledigen wurde nicht protokolliert.');
[$status, $labelPage] = testRequest('/?etiketten=1', $cookie);
httpExpect($status === 200 && str_contains($labelPage, 'Erledigt am')
    && substr_count($labelPage, 'name="action" value="complete_inventory_label"') === 3,
    'Erledigter Eintrag wird nicht angezeigt oder bleibt bearbeitbar.');
[$status] = testRequest('/?etiketten=1', $cookie, [
    'csrf' => testCsrf($labelPage), 'action' => 'complete_inventory_label',
    'expansion_id' => (string) $secondExpansion, 'identity_id' => (string) $labelIdentity,
]);
$auditLabel->execute([$secondExpansion . ':' . $labelIdentity]);
httpExpect($status === 400 && (int) $auditLabel->fetchColumn() === 1, 'Wiederholung erzeugte eine zweite Erledigung.');

$db->exec('RENAME TABLE inventory_numbering_lock TO test_hidden_numbering_lock');
try {
    [$status, $missingLock] = testRequest('/?geraete=1', $cookie);
    httpExpect($status === 200 && str_contains($missingLock, 'Die Sperre für Inventarnummern ist noch nicht eingerichtet.'),
        'Fehlende Nummernsperre wurde nicht angezeigt.');
    $fallbackNumber = 'TEST-LOCK-FALLBACK-' . bin2hex(random_bytes(6));
    [$status] = testRequest('/', $cookie, [
        'csrf' => testCsrf($adminPage), 'action' => 'save_device', 'number_mode' => 'manual',
        'Inventarnummer' => $fallbackNumber,
    ]);
    httpExpect($status === 500, 'Geplante Geräteanlage ohne Nummernsperre wurde nicht abgewiesen.');
    $query = $db->prepare('SELECT COUNT(*) FROM devices WHERE inventory_number = ?');
    $query->execute([$fallbackNumber]);
    httpExpect((int) $query->fetchColumn() === 0, 'Gerät wurde ohne Nummernsperre angelegt.');
} finally {
    $db->exec('RENAME TABLE test_hidden_numbering_lock TO inventory_numbering_lock');
}
$db->exec('RENAME TABLE inventory_room_aliases TO test_hidden_room_aliases, inventory_rooms TO test_hidden_rooms');
try {
    [$status, $missingRooms] = testRequest('/?raeume=1', $cookie);
    httpExpect($status === 200 && str_contains($missingRooms, 'Die Raumverwaltung ist noch nicht eingerichtet.'),
        'Fehlende Raumtabellen wurden nicht angezeigt.');
    [$status] = testRequest('/?raeume=1', $cookie, [
        'csrf' => testCsrf($adminPage), 'action' => 'save_inventory_room', 'code' => 'E01', 'name' => 'Test',
    ]);
    httpExpect($status === 503, 'Raumanlage ohne Raumtabellen wurde nicht gesperrt.');
    [$status, $legacyInventory] = testRequest('/?geraete=1', $cookie);
    httpExpect($status === 200 && !str_contains($legacyInventory, 'name="bereich_raum"'),
        'Inventarübersicht funktioniert ohne Raummigration nicht oder zeigt nicht verfügbare Filter.');
    [$status] = testRequest('/?geraete=1&charge=01', $cookie);
    httpExpect($status === 400, 'Inventarfilter ohne erforderliche Migration wurden akzeptiert.');
} finally {
    $db->exec('RENAME TABLE test_hidden_rooms TO inventory_rooms, test_hidden_room_aliases TO inventory_room_aliases');
}
$db->exec('RENAME TABLE inventory_room_aliases TO test_hidden_room_aliases');
try {
    [$status] = testRequest('/?raeume=1', $cookie);
    httpExpect($status === 503, 'Unvollständiges Raumschema wurde nicht abgewiesen.');
} finally {
    $db->exec('RENAME TABLE test_hidden_room_aliases TO inventory_room_aliases');
}
[$status, $roomPage] = testRequest('/?raeume=1', $cookie);
httpExpect($status === 200 && str_contains($roomPage, 'Räume verwalten'), 'Raumverwaltung fehlt.');
[$status] = testRequest('/?raeume=1&raumsuche%5B%5D=invalid', $cookie);
httpExpect($status === 400, 'Ungültiges Raumsuchformat wurde akzeptiert.');
[$status] = testRequest('/?raeume=1', $cookie, [
    'csrf' => testCsrf($roomPage), 'action' => 'save_inventory_room', 'code' => 'ABC', 'name' => 'Ungültiger Raum',
]);
httpExpect($status === 400, 'Raumkürzel ohne Ziffer wurde angenommen.');
[$status] = testRequest('/?raeume=1', $cookie, [
    'csrf' => testCsrf($roomPage), 'action' => 'save_inventory_room', 'code' => 'e01', 'name' => 'Alter Raum_%!',
]);
httpExpect($status === 303, 'Raum konnte nicht angelegt werden.');
$query = $db->prepare('SELECT id FROM inventory_rooms WHERE code = ?');
$query->execute(['E01']);
$roomId = (int) $query->fetchColumn();
httpExpect($roomId > 0, 'Raumkürzel wurde nicht dauerhaft gespeichert.');
[$status] = testRequest('/?raeume=1&edit=' . $roomId, $cookie, [
    'csrf' => testCsrf($roomPage), 'action' => 'save_inventory_room',
    'room_id' => (string) $roomId, 'code' => 'E02', 'name' => 'Neuer Raum',
]);
httpExpect($status === 400, 'Ein Raumkürzel konnte geändert werden.');
[$status] = testRequest('/?raeume=1&edit=' . $roomId, $cookie, [
    'csrf' => testCsrf($roomPage), 'action' => 'save_inventory_room',
    'room_id' => (string) $roomId, 'code' => 'E01', 'name' => 'Neuer Raum',
]);
httpExpect($status === 303, 'Raumname konnte nicht geändert werden.');
[$status] = testRequest('/?raeume=1', $cookie, [
    'csrf' => testCsrf($roomPage), 'action' => 'save_inventory_room', 'code' => 'E02', 'name' => 'Anderer Raum',
]);
httpExpect($status === 303, 'Zweiter Raum konnte nicht angelegt werden.');
[$status] = testRequest('/?raeume=1&edit=' . $roomId, $cookie, [
    'csrf' => testCsrf($roomPage), 'action' => 'save_inventory_room',
    'room_id' => (string) $roomId, 'code' => 'E01', 'name' => 'Anderer Raum',
]);
$query = $db->prepare('SELECT COUNT(*) FROM inventory_room_aliases WHERE room_id = ? AND name = ?');
$query->execute([$roomId, 'Neuer Raum']);
httpExpect($status === 400 && (int) $query->fetchColumn() === 0,
    'Fehlgeschlagene Raumumbenennung hinterließ einen Alias.');
[$status, $aliasPage] = testRequest('/?raeume=1&raumsuche=' . rawurlencode('Alter Raum_%!'), $cookie);
httpExpect($status === 200 && str_contains($aliasPage, 'Neuer Raum') && str_contains($aliasPage, 'E01'),
    'Früherer Raumname ist nicht suchbar.');
[$status, $aliasPage] = testRequest('/?raeume=1&raumsuche=' . rawurlencode('Alter Raum__!'), $cookie);
httpExpect($status === 200 && !str_contains($aliasPage, 'Neuer Raum'), 'Raumsuche behandelte einen Platzhalter nicht wörtlich.');
[$status] = testRequest('/?raeume=1', $cookie, [
    'csrf' => testCsrf($roomPage), 'action' => 'set_inventory_room_active',
    'room_id' => (string) $roomId, 'active' => '0',
]);
httpExpect($status === 303, 'Raum konnte nicht deaktiviert werden.');
[$status, $disabledRoom] = testRequest('/?raeume=1', $cookie);
httpExpect($status === 200 && str_contains($disabledRoom, 'Deaktiviert'), 'Deaktivierter Raum fehlt.');
[$status] = testRequest('/?raeume=1', $cookie, [
    'csrf' => testCsrf($roomPage), 'action' => 'save_inventory_room', 'code' => 'E01', 'name' => 'Anderer Raum',
]);
httpExpect($status === 400, 'Kürzel eines deaktivierten Raums wurde erneut vergeben.');
[$status] = testRequest('/?raeume=1', $cookie, [
    'csrf' => testCsrf($roomPage), 'action' => 'set_inventory_room_active',
    'room_id' => (string) $roomId, 'active' => '1',
]);
httpExpect($status === 303, 'Der ursprüngliche Raum konnte nicht wieder aktiviert werden.');

[$status, $plannedForm] = testRequest('/?neu=1', $cookie);
httpExpect($status === 200 && str_contains($plannedForm, 'name="location_kind" value="area"')
    && str_contains($plannedForm, 'name="location_kind" value="room"')
    && str_contains($plannedForm, 'name="status_id" required')
    && str_contains($plannedForm, 'name="Charge"') && !str_contains($plannedForm, 'name="Inventarnummer"'),
    'Die geplante Geräteanlage zeigt nicht die Pflichtauswahlen oder erlaubt manuelle Nummern.');

$areaCode = 'Z' . chr(random_int(65, 90)) . chr(random_int(65, 90));
$db->prepare("INSERT INTO inventory_settings (kind, name, code) VALUES ('area', ?, ?)")
    ->execute(['Testbereich ' . $areaCode, $areaCode]);
$areaId = (int) $db->lastInsertId();
$statusName = 'Teststatus ' . bin2hex(random_bytes(6));
$db->prepare("INSERT INTO inventory_settings (kind, name) VALUES ('status', ?)")
    ->execute([$statusName]);
$statusId = (int) $db->lastInsertId();
$categoryId = (int) $db->query("SELECT id FROM inventory_settings WHERE kind = 'category' AND name = 'iMac'")->fetchColumn();
$autoForm = [
    'csrf' => testCsrf($adminPage), 'action' => 'save_device', 'location_kind' => 'area',
    'area_id' => (string) $areaId, 'room_id' => '', 'category_id' => (string) $categoryId,
    'status_id' => (string) $statusId, 'Charge' => '01',
];
$positionWidth = (int) $db->query('SELECT position_width FROM inventory_position_state WHERE id = 1')->fetchColumn();
$autoNumber = $areaCode . '01PC' . str_pad('1', $positionWidth, '0', STR_PAD_LEFT);
$secondAutoNumber = $areaCode . '01PC' . str_pad('2', $positionWidth, '0', STR_PAD_LEFT);
$thirdAutoNumber = $areaCode . '01PC' . str_pad('3', $positionWidth, '0', STR_PAD_LEFT);
$fourthAutoNumber = $areaCode . '01PC' . str_pad('4', $positionWidth, '0', STR_PAD_LEFT);
$oldNumber = $autoNumber;
$newNumber = $areaCode . '02PC' . str_pad('1', $positionWidth, '0', STR_PAD_LEFT);
$forgedNumber = 'TEST-MANUAL-' . bin2hex(random_bytes(6));
[$status] = testRequest('/', $cookie, [
    'csrf' => testCsrf($adminPage), 'action' => 'save_device', 'number_mode' => 'manual',
    'Inventarnummer' => 'MANUELL-DARF-NICHT-ANGELEGT-WERDEN',
]);
httpExpect($status === 400, 'Manuelle Inventarnummer ohne geplante Zuordnung wurde angenommen.');
[$status] = testRequest('/', $cookie, array_replace($autoForm, [
    'Händler' => ' Händler <Test> ', 'Garantieende' => '2028-02-29',
]));
httpExpect($status === 303, 'Geplante automatische Inventarnummer konnte nicht gespeichert werden.');
$query = $db->prepare('SELECT id FROM devices WHERE inventory_number = ?');
$query->execute([$oldNumber]);
$historyDeviceId = (int) $query->fetchColumn();
[$status, $editPage] = testRequest('/?id=' . $historyDeviceId, $cookie);
httpExpect($status === 200 && str_contains($editPage, 'Aktuelle Inventarnummer:')
    && str_contains($editPage, 'name="Charge"') && str_contains($editPage, 'name="status_id" required')
    && str_contains($editPage, 'name="Händler"') && str_contains($editPage, 'Händler &lt;Test&gt;')
    && str_contains($editPage, 'name="Garantieende"') && str_contains($editPage, 'value="2028-02-29"')
    && !str_contains($editPage, 'name="Inventarnummer"'),
    'Die Bearbeitung zeigt keine geplanten Stammdaten oder erlaubt manuelle Inventarnummern.');
[$status] = testRequest('/', $cookie, array_replace($autoForm, [
    'id' => (string) $historyDeviceId, 'Händler' => 'Nicht speichern', 'Garantieende' => '2027-02-29',
]));
$purchaseQuery = $db->prepare('SELECT dealer, warranty_ends_on FROM devices WHERE id = ?');
$purchaseQuery->execute([$historyDeviceId]);
$purchaseFields = $purchaseQuery->fetch();
httpExpect($status === 400 && $purchaseFields['dealer'] === 'Händler <Test>'
    && $purchaseFields['warranty_ends_on'] === '2028-02-29', 'Ungültiges Garantieende wurde gespeichert.');
[$status] = testRequest('/', $cookie, array_replace($autoForm, [
    'id' => (string) $historyDeviceId, 'Charge' => '02', 'Inventarnummer' => $forgedNumber,
    'Seriennummer' => 'serial_%!-unique', 'Produktname' => 'Testprodukt-Suche', 'Modell' => 'Testmodell-Suche',
]));
httpExpect($status === 303, 'Gerät mit geänderter Charge konnte nicht gespeichert werden.');
$purchaseQuery->execute([$historyDeviceId]);
$purchaseFields = $purchaseQuery->fetch();
httpExpect($purchaseFields['dealer'] === 'Händler <Test>' && $purchaseFields['warranty_ends_on'] === '2028-02-29',
    'Nicht übermittelte Kaufangaben wurden beim Bearbeiten überschrieben.');
$query = $db->prepare(
    'SELECT d.inventory_number, h.retired_at FROM inventory_number_history h
     JOIN inventory_identities i ON i.id = h.identity_id JOIN devices d ON d.id = i.device_id
     WHERE h.inventory_number = ?'
);
$query->execute([$oldNumber]);
$previous = $query->fetch();
httpExpect($previous !== false && $previous['inventory_number'] === $newNumber && $previous['retired_at'] !== null,
    'Die alte Inventarnummer wurde bei der automatischen Anpassung nicht historisiert.');
[$status, $updatedPage] = testRequest('/?id=' . $historyDeviceId, $cookie);
httpExpect($status === 200 && str_contains($updatedPage, $newNumber)
    && str_contains($updatedPage, 'Inventarnummer wurde automatisch angepasst'),
    'Die automatische Nummernänderung wurde nicht angezeigt oder der manipulierte Wert wurde übernommen.');
[$status] = testRequest('/', $cookie, array_replace($autoForm, ['Inventarnummer' => $oldNumber]));
httpExpect($status === 303, 'Ein Formularwert durfte die automatische Inventarnummer überschreiben.');
$query = $db->prepare('SELECT COUNT(*) FROM devices WHERE inventory_number = ?');
$query->execute([$oldNumber]);
httpExpect((int) $query->fetchColumn() === 0, 'Eine frühere Inventarnummer wurde erneut vergeben.');
$query = $db->prepare('SELECT COUNT(*) FROM devices WHERE inventory_number = ?');
$query->execute([$secondAutoNumber]);
httpExpect((int) $query->fetchColumn() === 1, 'Die automatische Vergabe übersprang die frühere Nummer nicht.');
[$status] = testRequest('/', $cookie, $autoForm);
httpExpect($status === 303, 'Ein weiteres Gerät konnte nicht automatisch nummeriert werden.');
$query->execute([$thirdAutoNumber]);
httpExpect($query->fetchColumn() !== false, 'Automatische Vergabe übersprang die historische Nummer nicht.');
$thirdDeviceQuery = $db->prepare('SELECT id FROM devices WHERE inventory_number = ?');
$thirdDeviceQuery->execute([$thirdAutoNumber]);
$thirdDeviceId = (int) $thirdDeviceQuery->fetchColumn();
[$status] = testRequest('/', $cookie, array_replace($autoForm, [
    'id' => (string) $thirdDeviceId, 'Händler' => 'Testhändler', 'Garantieende' => '2030-01-15',
]));
httpExpect($status === 303, 'Kaufangaben konnten nicht bearbeitet werden.');
[$status] = testRequest('/', $cookie, array_replace($autoForm, [
    'id' => (string) $thirdDeviceId, 'Händler' => '', 'Garantieende' => '',
]));
$purchaseQuery->execute([$thirdDeviceId]);
$clearedPurchaseFields = $purchaseQuery->fetch();
httpExpect($status === 303 && $clearedPurchaseFields['dealer'] === '' && $clearedPurchaseFields['warranty_ends_on'] === null,
    'Optionale Kaufangaben konnten nicht geleert werden.');

$db->prepare('UPDATE devices SET serial_number = ? WHERE inventory_number = ?')
    ->execute(['serialXXother', $thirdAutoNumber]);
[$status, $allDevices] = testRequest('/?geraete=1', $cookie);
httpExpect($status === 200 && str_contains($allDevices, $newNumber)
    && str_contains($allDevices, $thirdAutoNumber), 'Leere Suche zeigt nicht alle Geräte.');
[$status, $sharedPrefix] = testRequest('/?geraete=1&suche=' . rawurlencode($oldNumber), $cookie);
httpExpect($status === 200 && substr_count($sharedPrefix, 'href="/?id=' . $historyDeviceId . '"') === 1,
    'Mehrere passende Inventarnummern erzeugten doppelte Geräte.');
foreach ([$oldNumber, $newNumber, 'serial_%', 'serial_%!', 'Testprodukt-Suche', 'Testmodell-Suche'] as $term) {
    [$status, $searchPage] = testRequest('/?geraete=1&suche=' . rawurlencode($term), $cookie);
    httpExpect($status === 200 && str_contains($searchPage, $newNumber)
        && !str_contains($searchPage, $thirdAutoNumber), 'Inventarsuche lieferte nicht das erwartete Gerät.');
}
[$status, $searchPage] = testRequest('/?geraete=1&suche=' . rawurlencode('serial_X'), $cookie);
httpExpect($status === 200 && !str_contains($searchPage, $newNumber)
    && str_contains($searchPage, 'Keine passenden Geräte gefunden.'), 'Suchbegriff wurde als SQL-Platzhalter behandelt.');
[$status] = testRequest('/?geraete=1&suche%5B%5D=invalid', $cookie);
httpExpect($status === 400, 'Ungültiges Suchformat wurde akzeptiert.');
[$status] = testRequest('/?geraete=1&suche=' . str_repeat('x', 151), $cookie);
httpExpect($status === 400, 'Zu langer Suchbegriff wurde akzeptiert.');
[$status] = testRequest('/?geraete=1&suche=%FF', $cookie);
httpExpect($status === 400, 'Ungültiges UTF-8 wurde akzeptiert.');
[$status, $escapedSearch] = testRequest('/?geraete=1&suche=' . rawurlencode('<script>'), $cookie);
httpExpect($status === 200 && str_contains($escapedSearch, '&lt;script&gt;')
    && !str_contains($escapedSearch, '<script>'), 'Suchbegriff wurde nicht HTML-maskiert.');
[$status, $anonymousSearch] = testRequest('/?geraete=1&suche=' . rawurlencode($oldNumber), $probeCookie);
httpExpect($status === 200 && !str_contains($anonymousSearch, $newNumber), 'Unangemeldete Suche zeigte Inventardaten.');
$deletedNumber = 'TEST-DELETED-' . bin2hex(random_bytes(6));
$db->exec("INSERT INTO inventory_identities (device_id, deleted_at) VALUES (NULL, '2026-01-02 03:04:05')");
$deletedIdentity = (int) $db->lastInsertId();
$db->prepare('INSERT INTO inventory_number_history (inventory_number, identity_id, retired_at) VALUES (?, ?, NOW(6))')
    ->execute([$deletedNumber, $deletedIdentity]);
[$status, $deletedSearch] = testRequest('/?geraete=1&suche=' . rawurlencode($deletedNumber), $cookie);
httpExpect($status === 200 && str_contains($deletedSearch, 'Historie gelöschter Geräte')
    && str_contains($deletedSearch, $deletedNumber) && str_contains($deletedSearch, '2026-01-02 03:04:05'),
    'Minimierte Historie eines gelöschten Geräts fehlt.');
$db->prepare("INSERT INTO inventory_settings (kind, name) VALUES ('location', ?)")
    ->execute(['Filterstandort <Test>']);
$filterLocationId = (int) $db->lastInsertId();
$db->prepare("UPDATE devices SET inventory_location_id = ?, location = 'Anderer alter Standort' WHERE id = ?")
    ->execute([$filterLocationId, $historyDeviceId]);
$db->prepare('UPDATE devices SET location = ? WHERE inventory_number = ?')
    ->execute(['Alter Standort', $thirdAutoNumber]);
[$status] = testRequest('/', $cookie, array_replace($autoForm, [
    'location_kind' => 'room', 'area_id' => '', 'room_id' => (string) $roomId, 'Charge' => '03',
]));
httpExpect($status === 303, 'Gerät im Testraum konnte nicht angelegt werden.');
$query = $db->prepare('SELECT id FROM devices WHERE inventory_room_id = ? AND inventory_batch = ?');
$query->execute([$roomId, '03']);
$roomDeviceId = (int) $query->fetchColumn();
$typeId = (int) $db->query("SELECT id FROM inventory_settings WHERE kind = 'type' AND code = 'PC'")->fetchColumn();
$otherTypeId = (int) $db->query("SELECT id FROM inventory_settings WHERE kind = 'type' AND code = 'TB'")->fetchColumn();
$db->prepare("INSERT INTO inventory_settings (kind, name) VALUES ('status', ?)")->execute(['Anderer Filterstatus']);
$otherStatusId = (int) $db->lastInsertId();
$combinedFilter = http_build_query([
    'geraete' => '1', 'suche' => $oldNumber, 'bereich_raum' => 'area:' . $areaId,
    'geraeteart' => (string) $typeId, 'charge' => '02', 'standort' => 'Filterstandort <Test>',
    'status' => (string) $statusId,
]);
[$status, $filteredDevices] = testRequest('/?' . $combinedFilter, $cookie);
httpExpect($status === 200 && substr_count($filteredDevices, 'href="/?id=' . $historyDeviceId . '"') === 1
    && !str_contains($filteredDevices, 'href="/?id=' . $roomDeviceId . '"')
    && str_contains($filteredDevices, 'Filterstandort &lt;Test&gt;')
    && str_contains($filteredDevices, 'value="02"')
    && str_contains($filteredDevices, 'name="inventarexport"'), 'Kombinierte Inventarfilter, Suchhistorie oder Export fehlen.');
$db->prepare('UPDATE devices SET manufacturer = ? WHERE id = ?')
    ->execute([" =SUM(1;2)\n\"Test\"", $historyDeviceId]);
$inventoryExportEvents = (int) $db->query(
    "SELECT COUNT(*) FROM audit_events WHERE event_type = 'inventory_exported'"
)->fetchColumn();
[$status, $csv, $csvHeaders] = testRequest('/?' . $combinedFilter . '&inventarexport=1', $cookie);
$csvStream = fopen('php://temp', 'w+');
fwrite($csvStream, substr($csv, 3));
rewind($csvStream);
$csvColumns = fgetcsv($csvStream, 0, ';', '"', '');
$csvRow = fgetcsv($csvStream, 0, ';', '"', '');
$csvExtraRow = fgetcsv($csvStream, 0, ';', '"', '');
fclose($csvStream);
httpExpect($status === 200 && str_starts_with($csv, "\xEF\xBB\xBF")
    && str_contains(implode("\n", $csvHeaders), 'Content-Type: text/csv; charset=UTF-8')
    && str_contains(implode("\n", $csvHeaders), 'filename="geraete.csv"')
    && $csvColumns === array_keys(inventoryOverviewFields(true, true)) && is_array($csvRow)
    && count($csvRow) === count($csvColumns) && $csvRow[0] === $newNumber && $csvExtraRow === false
    && $csvRow[array_search('Hersteller', $csvColumns, true)] === "' =SUM(1;2)\n\"Test\""
    && $csvRow[array_search('Händler', $csvColumns, true)] === 'Händler <Test>'
    && $csvRow[array_search('Garantieende', $csvColumns, true)] === '2028-02-29'
    && $csvRow[array_search('Typ', $csvColumns, true)] !== ''
    && !str_contains($csv, $oldNumber) && !str_contains($csv, $thirdAutoNumber)
    && !str_contains($csv, 'test-private-recipient'),
    'Gefilterter Inventarexport ist fehlerhaft oder enthält ausgeschlossene Daten.');
$exportEvent = $db->query(
    "SELECT actor_id, details FROM audit_events WHERE event_type = 'inventory_exported' ORDER BY sequence DESC LIMIT 1"
)->fetch();
httpExpect((int) $db->query(
    "SELECT COUNT(*) FROM audit_events WHERE event_type = 'inventory_exported'"
)->fetchColumn() === $inventoryExportEvents + 1
    && (int) $exportEvent['actor_id'] === $adminId && $exportEvent['details'] === '[]',
    'Inventarexport wurde nicht minimal und korrekt protokolliert.');
[$status, $emptyCsv] = testRequest('/?geraete=1&inventarexport=1&suche=' . rawurlencode($deletedNumber), $cookie);
httpExpect($status === 200 && !str_contains($emptyCsv, $deletedNumber)
    && substr_count($emptyCsv, "\n") === 1, 'Gelöschte Geräte oder zusätzliche Zeilen im leeren Inventarexport.');
[$status] = testRequest('/?geraete=1&inventarexport=1&charge=00', $cookie);
httpExpect($status === 400, 'Inventarexport akzeptierte einen ungültigen Filter.');
[$status] = testRequest('/?inventarexport=1', $cookie);
httpExpect($status === 400, 'Inventarexport ohne Geräteansicht wurde akzeptiert.');
$originalAuditHash = $db->query('SELECT last_hash FROM audit_log_state WHERE id = 1')->fetchColumn();
$db->exec("UPDATE audit_log_state SET last_hash = REPEAT('0', 64) WHERE id = 1");
try {
    [$status, $failedExport, $failedHeaders] = testRequest('/?' . $combinedFilter . '&inventarexport=1', $cookie);
    httpExpect($status === 503 && !str_starts_with($failedExport, "\xEF\xBB\xBF")
        && !str_contains(implode("\n", $failedHeaders), 'text/csv')
        && !str_contains($failedExport, $newNumber), 'Inventarexport trotz fehlgeschlagener Audit-Protokollierung ausgegeben.');
} finally {
    $db->prepare('UPDATE audit_log_state SET last_hash = ? WHERE id = 1')->execute([$originalAuditHash]);
}
$db->prepare('UPDATE devices SET manufacturer = ? WHERE id = ?')->execute(['', $historyDeviceId]);
foreach ([
    ['bereich_raum' => 'room:' . $roomId, 'expected' => $roomDeviceId],
    ['charge' => '01', 'expected' => null],
    ['standort' => 'Alter Standort', 'expected' => null],
    ['geraeteart' => (string) $otherTypeId, 'expected' => null],
    ['status' => (string) $otherStatusId, 'expected' => null],
] as $case) {
    $expectedId = $case['expected'];
    unset($case['expected']);
    [$status, $filteredDevices] = testRequest('/?' . http_build_query(['geraete' => '1'] + $case), $cookie);
    httpExpect($status === 200 && !str_contains($filteredDevices, 'href="/?id=' . $historyDeviceId . '"')
        && ($expectedId === null || str_contains($filteredDevices, 'href="/?id=' . $expectedId . '"'))
        && (!isset($case['standort']) || str_contains($filteredDevices, $thirdAutoNumber)),
        'Einzelner Inventarfilter lieferte falsche Geräte.');
}
[$status, $filteredDeleted] = testRequest('/?' . http_build_query([
    'geraete' => '1', 'suche' => $deletedNumber, 'bereich_raum' => 'area:' . $areaId,
]), $cookie);
httpExpect($status === 200 && !str_contains($filteredDeleted, 'Historie gelöschter Geräte')
    && str_contains($filteredDeleted, 'Gelöschte Geräte erscheinen bei gesetzten Filtern nicht'),
    'Gelöschte Inventarhistorie wird irreführend mit aktuellen Filtern kombiniert.');
foreach ([
    'bereich_raum=area%3A0', 'bereich_raum=room%3A999999999',
    'geraeteart%5B%5D=1', 'status=999999999', 'charge=00', 'charge=1', 'standort=Unbekannt',
] as $invalidFilter) {
    [$status] = testRequest('/?geraete=1&' . $invalidFilter, $cookie);
    httpExpect($status === 400, 'Ungültiger Inventarfilter wurde akzeptiert.');
}
$db->exec('RENAME TABLE inventory_number_history TO test_hidden_number_history, inventory_identities TO test_hidden_identities');
try {
    [$status, $withoutHistory] = testRequest('/?geraete=1&suche=' . rawurlencode('Testprodukt-Suche'), $cookie);
    httpExpect($status === 200 && str_contains($withoutHistory, $newNumber)
        && str_contains($withoutHistory, 'Die Inventarnummernhistorie ist noch nicht eingerichtet.'),
        'Suche ohne Historientabellen oder Warnung fehlgeschlagen.');
    [$status, $withoutHistory] = testRequest('/?geraete=1&suche=' . rawurlencode($oldNumber), $cookie);
    httpExpect($status === 200 && !str_contains($withoutHistory, $newNumber),
        'Suche ohne Historientabellen zeigte ein nicht passendes Gerät.');
} finally {
    $db->exec('RENAME TABLE test_hidden_identities TO inventory_identities, test_hidden_number_history TO inventory_number_history');
}

$otherName = 'test-user-' . bin2hex(random_bytes(6));
$otherPassword = 'other-password-' . bin2hex(random_bytes(8));
[$status] = testRequest('/?konten=1', $cookie, [
    'csrf' => testCsrf($adminPage), 'action' => 'create_user', 'new_username' => $otherName,
    'new_password' => $otherPassword, 'confirm_password' => $otherPassword, 'two_factor_profile' => 'read_only',
    'can_manage_handover' => '1',
]);
httpExpect($status === 403, 'Deaktiviertes Ausgaberecht konnte vergeben werden.');
$query = $db->prepare('SELECT COUNT(*) FROM app_users WHERE username = ?');
$query->execute([$otherName]);
httpExpect((int) $query->fetchColumn() === 0, 'Abgewiesener Antrag legte ein Konto an.');
[$status] = testRequest('/?konten=1', $cookie, [
    'csrf' => testCsrf($adminPage), 'action' => 'create_user', 'new_username' => $otherName,
    'new_password' => $otherPassword, 'confirm_password' => $otherPassword, 'two_factor_profile' => 'read_only',
]);
httpExpect($status === 303, 'Konto konnte nicht angelegt werden.');
$query = $db->prepare('SELECT id, can_manage_licenses, can_view_license_keys FROM app_users WHERE username = ?');
$query->execute([$otherName]);
$otherAccount = $query->fetch();
$otherId = (int) $otherAccount['id'];
httpExpect(!(bool) $otherAccount['can_manage_licenses'] && !(bool) $otherAccount['can_view_license_keys'],
    'Ein neues Konto erhielt unerwartet Lizenzrechte.');
$permissions->execute([$otherId]);
$defaultPermissions = $permissions->fetch();
httpExpect(!(bool) $defaultPermissions['can_read_inventory'] && !(bool) $defaultPermissions['can_edit_inventory'],
    'Ein neues Konto erhielt unerwartet Inventarzugriff.');
$db->prepare('UPDATE app_users SET can_manage_handover = 1 WHERE id = ?')->execute([$otherId]);
$db->prepare("INSERT INTO devices (inventory_number, category, model, location, device_condition, notes)
    VALUES (?, '', '', '', 'Gut', '')")->execute(['test-device-' . bin2hex(random_bytes(6))]);
$deviceId = (int) $db->lastInsertId();
$db->prepare("INSERT INTO handovers (device_id, recipient_id, recipient_class, kind, handed_over_on)
    VALUES (?, 'test-private-recipient', 'test-class', 'loan', '2026-01-01')")->execute([$deviceId]);
$db->exec('ALTER TABLE devices DROP CHECK ck_devices_deletion_marked, DROP COLUMN deletion_marked');
try {
    [$status, $legacyMarkPage] = testRequest('/?id=' . $deviceId, $cookie);
    httpExpect($status === 200 && str_contains($legacyMarkPage, 'Die Löschvormerkung ist noch nicht eingerichtet.')
        && !str_contains($legacyMarkPage, 'name="deletion_mark"'),
        'Fehlende Vormerkungsmigration wurde nicht korrekt angezeigt.');
    [$status] = testRequest('/?id=' . $deviceId, $cookie, [
        'csrf' => testCsrf($adminPage), 'action' => 'set_device_deletion_mark', 'id' => (string) $deviceId,
        'previous_mark' => '0', 'deletion_mark' => '1',
    ]);
    httpExpect($status === 503, 'Vormerkung ohne Migration wurde erlaubt.');
    [$status] = testRequest('/?geraete=1&loeschvormerkung=ja', $cookie);
    httpExpect($status === 400, 'Vormerkungsfilter ohne Migration wurde erlaubt.');
} finally {
    $db->exec('ALTER TABLE devices ADD COLUMN deletion_marked TINYINT UNSIGNED NOT NULL DEFAULT 0,
        ADD CONSTRAINT ck_devices_deletion_marked CHECK (deletion_marked IN (0, 1))');
}
$otherCookie = '';
[$status, $otherPage] = testLogin($otherCookie, $otherName, $otherPassword);
httpExpect($status === 200 && str_contains($otherPage, 'dringend empfohlen'), 'Freiwilliger 2FA-Hinweis fehlt.');
[$status] = testRequest('/?geraete=1', $otherCookie);
httpExpect($status === 403, 'Konto ohne Inventarrecht konnte die Geräteübersicht lesen.');
[$status] = testRequest('/?geraete=1&inventarexport=1', $otherCookie);
httpExpect($status === 403, 'Inventarexport ohne Inventar-Leserecht erlaubt.');
$anonymousInventoryCookie = '';
[$status] = testRequest('/?geraete=1&inventarexport=1', $anonymousInventoryCookie);
httpExpect($status === 403, 'Inventarexport ohne Anmeldung erlaubt.');
[$status] = testRequest('/?konten=1', $otherCookie, [
    'csrf' => testCsrf($otherPage), 'action' => 'set_inventory_access_permissions',
    'account_id' => (string) $otherId, 'can_read_inventory' => '1',
]);
httpExpect($status === 403, 'Nichtadministratives Konto konnte Inventarberechtigungen vergeben.');
[$status] = testRequest('/?konten=1', $otherCookie, [
    'csrf' => testCsrf($otherPage), 'action' => 'set_license_permissions',
    'account_id' => (string) $otherId, 'can_manage_licenses' => '1', 'can_view_license_keys' => '1',
]);
httpExpect($status === 403, 'Nichtadministratives Konto konnte Lizenzberechtigungen vergeben.');
[$status] = testRequest('/?konten=1', $cookie, [
    'csrf' => testCsrf($adminPage), 'action' => 'set_license_permissions',
    'account_id' => (string) $otherId, 'can_manage_licenses' => '1',
]);
$licensePermissions = $db->prepare('SELECT can_manage_licenses, can_view_license_keys FROM app_users WHERE id = ?');
$licensePermissions->execute([$otherId]);
$managerOnly = $licensePermissions->fetch();
httpExpect($status === 303 && (bool) $managerOnly['can_manage_licenses'] && !(bool) $managerOnly['can_view_license_keys'],
    'Lizenzverwaltung gewährte automatisch Schlüsselanzeige.');
[$status] = testRequest('/?konten=1', $cookie, [
    'csrf' => testCsrf($adminPage), 'action' => 'set_license_permissions',
    'account_id' => (string) $otherId, 'can_view_license_keys' => '1',
]);
$licensePermissions->execute([$otherId]);
$keyViewerOnly = $licensePermissions->fetch();
httpExpect($status === 303 && !(bool) $keyViewerOnly['can_manage_licenses'] && (bool) $keyViewerOnly['can_view_license_keys'],
    'Schlüsselanzeigerecht konnte nicht unabhängig vergeben werden.');
[$status] = testRequest('/?konten=1', $cookie, [
    'csrf' => testCsrf($adminPage), 'action' => 'set_license_permissions',
    'account_id' => (string) $otherId, 'can_manage_licenses' => '1', 'can_view_license_keys' => '1',
]);
$licensePermissions->execute([$otherId]);
$allLicensePermissions = $licensePermissions->fetch();
httpExpect($status === 303 && (bool) $allLicensePermissions['can_manage_licenses']
    && (bool) $allLicensePermissions['can_view_license_keys'],
    'Lizenzrechte konnten nicht gemeinsam vergeben werden.');
$licensePermissionAudit = $db->prepare(
    "SELECT COUNT(*) FROM audit_events
     WHERE event_type = 'permission_changed' AND target_id = ?
       AND JSON_UNQUOTE(JSON_EXTRACT(details, '$.permission')) = 'license_module'"
);
$licensePermissionAudit->execute([$otherId]);
httpExpect((int) $licensePermissionAudit->fetchColumn() === 3,
    'Lizenzberechtigungsänderungen wurden nicht korrekt protokolliert.');
[$status] = testRequest('/', $otherCookie, [
    'csrf' => testCsrf($otherPage), 'action' => 'save_device', 'Inventarnummer' => 'UNAUTHORIZED',
]);
httpExpect($status === 403, 'Konto ohne Inventarrecht konnte ein Gerät anlegen.');
[$status] = testRequest('/?konten=1', $cookie, [
    'csrf' => testCsrf($adminPage), 'action' => 'set_inventory_access_permissions',
    'account_id' => (string) $otherId, 'can_read_inventory' => '1',
]);
httpExpect($status === 303, 'Inventar-Leserecht konnte nicht einzeln vergeben werden.');

[$status] = testRequest('/?konten=1', $cookie, [
    'csrf' => testCsrf($adminPage), 'action' => 'set_license_permissions',
    'account_id' => (string) $adminId, 'can_manage_licenses' => '1', 'can_view_license_keys' => '1',
]);
httpExpect($status === 303, 'Lizenzrechte konnten dem Administratorkonto nicht vergeben werden.');
$productsImport = "import_id;name;publisher\np1;Importprodukt;Hersteller\n";
$poolsImport = "import_id;product_import_id;license_model;purchased_quantity;supplier;purchase_date;purchase_price;contract_reference;status;valid_from;expires_on;renewal_cycle\n"
    . "l1;p1;device;2;;;;;active;2025-01-01;2025-12-31;annual\n";
[$status] = testRequest('/?konten=1', $cookie, [
    'csrf' => testCsrf($adminPage), 'action' => 'set_license_permissions', 'account_id' => (string) $otherId,
]);
httpExpect($status === 303, 'Lizenzrecht für Importtest konnte nicht entzogen werden.');
[$status] = testLicenseUpload($otherCookie, testCsrf($otherPage), $productsImport, $poolsImport);
httpExpect($status === 403, 'Lizenzimport ohne Verwaltungsrecht zugelassen.');
[$status] = testRequest('/?konten=1', $cookie, [
    'csrf' => testCsrf($adminPage), 'action' => 'set_license_permissions',
    'account_id' => (string) $otherId, 'can_manage_licenses' => '1', 'can_view_license_keys' => '1',
]);
httpExpect($status === 303, 'Lizenzrecht für Importtest konnte nicht wiederhergestellt werden.');
[$status] = testRequest('/?konten=1', $cookie, [
    'csrf' => testCsrf($adminPage), 'action' => 'set_inventory_access_permissions', 'account_id' => (string) $otherId,
]);
httpExpect($status === 303, 'Inventarrecht für Importtest konnte nicht entzogen werden.');
[$status] = testLicenseUpload($otherCookie, testCsrf($otherPage), $productsImport, $poolsImport);
httpExpect($status === 403, 'Lizenzimport ohne Inventar-Leserecht zugelassen.');
[$status] = testRequest('/?konten=1', $cookie, [
    'csrf' => testCsrf($adminPage), 'action' => 'set_inventory_access_permissions',
    'account_id' => (string) $otherId, 'can_read_inventory' => '1',
]);
httpExpect($status === 303, 'Inventarrecht für Importtest konnte nicht wiederhergestellt werden.');
[$status] = testLicenseUpload($cookie, str_repeat('0', 64), $productsImport, $poolsImport);
httpExpect($status === 400, 'Lizenzimport akzeptierte einen ungültigen CSRF-Wert.');
[$status] = testLicenseUpload($cookie, testCsrf($adminPage), $productsImport, str_replace('l1;p1;', 'l1;fehlt;', $poolsImport));
httpExpect($status === 400 && (int) $db->query('SELECT COUNT(*) FROM software_products')->fetchColumn() === 0,
    'Ungültiger Import wurde akzeptiert oder teilweise gespeichert.');
[$status] = testLicenseUpload($cookie, testCsrf($adminPage),
    $productsImport . "p2;IMPORTPRODUKT;Hersteller\n", $poolsImport);
httpExpect($status === 400 && (int) $db->query('SELECT COUNT(*) FROM software_products')->fetchColumn() === 0,
    'Produkte mit derselben Datenbankidentität wurden nicht vor der Vorschau abgelehnt.');
[$status] = testLicenseUpload($cookie, testCsrf($adminPage), $productsImport, $poolsImport);
httpExpect($status === 303, 'Gültige Lizenzimportvorschau fehlgeschlagen.');
[$status, $importPage] = testRequest('/?lizenzen=1&importvorschau=1', $cookie);
httpExpect($status === 200 && str_contains($importPage, 'Importprodukt')
    && preg_match('/name="import_nonce" value="([a-f0-9]{64})"/', $importPage, $importNonce),
    'Lizenzimportvorschau oder Bestätigung fehlt.');
[$status] = testRequest('/?lizenzen=1', $cookie, [
    'csrf' => testCsrf($importPage), 'action' => 'cancel_license_import',
]);
httpExpect($status === 303, 'Importvorschau konnte nicht verworfen werden.');
[$status] = testRequest('/?lizenzen=1&importvorschau=1', $cookie, [
    'csrf' => testCsrf($importPage), 'action' => 'confirm_license_import', 'import_nonce' => $importNonce[1],
]);
httpExpect($status === 400, 'Verworfene Importvorschau konnte noch gespeichert werden.');
[$status] = testLicenseUpload($cookie, testCsrf($adminPage), $productsImport, $poolsImport);
[$status, $importPage] = testRequest('/?lizenzen=1&importvorschau=1', $cookie);
[$status] = testRequest('/?lizenzen=1&importvorschau=1', $cookie, [
    'csrf' => testCsrf($importPage), 'action' => 'confirm_license_import', 'import_nonce' => str_repeat('0', 64),
]);
httpExpect($status === 400 && (int) $db->query('SELECT COUNT(*) FROM software_products')->fetchColumn() === 0,
    'Lizenzimport ohne gültige Vorschaubestätigung gespeichert.');
[$status] = testLicenseUpload($cookie, testCsrf($adminPage), $productsImport, $poolsImport);
[$status, $importPage] = testRequest('/?lizenzen=1&importvorschau=1', $cookie);
preg_match('/name="import_nonce" value="([a-f0-9]{64})"/', $importPage, $importNonce);
$db->exec("INSERT INTO software_products (name, publisher, notes) VALUES ('Zwischenzeitlich', '', '')");
[$status] = testRequest('/?lizenzen=1&importvorschau=1', $cookie, [
    'csrf' => testCsrf($importPage), 'action' => 'confirm_license_import', 'import_nonce' => $importNonce[1],
]);
httpExpect($status === 400 && (int) $db->query('SELECT COUNT(*) FROM license_pools')->fetchColumn() === 0,
    'Lizenzimport trotz zwischenzeitlicher Katalogänderung durchgeführt.');
$db->exec("DELETE FROM software_products WHERE name = 'Zwischenzeitlich'");
$originalAuditHash = $db->query('SELECT last_hash FROM audit_log_state WHERE id = 1')->fetchColumn();
$db->exec("UPDATE audit_log_state SET last_hash = REPEAT('0', 64) WHERE id = 1");
try {
    [$status] = testRequest('/?lizenzen=1&importvorschau=1', $cookie, [
        'csrf' => testCsrf($importPage), 'action' => 'confirm_license_import', 'import_nonce' => $importNonce[1],
    ]);
    httpExpect($status === 500 && (int) $db->query('SELECT COUNT(*) FROM software_products')->fetchColumn() === 0
        && (int) $db->query('SELECT COUNT(*) FROM license_pools')->fetchColumn() === 0
        && (int) $db->query('SELECT COUNT(*) FROM license_periods')->fetchColumn() === 0,
        'Audit-Fehler führte zu einem teilweisen Import.');
} finally {
    $db->prepare('UPDATE audit_log_state SET last_hash = ? WHERE id = 1')->execute([$originalAuditHash]);
}
[$status] = testRequest('/?lizenzen=1&importvorschau=1', $cookie, [
    'csrf' => testCsrf($importPage), 'action' => 'confirm_license_import', 'import_nonce' => $importNonce[1],
]);
httpExpect($status === 303 && (int) $db->query('SELECT COUNT(*) FROM software_products')->fetchColumn() === 1
    && (int) $db->query('SELECT COUNT(*) FROM license_pools')->fetchColumn() === 1
    && (int) $db->query('SELECT COUNT(*) FROM license_periods')->fetchColumn() === 1
    && $db->query("SELECT import_id FROM software_products WHERE name = 'Importprodukt'")->fetchColumn() === 'p1'
    && $db->query("SELECT import_id FROM license_pools WHERE license_model = 'device'")->fetchColumn() === 'l1'
    && (int) $db->query("SELECT COUNT(*) FROM audit_events WHERE event_type = 'license_metadata_imported'")->fetchColumn() === 1,
    'Lizenz-Erstimport, stabile IDs oder Audit-Protokoll fehlgeschlagen.');
$query = $db->prepare("SELECT id FROM license_pools WHERE import_id = 'l1'");
$query->execute();
$reminderPoolId = (int) $query->fetchColumn();
[$status] = testRequest('/?lizenzen=1', $cookie, [
    'csrf' => testCsrf($adminPage), 'action' => 'save_license_expiry_reminder',
    'pool_id' => (string) $reminderPoolId, 'lead_days' => '30', 'recipient_ids' => [(string) $adminId],
]);
httpExpect($status === 303, 'Lizenzablaufhinweis konnte nicht gespeichert werden.');
$dashboard = '';
[$status, $dashboard] = testRequest('/', $cookie);
httpExpect($status === 200 && str_contains($dashboard, 'Lizenzablaufhinweise')
    && str_contains($dashboard, 'Abgelaufen am 2025-12-31'),
    'Empfänger sieht den abgelaufenen Lizenzhinweis im Dashboard nicht.');
[$status, $otherDashboard] = testRequest('/', $otherCookie);
httpExpect($status === 200 && !str_contains($otherDashboard, 'Lizenzablaufhinweise'),
    'Nicht ausgewähltes Konto sieht den Lizenzablaufhinweis.');
[$status] = testRequest('/?lizenzen=1', $cookie, [
    'csrf' => testCsrf($adminPage), 'action' => 'save_license_expiry_reminder',
    'pool_id' => (string) $reminderPoolId, 'lead_days' => '30', 'recipient_ids' => ['999999999'],
]);
httpExpect($status === 400 && (int) $db->query(
    'SELECT COUNT(*) FROM license_expiry_reminder_recipients WHERE license_pool_id = ' . $reminderPoolId
)->fetchColumn() === 1, 'Ungültiger Empfänger wurde akzeptiert oder bestehende Auswahl geändert.');
[$status] = testRequest('/?lizenzen=1', $cookie, [
    'csrf' => testCsrf($adminPage), 'action' => 'clear_license_expiry_reminder',
    'pool_id' => (string) $reminderPoolId,
]);
httpExpect($status === 400, 'Ablaufhinweis konnte ohne ausdrückliche Bestätigung entfernt werden.');
[$status] = testRequest('/?lizenzen=1', $cookie, [
    'csrf' => testCsrf($adminPage), 'action' => 'clear_license_expiry_reminder',
    'pool_id' => (string) $reminderPoolId, 'confirm_clear_reminder' => '1',
]);
httpExpect($status === 303, 'Ablaufhinweis konnte nicht entfernt werden.');
[$status, $dashboard] = testRequest('/', $cookie);
httpExpect($status === 200 && !str_contains($dashboard, 'Lizenzablaufhinweise')
    && (int) $db->query(
        "SELECT COUNT(*) FROM audit_events WHERE event_type IN ('license_expiry_reminder_saved', 'license_expiry_reminder_cleared')"
    )->fetchColumn() === 2, 'Entfernter Ablaufhinweis wird angezeigt oder nicht protokolliert.');
[$status] = testLicenseUpload($cookie, testCsrf($adminPage), $productsImport, $poolsImport);
httpExpect($status === 400 && (int) $db->query('SELECT COUNT(*) FROM license_pools')->fetchColumn() === 1,
    'Wiederholter Erstimport wurde zugelassen.');
$licenseProductName = 'HTTP-Lizenztest-' . bin2hex(random_bytes(6));
[$status] = testRequest('/?lizenzen=1', $cookie, [
    'csrf' => testCsrf($adminPage), 'action' => 'save_license_product',
    'product_name' => $licenseProductName, 'active' => '1',
]);
httpExpect($status === 303, 'Testprodukt konnte nicht über HTTP angelegt werden.');
$query = $db->prepare('SELECT id FROM software_products WHERE name = ?');
$query->execute([$licenseProductName]);
$licenseProductId = (int) $query->fetchColumn();
httpExpect($licenseProductId > 0, 'Testprodukt wurde nicht gespeichert.');
[$status] = testRequest('/?lizenzen=1', $cookie, [
    'csrf' => testCsrf($adminPage), 'action' => 'save_license_pool',
    'product_id' => (string) $licenseProductId, 'license_model' => 'site', 'status' => 'active',
]);
httpExpect($status === 303, 'Testlizenzbestand konnte nicht über HTTP angelegt werden.');
$query = $db->prepare('SELECT id FROM license_pools WHERE product_id = ?');
$query->execute([$licenseProductId]);
$licensePoolId = (int) $query->fetchColumn();
httpExpect($licensePoolId > 0, 'Testlizenzbestand wurde nicht gespeichert.');
$testLicenseKey = 'HTTP-TEST-KEY-' . bin2hex(random_bytes(12));
[$status, $body, $headers] = testRequest('/?lizenzen=1', $cookie, [
    'csrf' => testCsrf($adminPage), 'action' => 'store_license_key',
    'pool_id' => (string) $licensePoolId, 'license_key' => $testLicenseKey,
]);
httpExpect($status === 303 && !str_contains($body . implode("\n", $headers), $testLicenseKey),
    'Testschlüssel konnte nicht sicher über HTTP gespeichert werden.');
$query = $db->prepare('SELECT id, encrypted_value FROM license_keys WHERE license_pool_id = ?');
$query->execute([$licensePoolId]);
$keyRecord = $query->fetch();
httpExpect(is_array($keyRecord) && !str_contains($keyRecord['encrypted_value'], $testLicenseKey),
    'Testschlüssel fehlt oder wurde nicht verschlüsselt gespeichert.');
[$status, $inventoryCsv] = testRequest('/?geraete=1&inventarexport=1', $cookie);
httpExpect($status === 200 && !str_contains($inventoryCsv, $testLicenseKey)
    && !str_contains($inventoryCsv, 'test-private-recipient') && !str_contains($inventoryCsv, $deletedNumber),
    'Inventarexport enthält Lizenzschlüssel, Ausgabedaten oder gelöschte Geräte.');
$licenseKeyId = (string) $keyRecord['id'];
[$status, $licensePage] = testRequest('/?lizenzen=1', $cookie);
httpExpect($status === 200 && !str_contains($licensePage, $testLicenseKey)
    && str_contains($licensePage, 'name="action" value="show_license_key"'),
    'Lizenzübersicht enthält Klartext oder das Anzeigeformular fehlt.');
[$status, $body] = testRequest('/?lizenzen=1', $cookie, [
    'csrf' => str_repeat('0', 64), 'action' => 'show_license_key', 'key_id' => $licenseKeyId,
]);
httpExpect($status === 400 && !str_contains($body, $testLicenseKey), 'Schlüsselanzeige ohne gültiges CSRF-Token erlaubt.');
[$status] = testRequest('/?konten=1', $cookie, [
    'csrf' => testCsrf($adminPage), 'action' => 'set_license_permissions',
    'account_id' => (string) $adminId, 'can_manage_licenses' => '1',
]);
httpExpect($status === 303, 'Schlüsselanzeigerecht konnte nicht entzogen werden.');
[$status, $body] = testRequest('/?lizenzen=1', $cookie, [
    'csrf' => testCsrf($licensePage), 'action' => 'show_license_key', 'key_id' => $licenseKeyId,
]);
httpExpect($status === 403 && !str_contains($body, $testLicenseKey), 'Schlüsselanzeige ohne separates Anzeigerecht erlaubt.');
[$status, $body] = testRequest('/?lizenzen=1', $cookie, [
    'csrf' => testCsrf($licensePage), 'action' => 'search_license_key', 'license_key' => $testLicenseKey,
]);
httpExpect($status === 403 && !str_contains($body, $testLicenseKey),
    'Exakte Schlüsselsuche ohne separates Anzeigerecht erlaubt.');
[$status] = testRequest('/?konten=1', $cookie, [
    'csrf' => testCsrf($adminPage), 'action' => 'set_license_permissions',
    'account_id' => (string) $adminId, 'can_manage_licenses' => '1', 'can_view_license_keys' => '1',
]);
httpExpect($status === 303, 'Schlüsselanzeigerecht konnte nicht wiederhergestellt werden.');
[$status, $body, $headers] = testRequest('/?lizenzen=1', $cookie, [
    'csrf' => testCsrf($licensePage), 'action' => 'search_license_key', 'license_key' => $testLicenseKey,
]);
$searchLocation = implode("\n", $headers);
httpExpect($status === 303 && str_contains($searchLocation, 'Location: /?lizenzen=1&schluesselsuche=1')
    && !str_contains($body . $searchLocation, $testLicenseKey),
    'Exakte Schlüsselsuche speicherte oder zeigte den Suchwert in der Antwort.');
[$status, $keySearchPage] = testRequest('/?lizenzen=1&schluesselsuche=1', $cookie);
httpExpect($status === 200 && str_contains($keySearchPage, 'Ergebnis der exakten Schlüsselsuche')
    && str_contains($keySearchPage, $licenseProductName) && !str_contains($keySearchPage, $testLicenseKey),
    'Exakte Schlüsselsuche zeigte keinen passenden Lizenzbestand oder legte den Schlüssel offen.');
[$status, $body, $headers] = testRequest('/?lizenzen=1', $cookie, [
    'csrf' => testCsrf($keySearchPage), 'action' => 'search_license_key',
    'license_key' => substr($testLicenseKey, 0, -1),
]);
httpExpect($status === 303 && !str_contains($body . implode("\n", $headers), $testLicenseKey),
    'Schlüsselsuche für einen unvollständigen Schlüssel wurde nicht sicher beendet.');
[$status, $keySearchPage] = testRequest('/?lizenzen=1&schluesselsuche=1', $cookie);
httpExpect($status === 200 && str_contains($keySearchPage, 'Kein aktiver Treffer gefunden.')
    && !str_contains($keySearchPage, $testLicenseKey),
    'Schlüsselsuche akzeptierte einen Teiltreffer statt exakter Übereinstimmung.');
[$status] = testRequest('/?konten=1', $cookie, [
    'csrf' => testCsrf($adminPage), 'action' => 'set_inventory_access_permissions',
    'account_id' => (string) $adminId,
]);
httpExpect($status === 303, 'Inventar-Leserecht konnte nicht entzogen werden.');
[$status, $body] = testRequest('/?lizenzen=1', $cookie, [
    'csrf' => testCsrf($licensePage), 'action' => 'show_license_key', 'key_id' => $licenseKeyId,
]);
httpExpect($status === 403 && !str_contains($body, $testLicenseKey), 'Schlüsselanzeige ohne Inventar-Leserecht erlaubt.');
[$status] = testRequest('/?konten=1', $cookie, [
    'csrf' => testCsrf($adminPage), 'action' => 'set_inventory_access_permissions',
    'account_id' => (string) $adminId, 'can_read_inventory' => '1', 'can_edit_inventory' => '1',
]);
httpExpect($status === 303, 'Inventarberechtigungen konnten nicht wiederhergestellt werden.');
$pendingCookie = '';
[$status, $pendingPage] = testLogin($pendingCookie, $username, $password);
[$status, $body] = testRequest('/?lizenzen=1', $pendingCookie, [
    'csrf' => testCsrf($pendingPage), 'action' => 'show_license_key', 'key_id' => $licenseKeyId,
]);
httpExpect($status === 403 && !str_contains($body, $testLicenseKey), 'Schlüsselanzeige vor Abschluss der Anmeldung erlaubt.');
[$status, $otherLicensePage] = testRequest('/?lizenzen=1', $otherCookie);
[$status, $body] = testRequest('/?lizenzen=1', $otherCookie, [
    'csrf' => testCsrf($otherLicensePage), 'action' => 'show_license_key', 'key_id' => $licenseKeyId,
]);
httpExpect($status === 403 && !str_contains($body, $testLicenseKey), 'Schlüsselanzeige ohne abgeschlossene 2FA erlaubt.');
[$status, $body, $headers] = testRequest('/?lizenzen=1', $cookie, [
    'csrf' => testCsrf($licensePage), 'action' => 'show_license_key', 'key_id' => $licenseKeyId,
]);
$headerText = strtolower(implode("\n", $headers));
httpExpect($status === 200 && $body === $testLicenseKey
    && str_contains($headerText, 'content-type: text/plain; charset=utf-8')
    && str_contains($headerText, 'cache-control: no-store')
    && str_contains($headerText, "content-security-policy: default-src 'none'; frame-ancestors 'none'")
    && str_contains($headerText, 'referrer-policy: no-referrer'),
    'Berechtigte Anzeige oder Schutzheader der Schlüsselantwort fehlerhaft.');
[$status] = testRequest('/?lizenzen=1', $cookie, [
    'csrf' => testCsrf($licensePage), 'action' => 'revoke_license_key',
    'pool_id' => (string) $licensePoolId, 'key_id' => $licenseKeyId, 'confirm_revoke' => '1',
]);
httpExpect($status === 303, 'Testschlüssel konnte nicht über HTTP widerrufen werden.');
[$status, $body] = testRequest('/?lizenzen=1', $cookie, [
    'csrf' => testCsrf($licensePage), 'action' => 'show_license_key', 'key_id' => $licenseKeyId,
]);
httpExpect($status === 400 && !str_contains($body, $testLicenseKey), 'Widerrufener Schlüssel blieb anzeigbar.');
[$status, $body, $headers] = testRequest('/?lizenzen=1', $cookie, [
    'csrf' => testCsrf($licensePage), 'action' => 'search_license_key', 'license_key' => $testLicenseKey,
]);
httpExpect($status === 303, 'Exakte Suche eines widerrufenen Schlüssels wurde nicht abgeschlossen.');
[$status, $keySearchPage] = testRequest('/?lizenzen=1&schluesselsuche=1', $cookie);
httpExpect($status === 200 && str_contains($keySearchPage, 'Kein aktiver Treffer gefunden.'),
    'Widerrufener Schlüssel wurde über die exakte Suche gefunden.');
$query = $db->prepare(
    "SELECT event_type, details FROM audit_events
     WHERE entity_type = 'license_key' AND entity_id = ? ORDER BY sequence"
);
$query->execute([$licenseKeyId]);
$keyEvents = $query->fetchAll();
httpExpect(array_column($keyEvents, 'event_type') === ['license_key_stored', 'license_key_viewed', 'license_key_revoked']
    && !str_contains(json_encode($keyEvents, JSON_THROW_ON_ERROR), $testLicenseKey),
    'Schlüsselaktionen wurden nicht korrekt oder mit Klartext protokolliert.');

[$status] = testRequest('/?lizenzen=1', $cookie, [
    'csrf' => testCsrf($licensePage), 'action' => 'save_license_pool',
    'product_id' => (string) $licenseProductId, 'license_model' => 'device',
    'purchased_quantity' => '1', 'status' => 'active',
]);
httpExpect($status === 303, 'Gerätelizenzbestand konnte nicht angelegt werden.');
$query = $db->prepare("SELECT id FROM license_pools WHERE product_id = ? AND license_model = 'device'");
$query->execute([$licenseProductId]);
$devicePoolId = (int) $query->fetchColumn();
httpExpect($devicePoolId > 0, 'Gerätelizenzbestand fehlt.');
[$status, $freePage] = testRequest('/?lizenzen=1&suche=' . rawurlencode($licenseProductName)
    . '&modell=device&belegung=free', $otherCookie);
httpExpect($status === 200 && !str_contains($freePage, 'Keine Lizenzbestände gefunden.')
    && str_contains($freePage, 'value="free" selected'), 'Nicht belegte Gerätelizenz wurde nicht als frei gefunden.');
$db->prepare("INSERT INTO devices (inventory_number, category, model, location, device_condition, notes)
    VALUES (?, '', '', '', 'Gut', '')")->execute(['test-license-device-' . bin2hex(random_bytes(6))]);
$secondLicenseDeviceId = (int) $db->lastInsertId();
[$status] = testRequest('/?lizenzen=1', $pendingCookie, [
    'csrf' => testCsrf($pendingPage), 'action' => 'assign_license_device',
    'pool_id' => (string) $devicePoolId, 'device_id' => (string) $deviceId,
]);
httpExpect($status === 403, 'Unvollständige Anmeldung erlaubte eine Geräte-Lizenzzuordnung.');
[$status] = testRequest('/?lizenzen=1', $cookie, [
    'csrf' => testCsrf($licensePage), 'action' => 'assign_license_device',
    'pool_id' => (string) $devicePoolId, 'device_id' => (string) $deviceId,
]);
httpExpect($status === 303, 'Gerät konnte nicht zugeordnet werden.');
[$status, $assignmentPage] = testRequest('/?lizenzen=1', $cookie);
httpExpect($status === 200 && str_contains($assignmentPage, '1 zugeordnet')
    && str_contains($assignmentPage, '0 frei'), 'Zuordnung und freie Plätze werden nicht angezeigt.');
[$status, $fullPage] = testRequest('/?lizenzen=1&suche=' . rawurlencode($licenseProductName)
    . '&modell=device&belegung=free', $otherCookie);
httpExpect($status === 200 && str_contains($fullPage, 'Keine Lizenzbestände gefunden.'),
    'Vollständig belegte Gerätelizenz wurde als frei gefunden.');
[$status, $assignedDevicePage] = testRequest('/?id=' . $deviceId, $otherCookie);
httpExpect($status === 200 && str_contains($assignedDevicePage, 'Zugeordnete Lizenzbestände')
    && str_contains($assignedDevicePage, $licenseProductName),
    'Ein leseberechtigtes Konto sieht die Lizenzzuordnung in den Gerätedetails nicht.');
[$status, $warningPage] = testRequest('/?lizenzen=1', $cookie, [
    'csrf' => testCsrf($assignmentPage), 'action' => 'assign_license_device',
    'pool_id' => (string) $devicePoolId, 'device_id' => (string) $secondLicenseDeviceId,
]);
httpExpect($status === 409 && str_contains($warningPage, 'Platzüberschreitung bestätigen')
    && str_contains($warningPage, $licenseProductName)
    && str_contains($warningPage, 'Gekauft sind 1 Plätze'), 'Warnung vor Platzüberschreitung fehlt.');
$query = $db->prepare('SELECT COUNT(*) FROM license_device_assignments WHERE license_pool_id = ? AND removed_at IS NULL');
$query->execute([$devicePoolId]);
httpExpect((int) $query->fetchColumn() === 1, 'Überschreitung wurde ohne Bestätigung gespeichert.');
[$status] = testRequest('/?lizenzen=1', $cookie, [
    'csrf' => testCsrf($warningPage), 'action' => 'assign_license_device',
    'pool_id' => (string) $devicePoolId, 'device_id' => (string) $secondLicenseDeviceId,
    'confirm_over_limit' => '1', 'confirmed_count' => '0', 'confirmed_quantity' => '1',
]);
httpExpect($status === 409, 'Eine veraltete Überschreitungsbestätigung wurde akzeptiert.');
[$status] = testRequest('/?lizenzen=1', $cookie, [
    'csrf' => testCsrf($warningPage), 'action' => 'assign_license_device',
    'pool_id' => (string) $devicePoolId, 'device_id' => (string) $secondLicenseDeviceId,
    'confirm_over_limit' => '1', 'confirmed_count' => '1', 'confirmed_quantity' => '1',
]);
httpExpect($status === 303, 'Bestätigte Überschreitung wurde nicht gespeichert.');
[$status, $assignmentPage] = testRequest('/?lizenzen=1', $cookie);
httpExpect($status === 200 && str_contains($assignmentPage, '1 überzählig'),
    'Die Platzüberschreitung wird nicht angezeigt.');
[$status, $overPage] = testRequest('/?lizenzen=1&suche=' . rawurlencode($licenseProductName)
    . '&modell=device&belegung=over', $otherCookie);
httpExpect($status === 200 && str_contains($overPage, '1 überzählig'),
    'Überschrittene Gerätelizenz wurde nicht gefunden.');
$query = $db->prepare(
    'SELECT id FROM license_device_assignments WHERE license_pool_id = ? AND device_id = ? AND removed_at IS NULL'
);
$query->execute([$devicePoolId, $secondLicenseDeviceId]);
$assignmentId = (int) $query->fetchColumn();
[$status] = testRequest('/?lizenzen=1', $cookie, [
    'csrf' => testCsrf($assignmentPage), 'action' => 'unassign_license_device',
    'pool_id' => (string) $devicePoolId, 'assignment_id' => (string) $assignmentId, 'confirm_unassign' => '1',
]);
httpExpect($status === 303, 'Gerätezuordnung konnte nicht entfernt werden.');
[$status, $overPage] = testRequest('/?lizenzen=1&suche=' . rawurlencode($licenseProductName)
    . '&modell=device&belegung=over', $otherCookie);
httpExpect($status === 200 && str_contains($overPage, 'Keine Lizenzbestände gefunden.'),
    'Entfernte Gerätezuordnung wurde bei der Belegung gezählt.');
$query = $db->prepare(
    "SELECT event_type FROM audit_events WHERE entity_type = 'license_assignment' AND entity_id = ? ORDER BY sequence"
);
$query->execute([(string) $assignmentId]);
httpExpect($query->fetchAll(PDO::FETCH_COLUMN) === ['license_device_assigned', 'license_device_unassigned'],
    'Zuordnung und Entfernung wurden nicht protokolliert.');

[$status] = testRequest('/?lizenzen=1', $cookie, [
    'csrf' => testCsrf($licensePage), 'action' => 'save_license_pool',
    'product_id' => (string) $licenseProductId, 'license_model' => 'user',
    'purchased_quantity' => '1', 'status' => 'active',
]);
httpExpect($status === 303, 'Benutzerlizenzbestand konnte nicht angelegt werden.');
$query = $db->prepare("SELECT id FROM license_pools WHERE product_id = ? AND license_model = 'user'");
$query->execute([$licenseProductId]);
$userPoolId = (int) $query->fetchColumn();
$userName = 'test-user-<tag>-' . bin2hex(random_bytes(6));
[$status] = testRequest('/?konten=1', $cookie, [
    'csrf' => testCsrf($adminPage), 'action' => 'set_license_permissions',
    'account_id' => (string) $otherId, 'can_view_license_keys' => '1',
]);
httpExpect($status === 303, 'Lizenzverwaltungsrecht für den Lesetest konnte nicht entzogen werden.');
[$status] = testRequest('/?lizenzen=1', $otherCookie, [
    'csrf' => testCsrf($otherLicensePage), 'action' => 'assign_license_user',
    'pool_id' => (string) $userPoolId, 'user_name' => $userName,
]);
httpExpect($status === 403, 'Leserecht allein erlaubte eine Benutzer-Lizenzzuordnung.');
[$status] = testRequest('/?konten=1', $cookie, [
    'csrf' => testCsrf($adminPage), 'action' => 'set_license_permissions',
    'account_id' => (string) $otherId, 'can_manage_licenses' => '1', 'can_view_license_keys' => '1',
]);
httpExpect($status === 303, 'Lizenzverwaltungsrecht konnte nicht wiederhergestellt werden.');
[$status] = testRequest('/?lizenzen=1', $cookie, [
    'csrf' => 'invalid', 'action' => 'assign_license_user',
    'pool_id' => (string) $userPoolId, 'user_name' => $userName,
]);
httpExpect($status === 400, 'Benutzer-Lizenzzuordnung ohne gültiges CSRF-Token erlaubt.');
[$status] = testRequest('/?lizenzen=1', $cookie, [
    'csrf' => testCsrf($assignmentPage), 'action' => 'assign_license_user',
    'pool_id' => (string) $userPoolId, 'user_name' => $userName,
]);
httpExpect($status === 303, 'Benutzerkennung konnte nicht zugeordnet werden.');
$query = $db->prepare('SELECT id FROM license_user_assignments WHERE license_pool_id = ? AND removed_at IS NULL');
$query->execute([$userPoolId]);
$firstUserAssignmentId = (int) $query->fetchColumn();
[$status] = testRequest('/?konten=1', $cookie, [
    'csrf' => testCsrf($adminPage), 'action' => 'set_inventory_access_permissions',
    'account_id' => (string) $otherId,
]);
httpExpect($status === 303, 'Inventar-Leserecht konnte für den Lizenztest nicht entzogen werden.');
[$status] = testRequest('/?lizenzen=1&lizenzexport=1', $otherCookie);
httpExpect($status === 403, 'Lizenzexport ohne Inventar-Leserecht erlaubt.');
$anonymousCookie = '';
[$status] = testRequest('/?lizenzen=1&lizenzexport=1', $anonymousCookie);
httpExpect($status === 403, 'Lizenzexport ohne Anmeldung erlaubt.');
$db->prepare('UPDATE app_users SET can_manage_documentation = 1, can_read_restricted_documents = 1 WHERE id = ?')
    ->execute([$adminId]);
$membership = $db->prepare("INSERT INTO documentation_group_members (group_key, user_id) VALUES ('it', ?)");
$membership->execute([$adminId]);
$membership->execute([$otherId]);
$documentInput = [
    'title' => 'Drucktest eingeschränkt',
    'document_type' => 'work_instruction',
    'is_restricted' => '1',
    'responsible_id' => (string) $adminId,
    'next_review_on' => '2030-01-15',
    'markdown_content' => '<script>Testinhalt</script>',
];
$printDocument = documentationCreate($db, $adminId, true, $documentInput);
$documentInput['title'] = 'Drucktest aktuell';
$documentInput['is_restricted'] = '0';
$documentInput['markdown_content'] = 'Aktueller Testinhalt';
documentationUpdate($db, $printDocument['id'], $adminId, true, $documentInput);
$printUrl = '/?dokumentation=1&dokument=' . $printDocument['id'] . '&druck=1';
$printEventsBefore = (int) $db->query(
    "SELECT COUNT(*) FROM audit_events WHERE event_type = 'documentation_print_viewed'"
)->fetchColumn();
[$status] = testRequest($printUrl, $anonymousCookie);
httpExpect($status === 403, 'Druckansicht ohne Anmeldung erlaubt.');
[$status] = testRequest($printUrl, $otherCookie);
httpExpect($status === 403, 'Druckansicht ohne abgeschlossene 2FA erlaubt.');
$db->prepare("DELETE FROM documentation_group_members WHERE group_key = 'it' AND user_id = ?")->execute([$adminId]);
[$status] = testRequest($printUrl, $cookie);
httpExpect($status === 403, 'Druckansicht ohne IT-Gruppenmitgliedschaft erlaubt.');
$membership->execute([$adminId]);
$db->prepare('UPDATE app_users SET can_read_restricted_documents = 0 WHERE id = ?')->execute([$adminId]);
[$status] = testRequest($printUrl . '&version=1', $cookie);
httpExpect($status === 404, 'Druckansicht einer eingeschränkten Fassung ohne Leserecht erlaubt.');
$db->prepare('UPDATE app_users SET can_read_restricted_documents = 1 WHERE id = ?')->execute([$adminId]);
httpExpect((int) $db->query(
    "SELECT COUNT(*) FROM audit_events WHERE event_type = 'documentation_print_viewed'"
)->fetchColumn() === $printEventsBefore, 'Abgewiesene Druckansicht wurde als erfolgreich protokolliert.');
[$status, $printBody, $printHeaders] = testRequest($printUrl, $cookie);
httpExpect($status === 200 && str_contains($printBody, 'Drucktest aktuell')
    && str_contains($printBody, 'Aktueller Testinhalt') && !str_contains($printBody, 'Drucktest eingeschränkt')
    && str_contains(implode("\n", $printHeaders), 'Cache-Control: no-store'),
    'Die Druckansicht zeigt nicht ausschließlich die aktuelle Fassung oder ist nicht gegen Caching geschützt.');
[$status, $printBody] = testRequest($printUrl . '&version=1', $cookie);
httpExpect($status === 200 && str_contains($printBody, 'Drucktest eingeschränkt')
    && str_contains($printBody, '&lt;script&gt;Testinhalt&lt;/script&gt;')
    && !str_contains($printBody, 'Aktueller Testinhalt'),
    'Die Druckansicht zeigt die frühere Fassung nicht sicher und getrennt an.');
httpExpect((int) $db->query(
    "SELECT COUNT(*) FROM audit_events WHERE event_type = 'documentation_print_viewed'"
)->fetchColumn() === $printEventsBefore + 2, 'Druckansichten wurden nicht protokolliert.');
$documentUrl = '/?dokumentation=1&dokument=' . $printDocument['id'];
[$status] = testRequest($documentUrl, $cookie, [
    'csrf' => testCsrf($adminPage), 'action' => 'link_document_device',
    'document_id' => (string) $printDocument['id'], 'device_id' => (string) $deviceId,
]);
httpExpect($status === 303, 'Geräteverknüpfung konnte nicht angelegt werden.');
[$status, $documentPage] = testRequest($documentUrl, $cookie);
httpExpect($status === 200 && str_contains($documentPage, 'Verknüpfte Geräte und Zubehör')
    && str_contains($documentPage, '/?id=' . $deviceId), 'Geräteverknüpfung fehlt in der Dokumentansicht.');
[$status, $linkedDevicePage] = testRequest('/?id=' . $deviceId, $cookie);
httpExpect($status === 200 && str_contains($linkedDevicePage, 'Verknüpfte Dokumente')
    && str_contains($linkedDevicePage, 'Drucktest aktuell')
    && str_contains($linkedDevicePage, 'dokument=' . $printDocument['id']),
    'Die Geräteansicht zeigt das verknüpfte Dokument nicht an.');
$restrictedDeviceInput = $documentInput;
$restrictedDeviceInput['title'] = 'Eingeschränktes Gerätedokument';
$restrictedDeviceInput['is_restricted'] = '1';
$restrictedDeviceDocument = documentationCreate($db, $adminId, true, $restrictedDeviceInput);
[$status] = testRequest($documentUrl, $cookie, [
    'csrf' => testCsrf($adminPage), 'action' => 'link_document_device',
    'document_id' => (string) $restrictedDeviceDocument['id'], 'device_id' => (string) $deviceId,
]);
httpExpect($status === 303, 'Eingeschränktes Dokument konnte nicht verknüpft werden.');
$deviceReadEvents = $db->prepare(
    "SELECT COUNT(*) FROM audit_events WHERE event_type = 'documentation_read'
     AND entity_type = 'document' AND entity_id = ? AND details LIKE '%device_detail%'"
);
$deviceReadEvents->execute([(string) $restrictedDeviceDocument['id']]);
$deviceReadEventsBefore = (int) $deviceReadEvents->fetchColumn();
[$status, $linkedDevicePage] = testRequest('/?id=' . $deviceId, $cookie);
$deviceReadEvents->execute([(string) $restrictedDeviceDocument['id']]);
httpExpect($status === 200 && str_contains($linkedDevicePage, 'Eingeschränktes Gerätedokument')
    && (int) $deviceReadEvents->fetchColumn() === $deviceReadEventsBefore + 1,
    'Eingeschränktes Gerätedokument wurde nicht angezeigt oder sein Aufruf nicht protokolliert.');
[$status] = testRequest('/?konten=1', $cookie, [
    'csrf' => testCsrf($adminPage), 'action' => 'set_inventory_access_permissions',
    'account_id' => (string) $otherId, 'can_read_inventory' => '1',
]);
httpExpect($status === 303, 'Inventar-Leserecht für den Dokumenttest konnte nicht vergeben werden.');
[$status, $otherDevicePage] = testRequest('/?id=' . $deviceId, $otherCookie);
httpExpect($status === 200 && str_contains($otherDevicePage, 'Drucktest aktuell')
    && !str_contains($otherDevicePage, 'Eingeschränktes Gerätedokument'),
    'Die Geräteansicht umgeht das Leserecht für eingeschränkte Dokumente.');
$db->prepare("DELETE FROM documentation_group_members WHERE group_key = 'it' AND user_id = ?")->execute([$otherId]);
[$status, $otherDevicePage] = testRequest('/?id=' . $deviceId, $otherCookie);
httpExpect($status === 200 && !str_contains($otherDevicePage, 'Verknüpfte Dokumente')
    && !str_contains($otherDevicePage, 'Drucktest aktuell'),
    'Die Geräteansicht zeigt Dokumente ohne IT-Gruppenmitgliedschaft.');
$membership->execute([$otherId]);
[$status] = testRequest('/?konten=1', $cookie, [
    'csrf' => testCsrf($adminPage), 'action' => 'set_inventory_access_permissions',
    'account_id' => (string) $otherId,
]);
httpExpect($status === 303, 'Inventar-Leserecht für den Dokumenttest konnte nicht entzogen werden.');
[$status] = testRequest($documentUrl, $cookie, [
    'csrf' => testCsrf($adminPage), 'action' => 'archive_documentation',
    'document_id' => (string) $printDocument['id'],
]);
httpExpect($status === 303, 'Verknüpftes Dokument konnte nicht archiviert werden.');
[$status, $linkedDevicePage] = testRequest('/?id=' . $deviceId, $cookie);
httpExpect($status === 200 && str_contains($linkedDevicePage, 'Drucktest aktuell')
    && str_contains($linkedDevicePage, 'Archiviert'), 'Archivierte Dokumentverknüpfung fehlt in der Geräteansicht.');
[$status] = testRequest($documentUrl, $cookie, [
    'csrf' => testCsrf($adminPage), 'action' => 'unlink_document_device',
    'document_id' => (string) $printDocument['id'], 'device_id' => (string) $deviceId,
]);
httpExpect($status === 400, 'Verknüpfung eines archivierten Dokuments konnte entfernt werden.');
[$status] = testRequest($documentUrl, $cookie, [
    'csrf' => testCsrf($adminPage), 'action' => 'unarchive_documentation',
    'document_id' => (string) $printDocument['id'],
]);
httpExpect($status === 303, 'Verknüpftes Dokument konnte nicht wiederhergestellt werden.');
[$status] = testRequest($documentUrl, $cookie, [
    'csrf' => testCsrf($adminPage), 'action' => 'unlink_document_device',
    'document_id' => (string) $restrictedDeviceDocument['id'], 'device_id' => (string) $deviceId,
]);
httpExpect($status === 303, 'Eingeschränktes Dokument konnte nicht entknüpft werden.');
[$status, $unprivilegedDocumentPage] = testRequest($documentUrl, $otherCookie);
httpExpect($status === 200 && !str_contains($unprivilegedDocumentPage, 'Verknüpfte Geräte und Zubehör')
    && !str_contains($unprivilegedDocumentPage, '/?id=' . $deviceId),
    'Geräteverknüpfung wurde ohne Inventar-Leserecht angezeigt.');
[$status] = testRequest($documentUrl, $otherCookie, [
    'csrf' => testCsrf($otherLicensePage), 'action' => 'unlink_document_device',
    'document_id' => (string) $printDocument['id'], 'device_id' => (string) $deviceId,
]);
httpExpect($status === 403, 'Geräteverknüpfung konnte ohne notwendige Rechte entfernt werden.');
[$status] = testRequest($documentUrl, $cookie, [
    'csrf' => testCsrf($adminPage), 'action' => 'link_document_device',
    'document_id' => (string) $printDocument['id'], 'device_id' => (string) $deviceId,
]);
httpExpect($status === 400, 'Doppelte Geräteverknüpfung wurde akzeptiert.');
[$status] = testRequest($documentUrl, $cookie, [
    'csrf' => testCsrf($adminPage), 'action' => 'unlink_document_device',
    'document_id' => (string) $printDocument['id'], 'device_id' => (string) $deviceId,
]);
httpExpect($status === 303, 'Geräteverknüpfung konnte nicht entfernt werden.');
[$status, $linkedDevicePage] = testRequest('/?id=' . $deviceId, $cookie);
httpExpect($status === 200 && !str_contains($linkedDevicePage, 'Drucktest aktuell'),
    'Das entfernte Dokument wird in der Geräteansicht weiterhin angezeigt.');
$documentLinkEvents = $db->prepare(
    "SELECT event_type FROM audit_events WHERE entity_type = 'document' AND entity_id = ?
     AND event_type IN ('documentation_device_linked', 'documentation_device_unlinked') ORDER BY sequence"
);
$documentLinkEvents->execute([(string) $printDocument['id']]);
httpExpect($documentLinkEvents->fetchAll(PDO::FETCH_COLUMN)
    === ['documentation_device_linked', 'documentation_device_unlinked'],
    'Geräteverknüpfung und Entfernung wurden nicht korrekt protokolliert.');
foreach ([$printDocument['id'], $restrictedDeviceDocument['id']] as $linkedDocumentId) {
    [$status] = testRequest($documentUrl, $cookie, [
        'csrf' => testCsrf($adminPage), 'action' => 'link_document_license_pool',
        'document_id' => (string) $linkedDocumentId, 'pool_id' => (string) $userPoolId,
    ]);
    httpExpect($status === 303, 'Lizenzbestand konnte nicht mit Dokument verknüpft werden.');
}
[$status, $documentPage] = testRequest($documentUrl, $cookie);
httpExpect($status === 200 && str_contains($documentPage, 'Verknüpfte Lizenzbestände')
    && str_contains($documentPage, '/?lizenzen=1#license-pool-' . $userPoolId)
    && !str_contains($documentPage, $testLicenseKey),
    'Lizenzverknüpfung fehlt in der Dokumentansicht.');
$poolReadEvents = $db->prepare(
    "SELECT COUNT(*) FROM audit_events WHERE event_type = 'documentation_read'
     AND entity_type = 'document' AND entity_id = ? AND details LIKE '%license_pool%'"
);
$poolReadEvents->execute([(string) $restrictedDeviceDocument['id']]);
$poolReadBefore = (int) $poolReadEvents->fetchColumn();
[$status, $linkedPoolPage] = testRequest('/?lizenzen=1', $cookie);
$poolReadEvents->execute([(string) $restrictedDeviceDocument['id']]);
httpExpect($status === 200 && str_contains($linkedPoolPage, 'Drucktest aktuell')
    && str_contains($linkedPoolPage, 'Eingeschränktes Gerätedokument')
    && (int) $poolReadEvents->fetchColumn() === $poolReadBefore + 1,
    'Lizenzansicht zeigt die Dokumente nicht oder protokolliert den eingeschränkten Zugriff nicht.');
[$status, $unprivilegedDocumentPage] = testRequest($documentUrl, $otherCookie);
httpExpect($status === 200 && !str_contains($unprivilegedDocumentPage, 'Verknüpfte Lizenzbestände'),
    'Lizenzverknüpfung ohne Inventar-Leserecht angezeigt.');
[$status] = testRequest($documentUrl, $otherCookie, [
    'csrf' => testCsrf($otherLicensePage), 'action' => 'unlink_document_license_pool',
    'document_id' => (string) $printDocument['id'], 'pool_id' => (string) $userPoolId,
]);
httpExpect($status === 403, 'Lizenzverknüpfung ohne Rechte verändert.');
[$status] = testRequest($documentUrl, $cookie, [
    'csrf' => 'invalid', 'action' => 'unlink_document_license_pool',
    'document_id' => (string) $printDocument['id'], 'pool_id' => (string) $userPoolId,
]);
httpExpect($status === 400, 'Lizenzverknüpfung ohne CSRF-Schutz verändert.');
[$status] = testRequest($documentUrl, $cookie, [
    'csrf' => testCsrf($adminPage), 'action' => 'link_document_license_pool',
    'document_id' => (string) $printDocument['id'], 'pool_id' => (string) $userPoolId,
]);
httpExpect($status === 400, 'Doppelte Lizenzverknüpfung wurde akzeptiert.');
[$status] = testRequest('/?konten=1', $cookie, [
    'csrf' => testCsrf($adminPage), 'action' => 'set_inventory_access_permissions',
    'account_id' => (string) $otherId, 'can_read_inventory' => '1',
]);
httpExpect($status === 303, 'Inventar-Leserecht konnte nicht gesetzt werden.');
[$status, $otherPoolPage] = testRequest('/?lizenzen=1', $otherCookie);
httpExpect($status === 200 && str_contains($otherPoolPage, 'Drucktest aktuell')
    && !str_contains($otherPoolPage, 'Eingeschränktes Gerätedokument'),
    'Lizenzansicht zeigt eingeschränkte Dokumente ohne Berechtigung und 2FA.');
[$status] = testRequest('/?konten=1', $cookie, [
    'csrf' => testCsrf($adminPage), 'action' => 'set_inventory_access_permissions',
    'account_id' => (string) $otherId,
]);
httpExpect($status === 303, 'Inventar-Leserecht konnte nicht entzogen werden.');
[$status] = testRequest($documentUrl, $cookie, [
    'csrf' => testCsrf($adminPage), 'action' => 'archive_documentation',
    'document_id' => (string) $printDocument['id'],
]);
httpExpect($status === 303, 'Dokument konnte nicht archiviert werden.');
[$status, $linkedPoolPage] = testRequest('/?lizenzen=1', $cookie);
httpExpect($status === 200 && str_contains($linkedPoolPage, 'Drucktest aktuell')
    && str_contains($linkedPoolPage, 'Archiviert'), 'Archiviertes Dokument fehlt in der Lizenzansicht.');
[$status] = testRequest($documentUrl, $cookie, [
    'csrf' => testCsrf($adminPage), 'action' => 'unlink_document_license_pool',
    'document_id' => (string) $printDocument['id'], 'pool_id' => (string) $userPoolId,
]);
httpExpect($status === 400, 'Lizenzverknüpfung eines archivierten Dokuments verändert.');
[$status] = testRequest($documentUrl, $cookie, [
    'csrf' => testCsrf($adminPage), 'action' => 'unarchive_documentation',
    'document_id' => (string) $printDocument['id'],
]);
httpExpect($status === 303, 'Dokument konnte nicht wiederhergestellt werden.');
$db->prepare("UPDATE license_pools SET status = 'archived' WHERE id = ?")->execute([$userPoolId]);
[$status, $documentPage] = testRequest($documentUrl, $cookie);
httpExpect($status === 200 && str_contains($documentPage, '/?lizenzen=1#license-pool-' . $userPoolId),
    'Archivierter Lizenzbestand fehlt in der Dokumentansicht.');
[$status] = testRequest($documentUrl, $cookie, [
    'csrf' => testCsrf($adminPage), 'action' => 'unlink_document_license_pool',
    'document_id' => (string) $printDocument['id'], 'pool_id' => (string) $userPoolId,
]);
httpExpect($status === 400, 'Verknüpfung eines archivierten Lizenzbestands verändert.');
$db->prepare("UPDATE license_pools SET status = 'active' WHERE id = ?")->execute([$userPoolId]);
[$status] = testRequest($documentUrl, $cookie, [
    'csrf' => testCsrf($adminPage), 'action' => 'unlink_document_license_pool',
    'document_id' => (string) $printDocument['id'], 'pool_id' => (string) $userPoolId,
]);
httpExpect($status === 303, 'Lizenzverknüpfung konnte nicht entfernt werden.');
$poolLinkEvents = $db->prepare(
    "SELECT event_type FROM audit_events WHERE entity_type = 'document' AND entity_id = ?
     AND event_type IN ('documentation_license_pool_linked', 'documentation_license_pool_unlinked') ORDER BY sequence"
);
$poolLinkEvents->execute([(string) $printDocument['id']]);
httpExpect($poolLinkEvents->fetchAll(PDO::FETCH_COLUMN)
    === ['documentation_license_pool_linked', 'documentation_license_pool_unlinked'],
    'Lizenzverknüpfung und Entfernung wurden nicht korrekt protokolliert.');
foreach ([$printDocument['id'], $restrictedDeviceDocument['id']] as $linkedDocumentId) {
    [$status] = testRequest($documentUrl, $cookie, [
        'csrf' => testCsrf($adminPage), 'action' => 'link_document_software_product',
        'document_id' => (string) $linkedDocumentId, 'product_id' => (string) $licenseProductId,
    ]);
    httpExpect($status === 303, 'Softwareprodukt konnte nicht mit Dokument verknüpft werden.');
}
[$status, $documentPage] = testRequest($documentUrl, $cookie);
httpExpect($status === 200 && str_contains($documentPage, 'Verknüpfte Softwareprodukte')
    && str_contains($documentPage, '/?lizenzen=1#software-product-' . $licenseProductId)
    && !str_contains($documentPage, $testLicenseKey), 'Softwareprodukt fehlt in der Dokumentansicht.');
$productReadEvents = $db->prepare(
    "SELECT COUNT(*) FROM audit_events WHERE event_type = 'documentation_read'
     AND entity_type = 'document' AND entity_id = ? AND details LIKE '%software_product%'"
);
$productReadEvents->execute([(string) $restrictedDeviceDocument['id']]);
$productReadBefore = (int) $productReadEvents->fetchColumn();
[$status, $productPage] = testRequest('/?lizenzen=1', $cookie);
$productReadEvents->execute([(string) $restrictedDeviceDocument['id']]);
httpExpect($status === 200 && str_contains($productPage, 'id="software-product-' . $licenseProductId . '"')
    && str_contains($productPage, 'Drucktest aktuell')
    && str_contains($productPage, 'Eingeschränktes Gerätedokument')
    && (int) $productReadEvents->fetchColumn() === $productReadBefore + 1,
    'Produktansicht oder Protokollierung eingeschränkter Dokumente fehlerhaft.');
[$status, $unprivilegedDocumentPage] = testRequest($documentUrl, $otherCookie);
httpExpect($status === 200 && !str_contains($unprivilegedDocumentPage, 'Verknüpfte Softwareprodukte'),
    'Softwareproduktverknüpfung ohne Inventar-Leserecht angezeigt.');
[$status] = testRequest($documentUrl, $otherCookie, [
    'csrf' => testCsrf($otherLicensePage), 'action' => 'unlink_document_software_product',
    'document_id' => (string) $printDocument['id'], 'product_id' => (string) $licenseProductId,
]);
httpExpect($status === 403, 'Softwareproduktverknüpfung ohne Rechte verändert.');
[$status] = testRequest($documentUrl, $cookie, [
    'csrf' => 'invalid', 'action' => 'unlink_document_software_product',
    'document_id' => (string) $printDocument['id'], 'product_id' => (string) $licenseProductId,
]);
httpExpect($status === 400, 'Softwareproduktverknüpfung ohne CSRF-Schutz verändert.');
[$status] = testRequest($documentUrl, $cookie, [
    'csrf' => testCsrf($adminPage), 'action' => 'link_document_software_product',
    'document_id' => (string) $printDocument['id'], 'product_id' => (string) $licenseProductId,
]);
httpExpect($status === 400, 'Doppelte Softwareproduktverknüpfung wurde akzeptiert.');
[$status] = testRequest('/?konten=1', $cookie, [
    'csrf' => testCsrf($adminPage), 'action' => 'set_inventory_access_permissions',
    'account_id' => (string) $otherId, 'can_read_inventory' => '1',
]);
httpExpect($status === 303, 'Inventar-Leserecht konnte nicht gesetzt werden.');
[$status, $otherProductPage] = testRequest('/?lizenzen=1', $otherCookie);
httpExpect($status === 200 && str_contains($otherProductPage, 'Drucktest aktuell')
    && !str_contains($otherProductPage, 'Eingeschränktes Gerätedokument'),
    'Produktansicht zeigt eingeschränkte Dokumente ohne Berechtigung und 2FA.');
[$status] = testRequest('/?konten=1', $cookie, [
    'csrf' => testCsrf($adminPage), 'action' => 'set_inventory_access_permissions',
    'account_id' => (string) $otherId,
]);
httpExpect($status === 303, 'Inventar-Leserecht konnte nicht entzogen werden.');
[$status] = testRequest($documentUrl, $cookie, [
    'csrf' => testCsrf($adminPage), 'action' => 'archive_documentation',
    'document_id' => (string) $printDocument['id'],
]);
httpExpect($status === 303, 'Dokument konnte nicht archiviert werden.');
[$status, $productPage] = testRequest('/?lizenzen=1', $cookie);
httpExpect($status === 200 && str_contains($productPage, 'Drucktest aktuell')
    && str_contains($productPage, 'Archiviert'), 'Archiviertes Dokument fehlt in der Produktansicht.');
[$status] = testRequest($documentUrl, $cookie, [
    'csrf' => testCsrf($adminPage), 'action' => 'unlink_document_software_product',
    'document_id' => (string) $printDocument['id'], 'product_id' => (string) $licenseProductId,
]);
httpExpect($status === 400, 'Softwareproduktverknüpfung eines archivierten Dokuments verändert.');
[$status] = testRequest($documentUrl, $cookie, [
    'csrf' => testCsrf($adminPage), 'action' => 'unarchive_documentation',
    'document_id' => (string) $printDocument['id'],
]);
httpExpect($status === 303, 'Dokument konnte nicht wiederhergestellt werden.');
$db->prepare('UPDATE software_products SET active = 0 WHERE id = ?')->execute([$licenseProductId]);
[$status, $documentPage] = testRequest($documentUrl, $cookie);
httpExpect($status === 200 && str_contains($documentPage, '/?lizenzen=1#software-product-' . $licenseProductId)
    && str_contains($documentPage, 'Inaktiv'), 'Inaktives Produkt fehlt in der Dokumentansicht.');
$db->exec('RENAME TABLE document_device_links TO test_document_device_links');
try {
    [$status, $documentPage] = testRequest($documentUrl, $cookie);
    httpExpect($status === 200 && str_contains($documentPage, '/?lizenzen=1#software-product-' . $licenseProductId)
        && str_contains($documentPage, '/?lizenzen=1#license-pool-' . $userPoolId) === false
        && str_contains($documentPage, 'Keine Lizenzbestände verknüpft.'),
        'Lizenzverknüpfungen hängen fälschlich von der Geräteverknüpfungsmigration ab.');
} finally {
    $db->exec('RENAME TABLE test_document_device_links TO document_device_links');
}
[$status] = testRequest($documentUrl, $cookie, [
    'csrf' => testCsrf($adminPage), 'action' => 'unlink_document_software_product',
    'document_id' => (string) $printDocument['id'], 'product_id' => (string) $licenseProductId,
]);
httpExpect($status === 303, 'Verknüpfung eines inaktiven Softwareprodukts konnte nicht entfernt werden.');
$db->prepare('UPDATE software_products SET active = 1 WHERE id = ?')->execute([$licenseProductId]);
$productLinkEvents = $db->prepare(
    "SELECT event_type FROM audit_events WHERE entity_type = 'document' AND entity_id = ?
     AND event_type IN ('documentation_software_product_linked', 'documentation_software_product_unlinked') ORDER BY sequence"
);
$productLinkEvents->execute([(string) $printDocument['id']]);
httpExpect($productLinkEvents->fetchAll(PDO::FETCH_COLUMN)
    === ['documentation_software_product_linked', 'documentation_software_product_unlinked'],
    'Softwareproduktverknüpfung und Entfernung wurden nicht korrekt protokolliert.');
$db->prepare('UPDATE app_users SET can_manage_tickets = 1 WHERE id = ?')->execute([$adminId]);
$db->prepare(
    "INSERT INTO tickets (device_id, created_by, inventory_number_snapshot, subject, category, description)
     VALUES (?, ?, 'test-ticket-device', 'Dokument-Ticket-Test', 'device', 'Testbeschreibung')"
)->execute([$deviceId, $adminId]);
$documentTicketId = (int) $db->lastInsertId();
$markEvents = $db->prepare(
    "SELECT event_type, details FROM audit_events WHERE event_type = 'device_deletion_mark_changed'
     AND entity_type = 'device' AND entity_id = ? ORDER BY sequence"
);
[$status, $markPage] = testRequest('/?id=' . $deviceId, $cookie);
httpExpect($status === 200 && str_contains($markPage, 'Verknüpfte Tickets: 1.')
    && str_contains($markPage, 'Aktive Lizenzzuordnungen: 1.')
    && str_contains($markPage, 'name="deletion_mark"'), 'Hinweise zur Löschvormerkung fehlen.');
$markInput = [
    'csrf' => testCsrf($adminPage), 'action' => 'set_device_deletion_mark', 'id' => (string) $deviceId,
    'previous_mark' => '0', 'deletion_mark' => '1',
];
[$status] = testRequest('/?id=' . $deviceId, $otherCookie,
    array_replace($markInput, ['csrf' => testCsrf($otherLicensePage)]));
httpExpect($status === 403, 'Löschvormerkung ohne Inventar-Änderungsrecht erlaubt.');
[$status] = testRequest('/?id=' . $deviceId, $cookie, array_replace($markInput, ['csrf' => 'invalid']));
httpExpect($status === 400, 'Löschvormerkung ohne CSRF-Schutz erlaubt.');
[$status] = testRequest('/?id=' . $deviceId, $cookie, array_replace($markInput, ['deletion_mark' => 'invalid']));
httpExpect($status === 400, 'Ungültige Löschvormerkung wurde akzeptiert.');
$beforeMarkHash = $db->query('SELECT last_hash FROM audit_log_state WHERE id = 1')->fetchColumn();
$db->exec("UPDATE audit_log_state SET last_hash = REPEAT('0', 64) WHERE id = 1");
try {
    [$status] = testRequest('/?id=' . $deviceId, $cookie, $markInput);
    $checkMark = $db->prepare('SELECT deletion_marked FROM devices WHERE id = ?');
    $checkMark->execute([$deviceId]);
    httpExpect($status === 500 && (int) $checkMark->fetchColumn() === 0,
        'Löschvormerkung wurde trotz Auditfehler gespeichert.');
} finally {
    $db->prepare('UPDATE audit_log_state SET last_hash = ? WHERE id = 1')->execute([$beforeMarkHash]);
}
[$status] = testRequest('/?id=' . $deviceId, $cookie, $markInput);
$checkMark = $db->prepare('SELECT deletion_marked FROM devices WHERE id = ?');
$checkMark->execute([$deviceId]);
$ticketState = $db->prepare('SELECT status, device_id FROM tickets WHERE id = ?');
$ticketState->execute([$documentTicketId]);
$ticketAfterMark = $ticketState->fetch();
$licenseState = $db->prepare('SELECT COUNT(*) FROM license_device_assignments WHERE device_id = ? AND removed_at IS NULL');
$licenseState->execute([$deviceId]);
$markEvents->execute([(string) $deviceId]);
$events = $markEvents->fetchAll();
httpExpect($status === 303 && (int) $checkMark->fetchColumn() === 1
    && $ticketAfterMark['status'] === 'new' && (int) $ticketAfterMark['device_id'] === $deviceId
    && (int) $licenseState->fetchColumn() === 1 && count($events) === 1
    && $events[0]['details'] === '{"marked":true}', 'Vormerkung änderte Verknüpfungen oder wurde nicht protokolliert.');
[$status] = testRequest('/?id=' . $deviceId, $cookie, $markInput);
httpExpect($status === 400, 'Veraltetes Vormerkungsformular wurde akzeptiert.');
[$status, $markedList] = testRequest('/?geraete=1&loeschvormerkung=ja', $cookie);
httpExpect($status === 200 && str_contains($markedList, 'href="/?id=' . $deviceId . '"')
    && !str_contains($markedList, 'href="/?id=' . $historyDeviceId . '"'),
    'Filter zeigt nicht genau vorgemerkte Geräte.');
[$status, $unmarkedList] = testRequest('/?geraete=1&loeschvormerkung=nein', $cookie);
httpExpect($status === 200 && !str_contains($unmarkedList, 'href="/?id=' . $deviceId . '"')
    && str_contains($unmarkedList, 'href="/?id=' . $historyDeviceId . '"'),
    'Filter zeigt nicht genau unmarkierte Geräte.');
[$status, $markedCsv] = testRequest('/?geraete=1&loeschvormerkung=ja&inventarexport=1', $cookie);
httpExpect($status === 200 && str_contains($markedCsv, 'Löschvormerkung') && str_contains($markedCsv, ';Ja;')
    && !str_contains($markedCsv, $newNumber), 'CSV-Export berücksichtigt die Löschvormerkung nicht.');
[$status] = testRequest('/?geraete=1&loeschvormerkung%5B%5D=ja', $cookie);
httpExpect($status === 400, 'Ungültiges Format des Vormerkungsfilters akzeptiert.');
[$status] = testRequest('/?id=' . $deviceId, $cookie, [
    'csrf' => testCsrf($adminPage), 'action' => 'set_device_deletion_mark', 'id' => (string) $deviceId,
    'previous_mark' => '1',
]);
$markEvents->execute([(string) $deviceId]);
$events = $markEvents->fetchAll();
$checkMark->execute([$deviceId]);
httpExpect($status === 303 && (int) $checkMark->fetchColumn() === 0 && count($events) === 2
    && $events[1]['details'] === '{"marked":false}', 'Vormerkung konnte nicht protokolliert aufgehoben werden.');
[$status] = testRequest('/?id=' . $deviceId, $cookie, [
    'csrf' => testCsrf($adminPage), 'action' => 'set_device_deletion_mark', 'id' => (string) $deviceId,
    'previous_mark' => '0',
]);
$markEvents->execute([(string) $deviceId]);
httpExpect($status === 303 && count($markEvents->fetchAll()) === 2,
    'Unveränderte Vormerkung erzeugte einen weiteren Protokolleintrag.');
[$status] = testRequest($documentUrl, $otherCookie, [
    'csrf' => testCsrf($otherLicensePage), 'action' => 'link_document_ticket',
    'document_id' => (string) $printDocument['id'], 'ticket_id' => (string) $documentTicketId,
]);
httpExpect($status === 403, 'Ticketverknüpfung ohne notwendige Rechte erlaubt.');
foreach ([$printDocument['id'], $restrictedDeviceDocument['id']] as $documentId) {
    [$status] = testRequest($documentUrl, $cookie, [
        'csrf' => testCsrf($adminPage), 'action' => 'link_document_ticket',
        'document_id' => (string) $documentId, 'ticket_id' => (string) $documentTicketId,
    ]);
    httpExpect($status === 303, 'Ticket konnte nicht mit dem Dokument verknüpft werden.');
}
[$status] = testRequest($documentUrl, $cookie, [
    'csrf' => testCsrf($adminPage), 'action' => 'link_document_ticket',
    'document_id' => (string) $printDocument['id'], 'ticket_id' => (string) $documentTicketId,
]);
httpExpect($status === 400, 'Doppelte Ticketverknüpfung wurde akzeptiert.');
[$status, $documentPage] = testRequest($documentUrl, $cookie);
httpExpect($status === 200 && str_contains($documentPage, 'Dokument-Ticket-Test')
    && str_contains($documentPage, 'ticket_exact=' . $documentTicketId),
    'Die Dokumentansicht zeigt die direkte Ticketverknüpfung nicht an.');
[$status, $unprivilegedDocumentPage] = testRequest($documentUrl, $otherCookie);
httpExpect($status === 200 && !str_contains($unprivilegedDocumentPage, 'Dokument-Ticket-Test'),
    'Die Dokumentansicht zeigt Ticketdaten ohne Ticketrecht.');
$ticketUrl = '/?tickets=1&ticket_exact=' . $documentTicketId . '&ticket_edit=' . $documentTicketId;
$ticketReadEvents = $db->prepare(
    "SELECT COUNT(*) FROM audit_events WHERE event_type = 'documentation_read'
     AND entity_type = 'document' AND entity_id = ? AND details LIKE '%ticket_detail%'"
);
$ticketReadEvents->execute([(string) $restrictedDeviceDocument['id']]);
$ticketReadEventsBefore = (int) $ticketReadEvents->fetchColumn();
[$status, $ticketPage] = testRequest($ticketUrl, $cookie);
$ticketReadEvents->execute([(string) $restrictedDeviceDocument['id']]);
httpExpect($status === 200 && str_contains($ticketPage, 'Drucktest aktuell')
    && str_contains($ticketPage, 'Eingeschränktes Gerätedokument')
    && (int) $ticketReadEvents->fetchColumn() === $ticketReadEventsBefore + 1,
    'Die Ticketansicht oder Protokollierung der verknüpften Dokumente ist fehlerhaft.');
[$status, , $updatedTicketHeaders] = testRequest($ticketUrl, $cookie, [
    'csrf' => testCsrf($adminPage), 'action' => 'update_ticket', 'ticket_id' => (string) $documentTicketId,
    'ticket_exact' => (string) $documentTicketId, 'status' => 'in_progress', 'assignee_id' => '', 'note' => '',
]);
httpExpect($status === 303 && str_contains(implode("\n", $updatedTicketHeaders), 'ticket_exact=' . $documentTicketId),
    'Die direkte Ticketansicht geht beim Aktualisieren verloren.');
$db->prepare('UPDATE app_users SET can_manage_tickets = 1 WHERE id = ?')->execute([$otherId]);
[$status, $otherDocumentPage] = testRequest($documentUrl, $otherCookie);
httpExpect($status === 200 && str_contains($otherDocumentPage, 'Dokument-Ticket-Test'),
    'Die Dokumentansicht zeigt Ticketverknüpfungen ohne Inventarrecht nicht an.');
[$status, $otherTicketPage] = testRequest($ticketUrl, $otherCookie);
httpExpect($status === 200 && str_contains($otherTicketPage, 'Drucktest aktuell')
    && !str_contains($otherTicketPage, 'Eingeschränktes Gerätedokument'),
    'Die Ticketansicht umgeht das Leserecht für eingeschränkte Dokumente.');
$db->prepare("DELETE FROM documentation_group_members WHERE group_key = 'it' AND user_id = ?")->execute([$otherId]);
[$status, $otherTicketPage] = testRequest($ticketUrl, $otherCookie);
httpExpect($status === 200 && !str_contains($otherTicketPage, 'Drucktest aktuell'),
    'Die Ticketansicht zeigt Dokumente ohne IT-Gruppenmitgliedschaft.');
$membership->execute([$otherId]);
$db->prepare('UPDATE app_users SET can_manage_tickets = 0 WHERE id = ?')->execute([$otherId]);
[$status] = testRequest($documentUrl, $cookie, [
    'csrf' => testCsrf($adminPage), 'action' => 'archive_documentation',
    'document_id' => (string) $printDocument['id'],
]);
httpExpect($status === 303, 'Mit Ticket verknüpftes Dokument konnte nicht archiviert werden.');
[$status, $ticketPage] = testRequest($ticketUrl, $cookie);
httpExpect($status === 200 && str_contains($ticketPage, 'Drucktest aktuell') && str_contains($ticketPage, 'Archiviert'),
    'Archiviertes Dokument fehlt in der Ticketansicht.');
[$status] = testRequest($documentUrl, $cookie, [
    'csrf' => testCsrf($adminPage), 'action' => 'unlink_document_ticket',
    'document_id' => (string) $printDocument['id'], 'ticket_id' => (string) $documentTicketId,
]);
httpExpect($status === 400, 'Ticketverknüpfung eines archivierten Dokuments konnte entfernt werden.');
[$status] = testRequest($documentUrl, $cookie, [
    'csrf' => testCsrf($adminPage), 'action' => 'unarchive_documentation',
    'document_id' => (string) $printDocument['id'],
]);
httpExpect($status === 303, 'Mit Ticket verknüpftes Dokument konnte nicht wiederhergestellt werden.');
$db->prepare("UPDATE tickets SET status = 'archived' WHERE id = ?")->execute([$documentTicketId]);
[$status, $documentPage] = testRequest($documentUrl, $cookie);
httpExpect($status === 200 && str_contains($documentPage, 'Dokument-Ticket-Test')
    && str_contains($documentPage, 'Archiviert'), 'Archiviertes Ticket fehlt in der Dokumentansicht.');
[$status, $ticketPage] = testRequest($ticketUrl, $cookie);
httpExpect($status === 200 && str_contains($ticketPage, 'Drucktest aktuell')
    && !str_contains($ticketPage, 'Ticket aktualisieren'), 'Archiviertes Ticket ist nicht schreibgeschützt.');
[$status] = testRequest($documentUrl, $cookie, [
    'csrf' => testCsrf($adminPage), 'action' => 'unlink_document_ticket',
    'document_id' => (string) $printDocument['id'], 'ticket_id' => (string) $documentTicketId,
]);
httpExpect($status === 400, 'Verknüpfung eines archivierten Tickets konnte entfernt werden.');
$db->prepare("UPDATE tickets SET status = 'new' WHERE id = ?")->execute([$documentTicketId]);
[$status] = testRequest($documentUrl, $cookie, [
    'csrf' => testCsrf($adminPage), 'action' => 'unlink_document_ticket',
    'document_id' => (string) $printDocument['id'], 'ticket_id' => (string) $documentTicketId,
]);
httpExpect($status === 303, 'Ticketverknüpfung konnte nicht entfernt werden.');
$ticketLinkEvents = $db->prepare(
    "SELECT event_type FROM audit_events WHERE entity_type = 'document' AND entity_id = ?
     AND event_type IN ('documentation_ticket_linked', 'documentation_ticket_unlinked') ORDER BY sequence"
);
$ticketLinkEvents->execute([(string) $printDocument['id']]);
httpExpect($ticketLinkEvents->fetchAll(PDO::FETCH_COLUMN)
    === ['documentation_ticket_linked', 'documentation_ticket_unlinked'],
    'Ticketverknüpfung und Entfernung wurden nicht korrekt protokolliert.');
$db->prepare('UPDATE app_users SET can_manage_tickets = 0 WHERE id = ?')->execute([$adminId]);
$relatedInput = $documentInput;
$relatedInput['title'] = 'Verknüpftes Testdokument';
$relatedDocument = documentationCreate($db, $adminId, true, $relatedInput);
foreach ([$relatedDocument['id'], $restrictedDeviceDocument['id']] as $relatedId) {
    [$status] = testRequest($documentUrl, $cookie, [
        'csrf' => testCsrf($adminPage), 'action' => 'link_document_relation',
        'document_id' => (string) $printDocument['id'], 'related_id' => (string) $relatedId,
    ]);
    httpExpect($status === 303, 'Dokument konnte nicht verknüpft werden.');
}
$relatedReadEvents = $db->prepare(
    "SELECT COUNT(*) FROM audit_events WHERE event_type = 'documentation_read'
     AND entity_type = 'document' AND entity_id = ? AND details LIKE '%document_related%'"
);
$relatedReadEvents->execute([(string) $restrictedDeviceDocument['id']]);
$relatedReadEventsBefore = (int) $relatedReadEvents->fetchColumn();
[$status, $documentPage] = testRequest($documentUrl, $cookie);
$relatedReadEvents->execute([(string) $restrictedDeviceDocument['id']]);
httpExpect($status === 200 && str_contains($documentPage, 'Verknüpftes Testdokument')
    && str_contains($documentPage, 'Eingeschränktes Gerätedokument')
    && (int) $relatedReadEvents->fetchColumn() === $relatedReadEventsBefore + 1,
    'Dokumentverknüpfungen oder die Protokollierung eingeschränkter Ziele fehlen.');
[$status, $otherDocumentPage] = testRequest($documentUrl, $otherCookie);
httpExpect($status === 200 && str_contains($otherDocumentPage, 'Verknüpftes Testdokument')
    && !str_contains($otherDocumentPage, 'Eingeschränktes Gerätedokument'),
    'Die Dokumentverknüpfung zeigt eingeschränkte Ziele ohne Berechtigung.');
[$status] = testRequest($documentUrl, $otherCookie, [
    'csrf' => testCsrf($otherLicensePage), 'action' => 'unlink_document_relation',
    'document_id' => (string) $printDocument['id'], 'related_id' => (string) $relatedDocument['id'],
]);
httpExpect($status === 403, 'Dokumentverknüpfung ohne Bearbeitungsrecht verändert.');
[$status] = testRequest($documentUrl, $cookie, [
    'csrf' => testCsrf($adminPage), 'action' => 'link_document_relation',
    'document_id' => (string) $printDocument['id'], 'related_id' => (string) $printDocument['id'],
]);
httpExpect($status === 400, 'Selbstverknüpfung eines Dokuments wurde akzeptiert.');
$reverseUrl = '/?dokumentation=1&dokument=' . $relatedDocument['id'];
[$status, $reversePage] = testRequest($reverseUrl, $cookie);
httpExpect($status === 200 && str_contains($reversePage, 'Drucktest aktuell'),
    'Die Dokumentverknüpfung wird nicht in beide Richtungen angezeigt.');
[$status] = testRequest($reverseUrl, $cookie, [
    'csrf' => testCsrf($adminPage), 'action' => 'link_document_relation',
    'document_id' => (string) $relatedDocument['id'], 'related_id' => (string) $printDocument['id'],
]);
httpExpect($status === 400, 'Umgekehrte doppelte Dokumentverknüpfung wurde akzeptiert.');
[$status] = testRequest($documentUrl, $cookie, [
    'csrf' => testCsrf($adminPage), 'action' => 'archive_documentation',
    'document_id' => (string) $relatedDocument['id'],
]);
httpExpect($status === 303, 'Verknüpftes Dokument konnte nicht archiviert werden.');
[$status, $documentPage] = testRequest($documentUrl, $cookie);
httpExpect($status === 200 && str_contains($documentPage, 'Verknüpftes Testdokument')
    && str_contains($documentPage, 'Archiviert'), 'Archiviertes Zieldokument wird nicht angezeigt.');
[$status] = testRequest($documentUrl, $cookie, [
    'csrf' => testCsrf($adminPage), 'action' => 'unlink_document_relation',
    'document_id' => (string) $printDocument['id'], 'related_id' => (string) $relatedDocument['id'],
]);
httpExpect($status === 400, 'Archivierte Dokumentverknüpfung konnte verändert werden.');
[$status] = testRequest($documentUrl, $cookie, [
    'csrf' => testCsrf($adminPage), 'action' => 'unarchive_documentation',
    'document_id' => (string) $relatedDocument['id'],
]);
httpExpect($status === 303, 'Verknüpftes Dokument konnte nicht wiederhergestellt werden.');
[$status] = testRequest($reverseUrl, $cookie, [
    'csrf' => testCsrf($adminPage), 'action' => 'unlink_document_relation',
    'document_id' => (string) $relatedDocument['id'], 'related_id' => (string) $printDocument['id'],
]);
httpExpect($status === 303, 'Umgekehrte Dokumentverknüpfung konnte nicht entfernt werden.');
$relationEvents = $db->prepare(
    "SELECT event_type FROM audit_events WHERE event_type IN ('documentation_relation_linked', 'documentation_relation_unlinked')
     AND ((entity_id = ? AND details LIKE ?) OR (entity_id = ? AND details LIKE ?)) ORDER BY sequence"
);
$relationEvents->execute([
    (string) $printDocument['id'], '%"related_document_id":' . $relatedDocument['id'] . '%',
    (string) $relatedDocument['id'], '%"related_document_id":' . $printDocument['id'] . '%',
]);
httpExpect($relationEvents->fetchAll(PDO::FETCH_COLUMN)
    === ['documentation_relation_linked', 'documentation_relation_unlinked'],
    'Dokumentverknüpfung und Entfernung wurden nicht protokolliert.');
foreach ([
    ['action' => 'assign_license_user', 'user_name' => 'blocked-' . bin2hex(random_bytes(6))],
    ['action' => 'unassign_license_user', 'assignment_id' => (string) $firstUserAssignmentId, 'confirm_unassign' => '1'],
] as $attempt) {
    [$status] = testRequest('/?lizenzen=1', $otherCookie, array_merge([
        'csrf' => testCsrf($otherLicensePage), 'pool_id' => (string) $userPoolId,
    ], $attempt));
    httpExpect($status === 403, 'Lizenzverwaltung ohne Inventar-Leserecht änderte eine Benutzerzuordnung.');
}
$query = $db->prepare('SELECT COUNT(*) FROM license_user_assignments WHERE license_pool_id = ? AND removed_at IS NULL');
$query->execute([$userPoolId]);
httpExpect((int) $query->fetchColumn() === 1, 'Verweigerte Aktion veränderte Benutzerzuordnungen.');
[$status] = testRequest('/?konten=1', $cookie, [
    'csrf' => testCsrf($adminPage), 'action' => 'set_inventory_access_permissions',
    'account_id' => (string) $otherId, 'can_read_inventory' => '1',
]);
httpExpect($status === 303, 'Inventar-Leserecht konnte nach dem Lizenztest nicht wiederhergestellt werden.');
[$status, $assignedUserPage] = testRequest('/?lizenzen=1&suche=' . rawurlencode($userName)
    . '&modell=user&belegung=assigned', $otherCookie);
httpExpect($status === 200 && str_contains($assignedUserPage, '1 zugeordnet'),
    'Zugeordnete Benutzerlizenz wurde nicht gefunden.');
$exportEventsBefore = (int) $db->query(
    "SELECT COUNT(*) FROM audit_events WHERE event_type = 'license_metadata_exported'"
)->fetchColumn();
[$status] = testRequest('/?lizenzen=1&lizenzexport=1&suche=' . rawurlencode($userName)
    . '&modell=user&belegung=assigned', $otherCookie);
httpExpect($status === 403, 'Lizenzexport ohne abgeschlossene 2FA erlaubt.');
httpExpect((int) $db->query(
    "SELECT COUNT(*) FROM audit_events WHERE event_type = 'license_metadata_exported'"
)->fetchColumn() === $exportEventsBefore, 'Abgewiesener Lizenzexport wurde als erfolgreich protokolliert.');
[$status, $body, $headers] = testRequest('/?lizenzen=1', $otherCookie, [
    'csrf' => testCsrf($assignedUserPage), 'action' => 'search_license_key', 'license_key' => $testLicenseKey,
]);
httpExpect($status === 403 && !str_contains($body . implode("\n", $headers), $testLicenseKey),
    'Exakte Schlüsselsuche ohne abgeschlossene 2FA erlaubt.');
[$status, $csv, $csvHeaders] = testRequest('/?lizenzen=1&lizenzexport=1&suche=' . rawurlencode($userName)
    . '&modell=user&belegung=assigned', $cookie);
httpExpect($status === 200 && str_contains(implode("\n", $csvHeaders), 'Content-Type: text/csv; charset=UTF-8')
    && str_contains($csv, $licenseProductName) && !str_contains($csv, $userName)
    && !str_contains($csv, $testLicenseKey) && str_contains($csv, ';user;')
    && !str_contains($csv, ';device;'), 'Gefilterter CSV-Export ist fehlerhaft oder enthält geschützte Daten.');
$exportEvent = $db->query(
    "SELECT actor_id, details FROM audit_events WHERE event_type = 'license_metadata_exported' ORDER BY sequence DESC LIMIT 1"
)->fetch();
httpExpect((int) $db->query(
    "SELECT COUNT(*) FROM audit_events WHERE event_type = 'license_metadata_exported'"
)->fetchColumn() === $exportEventsBefore + 1
    && (int) $exportEvent['actor_id'] === $adminId && $exportEvent['details'] === '[]',
    'Erfolgreicher Lizenzexport wurde nicht minimal und korrekt protokolliert.');
[$status] = testRequest('/?lizenzen=1&lizenzexport=1&modell=ungueltig', $cookie);
httpExpect($status === 400, 'Lizenzexport akzeptierte einen ungültigen Filter.');
$db->exec('RENAME TABLE license_device_assignments TO test_hidden_license_device_assignments');
try {
    [$status, $assignedUserPage] = testRequest('/?lizenzen=1&suche=' . rawurlencode($userName)
        . '&modell=user&belegung=assigned', $otherCookie);
    httpExpect($status === 200 && str_contains($assignedUserPage, '1 zugeordnet')
        && str_contains($assignedUserPage, 'Geräte-Lizenzzuordnungen sind noch nicht eingerichtet'),
        'Benutzerbelegung ohne Gerätezuordnungstabelle nicht verfügbar oder fehlender Hinweis.');
} finally {
    $db->exec('RENAME TABLE test_hidden_license_device_assignments TO license_device_assignments');
}
foreach (['belegung=invalid', 'belegung%5B%5D=free'] as $invalidFilter) {
    [$status] = testRequest('/?lizenzen=1&' . $invalidFilter, $otherCookie);
    httpExpect($status === 400, 'Ungültiger Belegungsfilter wurde akzeptiert.');
}
[$status, $userSearchPage] = testRequest('/?lizenzen=1&suche=' . rawurlencode($userName), $otherCookie);
httpExpect($status === 200 && str_contains($userSearchPage, htmlspecialchars($userName, ENT_QUOTES, 'UTF-8'))
    && !str_contains($userSearchPage, $userName) && str_contains($userSearchPage, $licenseProductName),
    'Leseberechtigte Suche nach Benutzerkennung oder HTML-Maskierung fehlgeschlagen.');
[$status, $filteredPage] = testRequest('/?lizenzen=1&suche=' . rawurlencode($userName)
    . '&modell=user&status=active', $otherCookie);
httpExpect($status === 200 && str_contains($filteredPage, $licenseProductName)
    && str_contains($filteredPage, 'value="user" selected')
    && str_contains($filteredPage, 'value="active" selected'),
    'Kombinierte Lizenzsuche und Filter oder Auswahl fehlgeschlagen.');
[$status, $filteredPage] = testRequest('/?lizenzen=1&suche=' . rawurlencode($userName)
    . '&modell=device&status=active', $otherCookie);
httpExpect($status === 200 && str_contains($filteredPage, 'Keine Lizenzbestände gefunden.'),
    'Modellfilter schloss den gesuchten Benutzerbestand nicht aus.');
foreach (['modell=invalid', 'status=invalid', 'status%5B%5D=active'] as $invalidFilter) {
    [$status] = testRequest('/?lizenzen=1&' . $invalidFilter, $otherCookie);
    httpExpect($status === 400, 'Ungültiger Lizenzfilter wurde akzeptiert.');
}
[$status, $noExpiry] = testRequest('/?lizenzen=1&suche=' . rawurlencode($userName)
    . '&ablauf_bis=2025-12-31', $otherCookie);
httpExpect($status === 200 && str_contains($noExpiry, 'Keine Lizenzbestände gefunden.'),
    'Ein Bestand ohne Ablaufdatum wurde beim Datumsfilter angezeigt.');
foreach ([['2020-01-01', '2020-12-31'], ['2025-01-01', '2025-12-31']] as [$validFrom, $expiresOn]) {
    [$status] = testRequest('/?lizenzen=1', $cookie, [
        'csrf' => testCsrf($licensePage), 'action' => 'append_license_period',
        'pool_id' => (string) $userPoolId, 'valid_from' => $validFrom,
        'expires_on' => $expiresOn, 'renewal_cycle' => 'annual',
    ]);
    httpExpect($status === 303, 'Laufzeit für Datumsfiltertest konnte nicht angelegt werden.');
}
[$status, $datePage] = testRequest('/?lizenzen=1&suche=' . rawurlencode($userName)
    . '&modell=user&status=expired&ablauf_ab=2025-12-31&ablauf_bis=2025-12-31&belegung=assigned', $otherCookie);
httpExpect($status === 200 && str_contains($datePage, $licenseProductName)
    && str_contains($datePage, 'name="ablauf_ab" value="2025-12-31"')
    && str_contains($datePage, 'name="ablauf_bis" value="2025-12-31"'),
    'Kombinierter Datumsfilter, einschließlich Grenztag oder Formularwerte fehlgeschlagen.');
[$status, $oldPeriodPage] = testRequest('/?lizenzen=1&suche=' . rawurlencode($userName)
    . '&ablauf_ab=2020-01-01&ablauf_bis=2020-12-31', $otherCookie);
httpExpect($status === 200 && str_contains($oldPeriodPage, 'Keine Lizenzbestände gefunden.'),
    'Ein älteres Ablaufdatum statt der neuesten Laufzeit wurde berücksichtigt.');
foreach (['ablauf_ab=2025-02-30', 'ablauf_bis%5B%5D=2025-12-31',
    'ablauf_ab=2025-12-31&ablauf_bis=2025-01-01'] as $invalidFilter) {
    [$status] = testRequest('/?lizenzen=1&' . $invalidFilter, $otherCookie);
    httpExpect($status === 400, 'Ungültiger Ablaufdatumsfilter wurde akzeptiert.');
}
[$status, $expiredSoonPage] = testRequest('/?lizenzen=1&suche=' . rawurlencode($userName)
    . '&ablauf_in_tagen=30', $otherCookie);
httpExpect($status === 200 && str_contains($expiredSoonPage, 'Keine Lizenzbestände gefunden.'),
    'Bereits abgelaufener Bestand erschien im Zeitraumfilter.');
$soon = (new DateTimeImmutable('today'))->modify('+2 days')->format('Y-m-d');
[$status] = testRequest('/?lizenzen=1', $cookie, [
    'csrf' => testCsrf($licensePage), 'action' => 'append_license_period',
    'pool_id' => (string) $userPoolId, 'valid_from' => $soon, 'expires_on' => $soon, 'renewal_cycle' => 'manual',
]);
httpExpect($status === 303, 'Laufzeit für den Zeitraumfilter konnte nicht angelegt werden.');
[$status, $soonPage] = testRequest('/?lizenzen=1&suche=' . rawurlencode($userName)
    . '&modell=user&status=planned&belegung=assigned&ablauf_in_tagen=2', $otherCookie);
httpExpect($status === 200 && !str_contains($soonPage, 'Keine Lizenzbestände gefunden.')
    && str_contains($soonPage, 'name="ablauf_in_tagen" min="0" max="9999" step="1" value="2"'),
    'Kombinierter Zeitraumfilter einschließlich Grenztag fehlgeschlagen.');
[$status, $tooSoonPage] = testRequest('/?lizenzen=1&suche=' . rawurlencode($userName)
    . '&ablauf_in_tagen=1', $otherCookie);
httpExpect($status === 200 && str_contains($tooSoonPage, 'Keine Lizenzbestände gefunden.'),
    'Ein Ablauf außerhalb des Zeitraums wurde angezeigt.');
foreach (['ablauf_in_tagen=-1', 'ablauf_in_tagen=1.5', 'ablauf_in_tagen=10000',
    'ablauf_in_tagen%5B%5D=2'] as $invalidFilter) {
    [$status] = testRequest('/?lizenzen=1&' . $invalidFilter, $otherCookie);
    httpExpect($status === 400, 'Ungültiger Zeitraumfilter wurde akzeptiert.');
}
[$status] = testRequest('/?lizenzen=1', $cookie, [
    'csrf' => testCsrf($assignmentPage), 'action' => 'assign_license_user',
    'pool_id' => (string) $userPoolId, 'user_name' => strtoupper($userName),
]);
httpExpect($status === 400, 'Doppelte Benutzerkennung mit anderer Großschreibung wurde zugelassen.');
$secondUserName = 'second-' . bin2hex(random_bytes(6));
[$status, $userWarning] = testRequest('/?lizenzen=1', $cookie, [
    'csrf' => testCsrf($assignmentPage), 'action' => 'assign_license_user',
    'pool_id' => (string) $userPoolId, 'user_name' => $secondUserName,
]);
httpExpect($status === 409 && str_contains($userWarning, 'Platzüberschreitung bestätigen')
    && str_contains($userWarning, $secondUserName), 'Warnung für Benutzerlizenz fehlt.');
[$status] = testRequest('/?lizenzen=1', $cookie, [
    'csrf' => testCsrf($userWarning), 'action' => 'assign_license_user',
    'pool_id' => (string) $userPoolId, 'user_name' => $secondUserName,
    'confirm_over_limit' => '1', 'confirmed_count' => '0', 'confirmed_quantity' => '1',
]);
httpExpect($status === 409, 'Veraltete Bestätigung der Benutzerzuordnung wurde akzeptiert.');
[$status] = testRequest('/?lizenzen=1', $cookie, [
    'csrf' => testCsrf($userWarning), 'action' => 'assign_license_user',
    'pool_id' => (string) $userPoolId, 'user_name' => $secondUserName,
    'confirm_over_limit' => '1', 'confirmed_count' => '1', 'confirmed_quantity' => '1',
]);
httpExpect($status === 303, 'Bestätigte Benutzerzuordnung wurde nicht gespeichert.');
$query = $db->prepare('SELECT id FROM license_user_assignments WHERE license_pool_id = ? AND user_name = ? AND removed_at IS NULL');
$query->execute([$userPoolId, $secondUserName]);
$userAssignmentId = (int) $query->fetchColumn();
[$status] = testRequest('/?lizenzen=1', $cookie, [
    'csrf' => testCsrf($assignmentPage), 'action' => 'unassign_license_user',
    'pool_id' => (string) $userPoolId, 'assignment_id' => (string) $userAssignmentId, 'confirm_unassign' => '1',
]);
httpExpect($status === 303, 'Benutzerzuordnung konnte nicht entfernt werden.');
$query = $db->prepare(
    "SELECT event_type, details FROM audit_events WHERE entity_type = 'license_user_assignment' AND entity_id = ? ORDER BY sequence"
);
$query->execute([(string) $userAssignmentId]);
$userEvents = $query->fetchAll();
httpExpect(array_column($userEvents, 'event_type') === ['license_user_assigned', 'license_user_unassigned']
    && !str_contains(json_encode($userEvents, JSON_THROW_ON_ERROR), $secondUserName),
    'Benutzerzuordnung wurde nicht korrekt oder mit Kennung protokolliert.');

[$status] = testRequest('/?lizenzen=1', $cookie, [
    'csrf' => testCsrf($licensePage), 'action' => 'save_license_pool',
    'product_id' => (string) $licenseProductId, 'license_model' => 'concurrent',
    'purchased_quantity' => '2', 'status' => 'active',
]);
httpExpect($status === 303, 'Concurrent-Lizenzbestand konnte nicht angelegt werden.');
$query = $db->prepare("SELECT id FROM license_pools WHERE product_id = ? AND license_model = 'concurrent'");
$query->execute([$licenseProductId]);
$concurrentPoolId = (int) $query->fetchColumn();
$baseSearch = '/?lizenzen=1&suche=' . rawurlencode($licenseProductName) . '&modell=concurrent';
[$status, $unknownPage] = testRequest($baseSearch . '&belegung=free', $otherCookie);
httpExpect($status === 200 && str_contains($unknownPage, 'Keine Lizenzbestände gefunden.'),
    'Unbekannte Concurrent-Belegung wurde als frei behandelt.');
[$status] = testRequest('/?konten=1', $cookie, [
    'csrf' => testCsrf($adminPage), 'action' => 'set_inventory_access_permissions', 'account_id' => (string) $otherId,
]);
httpExpect($status === 303, 'Inventarrecht konnte nicht entzogen werden.');
[$status] = testRequest('/?lizenzen=1', $otherCookie, [
    'csrf' => testCsrf($otherLicensePage), 'action' => 'save_license_concurrent_usage',
    'pool_id' => (string) $concurrentPoolId, 'usage_count' => '0',
]);
httpExpect($status === 403, 'Concurrent-Belegung ohne Inventar-Leserecht geändert.');
[$status] = testRequest('/?konten=1', $cookie, [
    'csrf' => testCsrf($adminPage), 'action' => 'set_inventory_access_permissions',
    'account_id' => (string) $otherId, 'can_read_inventory' => '1',
]);
httpExpect($status === 303, 'Inventarrecht konnte nicht wiederhergestellt werden.');
foreach (['-1', '1.5', '1000000000'] as $invalidCount) {
    [$status] = testRequest('/?lizenzen=1', $cookie, [
        'csrf' => testCsrf($licensePage), 'action' => 'save_license_concurrent_usage',
        'pool_id' => (string) $concurrentPoolId, 'usage_count' => $invalidCount,
    ]);
    httpExpect($status === 400, 'Ungültige Concurrent-Belegung wurde akzeptiert.');
}
[$status] = testRequest('/?lizenzen=1', $cookie, [
    'csrf' => testCsrf($licensePage), 'action' => 'save_license_concurrent_usage',
    'pool_id' => (string) $concurrentPoolId, 'usage_count' => '0',
]);
httpExpect($status === 303, 'Concurrent-Belegung Null konnte nicht gespeichert werden.');
[$status, $freeConcurrentPage] = testRequest($baseSearch . '&belegung=free', $otherCookie);
httpExpect($status === 200 && str_contains($freeConcurrentPage, '0 manuell erfasst')
    && str_contains($freeConcurrentPage, '2 frei'), 'Null wurde nicht als freie Concurrent-Belegung angezeigt.');
[$status, $concurrentWarning] = testRequest('/?lizenzen=1', $cookie, [
    'csrf' => testCsrf($licensePage), 'action' => 'save_license_concurrent_usage',
    'pool_id' => (string) $concurrentPoolId, 'usage_count' => '3',
]);
httpExpect($status === 409 && str_contains($concurrentWarning, 'Concurrent-Platzüberschreitung bestätigen'),
    'Concurrent-Überschreitung wurde ohne Warnung akzeptiert.');
[$status] = testRequest('/?lizenzen=1', $cookie, [
    'csrf' => testCsrf($concurrentWarning), 'action' => 'save_license_concurrent_usage',
    'pool_id' => (string) $concurrentPoolId, 'usage_count' => '3', 'confirm_over_limit' => '1',
    'confirmed_previous' => '1', 'confirmed_quantity' => '2', 'confirmed_requested' => '3',
]);
httpExpect($status === 409, 'Veraltete Concurrent-Bestätigung wurde akzeptiert.');
[$status] = testRequest('/?lizenzen=1', $cookie, [
    'csrf' => testCsrf($concurrentWarning), 'action' => 'save_license_concurrent_usage',
    'pool_id' => (string) $concurrentPoolId, 'usage_count' => '4', 'confirm_over_limit' => '1',
    'confirmed_previous' => '0', 'confirmed_quantity' => '2', 'confirmed_requested' => '3',
]);
httpExpect($status === 409, 'Bestätigung wurde für einen anderen Eingabewert akzeptiert.');
[$status] = testRequest('/?lizenzen=1', $cookie, [
    'csrf' => testCsrf($concurrentWarning), 'action' => 'save_license_concurrent_usage',
    'pool_id' => (string) $concurrentPoolId, 'usage_count' => '3', 'confirm_over_limit' => '1',
    'confirmed_previous' => '0', 'confirmed_quantity' => '2', 'confirmed_requested' => '3',
]);
httpExpect($status === 303, 'Bestätigte Concurrent-Überschreitung wurde nicht gespeichert.');
[$status, $overConcurrentPage] = testRequest($baseSearch . '&belegung=over', $otherCookie);
httpExpect($status === 200 && str_contains($overConcurrentPage, '3 manuell erfasst')
    && str_contains($overConcurrentPage, '1 überzählig'), 'Concurrent-Überschreitung wird nicht gefiltert.');
[$status] = testRequest('/?lizenzen=1', $cookie, [
    'csrf' => testCsrf($licensePage), 'action' => 'save_license_pool',
    'pool_id' => (string) $concurrentPoolId, 'product_id' => (string) $licenseProductId,
    'license_model' => 'device', 'purchased_quantity' => '2', 'status' => 'active',
]);
httpExpect($status === 400, 'Lizenzmodell wurde trotz erfasster Concurrent-Belegung geändert.');
[$status] = testRequest('/?lizenzen=1', $cookie, [
    'csrf' => testCsrf($licensePage), 'action' => 'clear_license_concurrent_usage',
    'pool_id' => (string) $concurrentPoolId, 'confirm_clear' => '1',
]);
httpExpect($status === 303, 'Concurrent-Belegung konnte nicht entfernt werden.');
[$status, $unknownPage] = testRequest($baseSearch, $otherCookie);
httpExpect($status === 200 && str_contains($unknownPage, 'Belegung unbekannt'),
    'Entfernte Belegung wurde nicht als unbekannt angezeigt.');
$query = $db->prepare("SELECT event_type, details FROM audit_events WHERE entity_type = 'license_pool'
    AND entity_id = ? AND event_type IN ('license_concurrent_updated', 'license_concurrent_cleared') ORDER BY sequence");
$query->execute([(string) $concurrentPoolId]);
$concurrentEvents = $query->fetchAll();
httpExpect(array_column($concurrentEvents, 'event_type') === [
    'license_concurrent_updated', 'license_concurrent_updated', 'license_concurrent_cleared',
] && str_contains($concurrentEvents[2]['details'], '"previous_count":3'),
    'Concurrent-Änderungen wurden nicht korrekt protokolliert.');

[$status, $otherPage] = testRequest('/?konten=1', $otherCookie);
httpExpect($status === 200 && !str_contains($otherPage, 'href="/?neu=1"'),
    'Ein leseberechtigtes Konto erhielt sichtbar Geräte-Änderungszugriff.');
[$status] = testRequest('/', $otherCookie, [
    'csrf' => testCsrf($otherPage), 'action' => 'save_device', 'id' => (string) $deviceId,
    'Inventarnummer' => 'UNAUTHORIZED-UPDATE',
]);
httpExpect($status === 403, 'Leserecht erlaubte das Bearbeiten eines Geräts.');
[$status, $devicePage] = testRequest('/?id=' . $deviceId, $otherCookie);
httpExpect($status === 200 && str_contains($devicePage, '<h2>Gerätedetails</h2>')
    && !str_contains($devicePage, 'name="action" value="save_device"'),
    'Leserecht erlaubt keine sichere Geräteansicht ohne Bearbeitungsformular.');
[$status] = testRequest('/?neu=1', $otherCookie);
httpExpect($status === 403, 'Leserecht erlaubte die Geräteanlage.');
[$status, $readOnlyLabels] = testRequest('/?etiketten=1', $otherCookie);
httpExpect($status === 200 && !str_contains($readOnlyLabels, 'name="action" value="complete_inventory_label"'),
    'Leserecht erlaubt kein sichtbares Erledigen von Etiketten.');
[$status] = testRequest('/?etiketten=1', $otherCookie, [
    'csrf' => testCsrf($readOnlyLabels), 'action' => 'complete_inventory_label',
    'expansion_id' => (string) $firstExpansion, 'identity_id' => (string) $otherLabelIdentity,
]);
httpExpect($status === 403, 'Leserecht erlaubte das Erledigen eines Etiketts.');
[$status] = testRequest('/?konten=1', $cookie, [
    'csrf' => testCsrf($adminPage), 'action' => 'set_inventory_access_permissions',
    'account_id' => (string) $otherId, 'can_edit_inventory' => '1',
]);
$permissions->execute([$otherId]);
$elevatedPermissions = $permissions->fetch();
httpExpect($status === 303 && (bool) $elevatedPermissions['can_read_inventory']
    && (bool) $elevatedPermissions['can_edit_inventory'],
    'Änderungsrecht schloss das Leserecht nicht automatisch ein.');
[$status, $otherPage] = testRequest('/?konten=1', $otherCookie);
httpExpect($status === 200 && str_contains($otherPage, 'href="/?neu=1"'),
    'Änderungsrecht wurde nicht unmittelbar wirksam.');
[$status] = testRequest('/?stammdaten=status', $otherCookie);
httpExpect($status === 403, 'Konto ohne Einstellungsrecht konnte Status verwalten.');
[$status] = testRequest('/?stammdaten=status', $otherCookie, [
    'csrf' => testCsrf($otherPage), 'action' => 'save_inventory_setting', 'kind' => 'status', 'name' => 'Nicht erlaubt',
]);
httpExpect($status === 403, 'Konto ohne Einstellungsrecht konnte Status anlegen.');
[$status, $otherLabels] = testRequest('/?etiketten=1', $otherCookie);
httpExpect($status === 200 && str_contains($otherLabels, 'LNB01PC00002'),
    'Ein normales angemeldetes Konto kann die Etikettenliste nicht einsehen.');
[$status] = testRequest('/?etiketten=1', $otherCookie, [
    'csrf' => testCsrf($otherLabels), 'action' => 'complete_inventory_label',
    'expansion_id' => (string) $firstExpansion, 'identity_id' => (string) $otherLabelIdentity,
]);
$item->execute([$firstExpansion, $otherLabelIdentity]);
httpExpect($status === 303 && is_string($item->fetchColumn()),
    'Ein normales angemeldetes Konto konnte einen Etiketteneintrag nicht erledigen.');
[$status] = testRequest('/?raeume=1', $otherCookie);
httpExpect($status === 403, 'Konto ohne Inventareinstellungsrecht konnte Räume verwalten.');
[$status] = testRequest('/?raeume=1', $otherCookie, [
    'csrf' => testCsrf($otherPage), 'action' => 'save_inventory_room', 'code' => 'E99', 'name' => 'Nicht erlaubt',
]);
httpExpect($status === 403, 'Konto ohne Inventareinstellungsrecht konnte Räume anlegen.');
[$status, $devicePage] = testRequest('/?id=' . $deviceId, $otherCookie);
httpExpect($status === 200 && !str_contains($devicePage, 'test-private-recipient')
    && !str_contains($devicePage, 'Ausgabe und Rücknahme') && !str_contains($devicePage, 'Ausgabeverlauf'),
    'Deaktivierte Ausgabe oder historische Daten werden angezeigt.');
[$status, $inventoryPage] = testRequest('/?geraete=1', $otherCookie);
httpExpect($status === 200 && !str_contains($inventoryPage, 'Ausgegeben'),
    'Deaktivierter Ausgabestatus wird angezeigt.');
[$status, $readOnlyFilteredInventory] = testRequest('/?' . $combinedFilter, $otherCookie);
httpExpect($status === 200 && str_contains($readOnlyFilteredInventory, 'href="/?id=' . $historyDeviceId . '"'),
    'Ein Konto mit Inventar-Leserecht kann die Inventarfilter nicht nutzen.');
httpExpect(!str_contains($readOnlyFilteredInventory, 'name="inventarexport"')
    && str_contains($readOnlyFilteredInventory, 'Für den CSV-Export ist eine abgeschlossene 2FA erforderlich.'),
    'Inventarexport wurde ohne 2FA angeboten oder der Hinweis fehlt.');
$inventoryExportEvents = (int) $db->query(
    "SELECT COUNT(*) FROM audit_events WHERE event_type = 'inventory_exported'"
)->fetchColumn();
[$status] = testRequest('/?' . $combinedFilter . '&inventarexport=1', $otherCookie);
httpExpect($status === 403 && (int) $db->query(
    "SELECT COUNT(*) FROM audit_events WHERE event_type = 'inventory_exported'"
)->fetchColumn() === $inventoryExportEvents, 'Inventarexport ohne 2FA erlaubt oder als erfolgreich protokolliert.');
foreach (['handover', 'return'] as $action) {
    [$status] = testRequest('/?id=' . $deviceId, $otherCookie, [
        'csrf' => testCsrf($devicePage), 'action' => $action, 'id' => (string) $deviceId,
        'Schülerinnenkennung' => 'test-new-recipient', 'Klasse' => 'test', 'Art' => 'loan',
        'Ausgabedatum' => '2026-02-01', 'Rückgabedatum' => '2026-02-01', 'Rückgabezustand' => 'Test',
    ]);
    httpExpect($status === 403, 'Deaktivierte Ausgabe oder Rücknahme wurde nicht gesperrt.');
}
$query = $db->prepare('SELECT recipient_id, returned_on FROM handovers WHERE device_id = ?');
$query->execute([$deviceId]);
$handoverRows = $query->fetchAll();
httpExpect(count($handoverRows) === 1 && $handoverRows[0]['recipient_id'] === 'test-private-recipient'
    && $handoverRows[0]['returned_on'] === null, 'Vorhandene Ausgabedaten wurden verändert.');
[$status, $unauthorizedAudit] = testRequest('/?protokoll=1', $otherCookie);
httpExpect($status === 403 && !str_contains($unauthorizedAudit, 'Sicherheits- und Änderungsprotokoll'),
    'Nichtadministratives Konto konnte das Audit-Protokoll lesen.');
[$status] = testRequest('/', $otherCookie, [
    'csrf' => testCsrf($otherPage), 'action' => 'create_user', 'new_username' => 'blocked',
]);
httpExpect($status === 403, 'Nichtadministratives Konto konnte Benutzerverwaltung aufrufen.');

[$status] = testRequest('/?konten=1', $cookie, [
    'csrf' => testCsrf($adminPage), 'action' => 'set_two_factor_required', 'two_factor_profile' => 'read_only', 'required' => '1',
]);
httpExpect($status === 303, 'Profilpflicht konnte nicht aktiviert werden.');
[$status] = testRequest('/', $otherCookie, ['csrf' => testCsrf($otherPage), 'action' => 'logout']);
httpExpect($status === 303, 'Abmeldung fehlgeschlagen.');
$otherCookie = '';
[$status, $otherPage] = testLogin($otherCookie, $otherName, $otherPassword);
httpExpect($status === 200 && str_contains($otherPage, 'Zwei-Faktor-Anmeldung einrichten'),
    'Profilpflicht leitete nicht zur Einrichtung.');
$otherSecret = testSecret($otherPage);
expectQrMarkup($otherPage, $otherSecret, 'data-username="' . $otherName . '"');
[$status] = testRequest('/', $otherCookie, [
    'csrf' => testCsrf($otherPage), 'action' => 'two_factor_enroll',
    'code' => totpCodeForCounter($otherSecret, intdiv(time(), 30)),
]);
httpExpect($status === 303, 'Verpflichtende 2FA-Einrichtung fehlgeschlagen.');
[$status, $otherPage] = testRequest('/?2fa_codes=1', $otherCookie);
httpExpect($status === 200, 'Wiederherstellungsseite fehlt.');
testRecoveryCodes($otherPage);
[$status, $otherPage] = testRequest('/', $otherCookie);
httpExpect($status === 200 && !str_contains($otherPage, '<h2>Wiederherstellungscodes</h2>'),
    'Wiederherstellungscodes wurden mehrfach angezeigt.');
[$status] = testRequest('/?konten=1', $cookie, [
    'csrf' => testCsrf($adminPage), 'action' => 'set_inventory_access_permissions',
    'account_id' => (string) $otherId,
]);
httpExpect($status === 303, 'Inventarrecht konnte nicht für den 2FA-Exporttest entzogen werden.');
[$status] = testRequest('/?geraete=1&inventarexport=1', $otherCookie);
httpExpect($status === 403, 'Inventarexport trotz abgeschlossener 2FA ohne Leserecht erlaubt.');
[$status] = testRequest('/?konten=1', $cookie, [
    'csrf' => testCsrf($adminPage), 'action' => 'set_inventory_access_permissions',
    'account_id' => (string) $otherId, 'can_read_inventory' => '1',
]);
httpExpect($status === 303, 'Inventar-Leserecht konnte für den 2FA-Exporttest nicht vergeben werden.');
[$status, $readOnlyCsv] = testRequest('/?' . $combinedFilter . '&inventarexport=1', $otherCookie);
httpExpect($status === 200 && str_starts_with($readOnlyCsv, "\xEF\xBB\xBF")
    && str_contains($readOnlyCsv, $newNumber), 'Konto mit ausschließlich Leserecht und 2FA konnte nicht exportieren.');
[$status, $readOnlyDetail] = testRequest('/?id=' . $historyDeviceId, $otherCookie);
httpExpect($status === 200 && str_contains($readOnlyDetail, 'Händler &lt;Test&gt;')
    && str_contains($readOnlyDetail, '2028-02-29') && !str_contains($readOnlyDetail, 'name="Händler"'),
    'Kaufangaben fehlen in der schreibgeschützten Geräteansicht.');
httpExpect(!str_contains($readOnlyDetail, 'name="deletion_mark"'),
    'Löschvormerkung wird ohne Änderungsrecht angeboten.');
[$status, $restrictedTicketDetail] = testRequest('/?id=' . $deviceId, $otherCookie);
httpExpect($status === 200 && !str_contains($restrictedTicketDetail, 'Verknüpfte Tickets: 1.')
    && !str_contains($restrictedTicketDetail, 'Dokument-Ticket-Test'),
    'Löschvormerkung zeigte Ticketdaten ohne Ticketbearbeitungsrecht.');
[$status] = testRequest('/?id=' . $historyDeviceId, $otherCookie, [
    'csrf' => testCsrf($otherPage), 'action' => 'set_device_deletion_mark', 'id' => (string) $historyDeviceId,
    'previous_mark' => '0', 'deletion_mark' => '1',
]);
httpExpect($status === 403, 'Leserecht allein erlaubte eine Löschvormerkung.');

[$status, $adminPage] = testRequest('/?konten=1', $cookie);
[$status] = testRequest('/?konten=1', $cookie, [
    'csrf' => testCsrf($adminPage), 'action' => 'reset_two_factor', 'account_id' => $otherId, 'identity_checked' => '1',
]);
httpExpect($status === 303, 'Administrativer Reset fehlgeschlagen.');
[$status, $otherPage] = testRequest('/', $otherCookie);
httpExpect($status === 200 && str_contains($otherPage, '<h2>Anmelden</h2>'), 'Reset invalidierte die Sitzung nicht.');
[$status, $otherPage] = testLogin($otherCookie, $otherName, $otherPassword);
httpExpect($status === 200 && str_contains($otherPage, 'Zwei-Faktor-Anmeldung einrichten'), 'Reset erzwang keine erneute Einrichtung.');

[$status, $adminPage] = testRequest('/?konten=1', $cookie);
httpExpect($status === 200 && str_contains($adminPage, 'name="action" value="deactivate_user"'),
    'Die Kontoverwaltung bietet keine Kontodeaktivierung.');
[$status] = testRequest('/?konten=1', $cookie, [
    'csrf' => testCsrf($adminPage), 'action' => 'deactivate_user',
    'account_id' => (string) $adminId, 'confirm_deactivation' => '1',
]);
httpExpect($status === 400, 'Das eigene Administratorkonto konnte deaktiviert werden.');
[$status] = testRequest('/?konten=1', $cookie, [
    'csrf' => testCsrf($adminPage), 'action' => 'deactivate_user',
    'account_id' => (string) $otherId, 'confirm_deactivation' => '1',
]);
$accountState = $db->prepare(
    'SELECT active, can_manage_users, can_manage_handover, can_manage_inventory_settings,
            can_read_inventory, can_edit_inventory, can_manage_licenses, can_view_license_keys, auth_version
     FROM app_users WHERE id = ?'
);
$accountState->execute([$otherId]);
$disabledAccount = $accountState->fetch();
httpExpect($status === 303 && !(bool) $disabledAccount['active']
    && !(bool) $disabledAccount['can_manage_users'] && !(bool) $disabledAccount['can_manage_handover']
    && !(bool) $disabledAccount['can_manage_inventory_settings'] && !(bool) $disabledAccount['can_read_inventory']
    && !(bool) $disabledAccount['can_edit_inventory'] && !(bool) $disabledAccount['can_manage_licenses']
    && !(bool) $disabledAccount['can_view_license_keys'] && (int) $disabledAccount['auth_version'] > 0,
    'Kontodeaktivierung entzog nicht alle Rechte oder invalidierte die Sitzung nicht.');
$deactivationAudit = $db->prepare(
    "SELECT COUNT(*) FROM audit_events WHERE event_type = 'user_deactivated' AND target_id = ?"
);
$deactivationAudit->execute([$otherId]);
httpExpect((int) $deactivationAudit->fetchColumn() === 1, 'Kontodeaktivierung wurde nicht protokolliert.');
[$status, $otherPage] = testRequest('/', $otherCookie);
httpExpect($status === 200 && str_contains($otherPage, '<h2>Anmelden</h2>'),
    'Eine bestehende Sitzung blieb nach Kontodeaktivierung gültig.');
[$status] = testRequest('/', $cookie, ['csrf' => testCsrf($adminPage), 'action' => 'logout']);
httpExpect($status === 303, 'Administrator-Abmeldung fehlgeschlagen.');
$cookie = '';
[$status, $html] = testLogin($cookie, $username, $password);
[$status, $html] = testRequest('/', $cookie, ['csrf' => testCsrf($html), 'action' => 'two_factor_verify', 'code' => $recovery[0]]);
httpExpect($status === 400, 'Verbrauchter Wiederherstellungscode wurde erneut akzeptiert.');
$keyPath = $copyPath . '/storage/totp.key';
$savedKeyPath = $copyPath . '/storage/totp.key-test';
if (file_exists($savedKeyPath) || !rename($keyPath, $savedKeyPath)) {
    throw new RuntimeException('Testschlüssel konnte nicht vorübergehend entfernt werden.');
}
try {
    [$status, $html] = testRequest('/', $cookie, ['csrf' => testCsrf($html), 'action' => 'two_factor_verify', 'code' => $recovery[1]]);
    httpExpect($status === 500, 'Fehlender Anwendungsschlüssel wurde nicht erkannt.');
} finally {
    if (!rename($savedKeyPath, $keyPath)) {
        throw new RuntimeException('Testschlüssel konnte nicht wiederhergestellt werden.');
    }
}
[$status] = testRequest('/', $cookie, ['csrf' => testCsrf($html), 'action' => 'two_factor_verify', 'code' => $recovery[1]]);
httpExpect($status === 303, 'Code wurde trotz fehlgeschlagenem Schlüsselzugriff verbraucht.');
[$status, $adminAfterRecovery] = testRequest('/', $cookie);
httpExpect($status === 200, 'Administratorzugriff nach Wiederherstellung fehlt.');
$tampered = $db->query('SELECT sequence, details FROM audit_events ORDER BY sequence DESC LIMIT 1')->fetch();
$db->prepare('UPDATE audit_events SET details = ? WHERE sequence = ?')->execute(['{"tampered":true}', $tampered['sequence']]);
[$status, $integrityError] = testRequest('/?protokoll=1', $cookie);
httpExpect($status === 503 && str_contains($integrityError, 'Integrität kann nicht bestätigt werden'),
    'Veränderte Ereigniskette wurde nicht erkannt.');
[$status] = testRequest('/?stammdaten=status', $cookie, [
    'csrf' => testCsrf($adminAfterRecovery), 'action' => 'save_inventory_setting', 'kind' => 'status', 'name' => 'Rollback-Status',
]);
$query = $db->prepare("SELECT COUNT(*) FROM inventory_settings WHERE kind = 'status' AND name = ?");
$query->execute(['Rollback-Status']);
httpExpect($status === 500 && (int) $query->fetchColumn() === 0,
    'Neue Inventareinstellung wurde trotz Audit-Integritätsfehler gespeichert.');
[$status] = testRequest('/?etiketten=1', $cookie, [
    'csrf' => testCsrf($adminAfterRecovery), 'action' => 'complete_inventory_label',
    'expansion_id' => (string) $firstExpansion, 'identity_id' => (string) $labelIdentity,
]);
$item->execute([$firstExpansion, $labelIdentity]);
httpExpect($status === 500 && $item->fetchColumn() === null,
    'Etiketteneintrag wurde trotz Audit-Integritätsfehler als erledigt gespeichert.');
[$status] = testRequest('/?raeume=1', $cookie, [
    'csrf' => testCsrf($adminAfterRecovery), 'action' => 'save_inventory_room', 'code' => 'E99', 'name' => 'Rollback-Raum',
]);
httpExpect($status === 500 && (int) $db->query("SELECT COUNT(*) FROM inventory_rooms WHERE code = 'E99'")->fetchColumn() === 0,
    'Raumanlage wurde trotz Audit-Integritätsfehler gespeichert.');
[$status] = testRequest('/?raeume=1&edit=' . $roomId, $cookie, [
    'csrf' => testCsrf($adminAfterRecovery), 'action' => 'save_inventory_room',
    'room_id' => (string) $roomId, 'code' => 'E01', 'name' => 'Rollback-Raum',
]);
$query = $db->prepare('SELECT name FROM inventory_rooms WHERE id = ?');
$query->execute([$roomId]);
$nameAfterRollback = $query->fetchColumn();
$query = $db->prepare('SELECT COUNT(*) FROM inventory_room_aliases WHERE room_id = ? AND name = ?');
$query->execute([$roomId, 'Neuer Raum']);
httpExpect($status === 500 && $nameAfterRollback === 'Neuer Raum' && (int) $query->fetchColumn() === 0,
    'Raumumbenennung oder Alias wurde trotz Audit-Integritätsfehler gespeichert.');
[$status] = testRequest('/', $cookie, array_replace($autoForm, ['csrf' => testCsrf($adminAfterRecovery)]));
httpExpect($status === 500, 'Geräteanlage trotz Audit-Integritätsfehler nicht abgewiesen.');
$blockedNumber = $fourthAutoNumber;
$query = $db->prepare('SELECT COUNT(*) FROM devices WHERE inventory_number = ?');
$query->execute([$blockedNumber]);
httpExpect((int) $query->fetchColumn() === 0, 'Geräteanlage trotz Audit-Fehler gespeichert.');
$query = $db->prepare('SELECT COUNT(*) FROM inventory_number_history WHERE inventory_number = ?');
$query->execute([$blockedNumber]);
httpExpect((int) $query->fetchColumn() === 0, 'Nummernhistorie trotz Audit-Fehler gespeichert.');
$db->prepare('UPDATE audit_events SET details = ? WHERE sequence = ?')->execute([$tampered['details'], $tampered['sequence']]);
echo "Isolierte HTTP-Tests für Setup, Anmeldung, Profilpflicht und Reset erfolgreich.\n";
