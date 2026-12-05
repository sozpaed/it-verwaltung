<?php

declare(strict_types=1);

require_once dirname(__DIR__) . '/src/documentation.php';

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
if (!documentationModuleAvailable($database)) {
    echo "Dokumentations-Datenbanktests übersprungen: Dokumentationsmigration fehlt.\n";
    exit;
}

function expectDocumentationDatabase(bool $condition, string $message): void
{
    if (!$condition) {
        throw new RuntimeException($message);
    }
}

function expectDocumentationDatabaseException(string $class, callable $action): void
{
    try {
        $action();
    } catch (Throwable $exception) {
        if (!$exception instanceof $class) {
            throw $exception;
        }
        return;
    }
    throw new RuntimeException('Die erwartete Dokumentations-Ausnahme ist ausgeblieben.');
}

$suffix = bin2hex(random_bytes(8));
$database->beginTransaction();
try {
    $manager = createUser($database, 'doc-manager-' . $suffix, bin2hex(random_bytes(16)),
        false, false, false, 'it_team', false, false, false, false, false, true, true);
    $admin = createUser($database, 'doc-admin-' . $suffix, bin2hex(random_bytes(16)),
        true, false, false, 'it_team', false, false, false, false, false, true, true);
    $editor = createUser($database, 'doc-editor-' . $suffix, bin2hex(random_bytes(16)),
        false, false, false, 'it_team', false, false, false, false, false, true, false);
    $outsider = createUser($database, 'doc-outsider-' . $suffix, bin2hex(random_bytes(16)),
        false, false, false, 'it_team');
    $reviewer = createUser($database, 'doc-reviewer-' . $suffix, bin2hex(random_bytes(16)),
        false, false, false, 'it_team');
    $membership = $database->prepare(
        'INSERT INTO documentation_group_members (group_key, user_id) VALUES (\'it\', ?)'
    );
    $membership->execute([$manager]);
    $membership->execute([$admin]);
    $membership->execute([$editor]);
    $membership->execute([$reviewer]);

    $publicInput = [
        'document_type' => 'work_instruction',
        'title' => 'Testanweisung ' . $suffix,
        'is_restricted' => '0',
        'responsible_id' => (string) $manager,
        'next_review_on' => '2027-01-15',
        'markdown_content' => "# Erste Fassung\n\nNur intern.",
    ];
    $public = documentationCreate($database, $manager, true, $publicInput);
    $restrictedInput = $publicInput;
    $restrictedInput['title'] = 'Eingeschränkt ' . $suffix;
    $restrictedInput['is_restricted'] = '1';
    $restrictedInput['markdown_content'] = 'Vertraulicher Testinhalt.';
    $restricted = documentationCreate($database, $manager, true, $restrictedInput);
    $publicSearch = documentationRows($database, $manager, true, documentationFilterValues([
        'dokumentation_suche' => 'Nur intern',
    ]));
    expectDocumentationDatabase(count($publicSearch) === 1 && (int) $publicSearch[0]['id'] === $public['id'],
        'Die Volltextsuche findet den Markdown-Inhalt nicht gezielt.');
    $restrictedSearch = documentationRows($database, $editor, false, documentationFilterValues([
        'dokumentation_suche' => 'Eingeschränkt',
    ]));
    expectDocumentationDatabase($restrictedSearch === [],
        'Die Volltextsuche zeigt eingeschränkte Dokumente ohne Leserecht an.');
    $literalWildcardSearch = documentationRows($database, $manager, true, documentationFilterValues([
        'dokumentation_suche' => '%',
    ]));
    expectDocumentationDatabase($literalWildcardSearch === [],
        'Suchplatzhalter werden nicht als normale Suchzeichen behandelt.');
    $restrictedInput['responsible_id'] = (string) $reviewer;
    expectDocumentationDatabaseException(InvalidArgumentException::class,
        fn () => documentationCreate($database, $manager, true, $restrictedInput));
    expectDocumentationDatabaseException(InvalidArgumentException::class,
        fn () => setDocumentationPermissions($database, $admin, $manager, false, false));
    expectDocumentationDatabaseException(InvalidArgumentException::class,
        fn () => setDocumentationGroupMembership($database, $admin, $manager, 'it', false));
    expectDocumentationDatabaseException(InvalidArgumentException::class,
        fn () => deactivateUserAccount($database, $admin, $manager));

    $editorRows = documentationRows($database, $editor, false);
    expectDocumentationDatabase(count($editorRows) === 1 && (int) $editorRows[0]['id'] === $public['id'],
        'Ein IT-Mitglied ohne Leserecht sieht eingeschränkte Dokumente.');
    expectDocumentationDatabase(count(documentationRows($database, $manager, true)) === 2,
        'Ein berechtigter Nutzer sieht nicht alle Dokumente.');
    expectDocumentationDatabaseException(InvalidArgumentException::class,
        fn () => documentationGet($database, $restricted['id'], $editor, true));
    expectDocumentationDatabaseException(RuntimeException::class,
        fn () => documentationRows($database, $outsider, true));
    expectDocumentationDatabaseException(RuntimeException::class,
        fn () => documentationCreate($database, $outsider, true, $publicInput));

    $reviewInput = $publicInput;
    $reviewInput['title'] = 'Prüfung ' . $suffix;
    $reviewInput['responsible_id'] = (string) $reviewer;
    $reviewInput['next_review_on'] = (new DateTimeImmutable('today'))->modify('+14 days')->format('Y-m-d');
    $reviewDocument = documentationCreate($database, $manager, true, $reviewInput);
    $laterInput = $reviewInput;
    $laterInput['title'] .= ' später';
    $laterInput['document_type'] = 'service_overview';
    $laterInput['next_review_on'] = (new DateTimeImmutable('today'))->modify('+15 days')->format('Y-m-d');
    $laterDocument = documentationCreate($database, $manager, true, $laterInput);
    $dueInput = $reviewInput;
    $dueInput['title'] .= ' überfällig';
    $dueInput['next_review_on'] = (new DateTimeImmutable('today'))->modify('-1 day')->format('Y-m-d');
    $dueDocument = documentationCreate($database, $manager, true, $dueInput);
    $soonRows = documentationRows($database, $reviewer, false, documentationFilterValues([
        'dokumentation_pruefung' => 'soon',
    ]));
    $dueRows = documentationRows($database, $reviewer, false, documentationFilterValues([
        'dokumentation_pruefung' => 'due',
    ]));
    $typeRows = documentationRows($database, $reviewer, false, documentationFilterValues([
        'dokumentation_typ' => 'service_overview',
    ]));
    expectDocumentationDatabase(count($soonRows) === 1 && (int) $soonRows[0]['id'] === $reviewDocument['id']
        && count($dueRows) === 1 && (int) $dueRows[0]['id'] === $dueDocument['id']
        && count($typeRows) === 1 && (int) $typeRows[0]['id'] === $laterDocument['id'],
        'Dokumenttyp- oder Prüffälligkeitsfilter liefern falsche Ergebnisse.');
    $reviewReminders = documentationReviewReminders($database, $reviewer, false);
    $reminderById = array_column($reviewReminders, null, 'id');
    expectDocumentationDatabase(isset($reminderById[$reviewDocument['id']])
        && (int) $reminderById[$reviewDocument['id']]['days_until'] === 14
        && !isset($reminderById[$laterDocument['id']]),
        'Dashboardhinweise werden nicht exakt ab 14 Tagen vor dem Prüftermin angezeigt.');
    expectDocumentationDatabaseException(InvalidArgumentException::class,
        fn () => documentationConfirmReview($database, $reviewDocument['id'], $editor, false, [
            'next_review_on' => (new DateTimeImmutable('today'))->modify('+12 months')->format('Y-m-d'),
        ]));
    $newReviewDate = (new DateTimeImmutable('today'))->modify('+12 months')->format('Y-m-d');
    $reviewed = documentationConfirmReview($database, $reviewDocument['id'], $reviewer, false, [
        'next_review_on' => $newReviewDate,
    ]);
    $reviewedDocument = documentationGet($database, $reviewDocument['id'], $reviewer, false);
    expectDocumentationDatabase($reviewed['version_number'] === 2
        && $reviewedDocument['next_review_on'] === $newReviewDate
        && $reviewedDocument['markdown_content'] === $reviewInput['markdown_content']
        && $reviewedDocument['author_name'] === 'doc-reviewer-' . $suffix,
        'Die Prüfung wurde nicht als neue Fassung mit unverändertem Inhalt gespeichert.');
    $remindersAfterReview = array_map('intval', array_column(
        documentationReviewReminders($database, $reviewer, false), 'id'
    ));
    expectDocumentationDatabase(!in_array($reviewDocument['id'], $remindersAfterReview, true),
        'Ein bestätigtes Dokument wird weiterhin als fällig angezeigt.');

    $updatedInput = $publicInput;
    $updatedInput['title'] .= ' aktualisiert';
    $updatedInput['markdown_content'] = "# Zweite Fassung\n\nÄnderung.";
    $updated = documentationUpdate($database, $public['id'], $editor, false, $updatedInput);
    expectDocumentationDatabase($updated['version_number'] === 2,
        'Eine Bearbeitung hat keine neue Version erzeugt.');
    $versionRows = documentationVersions($database, $public['id'], $editor, false);
    expectDocumentationDatabase(count($versionRows) === 2
        && (int) $versionRows[0]['version_number'] === 2
        && (int) $versionRows[1]['version_number'] === 1,
        'Die Versionshistorie ist unvollständig oder falsch sortiert.');
    $priorVersion = documentationGetVersion($database, $public['id'], 1, $editor, false);
    expectDocumentationDatabase($priorVersion['markdown_content'] === $publicInput['markdown_content'],
        'Eine frühere Dokumentfassung kann nicht gelesen werden.');

    $restored = documentationRestoreVersion($database, $public['id'], 1, $editor, false);
    $current = documentationGet($database, $public['id'], $editor, false);
    expectDocumentationDatabase($restored['version_number'] === 3
        && (int) $current['current_version'] === 3
        && $current['markdown_content'] === $publicInput['markdown_content'],
        'Die Wiederherstellung hat die gewählte Fassung nicht als neue Version angelegt.');
    expectDocumentationDatabase(count(documentationVersions($database, $public['id'], $editor, false)) === 3,
        'Die Wiederherstellung hat frühere Versionen nicht erhalten.');

    $versionsBeforeArchive = documentationVersions($database, $public['id'], $manager, false);
    $archived = documentationSetArchived($database, $public['id'], $manager, false, true);
    $archivedDocument = documentationGet($database, $public['id'], $manager, false);
    $archivedRows = documentationRows($database, $manager, false, documentationFilterValues([
        'dokumentation_status' => 'archived',
    ]));
    $allRows = documentationRows($database, $manager, false, documentationFilterValues([
        'dokumentation_status' => 'all',
    ]));
    $activeRows = documentationRows($database, $manager, false);
    expectDocumentationDatabase($archived['archived']
        && $archivedDocument['archived_at'] !== null
        && count($versionsBeforeArchive) === count(documentationVersions($database, $public['id'], $manager, false))
        && count(array_filter($archivedRows, static fn (array $row): bool =>
            (int) $row['id'] === $public['id'])) === 1
        && count(array_filter($allRows, static fn (array $row): bool =>
            (int) $row['id'] === $public['id'])) === 1
        && count(array_filter($activeRows, static fn (array $row): bool =>
            (int) $row['id'] === $public['id'])) === 0,
        'Die Archivierung hat Fassungen entfernt oder Dokumentfilter nicht aktualisiert.');
    expectDocumentationDatabase(documentationGetVersion(
        $database, $public['id'], 1, $manager, false
    )['markdown_content'] === $publicInput['markdown_content'],
        'Eine archivierte Fassung kann nicht mehr gelesen werden.');
    expectDocumentationDatabaseException(InvalidArgumentException::class,
        fn () => documentationUpdate($database, $public['id'], $manager, false, $updatedInput));
    expectDocumentationDatabaseException(InvalidArgumentException::class,
        fn () => documentationRestoreVersion($database, $public['id'], 1, $manager, false));
    expectDocumentationDatabaseException(RuntimeException::class,
        fn () => documentationSetArchived($database, $public['id'], $reviewer, false, true));

    $unarchived = documentationSetArchived($database, $public['id'], $manager, false, false);
    $restoredDocument = documentationGet($database, $public['id'], $manager, false);
    expectDocumentationDatabase(!$unarchived['archived'] && $restoredDocument['archived_at'] === null
        && count(documentationRows($database, $manager, false)) === count($activeRows) + 1,
        'Ein archiviertes Dokument wurde nicht inklusive Historie wiederhergestellt.');

    documentationSetArchived($database, $restricted['id'], $manager, true, true);
    expectDocumentationDatabase(documentationRows($database, $editor, false, documentationFilterValues([
        'dokumentation_status' => 'archived',
    ])) === [],
        'Die Archivübersicht umgeht das Leserecht für eingeschränkte Dokumente.');
    expectDocumentationDatabaseException(InvalidArgumentException::class,
        fn () => documentationGet($database, $restricted['id'], $editor, true));
    documentationSetArchived($database, $restricted['id'], $manager, true, false);

    $archivedReviewInput = $reviewInput;
    $archivedReviewInput['title'] .= ' archiviert';
    $archivedReviewInput['next_review_on'] = (new DateTimeImmutable('today'))->modify('+7 days')->format('Y-m-d');
    $archivedReviewDocument = documentationCreate($database, $manager, true, $archivedReviewInput);
    documentationSetArchived($database, $archivedReviewDocument['id'], $manager, false, true);
    $archivedReminderIds = array_map('intval', array_column(
        documentationReviewReminders($database, $reviewer, false), 'id'
    ));
    expectDocumentationDatabase(!in_array($archivedReviewDocument['id'], $archivedReminderIds, true),
        'Archivierte Dokumente erscheinen weiterhin in den Prüfhinweisen.');
    documentationSetArchived($database, $archivedReviewDocument['id'], $manager, false, false);
    $activeReminderIds = array_map('intval', array_column(
        documentationReviewReminders($database, $reviewer, false), 'id'
    ));
    expectDocumentationDatabase(in_array($archivedReviewDocument['id'], $activeReminderIds, true),
        'Wiederhergestellte Dokumente erscheinen nicht wieder in den Prüfhinweisen.');

    if (documentationDeviceLinksAvailable($database)) {
        $deviceManager = createUser($database, 'doc-device-manager-' . $suffix, bin2hex(random_bytes(16)),
            false, false, false, 'it_team', true, false, false, false, false, true, true);
        $deviceReader = createUser($database, 'doc-device-reader-' . $suffix, bin2hex(random_bytes(16)),
            false, false, false, 'it_team', true);
        $membership->execute([$deviceManager]);
        $membership->execute([$deviceReader]);
        $device = $database->prepare(
            "INSERT INTO devices (inventory_number, designation, category, model, location, device_condition, notes)
             VALUES (?, ?, '', '', '', '', '')"
        );
        $device->execute(['test-doc-' . $suffix, 'Testgerät']);
        $deviceId = (int) $database->lastInsertId();
        documentationChangeDeviceLink($database, $public['id'], $deviceId, $deviceManager, true, true);
        $links = documentationDeviceLinks($database, $public['id'], $deviceReader, false);
        expectDocumentationDatabase(count($links) === 1 && (int) $links[0]['id'] === $deviceId,
            'Die Geräteverknüpfung wird berechtigten Lesenden nicht angezeigt.');
        expectDocumentationDatabaseException(RuntimeException::class,
            fn () => documentationDeviceLinks($database, $public['id'], $manager, true));
        expectDocumentationDatabaseException(RuntimeException::class,
            fn () => documentationChangeDeviceLink($database, $public['id'], $deviceId, $deviceReader, false, false));
        expectDocumentationDatabaseException(InvalidArgumentException::class,
            fn () => documentationChangeDeviceLink($database, $public['id'], $deviceId, $deviceManager, true, true));
        expectDocumentationDatabaseException(InvalidArgumentException::class,
            fn () => documentationChangeDeviceLink($database, $restricted['id'], $deviceId, $deviceManager, false, true));
        documentationChangeDeviceLink($database, $restricted['id'], $deviceId, $deviceManager, true, true);
        $visibleDocuments = array_map('intval', array_column(
            documentationForDevice($database, $deviceId, $deviceReader, true), 'id'
        ));
        expectDocumentationDatabase($visibleDocuments === [$public['id']],
            'Die Geräteansicht zeigt ohne separates Leserecht eingeschränkte Dokumente.');
        $visibleDocuments = array_map('intval', array_column(
            documentationForDevice($database, $deviceId, $deviceManager, false), 'id'
        ));
        expectDocumentationDatabase($visibleDocuments === [$public['id']],
            'Die Geräteansicht zeigt eingeschränkte Dokumente ohne abgeschlossene 2FA.');
        $visibleDocuments = array_map('intval', array_column(
            documentationForDevice($database, $deviceId, $deviceManager, true), 'id'
        ));
        expectDocumentationDatabase(count($visibleDocuments) === 2
            && in_array($public['id'], $visibleDocuments, true)
            && in_array($restricted['id'], $visibleDocuments, true),
            'Die Geräteansicht zeigt berechtigten Nutzern nicht alle verknüpften Dokumente.');
        expectDocumentationDatabaseException(RuntimeException::class,
            fn () => documentationForDevice($database, $deviceId, $manager, true));
        $database->prepare("DELETE FROM documentation_group_members WHERE group_key = 'it' AND user_id = ?")
            ->execute([$deviceReader]);
        expectDocumentationDatabaseException(RuntimeException::class,
            fn () => documentationForDevice($database, $deviceId, $deviceReader, true));
        $membership->execute([$deviceReader]);
        expectDocumentationDatabaseException(InvalidArgumentException::class,
            fn () => documentationDeviceLinks($database, $restricted['id'], $deviceReader, true));
        documentationSetArchived($database, $public['id'], $manager, false, true);
        $archivedDocuments = documentationForDevice($database, $deviceId, $deviceReader, false);
        expectDocumentationDatabase(count($archivedDocuments) === 1 && $archivedDocuments[0]['archived_at'] !== null,
            'Archivierte Dokumente bleiben in der Geräteansicht nicht erkennbar.');
        expectDocumentationDatabase(count(documentationDeviceLinks($database, $public['id'], $deviceReader, false)) === 1,
            'Archivierung hat die Geräteverknüpfung entfernt.');
        expectDocumentationDatabaseException(InvalidArgumentException::class,
            fn () => documentationChangeDeviceLink($database, $public['id'], $deviceId, $deviceManager, true, false));
        documentationSetArchived($database, $public['id'], $manager, false, false);
        documentationChangeDeviceLink($database, $public['id'], $deviceId, $deviceManager, true, false);
        expectDocumentationDatabase(documentationDeviceLinks($database, $public['id'], $deviceReader, false) === [],
            'Die Geräteverknüpfung wurde nicht entfernt.');
    } else {
        echo "Geräteverknüpfungs-Datenbanktests übersprungen: Migration fehlt.\n";
    }
    if (licenseCatalogAvailable($database) && documentationLicensePoolLinksAvailable($database)) {
        $poolManager = createUser($database, 'doc-pool-manager-' . $suffix, bin2hex(random_bytes(16)),
            false, false, false, 'it_team', true, false, false, false, false, true, true);
        $poolReader = createUser($database, 'doc-pool-reader-' . $suffix, bin2hex(random_bytes(16)),
            false, false, false, 'it_team', true);
        $membership->execute([$poolManager]);
        $membership->execute([$poolReader]);
        $database->prepare("INSERT INTO software_products (name, publisher, notes) VALUES (?, '', '')")
            ->execute(['Testprodukt ' . $suffix]);
        $productId = (int) $database->lastInsertId();
        $database->prepare(
            "INSERT INTO license_pools (product_id, license_model, purchased_quantity, notes, status)
             VALUES (?, 'user', 1, '', 'disabled')"
        )->execute([$productId]);
        $poolId = (int) $database->lastInsertId();
        documentationChangeLicensePoolLink($database, $public['id'], $poolId, $poolManager, true, true);
        expectDocumentationDatabase((int) documentationLicensePoolLinks(
            $database, $public['id'], $poolReader, false
        )[0]['id'] === $poolId, 'Lizenzverknüpfung fehlt auf der Dokumentseite.');
        expectDocumentationDatabaseException(RuntimeException::class,
            fn () => documentationLicensePoolLinks($database, $public['id'], $manager, true));
        expectDocumentationDatabaseException(RuntimeException::class,
            fn () => documentationChangeLicensePoolLink($database, $public['id'], $poolId, $poolReader, true, false));
        expectDocumentationDatabaseException(InvalidArgumentException::class,
            fn () => documentationChangeLicensePoolLink($database, $public['id'], $poolId, $poolManager, true, true));
        expectDocumentationDatabaseException(InvalidArgumentException::class,
            fn () => documentationChangeLicensePoolLink($database, $restricted['id'], $poolId, $poolManager, false, true));
        documentationChangeLicensePoolLink($database, $restricted['id'], $poolId, $poolManager, true, true);
        foreach ([[$poolReader, true], [$poolManager, false]] as [$readerId, $twoFactor]) {
            $visible = array_map('intval', array_column(
                documentationForLicensePools($database, [$poolId], $readerId, $twoFactor), 'id'
            ));
            expectDocumentationDatabase($visible === [$public['id']],
                'Lizenzansicht zeigt ein eingeschränktes Dokument ohne Recht oder 2FA.');
        }
        $visible = array_map('intval', array_column(
            documentationForLicensePools($database, [$poolId], $poolManager, true), 'id'
        ));
        expectDocumentationDatabase(count($visible) === 2 && in_array($public['id'], $visible, true)
            && in_array($restricted['id'], $visible, true), 'Lizenzansicht zeigt nicht beide Dokumente.');
        expectDocumentationDatabaseException(RuntimeException::class,
            fn () => documentationForLicensePools($database, [$poolId], $manager, true));
        $database->prepare("DELETE FROM documentation_group_members WHERE group_key = 'it' AND user_id = ?")
            ->execute([$poolReader]);
        expectDocumentationDatabaseException(RuntimeException::class,
            fn () => documentationForLicensePools($database, [$poolId], $poolReader, true));
        $membership->execute([$poolReader]);
        documentationSetArchived($database, $public['id'], $manager, true, true);
        $visible = documentationForLicensePools($database, [$poolId], $poolReader, false);
        expectDocumentationDatabase(count($visible) === 1 && $visible[0]['archived_at'] !== null,
            'Archiviertes Dokument bleibt nicht sichtbar.');
        expectDocumentationDatabaseException(InvalidArgumentException::class,
            fn () => documentationChangeLicensePoolLink($database, $public['id'], $poolId, $poolManager, true, false));
        documentationSetArchived($database, $public['id'], $manager, true, false);
        $database->prepare("UPDATE license_pools SET status = 'archived' WHERE id = ?")->execute([$poolId]);
        expectDocumentationDatabase(count(documentationLicensePoolLinks(
            $database, $public['id'], $poolReader, false
        )) === 1, 'Archivierung des Lizenzbestands hat die Verknüpfung entfernt.');
        expectDocumentationDatabaseException(InvalidArgumentException::class,
            fn () => documentationChangeLicensePoolLink($database, $public['id'], $poolId, $poolManager, true, false));
        $options = array_map('intval', array_column(documentationLicensePoolOptions($database, $poolReader), 'id'));
        expectDocumentationDatabase(!in_array($poolId, $options, true), 'Archivierter Bestand ist auswählbar.');
        $database->prepare("UPDATE license_pools SET status = 'active' WHERE id = ?")->execute([$poolId]);
        documentationChangeLicensePoolLink($database, $public['id'], $poolId, $poolManager, true, false);
        expectDocumentationDatabase(documentationLicensePoolLinks($database, $public['id'], $poolReader, false) === [],
            'Lizenzverknüpfung wurde nicht entfernt.');
        expectDocumentationDatabaseException(InvalidArgumentException::class,
            fn () => documentationChangeLicensePoolLink($database, $public['id'], $poolId, $poolManager, true, false));
    } else {
        echo "Lizenzverknüpfungs-Datenbanktests übersprungen: Migration fehlt.\n";
    }
    if (licenseCatalogAvailable($database) && documentationSoftwareProductLinksAvailable($database)) {
        $productManager = createUser($database, 'doc-product-manager-' . $suffix, bin2hex(random_bytes(16)),
            false, false, false, 'it_team', true, false, false, false, false, true, true);
        $productReader = createUser($database, 'doc-product-reader-' . $suffix, bin2hex(random_bytes(16)),
            false, false, false, 'it_team', true);
        $membership->execute([$productManager]);
        $membership->execute([$productReader]);
        $database->prepare("INSERT INTO software_products (name, publisher, notes, active) VALUES (?, '', '', 0)")
            ->execute(['Inaktives Testprodukt ' . $suffix]);
        $productId = (int) $database->lastInsertId();
        documentationChangeSoftwareProductLink($database, $public['id'], $productId, $productManager, true, true);
        $links = documentationSoftwareProductLinks($database, $public['id'], $productReader, false);
        expectDocumentationDatabase(count($links) === 1 && (int) $links[0]['id'] === $productId
            && !(bool) $links[0]['active'], 'Inaktives Produkt fehlt in der Dokumentansicht.');
        expectDocumentationDatabaseException(RuntimeException::class,
            fn () => documentationSoftwareProductLinks($database, $public['id'], $manager, true));
        expectDocumentationDatabaseException(RuntimeException::class,
            fn () => documentationChangeSoftwareProductLink($database, $public['id'], $productId, $productReader, true, false));
        expectDocumentationDatabaseException(InvalidArgumentException::class,
            fn () => documentationChangeSoftwareProductLink($database, $public['id'], $productId, $productManager, true, true));
        expectDocumentationDatabaseException(InvalidArgumentException::class,
            fn () => documentationChangeSoftwareProductLink($database, $restricted['id'], $productId, $productManager, false, true));
        documentationChangeSoftwareProductLink($database, $restricted['id'], $productId, $productManager, true, true);
        foreach ([[$productReader, true], [$productManager, false]] as [$readerId, $twoFactor]) {
            $visible = array_map('intval', array_column(
                documentationForSoftwareProducts($database, [$productId], $readerId, $twoFactor), 'id'
            ));
            expectDocumentationDatabase($visible === [$public['id']],
                'Produktansicht zeigt ein eingeschränktes Dokument ohne Recht oder 2FA.');
        }
        $visible = array_map('intval', array_column(
            documentationForSoftwareProducts($database, [$productId], $productManager, true), 'id'
        ));
        expectDocumentationDatabase(count($visible) === 2 && in_array($public['id'], $visible, true)
            && in_array($restricted['id'], $visible, true), 'Produktansicht zeigt nicht beide Dokumente.');
        expectDocumentationDatabaseException(RuntimeException::class,
            fn () => documentationForSoftwareProducts($database, [$productId], $manager, true));
        $database->prepare("DELETE FROM documentation_group_members WHERE group_key = 'it' AND user_id = ?")
            ->execute([$productReader]);
        expectDocumentationDatabaseException(RuntimeException::class,
            fn () => documentationForSoftwareProducts($database, [$productId], $productReader, true));
        $membership->execute([$productReader]);
        documentationSetArchived($database, $public['id'], $manager, true, true);
        $visible = documentationForSoftwareProducts($database, [$productId], $productReader, false);
        expectDocumentationDatabase(count($visible) === 1 && $visible[0]['archived_at'] !== null,
            'Archiviertes Dokument bleibt nicht in der Produktansicht sichtbar.');
        expectDocumentationDatabaseException(InvalidArgumentException::class,
            fn () => documentationChangeSoftwareProductLink($database, $public['id'], $productId, $productManager, true, false));
        documentationSetArchived($database, $public['id'], $manager, true, false);
        documentationChangeSoftwareProductLink($database, $public['id'], $productId, $productManager, true, false);
        expectDocumentationDatabase(documentationSoftwareProductLinks($database, $public['id'], $productReader, false) === [],
            'Softwareproduktverknüpfung wurde nicht entfernt.');
        expectDocumentationDatabaseException(InvalidArgumentException::class,
            fn () => documentationChangeSoftwareProductLink($database, $public['id'], $productId, $productManager, true, false));
        expectDocumentationDatabaseException(InvalidArgumentException::class,
            fn () => documentationChangeSoftwareProductLink($database, $public['id'], PHP_INT_MAX, $productManager, true, true));
    } else {
        echo "Softwareproduktverknüpfungs-Datenbanktests übersprungen: Migration fehlt.\n";
    }
    if (documentationTicketLinksAvailable($database)) {
        $ticketManager = createUser($database, 'doc-ticket-manager-' . $suffix, bin2hex(random_bytes(16)),
            false, false, false, 'it_team', false, false, false, false, true, true, true);
        $ticketReader = createUser($database, 'doc-ticket-reader-' . $suffix, bin2hex(random_bytes(16)),
            false, false, false, 'it_team', false, false, false, false, true);
        $membership->execute([$ticketManager]);
        $membership->execute([$ticketReader]);
        $database->prepare(
            "INSERT INTO devices (inventory_number, designation, category, model, location, device_condition, notes)
             VALUES (?, 'Ticketgerät', '', '', '', '', '')"
        )->execute(['test-doc-ticket-' . $suffix]);
        $ticketDeviceId = (int) $database->lastInsertId();
        $database->prepare(
            "INSERT INTO tickets (device_id, created_by, inventory_number_snapshot, subject, category, description)
             VALUES (?, ?, ?, 'Testticket', 'device', 'Testbeschreibung')"
        )->execute([$ticketDeviceId, $ticketManager, 'test-doc-ticket-' . $suffix]);
        $ticketId = (int) $database->lastInsertId();
        documentationChangeTicketLink($database, $public['id'], $ticketId, $ticketManager, true, true);
        expectDocumentationDatabase((int) documentationTicketLinks(
            $database, $public['id'], $ticketReader, false
        )[0]['id'] === $ticketId, 'Die Ticketverknüpfung fehlt in der Dokumentansicht.');
        expectDocumentationDatabaseException(RuntimeException::class,
            fn () => documentationTicketLinks($database, $public['id'], $manager, true));
        expectDocumentationDatabaseException(RuntimeException::class,
            fn () => documentationChangeTicketLink($database, $public['id'], $ticketId, $manager, true, false));
        expectDocumentationDatabaseException(RuntimeException::class,
            fn () => documentationChangeTicketLink($database, $public['id'], $ticketId, $ticketReader, true, false));
        expectDocumentationDatabaseException(InvalidArgumentException::class,
            fn () => documentationChangeTicketLink($database, $public['id'], $ticketId, $ticketManager, true, true));
        expectDocumentationDatabaseException(InvalidArgumentException::class,
            fn () => documentationChangeTicketLink($database, $restricted['id'], $ticketId, $ticketManager, false, true));
        documentationChangeTicketLink($database, $restricted['id'], $ticketId, $ticketManager, true, true);
        $visibleDocuments = array_map('intval', array_column(
            documentationForTicket($database, $ticketId, $ticketReader, true), 'id'
        ));
        expectDocumentationDatabase($visibleDocuments === [$public['id']],
            'Die Ticketansicht zeigt eingeschränkte Dokumente ohne Leserecht.');
        $visibleDocuments = array_map('intval', array_column(
            documentationForTicket($database, $ticketId, $ticketManager, false), 'id'
        ));
        expectDocumentationDatabase($visibleDocuments === [$public['id']],
            'Die Ticketansicht zeigt eingeschränkte Dokumente ohne abgeschlossene 2FA.');
        expectDocumentationDatabase(count(documentationForTicket($database, $ticketId, $ticketManager, true)) === 2,
            'Die Ticketansicht zeigt nicht alle zugänglichen Dokumente.');
        expectDocumentationDatabaseException(RuntimeException::class,
            fn () => documentationForTicket($database, $ticketId, $manager, true));
        $database->prepare("DELETE FROM documentation_group_members WHERE group_key = 'it' AND user_id = ?")
            ->execute([$ticketReader]);
        expectDocumentationDatabaseException(RuntimeException::class,
            fn () => documentationForTicket($database, $ticketId, $ticketReader, true));
        $membership->execute([$ticketReader]);
        documentationSetArchived($database, $public['id'], $manager, false, true);
        expectDocumentationDatabase(documentationForTicket($database, $ticketId, $ticketReader, false)[0]['archived_at'] !== null,
            'Die Ticketansicht kennzeichnet das archivierte Dokument nicht.');
        expectDocumentationDatabaseException(InvalidArgumentException::class,
            fn () => documentationChangeTicketLink($database, $public['id'], $ticketId, $ticketManager, true, false));
        documentationSetArchived($database, $public['id'], $manager, false, false);
        $database->prepare("UPDATE tickets SET status = 'archived' WHERE id = ?")->execute([$ticketId]);
        expectDocumentationDatabase(documentationTicketOptions($database, $ticketManager) === [],
            'Archivierte Tickets werden zur neuen Verknüpfung angeboten.');
        expectDocumentationDatabase(count(documentationTicketLinks($database, $public['id'], $ticketManager, true)) === 1,
            'Die Ticketarchivierung hat eine Verknüpfung entfernt.');
        expectDocumentationDatabaseException(InvalidArgumentException::class,
            fn () => documentationChangeTicketLink($database, $public['id'], $ticketId, $ticketManager, true, false));
        expectDocumentationDatabaseException(InvalidArgumentException::class,
            fn () => documentationChangeTicketLink($database, $public['id'], $ticketId, $ticketManager, true, true));
        $database->prepare("UPDATE tickets SET status = 'deactivated' WHERE id = ?")->execute([$ticketId]);
        expectDocumentationDatabaseException(InvalidArgumentException::class,
            fn () => documentationChangeTicketLink($database, $public['id'], $ticketId, $ticketManager, true, false));
        $database->prepare("UPDATE tickets SET status = 'new' WHERE id = ?")->execute([$ticketId]);
        documentationChangeTicketLink($database, $public['id'], $ticketId, $ticketManager, true, false);
        expectDocumentationDatabaseException(InvalidArgumentException::class,
            fn () => documentationChangeTicketLink($database, $public['id'], $ticketId, $ticketManager, true, false));
        $database->prepare('DELETE FROM tickets WHERE id = ?')->execute([$ticketId]);
        expectDocumentationDatabase(documentationForTicket($database, $ticketId, $ticketManager, true) === [],
            'Eine verwaiste Ticketverknüpfung ist nach der Testlöschung verblieben.');
    } else {
        echo "Ticketverknüpfungs-Datenbanktests übersprungen: Migration fehlt.\n";
    }
    if (documentationRelationsAvailable($database)) {
        $relatedInput = $publicInput;
        $relatedInput['title'] = 'Zugehöriges Dokument ' . $suffix;
        $related = documentationCreate($database, $manager, true, $relatedInput);
        documentationChangeRelation($database, $public['id'], $related['id'], $manager, true, true);
        expectDocumentationDatabase((int) documentationRelatedDocuments(
            $database, $related['id'], $editor, false
        )[0]['id'] === $public['id'], 'Die Dokumentverknüpfung ist nicht beidseitig sichtbar.');
        expectDocumentationDatabaseException(InvalidArgumentException::class,
            fn () => documentationChangeRelation($database, $related['id'], $public['id'], $manager, true, true));
        expectDocumentationDatabaseException(InvalidArgumentException::class,
            fn () => documentationChangeRelation($database, $public['id'], $public['id'], $manager, true, true));
        expectDocumentationDatabaseException(RuntimeException::class,
            fn () => documentationChangeRelation($database, $public['id'], $related['id'], $reviewer, true, false));
        expectDocumentationDatabaseException(InvalidArgumentException::class,
            fn () => documentationChangeRelation($database, $public['id'], $restricted['id'], $editor, true, true));
        expectDocumentationDatabaseException(InvalidArgumentException::class,
            fn () => documentationChangeRelation($database, $public['id'], $restricted['id'], $manager, false, true));
        documentationChangeRelation($database, $public['id'], $restricted['id'], $manager, true, true);
        $visible = array_map('intval', array_column(documentationRelatedDocuments(
            $database, $public['id'], $editor, true
        ), 'id'));
        expectDocumentationDatabase($visible === [$related['id']],
            'Die Dokumentverknüpfung zeigt eingeschränkte Ziele ohne Leserecht.');
        $visible = array_map('intval', array_column(documentationRelatedDocuments(
            $database, $public['id'], $manager, false
        ), 'id'));
        expectDocumentationDatabase($visible === [$related['id']],
            'Die Dokumentverknüpfung zeigt eingeschränkte Ziele ohne 2FA.');
        expectDocumentationDatabase(count(documentationRelatedDocuments(
            $database, $public['id'], $manager, true
        )) === 2, 'Zugängliche Dokumentverknüpfungen fehlen.');
        expectDocumentationDatabaseException(InvalidArgumentException::class,
            fn () => documentationRelatedDocuments($database, $public['id'], $outsider, true));
        documentationSetArchived($database, $related['id'], $manager, false, true);
        $visible = documentationRelatedDocuments($database, $public['id'], $editor, false);
        expectDocumentationDatabase(count($visible) === 1 && $visible[0]['archived_at'] !== null,
            'Archivierte Dokumentverknüpfungen bleiben nicht sichtbar.');
        expectDocumentationDatabaseException(InvalidArgumentException::class,
            fn () => documentationChangeRelation($database, $public['id'], $related['id'], $manager, true, false));
        documentationSetArchived($database, $related['id'], $manager, false, false);
        documentationSetArchived($database, $public['id'], $manager, false, true);
        expectDocumentationDatabaseException(InvalidArgumentException::class,
            fn () => documentationChangeRelation($database, $related['id'], $public['id'], $manager, true, false));
        documentationSetArchived($database, $public['id'], $manager, false, false);
        documentationChangeRelation($database, $related['id'], $public['id'], $manager, true, false);
        expectDocumentationDatabase(documentationRelatedDocuments($database, $related['id'], $manager, true) === [],
            'Die Dokumentverknüpfung wurde nicht beidseitig entfernt.');
        expectDocumentationDatabaseException(InvalidArgumentException::class,
            fn () => documentationChangeRelation($database, $related['id'], $public['id'], $manager, true, false));
    } else {
        echo "Dokumentverknüpfungs-Datenbanktests übersprungen: Migration fehlt.\n";
    }
} finally {
    if ($database->inTransaction()) {
        $database->rollBack();
    }
}

echo "Dokumentations-Datenbanktests erfolgreich.\n";
