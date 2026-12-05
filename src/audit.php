<?php

declare(strict_types=1);

require_once __DIR__ . '/totp-key.php';

const AUDIT_ZERO_HASH = '0000000000000000000000000000000000000000000000000000000000000000';
const AUDIT_EVENT_TYPES = [
    'setup_admin_created',
    'two_factor_enrolled',
    'two_factor_login_succeeded',
    'two_factor_login_failed',
    'two_factor_reset',
    'login_failed',
    'password_accepted',
    'login_succeeded',
    'logout_succeeded',
    'two_factor_profile_changed',
    'two_factor_required_changed',
    'password_changed',
    'user_created',
    'user_deactivated',
    'permission_changed',
    'inventory_setting_created',
    'inventory_setting_updated',
    'inventory_setting_deleted',
    'inventory_room_created',
    'inventory_room_updated',
    'inventory_room_status_changed',
    'inventory_position_expanded',
    'inventory_label_completed',
    'inventory_exported',
    'device_created',
    'device_updated',
    'device_deletion_mark_changed',
    'device_handover_created',
    'device_handover_returned',
    'license_product_created',
    'license_product_updated',
    'license_pool_created',
    'license_pool_updated',
    'license_period_added',
    'license_pool_archived',
    'license_key_stored',
    'license_key_revoked',
    'license_key_viewed',
    'license_device_assigned',
    'license_device_unassigned',
    'license_user_assigned',
    'license_user_unassigned',
    'license_concurrent_updated',
    'license_concurrent_cleared',
    'license_metadata_imported',
    'license_metadata_exported',
    'license_expiry_reminder_saved',
    'license_expiry_reminder_cleared',
    'ticket_created',
    'ticket_updated',
    'ticket_note_added',
    'ticket_category_created',
    'ticket_category_updated',
    'documentation_created',
    'documentation_updated',
    'documentation_archived',
    'documentation_unarchived',
    'documentation_print_viewed',
    'documentation_device_linked',
    'documentation_device_unlinked',
    'documentation_ticket_linked',
    'documentation_ticket_unlinked',
    'documentation_relation_linked',
    'documentation_relation_unlinked',
    'documentation_license_pool_linked',
    'documentation_license_pool_unlinked',
    'documentation_software_product_linked',
    'documentation_software_product_unlinked',
    'documentation_version_restored',
    'documentation_review_confirmed',
    'documentation_read',
    'documentation_version_read',
];

function auditKey(): string
{
    $applicationKey = loadTotpKeyFile(dirname(__DIR__) . '/storage/totp.key');
    return hash_hmac('sha256', 'itdoku-audit-chain-v1', $applicationKey, true);
}

function auditAttemptReference(string $value): string
{
    return hash_hmac('sha256', "login-attempt\0" . strtolower(trim($value)), auditKey());
}

function auditNormalizeDetails(array $details): string
{
    if (count($details) > 16) {
        throw new InvalidArgumentException('Zu viele Protokolldetails.');
    }
    ksort($details, SORT_STRING);
    foreach ($details as $name => $value) {
        if (!is_string($name) || !preg_match('/\A[a-z][a-z0-9_]{0,39}\z/', $name)
            || preg_match('/password|secret|token|code|credential|license|key/i', $name)) {
            throw new InvalidArgumentException('Ungültiges oder vertrauliches Protokollfeld.');
        }
        if (is_string($value)) {
            if (strlen($value) > 200 || str_contains($value, "\0")) {
                throw new InvalidArgumentException('Protokolldetail ist zu lang oder ungültig.');
            }
        } elseif (!is_int($value) && !is_bool($value) && $value !== null
            && !(is_array($value) && array_is_list($value) && count($value) <= 32
                && array_reduce($value, static fn (bool $valid, mixed $item): bool =>
                    $valid && (is_string($item) && strlen($item) <= 80 && !str_contains($item, "\0")
                        || is_int($item)), true))) {
            throw new InvalidArgumentException('Ungültiger Protokollwert.');
        }
    }
    $json = json_encode($details, JSON_UNESCAPED_SLASHES | JSON_UNESCAPED_UNICODE | JSON_THROW_ON_ERROR);
    if (strlen($json) > 2048) {
        throw new InvalidArgumentException('Protokolldetails sind zu umfangreich.');
    }
    return $json;
}

function auditPayload(array $event): string
{
    return json_encode([
        'sequence' => (int) $event['sequence'],
        'occurred_at' => $event['occurred_at'],
        'actor_id' => $event['actor_id'] === null ? null : (int) $event['actor_id'],
        'target_id' => $event['target_id'] === null ? null : (int) $event['target_id'],
        'event_type' => $event['event_type'],
        'entity_type' => $event['entity_type'],
        'entity_id' => $event['entity_id'],
        'details' => $event['details'],
        'previous_hash' => $event['previous_hash'],
    ], JSON_UNESCAPED_SLASHES | JSON_UNESCAPED_UNICODE | JSON_THROW_ON_ERROR);
}

function auditVerifyRows(array $events, array $state, string $key): bool
{
    $sequence = 0;
    $previous = AUDIT_ZERO_HASH;
    foreach ($events as $event) {
        if ((int) $event['sequence'] !== $sequence + 1
            || !hash_equals($previous, $event['previous_hash'])
            || !preg_match('/\A[a-f0-9]{64}\z/', $event['event_hash'])
            || !preg_match('/\A[a-f0-9]{64}\z/', $event['previous_hash'])) {
            return false;
        }
        try {
            $details = json_decode($event['details'], true, 16, JSON_THROW_ON_ERROR);
            if (!is_array($details) || auditNormalizeDetails($details) !== $event['details']) {
                return false;
            }
            $expected = hash_hmac('sha256', auditPayload($event), $key);
        } catch (Throwable) {
            return false;
        }
        if (!hash_equals($expected, $event['event_hash'])) {
            return false;
        }
        $previous = $event['event_hash'];
        $sequence++;
    }
    return (int) $state['last_sequence'] === $sequence
        && hash_equals($previous, $state['last_hash']);
}

function auditAppendEvent(PDO $database, ?int $actorId, string $eventType, array $details = [], ?int $targetId = null, ?string $entityType = null, ?string $entityId = null): void
{
    if (($actorId !== null && $actorId <= 0) || ($targetId !== null && $targetId <= 0)
        || !in_array($eventType, AUDIT_EVENT_TYPES, true)
        || ($entityType !== null && !preg_match('/\A[a-z][a-z0-9_]{0,29}\z/', $entityType))
        || ($entityId !== null && (strlen($entityId) > 100 || str_contains($entityId, "\0")))) {
        throw new InvalidArgumentException('Ungültiges Sicherheitsereignis.');
    }
    $detailsJson = auditNormalizeDetails($details);
    $key = auditKey();
    $ownsTransaction = !$database->inTransaction();
    if ($ownsTransaction) {
        $database->beginTransaction();
    }
    try {
        $state = $database->query('SELECT last_sequence, last_hash FROM audit_log_state WHERE id = 1 FOR UPDATE')->fetch();
        if ($state === false) {
            throw new RuntimeException('Der Protokollkopf fehlt.');
        }
        $events = $database->query(
            'SELECT sequence, occurred_at, actor_id, target_id, event_type, entity_type, entity_id, details, previous_hash, event_hash
             FROM audit_events ORDER BY sequence FOR UPDATE'
        )->fetchAll();
        if (!auditVerifyRows($events, $state, $key)) {
            throw new RuntimeException('Die Integrität des Sicherheitsprotokolls ist verletzt.');
        }
        $sequence = (int) $state['last_sequence'] + 1;
        $occurredAt = (string) $database->query('SELECT UTC_TIMESTAMP(6)')->fetchColumn();
        $event = [
            'sequence' => $sequence,
            'occurred_at' => $occurredAt,
            'actor_id' => $actorId,
            'target_id' => $targetId,
            'event_type' => $eventType,
            'entity_type' => $entityType,
            'entity_id' => $entityId,
            'details' => $detailsJson,
            'previous_hash' => $state['last_hash'],
        ];
        $eventHash = hash_hmac('sha256', auditPayload($event), $key);
        $insert = $database->prepare(
            'INSERT INTO audit_events
             (sequence, occurred_at, actor_id, target_id, event_type, entity_type, entity_id, details, previous_hash, event_hash)
             VALUES (?, ?, ?, ?, ?, ?, ?, ?, ?, ?)'
        );
        $insert->execute([
            $sequence, $occurredAt, $actorId, $targetId, $eventType, $entityType, $entityId,
            $detailsJson, $state['last_hash'], $eventHash,
        ]);
        $database->prepare('UPDATE audit_log_state SET last_sequence = ?, last_hash = ? WHERE id = 1')
            ->execute([$sequence, $eventHash]);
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

function auditTransaction(PDO $database, callable $operation, callable $record): mixed
{
    $ownsTransaction = !$database->inTransaction();
    if ($ownsTransaction) {
        $database->beginTransaction();
    }
    try {
        $result = $operation();
        $record($result);
        if ($ownsTransaction) {
            $database->commit();
        }
        return $result;
    } catch (Throwable $exception) {
        if ($ownsTransaction && $database->inTransaction()) {
            $database->rollBack();
        }
        throw $exception;
    }
}

function auditEvents(PDO $database, int $limit = 100): array
{
    if ($limit < 1 || $limit > 200) {
        throw new InvalidArgumentException('Ungültige Protokollgrenze.');
    }
    $key = auditKey();
    $database->beginTransaction();
    try {
        $state = $database->query('SELECT last_sequence, last_hash FROM audit_log_state WHERE id = 1 FOR SHARE')->fetch();
        if ($state === false) {
            throw new RuntimeException('Der Protokollkopf fehlt.');
        }
        $events = $database->query(
            'SELECT sequence, occurred_at, actor_id, target_id, event_type, entity_type, entity_id, details, previous_hash, event_hash
             FROM audit_events ORDER BY sequence'
        )->fetchAll();
        if (!auditVerifyRows($events, $state, $key)) {
            throw new RuntimeException('Die Integrität des Sicherheitsprotokolls ist verletzt.');
        }
        $database->commit();
        return array_slice(array_reverse($events), 0, $limit);
    } catch (Throwable $exception) {
        if ($database->inTransaction()) {
            $database->rollBack();
        }
        throw $exception;
    }
}
