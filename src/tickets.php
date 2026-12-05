<?php

declare(strict_types=1);

require_once __DIR__ . '/inventory.php';
require_once __DIR__ . '/users.php';

const TICKET_STATUSES = [
    'new' => 'Neu',
    'in_progress' => 'In Bearbeitung',
    'waiting' => 'Wartet auf Rückmeldung',
    'resolved' => 'Gelöst/Abgeschlossen',
    'deactivated' => 'Deaktiviert',
    'archived' => 'Archiviert',
];

const TICKET_EDITABLE_STATUSES = ['new', 'in_progress', 'waiting', 'resolved'];
const TICKET_PAGE_SIZE = 50;

function ticketsAvailable(PDO $database): bool
{
    $query = $database->query(
        "SELECT COUNT(*) FROM information_schema.tables
         WHERE table_schema = DATABASE()
           AND table_name IN ('tickets', 'ticket_messages', 'ticket_categories')"
    );
    $count = (int) $query->fetchColumn();
    if ($count !== 0 && $count !== 3) {
        throw new RuntimeException('Das Ticketschema ist unvollständig.');
    }
    return $count === 3;
}

function ticketCategories(PDO $database, bool $includeInactive = false): array
{
    $where = $includeInactive ? '' : ' WHERE active = 1';
    $rows = $database->query(
        'SELECT category_key, label, active FROM ticket_categories' . $where . ' ORDER BY label, category_key'
    )->fetchAll();
    $categories = [];
    foreach ($rows as $row) {
        $categories[$row['category_key']] = $row;
    }
    return $categories;
}

function ticketValues(PDO $database, array $input): array
{
    $deviceId = settingId($input['device_id'] ?? null, true);
    $category = field($input, 'category', 30);
    $priority = field($input, 'priority', 10);
    $categoryQuery = $database->prepare(
        'SELECT category_key FROM ticket_categories WHERE category_key = ? AND active = 1 FOR SHARE'
    );
    $categoryQuery->execute([$category]);
    if (!$categoryQuery->fetchColumn()) {
        throw new InvalidArgumentException('Bitte eine gültige Ticketkategorie auswählen.');
    }
    if (!in_array($priority, ['normal', 'urgent'], true)) {
        throw new InvalidArgumentException('Bitte eine gültige Dringlichkeit auswählen.');
    }

    return [
        'device_id' => $deviceId,
        'subject' => field($input, 'subject', 150),
        'category' => $category,
        'description' => field($input, 'description', 10000),
        'priority' => $priority,
    ];
}

function saveTicketCategory(PDO $database, int $actorId, array $input): bool
{
    if (!ticketActorAllowed($database, $actorId)) {
        throw new RuntimeException('Das Ticketbearbeitungsrecht ist erforderlich.');
    }
    $key = field($input, 'category_key', 30);
    if (!preg_match('/\A[a-z][a-z0-9_]{1,29}\z/', $key)) {
        throw new InvalidArgumentException('Der Kategoriename muss mit einem Kleinbuchstaben beginnen und darf nur Kleinbuchstaben, Ziffern und Unterstriche enthalten.');
    }
    $label = field($input, 'label', 60);
    if (isset($input['active']) && $input['active'] !== '1') {
        throw new InvalidArgumentException('Ungültiger Kategorienstatus.');
    }
    $active = isset($input['active']) ? 1 : 0;
    $existing = $database->query('SELECT category_key FROM ticket_categories ORDER BY category_key FOR UPDATE')
        ->fetchAll(PDO::FETCH_COLUMN);
    $isNew = !in_array($key, $existing, true);
    if ($isNew) {
        if ($active !== 1) {
            throw new InvalidArgumentException('Eine neue Kategorie muss aktiviert sein.');
        }
        $save = $database->prepare(
            'INSERT INTO ticket_categories (category_key, label, active) VALUES (?, ?, ?)'
        );
        $save->execute([$key, $label, $active]);
    } else {
        if ($active === 0) {
            $remaining = $database->prepare(
                'SELECT COUNT(*) FROM ticket_categories WHERE active = 1 AND category_key <> ?'
            );
            $remaining->execute([$key]);
            if ((int) $remaining->fetchColumn() === 0) {
                throw new InvalidArgumentException('Mindestens eine Ticketkategorie muss aktiv bleiben.');
            }
        }
        $save = $database->prepare('UPDATE ticket_categories SET label = ?, active = ? WHERE category_key = ?');
        $save->execute([$label, $active, $key]);
    }
    return $isNew;
}

function ticketEditableStatus(array $input): string
{
    $status = field($input, 'status', 20);
    if (!in_array($status, TICKET_EDITABLE_STATUSES, true)) {
        throw new InvalidArgumentException('Deaktivierung und Archivierung sind derzeit nicht verfügbar.');
    }
    return $status;
}

function ticketActorAllowed(PDO $database, int $actorId): bool
{
    $query = $database->prepare(
        'SELECT 1 FROM app_users WHERE id = ? AND active = 1 AND can_manage_tickets = 1'
    );
    $query->execute([$actorId]);
    return (bool) $query->fetchColumn();
}

function createTicket(PDO $database, mixed $actorId, array $input): int
{
    if (!is_int($actorId) || $actorId <= 0) {
        throw new InvalidArgumentException('Ungültiges Benutzerkonto.');
    }
    if (!ticketPermissionsAvailable($database) || !ticketsAvailable($database)) {
        throw new RuntimeException('Das Ticketmodul ist noch nicht eingerichtet.');
    }
    if (!ticketActorAllowed($database, $actorId)) {
        throw new RuntimeException('Das Ticketbearbeitungsrecht ist erforderlich.');
    }

    $values = ticketValues($database, $input);
    $device = $database->prepare(
        'SELECT inventory_number FROM devices WHERE id = ? FOR UPDATE'
    );
    $device->execute([$values['device_id']]);
    $inventoryNumber = $device->fetchColumn();
    if (!is_string($inventoryNumber)) {
        throw new InvalidArgumentException('Das ausgewählte Inventarobjekt ist nicht vorhanden.');
    }

    $insert = $database->prepare(
        "INSERT INTO tickets
            (device_id, created_by, inventory_number_snapshot, subject, category, description, priority, status)
         VALUES (?, ?, ?, ?, ?, ?, ?, 'new')"
    );
    $insert->execute([
        $values['device_id'],
        $actorId,
        $inventoryNumber,
        $values['subject'],
        $values['category'],
        $values['description'],
        $values['priority'],
    ]);
    return (int) $database->lastInsertId();
}

function updateTicket(PDO $database, mixed $actorId, array $input): array
{
    if (!is_int($actorId) || $actorId <= 0) {
        throw new InvalidArgumentException('Ungültiges Benutzerkonto.');
    }
    if (!ticketPermissionsAvailable($database) || !ticketsAvailable($database)) {
        throw new RuntimeException('Das Ticketmodul ist noch nicht eingerichtet.');
    }
    if (!ticketActorAllowed($database, $actorId)) {
        throw new RuntimeException('Das Ticketbearbeitungsrecht ist erforderlich.');
    }

    $ticketId = settingId($input['ticket_id'] ?? null, true);
    $status = ticketEditableStatus($input);
    $assigneeId = settingId($input['assignee_id'] ?? null);
    $note = field($input, 'note', 4000, false);

    $ticket = $database->prepare('SELECT id, status, assigned_to FROM tickets WHERE id = ? FOR UPDATE');
    $ticket->execute([$ticketId]);
    $existingTicket = $ticket->fetch();
    if ($existingTicket === false) {
        throw new InvalidArgumentException('Das Ticket wurde nicht gefunden.');
    }
    if (!in_array($existingTicket['status'], TICKET_EDITABLE_STATUSES, true)) {
        throw new RuntimeException('Deaktivierte oder archivierte Tickets können derzeit nicht bearbeitet werden.');
    }
    if ($assigneeId !== null) {
        $assignee = $database->prepare(
            'SELECT 1 FROM app_users WHERE id = ? AND active = 1 AND can_manage_tickets = 1'
        );
        $assignee->execute([$assigneeId]);
        if (!$assignee->fetchColumn()) {
            throw new InvalidArgumentException('Die zuständige Person ist nicht ticketberechtigt.');
        }
    }

    $update = $database->prepare(
        'UPDATE tickets SET status = ?, assigned_to = ?, updated_at = CURRENT_TIMESTAMP WHERE id = ?'
    );
    $update->execute([$status, $assigneeId, $ticketId]);
    if ($note !== '') {
        $insert = $database->prepare(
            'INSERT INTO ticket_messages (ticket_id, author_id, body) VALUES (?, ?, ?)'
        );
        $insert->execute([$ticketId, $actorId, $note]);
    }
    return [
        'id' => $ticketId,
        'previous_status' => $existingTicket['status'],
        'status' => $status,
        'assignee_changed' => ($existingTicket['assigned_to'] === null ? null : (int) $existingTicket['assigned_to'])
            !== $assigneeId,
        'note_added' => $note !== '',
    ];
}

function ticketItems(PDO $database): array
{
    return $database->query(
        "SELECT id, inventory_number, designation, category
         FROM devices ORDER BY inventory_number"
    )->fetchAll();
}

function ticketAssignees(PDO $database): array
{
    return $database->query(
        'SELECT id, username FROM app_users
         WHERE active = 1 AND can_manage_tickets = 1 ORDER BY username'
    )->fetchAll();
}

function ticketFilterValues(array $input, array $categoryKeys, array $assigneeIds): array
{
    $search = field($input, 'ticket_suche', 150, false);
    $status = field($input, 'ticket_status', 20, false);
    $category = field($input, 'ticket_category', 30, false);
    $priority = field($input, 'ticket_priority', 10, false);
    $assigneeId = settingId($input['ticket_assignee'] ?? null);
    $deviceId = settingId($input['ticket_device'] ?? null);
    $exactId = settingId($input['ticket_exact'] ?? null);
    $createdFrom = dateField($input, 'ticket_created_from', false);
    $createdTo = dateField($input, 'ticket_created_to', false);
    $pageText = field($input, 'ticket_page', 6, false);
    if ($pageText !== '' && (!preg_match('/\A[1-9][0-9]{0,4}\z/', $pageText) || (int) $pageText > 10000)) {
        throw new InvalidArgumentException('Ungültige Ticketseite.');
    }

    if (($status !== '' && !isset(TICKET_STATUSES[$status]))
        || ($category !== '' && !in_array($category, $categoryKeys, true))
        || ($priority !== '' && !in_array($priority, ['normal', 'urgent'], true))) {
        throw new InvalidArgumentException('Ungültiger Ticketfilter.');
    }
    $allowedAssigneeIds = array_fill_keys(array_map('intval', $assigneeIds), true);
    if ($assigneeId !== null && !isset($allowedAssigneeIds[$assigneeId])) {
        throw new InvalidArgumentException('Ungültige zuständige Person.');
    }
    if ($createdFrom !== null && $createdTo !== null && $createdFrom > $createdTo) {
        throw new InvalidArgumentException('Das Beginn-Datum darf nicht nach dem Enddatum liegen.');
    }

    return [
        'search' => $search,
        'status' => $status,
        'category' => $category,
        'priority' => $priority,
        'assignee_id' => $assigneeId,
        'device_id' => $deviceId,
        'exact_id' => $exactId,
        'created_from' => $createdFrom,
        'created_to' => $createdTo,
        'page' => $pageText === '' ? 1 : (int) $pageText,
    ];
}

function ticketWhere(array $filters): array
{
    $conditions = [];
    $parameters = [];
    if (($filters['search'] ?? '') !== '') {
        $pattern = '%' . str_replace(['!', '%', '_'], ['!!', '!%', '!_'], $filters['search']) . '%';
        $conditions[] = "(CAST(t.id AS CHAR) LIKE ? ESCAPE '!' OR CONCAT('#', t.id) LIKE ? ESCAPE '!'
            OR t.subject LIKE ? ESCAPE '!' OR t.description LIKE ? ESCAPE '!'
            OR COALESCE(d.inventory_number, t.inventory_number_snapshot) LIKE ? ESCAPE '!')";
        array_push($parameters, $pattern, $pattern, $pattern, $pattern, $pattern);
    }
    foreach ([
        'status' => 't.status',
        'category' => 't.category',
        'priority' => 't.priority',
        'assignee_id' => 't.assigned_to',
        'device_id' => 't.device_id',
        'exact_id' => 't.id',
    ] as $filter => $column) {
        if (($filters[$filter] ?? '') !== '') {
            $conditions[] = $column . ' = ?';
            $parameters[] = $filters[$filter];
        }
    }
    if (($filters['created_from'] ?? null) !== null) {
        $conditions[] = 't.created_at >= ?';
        $parameters[] = $filters['created_from'] . ' 00:00:00';
    }
    if (($filters['created_to'] ?? null) !== null) {
        $conditions[] = 't.created_at < DATE_ADD(?, INTERVAL 1 DAY)';
        $parameters[] = $filters['created_to'];
    }
    $where = $conditions === [] ? '' : ' WHERE ' . implode(' AND ', $conditions);
    return [$where, $parameters];
}

function ticketCount(PDO $database, array $filters): int
{
    [$where, $parameters] = ticketWhere($filters);
    $query = $database->prepare(
        'SELECT COUNT(*) FROM tickets t
         LEFT JOIN devices d ON d.id = t.device_id' . $where
    );
    $query->execute($parameters);
    return (int) $query->fetchColumn();
}

function ticketRows(PDO $database, array $filters = []): array
{
    $page = $filters['page'] ?? 1;
    if (!is_int($page) || $page < 1 || $page > 10000) {
        throw new InvalidArgumentException('Ungültige Ticketseite.');
    }
    [$where, $parameters] = ticketWhere($filters);
    $offset = ($page - 1) * TICKET_PAGE_SIZE;
    $query = $database->prepare(
        'SELECT t.id, t.device_id, t.created_by, t.assigned_to, t.inventory_number_snapshot,
                t.subject, t.category, t.description, t.priority, t.status, t.created_at, t.updated_at,
                d.inventory_number, d.designation, creator.username AS creator_name,
                assignee.username AS assignee_name
         FROM tickets t
         LEFT JOIN devices d ON d.id = t.device_id
         LEFT JOIN app_users creator ON creator.id = t.created_by
         LEFT JOIN app_users assignee ON assignee.id = t.assigned_to
         ' . $where . '
         ORDER BY t.updated_at DESC, t.id DESC
         LIMIT ' . TICKET_PAGE_SIZE . ' OFFSET ' . $offset
    );
    $query->execute($parameters);
    return $query->fetchAll();
}

function ticketMessagesForTickets(PDO $database, array $ticketIds): array
{
    if ($ticketIds === []) {
        return [];
    }
    if (count($ticketIds) > TICKET_PAGE_SIZE || array_reduce(
        $ticketIds,
        static fn (bool $valid, mixed $ticketId): bool => $valid && is_int($ticketId) && $ticketId > 0,
        true
    ) !== true) {
        throw new InvalidArgumentException('Ungültige Ticketliste für Notizen.');
    }

    $placeholders = implode(', ', array_fill(0, count($ticketIds), '?'));
    $query = $database->prepare(
        'SELECT m.ticket_id, m.body, m.created_at, u.username AS author_name
         FROM ticket_messages m LEFT JOIN app_users u ON u.id = m.author_id
         WHERE m.ticket_id IN (' . $placeholders . ')
         ORDER BY m.ticket_id, m.id'
    );
    $query->execute($ticketIds);
    $messagesByTicket = [];
    foreach ($query->fetchAll() as $message) {
        $ticketId = (int) $message['ticket_id'];
        $messagesByTicket[$ticketId][] = [
            'body' => $message['body'],
            'created_at' => $message['created_at'],
            'author_name' => $message['author_name'],
        ];
    }
    return $messagesByTicket;
}

function ticketPageUrl(array $filters, int $page, ?int $editTicketId = null): string
{
    if ($page < 1 || $page > 10000) {
        throw new InvalidArgumentException('Ungültige Ticketseite.');
    }
    if ($editTicketId !== null && $editTicketId < 1) {
        throw new InvalidArgumentException('Ungültige Ticketnummer.');
    }
    $parameters = ['tickets' => 1];
    foreach ([
        'search' => 'ticket_suche',
        'status' => 'ticket_status',
        'category' => 'ticket_category',
        'priority' => 'ticket_priority',
        'assignee_id' => 'ticket_assignee',
        'device_id' => 'ticket_device',
        'exact_id' => 'ticket_exact',
        'created_from' => 'ticket_created_from',
        'created_to' => 'ticket_created_to',
    ] as $filter => $name) {
        if (($filters[$filter] ?? '') !== '') {
            $parameters[$name] = $filters[$filter];
        }
    }
    $parameters['ticket_page'] = $page;
    if ($editTicketId !== null) {
        $parameters['ticket_edit'] = $editTicketId;
    }
    return '/?' . http_build_query($parameters, '', '&', PHP_QUERY_RFC3986);
}
