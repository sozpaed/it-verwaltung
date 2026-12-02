<?php

declare(strict_types=1);

function inventoryRoomsAvailable(PDO $db): bool
{
    $count = (int) $db->query(
        "SELECT COUNT(*) FROM information_schema.tables WHERE table_schema = DATABASE()
         AND table_name IN ('inventory_rooms', 'inventory_room_aliases')"
    )->fetchColumn();
    if ($count === 1) {
        throw new RuntimeException('Das Schema für die Raumverwaltung ist unvollständig.');
    }
    return $count === 2;
}

function inventoryRooms(PDO $db, string $search): array
{
    $sql = 'SELECT r.* FROM inventory_rooms r';
    $parameters = [];
    if ($search !== '') {
        $pattern = '%' . str_replace(['!', '%', '_'], ['!!', '!%', '!_'], $search) . '%';
        $sql .= " WHERE r.code LIKE ? ESCAPE '!' OR r.name LIKE ? ESCAPE '!'
            OR EXISTS (SELECT 1 FROM inventory_room_aliases a
                WHERE a.room_id = r.id AND a.name LIKE ? ESCAPE '!')";
        $parameters = [$pattern, $pattern, $pattern];
    }
    $query = $db->prepare($sql . ' ORDER BY r.name, r.id');
    $query->execute($parameters);
    return $query->fetchAll();
}

function saveInventoryRoom(PDO $db, array $input, ?int $id): int
{
    if (!$db->inTransaction()) {
        throw new LogicException('Die Raumverwaltung benötigt eine laufende Transaktion.');
    }
    $name = field($input, 'name', 100);
    $code = strtoupper(field($input, 'code', 3));
    if (!preg_match('/\A(?=[A-Z0-9]{3}\z)(?=[A-Z0-9]*[0-9])[A-Z0-9]{3}\z/', $code)) {
        throw new InvalidArgumentException('Das Raumkürzel muss aus drei Buchstaben oder Ziffern mit mindestens einer Ziffer bestehen.');
    }
    if ($id === null) {
        $db->prepare('INSERT INTO inventory_rooms (code, name) VALUES (?, ?)')->execute([$code, $name]);
        return (int) $db->lastInsertId();
    }
    $query = $db->prepare('SELECT code, name FROM inventory_rooms WHERE id = ? FOR UPDATE');
    $query->execute([$id]);
    $room = $query->fetch();
    if ($room === false) {
        throw new InvalidArgumentException('Der Raum existiert nicht.');
    }
    if ($code !== $room['code']) {
        throw new InvalidArgumentException('Ein Raumkürzel kann nicht geändert werden.');
    }
    if ($room['name'] !== $name) {
        $alias = $db->prepare('SELECT 1 FROM inventory_room_aliases WHERE room_id = ? AND name = ?');
        $alias->execute([$id, $room['name']]);
        if ($alias->fetchColumn() === false) {
            $db->prepare('INSERT INTO inventory_room_aliases (room_id, name) VALUES (?, ?)')
                ->execute([$id, $room['name']]);
        }
        $db->prepare('UPDATE inventory_rooms SET name = ? WHERE id = ?')->execute([$name, $id]);
    }
    return $id;
}

function setInventoryRoomActive(PDO $db, int $id, bool $active): void
{
    if (!$db->inTransaction()) {
        throw new LogicException('Die Raumverwaltung benötigt eine laufende Transaktion.');
    }
    $query = $db->prepare('SELECT id FROM inventory_rooms WHERE id = ? FOR UPDATE');
    $query->execute([$id]);
    if ($query->fetchColumn() === false) {
        throw new InvalidArgumentException('Der Raum existiert nicht.');
    }
    $db->prepare('UPDATE inventory_rooms SET active = ? WHERE id = ?')->execute([$active ? 1 : 0, $id]);
}
