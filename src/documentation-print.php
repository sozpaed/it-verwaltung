<!doctype html>
<html lang="de">
<head>
<meta charset="utf-8">
<meta name="viewport" content="width=device-width, initial-scale=1">
<title><?= h($documentationSelectedVersion['title']) ?> – Druckansicht</title>
<link rel="stylesheet" href="/style.css">
</head>
<body class="documentation-print">
<main>
<nav class="print-actions">
<p>Zum Drucken oder Speichern als PDF den Druckdialog des Browsers öffnen
(zum Beispiel mit Strg+P) und das gewünschte Ziel auswählen.</p>
<a href="/?dokumentation=1&amp;dokument=<?= (int) $documentationDocument['id'] ?>&amp;version=<?= (int) $documentationSelectedVersion['version_number'] ?>">Zurück zum Dokument</a>
</nav>
<article>
<h1><?= h($documentationSelectedVersion['title']) ?></h1>
<p><?= h(DOCUMENT_TYPES[$documentationSelectedVersion['document_type']] ?? $documentationSelectedVersion['document_type']) ?>
 · <?= $documentationSelectedVersion['is_restricted'] ? 'Eingeschränkt' : 'IT-intern' ?>
 · Version <?= (int) $documentationSelectedVersion['version_number'] ?>
 · Erstellt: <?= h((string) $documentationSelectedVersion['created_at']) ?>
 · Autor: <?= h($documentationSelectedVersion['author_name'] ?? 'Deaktiviertes Konto') ?>
 · Nächste Prüfung: <?= h((string) $documentationSelectedVersion['next_review_on']) ?></p>
<?php if ($documentationDocument['archived_at'] !== null): ?><p>Archiviertes Dokument</p><?php endif ?>
<pre><?= h($documentationSelectedVersion['markdown_content']) ?></pre>
</article>
</main>
</body>
</html>
