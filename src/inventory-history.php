<?php

declare(strict_types=1);

require_once __DIR__ . '/audit.php';
require_once __DIR__ . '/inventory-number.php';
require_once __DIR__ . '/inventory-lock.php';

function inventoryHistoryAvailable(PDO $database): bool
{
    $count = (int) $database->query(
        "SELECT COUNT(*) FROM information_schema.tables WHERE table_schema = DATABASE()
         AND table_name IN ('inventory_identities', 'inventory_number_history')"
    )->fetchColumn();
    if ($count === 1) {
        throw new RuntimeException('Das Schema für die Inventarnummernhistorie ist unvollständig.');
    }
    return $count === 2;
}

function inventoryHistoryRegister(PDO $database, int $deviceId): int
{
    if ($deviceId <= 0) {
        throw new InvalidArgumentException('Ungültige Geräte-ID.');
    }
    $ownsTransaction = !$database->inTransaction();
    if ($ownsTransaction) {
        $database->beginTransaction();
    }
    try {
        inventoryNumberingLock($database);
        $device = $database->prepare('SELECT inventory_number FROM devices WHERE id = ? FOR UPDATE');
        $device->execute([$deviceId]);
        $number = $device->fetchColumn();
        if (!is_string($number)) {
            throw new InvalidArgumentException('Das Gerät wurde nicht gefunden.');
        }
        $database->prepare('INSERT INTO inventory_identities (device_id) VALUES (?)')->execute([$deviceId]);
        $identityId = (int) $database->lastInsertId();
        $database->prepare('INSERT INTO inventory_number_history (inventory_number, identity_id) VALUES (?, ?)')
            ->execute([$number, $identityId]);
        if ($ownsTransaction) {
            $database->commit();
        }
        return $identityId;
    } catch (Throwable $exception) {
        if ($ownsTransaction && $database->inTransaction()) {
            $database->rollBack();
        }
        throw $exception;
    }
}

function inventoryHistorySynchronize(PDO $database, int $deviceId, string $previousNumber): void
{
    if (!$database->inTransaction()) {
        throw new LogicException('Die Nummernhistorie benötigt eine laufende Transaktion.');
    }
    inventoryNumberingLock($database);
    $query = $database->prepare(
        'SELECT i.id, d.inventory_number, h.inventory_number AS history_number
         FROM devices d
         INNER JOIN inventory_identities i ON i.device_id = d.id
         INNER JOIN inventory_number_history h ON h.active_identity_id = i.id
         WHERE d.id = ? FOR UPDATE'
    );
    $query->execute([$deviceId]);
    $identity = $query->fetch(PDO::FETCH_ASSOC);
    if ($identity === false || $identity['history_number'] !== $previousNumber) {
        throw new RuntimeException('Gerät und Nummernhistorie sind nicht konsistent.');
    }
    if ($identity['inventory_number'] === $previousNumber) {
        return;
    }
    $database->prepare('UPDATE inventory_number_history SET retired_at = UTC_TIMESTAMP(6) WHERE active_identity_id = ?')
        ->execute([$identity['id']]);
    $database->prepare('INSERT INTO inventory_number_history (inventory_number, identity_id) VALUES (?, ?)')
        ->execute([$identity['inventory_number'], $identity['id']]);
}

function inventoryHistoryRenumber(PDO $database, int $deviceId, string $number, int $actorId): void
{
    if ($deviceId <= 0 || $actorId <= 0
        || !preg_match('/\A([A-Z0-9]{3})((?:0[1-9]|[1-9][0-9]))([A-Z]{2})([0-9]{3,93})\z/', $number, $parts)) {
        throw new InvalidArgumentException('Ungültige Geräte-ID oder Inventarnummer.');
    }
    inventoryNumber(preg_match('/[0-9]/', $parts[1]) ? 'room' : 'area', $parts[1], $parts[2], $parts[3], $parts[4]);
    auditTransaction($database, function () use ($database, $deviceId, $number): void {
        inventoryNumberingLock($database);
        $query = $database->prepare(
            'SELECT i.id, d.inventory_number, h.inventory_number AS history_number
             FROM devices d
             INNER JOIN inventory_identities i ON i.device_id = d.id
             INNER JOIN inventory_number_history h ON h.active_identity_id = i.id
             WHERE d.id = ? FOR UPDATE'
        );
        $query->execute([$deviceId]);
        $identity = $query->fetch(PDO::FETCH_ASSOC);
        if ($identity === false || $identity['inventory_number'] !== $identity['history_number']) {
            throw new RuntimeException('Gerät und Nummernhistorie sind nicht konsistent.');
        }
        if ($identity['inventory_number'] === $number) {
            throw new InvalidArgumentException('Die Inventarnummer ist bereits aktuell.');
        }
        $database->prepare('UPDATE inventory_number_history SET retired_at = UTC_TIMESTAMP(6) WHERE active_identity_id = ?')
            ->execute([$identity['id']]);
        $database->prepare('INSERT INTO inventory_number_history (inventory_number, identity_id) VALUES (?, ?)')
            ->execute([$number, $identity['id']]);
        $database->prepare('UPDATE devices SET inventory_number = ? WHERE id = ?')->execute([$number, $deviceId]);
    }, fn () => auditAppendEvent($database, $actorId, 'device_updated', ['changed_fields' => ['inventory_number']], null, 'device', (string) $deviceId));
}

function inventoryHistoryFind(PDO $database, string $number, bool $forUpdate = false): ?array
{
    if ($number === '' || strlen($number) > 400 || preg_match('//u', $number) !== 1) {
        throw new InvalidArgumentException('Ungültige Inventarnummer.');
    }
    $query = $database->prepare(
        'SELECT h.inventory_number, h.retired_at, i.device_id, i.deleted_at
         FROM inventory_number_history h
         INNER JOIN inventory_identities i ON i.id = h.identity_id
         WHERE h.inventory_number = ?' . ($forUpdate ? ' FOR UPDATE' : '')
    );
    $query->execute([$number]);
    $row = $query->fetch(PDO::FETCH_ASSOC);
    return $row === false ? null : $row;
}

function inventoryPositionExpansionAvailable(PDO $database): bool
{
    $count = (int) $database->query(
        "SELECT COUNT(*) FROM information_schema.tables WHERE table_schema = DATABASE()
         AND table_name IN ('inventory_position_state', 'inventory_position_expansions', 'inventory_position_expansion_items')"
    )->fetchColumn();
    if ($count !== 0 && $count !== 3) {
        throw new RuntimeException('Das Schema für die Positionserweiterung ist unvollständig.');
    }
    return $count === 3;
}

function inventoryPositionLabels(PDO $database): array
{
    return $database->query(
        'SELECT p.expansion_id, p.identity_id, p.previous_number, p.new_number, p.relabeled_at,
                e.expanded_at, i.device_id, i.deleted_at, d.inventory_number AS current_number
         FROM inventory_position_expansion_items p
         INNER JOIN inventory_position_expansions e ON e.id = p.expansion_id
         INNER JOIN inventory_identities i ON i.id = p.identity_id
         LEFT JOIN devices d ON d.id = i.device_id
         ORDER BY e.expanded_at DESC, e.id DESC, p.identity_id'
    )->fetchAll(PDO::FETCH_ASSOC);
}

function inventoryPositionLabelComplete(PDO $database, int $expansionId, int $identityId): void
{
    if (!$database->inTransaction()) {
        throw new LogicException('Die Etiketten-Wiedervorlage benötigt eine laufende Transaktion.');
    }
    if ($expansionId <= 0 || $identityId <= 0) {
        throw new InvalidArgumentException('Ungültiger Eintrag der Etiketten-Wiedervorlage.');
    }
    if (!inventoryNumberingLock($database)) {
        throw new RuntimeException('Die Sperre für Inventarnummern ist nicht eingerichtet.');
    }
    $query = $database->prepare(
        'SELECT p.relabeled_at, i.device_id FROM inventory_position_expansion_items p
         INNER JOIN inventory_identities i ON i.id = p.identity_id
         WHERE p.expansion_id = ? AND p.identity_id = ? FOR UPDATE'
    );
    $query->execute([$expansionId, $identityId]);
    $item = $query->fetch(PDO::FETCH_ASSOC);
    if ($item === false) {
        throw new InvalidArgumentException('Der Eintrag der Etiketten-Wiedervorlage wurde nicht gefunden.');
    }
    if ($item['device_id'] === null) {
        throw new InvalidArgumentException('Ein gelöschtes Gerät kann nicht als etikettiert markiert werden.');
    }
    if ($item['relabeled_at'] !== null) {
        throw new InvalidArgumentException('Dieser Etiketteneintrag ist bereits erledigt.');
    }
    $update = $database->prepare(
        'UPDATE inventory_position_expansion_items SET relabeled_at = UTC_TIMESTAMP(6)
         WHERE expansion_id = ? AND identity_id = ? AND relabeled_at IS NULL'
    );
    $update->execute([$expansionId, $identityId]);
    if ($update->rowCount() !== 1) {
        throw new RuntimeException('Der Etiketteneintrag wurde zwischenzeitlich geändert.');
    }
}

function inventoryHistoryPreviewPositionExpansion(PDO $database, int $positionWidth, bool $forUpdate = false): array
{
    if (!$database->inTransaction()) {
        throw new LogicException('Die Erweiterungsvorschau benötigt eine laufende Transaktion.');
    }
    if ($positionWidth < 3 || $positionWidth > 92) {
        throw new InvalidArgumentException('Die bisherige Positionsbreite muss zwischen drei und 92 Stellen liegen.');
    }
    if ($forUpdate && !inventoryNumberingLock($database)) {
        throw new RuntimeException('Die Sperre für Inventarnummern ist nicht eingerichtet.');
    }
    if (!inventoryHistoryAvailable($database)) {
        throw new RuntimeException('Die Inventarnummernhistorie ist nicht eingerichtet.');
    }

    $rows = $database->query(
        'SELECT d.id, d.inventory_number, h.inventory_number AS history_number
         FROM devices d
         LEFT JOIN inventory_identities i ON i.device_id = d.id
         LEFT JOIN inventory_number_history h ON h.active_identity_id = i.id
         ORDER BY d.id' . ($forUpdate ? ' FOR UPDATE' : '')
    )->fetchAll(PDO::FETCH_ASSOC);
    $changes = [];
    foreach ($rows as $row) {
        $number = $row['inventory_number'];
        if ($row['history_number'] !== $number) {
            throw new RuntimeException('Gerät und Nummernhistorie sind nicht konsistent: Gerät ' . (int) $row['id'] . '.');
        }
        if (!preg_match('/\A([A-Z0-9]{3})((?:0[1-9]|[1-9][0-9]))([A-Z]{2})([0-9]{'
            . $positionWidth . '})\z/', $number, $parts)) {
            throw new RuntimeException('Inventarnummer entspricht nicht der bisherigen Positionsbreite: Gerät ' . (int) $row['id'] . '.');
        }
        $kind = preg_match('/[0-9]/', $parts[1]) ? 'room' : 'area';
        try {
            $expanded = inventoryNumber($kind, $parts[1], $parts[2], $parts[3], '0' . $parts[4]);
        } catch (InvalidArgumentException $exception) {
            throw new RuntimeException('Ungültige Inventarnummer: Gerät ' . (int) $row['id'] . '.', 0, $exception);
        }
        $changes[] = ['device_id' => (int) $row['id'], 'previous_number' => $number, 'new_number' => $expanded];
    }

    $newNumbers = array_column($changes, 'new_number');
    if (count(array_unique($newNumbers)) !== count($newNumbers)) {
        throw new RuntimeException('Die Erweiterung erzeugt doppelte Inventarnummern.');
    }
    foreach (array_chunk($newNumbers, 250) as $numbers) {
        $query = $database->prepare(
            'SELECT inventory_number FROM inventory_number_history WHERE inventory_number IN ('
            . implode(', ', array_fill(0, count($numbers), '?')) . ') LIMIT 1'
            . ($forUpdate ? ' FOR UPDATE' : '')
        );
        $query->execute($numbers);
        if ($query->fetchColumn() !== false) {
            throw new RuntimeException('Eine erweiterte Inventarnummer wurde bereits vergeben.');
        }
    }
    return $changes;
}

function inventoryHistoryExpandPositions(PDO $database, int $actorId): array
{
    if ($actorId <= 0) {
        throw new InvalidArgumentException('Ungültiges Benutzerkonto für die Erweiterung.');
    }
    $savepoint = $database->inTransaction() ? 'inventory_expansion_' . bin2hex(random_bytes(8)) : null;
    if ($savepoint !== null) {
        $database->exec('SAVEPOINT ' . $savepoint);
    }
    try {
        $result = auditTransaction($database, function () use ($database, $actorId): array {
            if (!inventoryNumberingLock($database)) {
                throw new RuntimeException('Die Sperre für Inventarnummern ist nicht eingerichtet.');
            }
            $width = $database->query('SELECT position_width FROM inventory_position_state WHERE id = 1 FOR UPDATE')->fetchColumn();
            if ($width === false) {
                throw new RuntimeException('Der Zustand der Positionsbreite fehlt.');
            }
            $width = (int) $width;
            $changes = inventoryHistoryPreviewPositionExpansion($database, $width, true);
            $database->prepare(
                'INSERT INTO inventory_position_expansions (previous_width, new_width, expanded_at, actor_id)
                 VALUES (?, ?, UTC_TIMESTAMP(6), ?)'
            )->execute([$width, $width + 1, $actorId]);
            $expansionId = (int) $database->lastInsertId();
            $identity = $database->prepare('SELECT id FROM inventory_identities WHERE device_id = ? FOR UPDATE');
            $retire = $database->prepare(
                'UPDATE inventory_number_history SET retired_at = UTC_TIMESTAMP(6)
                 WHERE active_identity_id = ? AND inventory_number = ?'
            );
            $register = $database->prepare('INSERT INTO inventory_number_history (inventory_number, identity_id) VALUES (?, ?)');
            $device = $database->prepare('UPDATE devices SET inventory_number = ? WHERE id = ? AND inventory_number = ?');
            $item = $database->prepare(
                'INSERT INTO inventory_position_expansion_items (expansion_id, identity_id, previous_number, new_number)
                 VALUES (?, ?, ?, ?)'
            );
            foreach ($changes as $change) {
                $identity->execute([$change['device_id']]);
                $identityId = $identity->fetchColumn();
                if ($identityId === false) {
                    throw new RuntimeException('Eine Inventaridentität fehlt während der Erweiterung.');
                }
                $retire->execute([$identityId, $change['previous_number']]);
                if ($retire->rowCount() !== 1) {
                    throw new RuntimeException('Eine bisherige Inventarnummer ist nicht mehr aktuell.');
                }
                $register->execute([$change['new_number'], $identityId]);
                $device->execute([$change['new_number'], $change['device_id'], $change['previous_number']]);
                if ($device->rowCount() !== 1) {
                    throw new RuntimeException('Ein Gerät wurde während der Erweiterung verändert.');
                }
                $item->execute([$expansionId, $identityId, $change['previous_number'], $change['new_number']]);
            }
            $update = $database->prepare('UPDATE inventory_position_state SET position_width = ? WHERE id = 1 AND position_width = ?');
            $update->execute([$width + 1, $width]);
            if ($update->rowCount() !== 1) {
                throw new RuntimeException('Die Positionsbreite wurde während der Erweiterung verändert.');
            }
            return ['id' => $expansionId, 'previous_width' => $width, 'new_width' => $width + 1, 'device_count' => count($changes)];
        }, fn (array $result) => auditAppendEvent(
            $database, $actorId, 'inventory_position_expanded',
            ['previous_width' => $result['previous_width'], 'new_width' => $result['new_width'], 'device_count' => $result['device_count']],
            null, 'inventory_expansion', (string) $result['id']
        ));
        if ($savepoint !== null) {
            $database->exec('RELEASE SAVEPOINT ' . $savepoint);
        }
        return $result;
    } catch (Throwable $exception) {
        if ($savepoint !== null && $database->inTransaction()) {
            try {
                $database->exec('ROLLBACK TO SAVEPOINT ' . $savepoint);
                $database->exec('RELEASE SAVEPOINT ' . $savepoint);
            } catch (Throwable $rollbackException) {
                throw new RuntimeException('Die Erweiterung konnte nicht zum Sicherungspunkt zurückgesetzt werden: '
                    . $rollbackException->getMessage(), 0, $exception);
            }
        }
        throw $exception;
    }
}
