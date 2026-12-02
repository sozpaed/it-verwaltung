<?php

declare(strict_types=1);

function inventoryNumberingLockAvailable(PDO $database): bool
{
    $query = $database->query(
        "SELECT engine FROM information_schema.tables
         WHERE table_schema = DATABASE() AND table_name = 'inventory_numbering_lock'"
    );
    $engine = $query->fetchColumn();
    if ($engine === false) {
        return false;
    }
    if ($engine !== 'InnoDB') {
        throw new RuntimeException('Die Nummernvergabe benötigt eine InnoDB-Sperrtabelle.');
    }
    return true;
}

function inventoryNumberingLock(PDO $database): bool
{
    if (!$database->inTransaction()) {
        throw new LogicException('Die Sperre für Inventarnummern benötigt eine laufende Transaktion.');
    }
    try {
        $row = $database->query('SELECT id FROM inventory_numbering_lock WHERE id = 1 FOR UPDATE')->fetchColumn();
    } catch (PDOException $exception) {
        if (($exception->errorInfo[1] ?? null) === 1146) {
            return false;
        }
        throw $exception;
    }
    if ($row === false) {
        throw new RuntimeException('Die Sperrzeile für Inventarnummern fehlt.');
    }
    if (!inventoryNumberingLockAvailable($database)) {
        throw new RuntimeException('Die Sperrtabelle für Inventarnummern fehlt.');
    }
    return true;
}

function inventoryNumberingTransaction(PDO $database, callable $operation): mixed
{
    $ownsTransaction = !$database->inTransaction();
    if ($ownsTransaction) {
        $database->beginTransaction();
    }
    try {
        inventoryNumberingLock($database);
        $result = $operation();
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
