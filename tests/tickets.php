<?php

declare(strict_types=1);

require_once dirname(__DIR__) . '/src/tickets.php';
require_once dirname(__DIR__) . '/src/audit.php';

function expectTicketFilter(bool $condition, string $message): void
{
    if (!$condition) {
        throw new RuntimeException($message);
    }
}

function expectTicketFilterException(callable $action): void
{
    try {
        $action();
    } catch (InvalidArgumentException) {
        return;
    }
    throw new RuntimeException('Ein ungültiger Ticketfilter wurde akzeptiert.');
}

$validInput = [
    'ticket_suche' => 'T-12',
    'ticket_status' => 'in_progress',
    'ticket_category' => 'network',
    'ticket_priority' => 'urgent',
    'ticket_assignee' => '12',
    'ticket_device' => '34',
    'ticket_created_from' => '2026-12-01',
    'ticket_created_to' => '2026-12-04',
    'ticket_page' => '2',
];
$filters = ticketFilterValues($validInput, ['device', 'network'], [12, 15]);
expectTicketFilter($filters === [
    'search' => 'T-12',
    'status' => 'in_progress',
    'category' => 'network',
    'priority' => 'urgent',
    'assignee_id' => 12,
    'device_id' => 34,
    'exact_id' => null,
    'created_from' => '2026-12-01',
    'created_to' => '2026-12-04',
    'page' => 2,
], 'Ticketfilter wurden nicht wie erwartet normalisiert.');
expectTicketFilter(in_array('ticket_updated', AUDIT_EVENT_TYPES, true), 'Ticketänderungen fehlen im Audit-Eventkatalog.');
auditNormalizeDetails([
    'status_from' => 'new',
    'status_to' => 'resolved',
    'assignee_changed' => true,
]);
foreach (TICKET_EDITABLE_STATUSES as $status) {
    expectTicketFilter(ticketEditableStatus(['status' => $status]) === $status,
        'Ein regulärer Ticketstatus wurde nicht akzeptiert.');
}
foreach (['deactivated', 'archived', 'unknown'] as $status) {
    expectTicketFilterException(fn () => ticketEditableStatus(['status' => $status]));
}
foreach (['0', '10001', 'abc'] as $page) {
    expectTicketFilterException(fn () => ticketFilterValues(
        ['ticket_page' => $page],
        ['device', 'network'],
        [12, 15]
    ));
}
$pageQuery = [];
parse_str((string) parse_url(ticketPageUrl($filters, 3), PHP_URL_QUERY), $pageQuery);
expectTicketFilter($pageQuery['ticket_suche'] === 'T-12' && $pageQuery['ticket_page'] === '3',
    'Die Ticketnavigation hat Suchkriterien nicht beibehalten.');
$editQuery = [];
parse_str((string) parse_url(ticketPageUrl($filters, 2, 42), PHP_URL_QUERY), $editQuery);
expectTicketFilter($editQuery['ticket_suche'] === 'T-12' && $editQuery['ticket_page'] === '2'
    && $editQuery['ticket_edit'] === '42',
    'Die Ticketbearbeitung hat Suchkriterien, Seite oder Ticketnummer nicht beibehalten.');
expectTicketFilterException(fn () => ticketPageUrl($filters, 2, 0));
$exactFilters = ticketFilterValues(['ticket_exact' => '42'], ['device'], []);
[$exactWhere, $exactParameters] = ticketWhere($exactFilters);
parse_str((string) parse_url(ticketPageUrl($exactFilters, 1, 42), PHP_URL_QUERY), $exactQuery);
expectTicketFilter($exactWhere === ' WHERE t.id = ?' && $exactParameters === [42]
    && $exactQuery['ticket_exact'] === '42' && $exactQuery['ticket_edit'] === '42',
    'Die direkte Ticketverknüpfung filtert nicht exakt nach der Ticketnummer.');

foreach ([
    ['ticket_status' => 'unknown'],
    ['ticket_category' => 'not-configured'],
    ['ticket_priority' => 'critical'],
    ['ticket_assignee' => '999'],
    ['ticket_device' => 'invalid'],
    ['ticket_exact' => 'invalid'],
    ['ticket_created_from' => '2026-12-05', 'ticket_created_to' => '2026-12-04'],
    ['ticket_created_from' => '2026-02-30'],
] as $invalid) {
    expectTicketFilterException(fn () => ticketFilterValues(
        array_merge($validInput, $invalid),
        ['device', 'network'],
        [12, 15]
    ));
}

echo "Ticketfilter-Validierungstests erfolgreich.\n";
