<?php
declare(strict_types=1);

require_once __DIR__.'/../app/local-admin/src/Workspace.php';
require_once __DIR__.'/../app/local-admin/src/Vitrine.php';

function render_draft_fixture(bool $calendar): string {
    $data = $calendar ? ['tripDateToday'=>'2026-12-09'] : ['tripGeneralDrafts'=>[-1,-2]];
    $isAvtovyvoz = true;
    $tripDraft = ['compactInputs'=>['F'=>'date'],'baseHash'=>'fixture'];
    $tripRowMenu = ['delete'=>true];
    $initialTripWindow = null;
    $initialColumnHidden = [];
    $columns = [['letter'=>'F','label'=>'Дата']];
    $escape = static fn(mixed $value): string => htmlspecialchars((string)$value,ENT_QUOTES|ENT_SUBSTITUTE,'UTF-8');
    $columnClass = 'vitrine_column_class';

    ob_start();
    try {
        require __DIR__.'/../app/local-admin/views/vitrine-drafts.php';
        return ob_get_contents();
    } finally {
        ob_end_clean();
    }
}

$calendar = render_draft_fixture(true);
if (!preg_match('/<template data-trip-day-draft-template>\s*<tr\b.*?data-row-number="-1".*?<\/tr>\s*<\/template>/s',$calendar)) {
    throw new RuntimeException('Calendar draft template is missing its editable row');
}
$flat = render_draft_fixture(false);
if (str_contains($flat,'<template') || substr_count($flat,'data-draft-slot')!==2
    || !str_contains($flat,'data-row-number="-2"')) {
    throw new RuntimeException('Flat drafts must render their editable rows');
}
echo "Vitrine draft rendering OK\n";
