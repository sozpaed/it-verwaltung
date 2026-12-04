<?php

declare(strict_types=1);

require_once dirname(__DIR__) . '/src/tickets.php';

$configPath = getenv('ITDOKU_2FA_TEST_CONFIG');
if (!is_string($configPath) || !is_file($configPath)) {
    throw new RuntimeException('ITDOKU_2FA_TEST_CONFIG muss auf eine isolierte Testdatenbank zeigen.');
}
$config = json_decode((string) file_get_contents($configPath), true, 512, JSON_THROW_ON_ERROR);
if (!is_array($config) || !is_int($config['port'] ?? null) || $config['port'] < 1
    || $config['port'] > 65535 || $config['port'] === 3307 || !is_string($config['password'] ?? null)) {
    throw new RuntimeException('Ungültige isolierte Testdatenbankkonfiguration.');
}
$database = new PDO(
    'mysql:host=127.0.0.1;port=' . $config['port'] . ';dbname=itdoku_2fa_test;charset=utf8mb4',
    'itdoku_test',
    $config['password'],
    [PDO::ATTR_ERRMODE => PDO::ERRMODE_EXCEPTION, PDO::ATTR_DEFAULT_FETCH_MODE => PDO::FETCH_ASSOC,
        PDO::ATTR_EMULATE_PREPARES => false]
);
if ($database->query('SELECT DATABASE()')->fetchColumn() !== 'itdoku_2fa_test') {
    throw new RuntimeException('Unerwartete Testdatenbank.');
}
if (!ticketPermissionsAvailable($database) || !ticketsAvailable($database)) {
    echo "Ticket-Datenbanktests übersprungen: Ticketmigration fehlt.\n";
    exit;
}

function expectTicketDatabase(bool $condition, string $message): void
{
    if (!$condition) {
        throw new RuntimeException($message);
    }
}

function expectTicketDatabaseException(string $class, callable $action): void
{
    try {
        $action();
    } catch (Throwable $exception) {
        if (get_class($exception) !== $class) {
            throw $exception;
        }
        return;
    }
    throw new RuntimeException('Die erwartete Ticket-Ausnahme ist ausgeblieben.');
}

$suffix = bin2hex(random_bytes(8));
$database->beginTransaction();
try {
    $manager = createUser($database, 'ticket-manager-' . $suffix, bin2hex(random_bytes(16)),
        false, false, false, 'it_team', false, false, false, false, true);
    $assignee = createUser($database, 'ticket-assignee-' . $suffix, bin2hex(random_bytes(16)),
        false, false, false, 'it_team', false, false, false, false, true);
    $unauthorized = createUser($database, 'ticket-viewer-' . $suffix, bin2hex(random_bytes(16)),
        false, false, false, 'it_team');
    $categories = ticketCategories($database);
    if ($categories === []) {
        throw new RuntimeException('Die Testdatenbank hat keine aktive Ticketkategorie.');
    }
    $category = (string) array_key_first($categories);
    $categoryKey = 'test_' . $suffix;
    expectTicketDatabase(saveTicketCategory($database, $manager, [
        'category_key' => $categoryKey, 'label' => 'Test ' . $suffix, 'active' => '1',
    ]), 'Neue Ticketkategorie wurde nicht angelegt.');

    $device = $database->prepare(
        "INSERT INTO devices (inventory_number, category, model, location, device_condition, notes)
         VALUES (?, '', '', '', '', '')"
    );
    $device->execute(['test-ticket-' . $suffix]);
    $deviceId = (int) $database->lastInsertId();
    $input = [
        'device_id' => (string) $deviceId,
        'subject' => 'Ticket test ' . $suffix,
        'category' => $category,
        'description' => 'Ticketbeschreibung ' . $suffix,
        'priority' => 'normal',
    ];
    $ticketId = createTicket($database, $manager, $input);
    expectTicketDatabaseException(RuntimeException::class, fn () => createTicket($database, $unauthorized, $input));

    $assignees = ticketAssignees($database);
    $filters = ticketFilterValues([
        'ticket_suche' => $suffix,
        'ticket_status' => 'new',
        'ticket_category' => $category,
        'ticket_priority' => 'normal',
        'ticket_device' => (string) $deviceId,
        'ticket_created_from' => '',
        'ticket_created_to' => '',
    ], array_keys(ticketCategories($database, true)), array_column($assignees, 'id'));
    $rows = ticketRows($database, $filters);
    expectTicketDatabase(count($rows) === 1 && (int) $rows[0]['id'] === $ticketId,
        'Das angelegte Ticket wurde über Suche und Filter nicht wiedergefunden.');
    expectTicketDatabase(ticketCount($database, $filters) === 1, 'Die Tickettrefferzahl ist inkorrekt.');

    $updated = updateTicket($database, $manager, [
        'ticket_id' => (string) $ticketId,
        'status' => 'in_progress',
        'assignee_id' => (string) $assignee,
        'note' => 'Interne Testnotiz',
    ]);
    expectTicketDatabase($updated['previous_status'] === 'new'
        && $updated['status'] === 'in_progress' && $updated['assignee_changed'] && $updated['note_added'],
        'Status, Zuweisung und Notiz wurden nicht korrekt aktualisiert.');
    $messages = ticketMessagesForTickets($database, [$ticketId]);
    expectTicketDatabase(($messages[$ticketId][0]['body'] ?? null) === 'Interne Testnotiz',
        'Die interne Notiz wurde nicht gespeichert oder gelesen.');

    updateTicket($database, $manager, [
        'ticket_id' => (string) $ticketId, 'status' => 'resolved', 'assignee_id' => (string) $assignee, 'note' => '',
    ]);
    $reopened = updateTicket($database, $manager, [
        'ticket_id' => (string) $ticketId, 'status' => 'in_progress', 'assignee_id' => (string) $assignee, 'note' => '',
    ]);
    expectTicketDatabase($reopened['previous_status'] === 'resolved' && $reopened['status'] === 'in_progress',
        'Ein abgeschlossenes Ticket konnte nicht wiedereröffnet werden.');

    $database->prepare("UPDATE tickets SET status = 'archived' WHERE id = ?")->execute([$ticketId]);
    expectTicketDatabaseException(RuntimeException::class, fn () => updateTicket($database, $manager, [
        'ticket_id' => (string) $ticketId, 'status' => 'resolved', 'assignee_id' => '', 'note' => '',
    ]));
} finally {
    if ($database->inTransaction()) {
        $database->rollBack();
    }
}
echo "Ticket-Datenbanktests erfolgreich getestet.\n";
