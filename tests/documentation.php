<?php

declare(strict_types=1);

require_once dirname(__DIR__) . '/src/documentation.php';
require_once dirname(__DIR__) . '/src/audit.php';

function expectDocumentation(bool $condition, string $message): void
{
    if (!$condition) {
        throw new RuntimeException($message);
    }
}

function expectDocumentationException(callable $action): void
{
    try {
        $action();
    } catch (InvalidArgumentException) {
        return;
    }
    throw new RuntimeException('Ungültige Dokumentangaben wurden akzeptiert.');
}

$validInput = [
    'document_type' => 'work_instruction',
    'title' => 'Gerät vorbereiten',
    'is_restricted' => '1',
    'responsible_id' => '17',
    'next_review_on' => '2027-01-15',
    'markdown_content' => "# Vorbereitung\n\n- Schritt eins",
];
$values = documentationValues($validInput);
expectDocumentation($values['document_type'] === 'work_instruction'
    && $values['title'] === 'Gerät vorbereiten' && $values['is_restricted']
    && $values['responsible_id'] === 17 && $values['next_review_on'] === '2027-01-15'
    && $values['markdown_content'] === "# Vorbereitung\n\n- Schritt eins",
    'Dokumentangaben wurden nicht korrekt normalisiert.');

$unrestricted = $validInput;
unset($unrestricted['is_restricted']);
expectDocumentation(!documentationValues($unrestricted)['is_restricted'],
    'Dokumente sind nicht standardmäßig uneingeschränkt.');
expectDocumentation(in_array('documentation_read', AUDIT_EVENT_TYPES, true)
    && in_array('documentation_version_read', AUDIT_EVENT_TYPES, true)
    && in_array('documentation_archived', AUDIT_EVENT_TYPES, true)
    && in_array('documentation_unarchived', AUDIT_EVENT_TYPES, true),
    'Dokumentzugriffe oder Archivierungsereignisse fehlen im Audit-Eventkatalog.');

$filters = documentationFilterValues([
    'dokumentation_suche' => 'Router 100%',
    'dokumentation_typ' => 'infrastructure_overview',
    'dokumentation_pruefung' => 'soon',
    'dokumentation_status' => 'archived',
]);
expectDocumentation($filters === [
    'search' => 'Router 100%',
    'document_type' => 'infrastructure_overview',
    'review' => 'soon',
    'status' => 'archived',
], 'Dokumentfilter wurden nicht wie erwartet normalisiert.');
expectDocumentation(documentationFilterValues([])['status'] === 'active',
    'Die Dokumentübersicht zeigt standardmäßig keine aktive Liste an.');
foreach ([
    ['dokumentation_typ' => 'unknown'],
    ['dokumentation_pruefung' => 'later'],
    ['dokumentation_status' => 'deleted'],
    ['dokumentation_suche' => str_repeat('x', 151)],
] as $invalidFilter) {
    expectDocumentationException(fn () => documentationFilterValues($invalidFilter));
}

$futureReview = (new DateTimeImmutable('today'))->modify('+12 months')->format('Y-m-d');
expectDocumentation(documentationNextReviewDate(['next_review_on' => $futureReview]) === $futureReview,
    'Ein zukünftiger Prüftermin wurde nicht akzeptiert.');

foreach ([
    ['document_type' => 'unknown'],
    ['is_restricted' => 'true'],
    ['next_review_on' => '2026-02-30'],
    ['title' => ''],
] as $invalidField) {
    expectDocumentationException(fn () => documentationValues(array_replace($validInput, $invalidField)));
}
expectDocumentationException(fn () => documentationNextReviewDate([
    'next_review_on' => (new DateTimeImmutable('today'))->format('Y-m-d'),
]));

echo "Dokumentations-Validierungstests erfolgreich.\n";
