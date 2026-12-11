<?php
declare(strict_types=1);
$tripGeneralDrafts = $data['tripGeneralDrafts'] ?? [];
$dayDraftTemplate = $isAvtovyvoz && $tripDraft && !empty($data['tripDateToday']);
// Open tabs can request view fragments with the previous grid script.
$compactTripDrafts = $tripDraft && ($dayDraftTemplate ? $tripGeneralDrafts!==[]
    : (empty($tripViewFragment) && count($tripGeneralDrafts)>1
        && $initialTripWindow !== null && $initialTripWindow['end'] < $initialTripWindow['length']));
?>
<?php if ($tripDraft): ?>
<tbody data-trip-drafts<?= $isAvtovyvoz && isset($tripDraft['compactInputs']['F']) && !isset($tripDraft['readOnly']['F']) ? ' data-trip-day-drafts' : '' ?> aria-label="<?= $isAvtovyvoz ? 'Новые рейсы' : 'Новые заявки' ?>"
       <?php if ($compactTripDrafts): ?>data-initial-draft-keys="<?= $escape(wjson($tripGeneralDrafts)) ?>"<?php endif; ?>>
<?php else: ?>
<tbody id="vitrine-draft-rows" aria-label="Новые записи справочника"
       data-draft-version="<?= $escape($catalogGrid['draftVersion'] ?? '') ?>"
       data-draft-fields="<?= $escape(wjson($catalogGrid['draftFields'])) ?>">
<?php endif; ?>
<?php if ($dayDraftTemplate): ?><template data-trip-day-draft-template><?php endif; ?>
<?php
(static function (array $columns, ?array $tripDraft, array $tripGeneralDrafts, array $fields, int $draftRowCount, Closure $escape, callable $columnClass, array $initialColumnHidden, bool $tripDraftActions, bool $isAvtovyvoz): void {
    $template = $tripDraft ?? ['rowLabel'=>'','draftSlot'=>true,
        'readOnly'=>array_fill_keys(array_column(array_filter($columns,static fn(array $column): bool=>($column['export']??true)===false),'letter'),
            'Сначала сохраните машину и укажите водителя.'),
        'singleLine'=>array_map(static fn(array $field): bool=>$field['singleLine'] ?? true,$fields),
        'choices'=>array_map(static fn(array $field): array=>$field['choices'] ?? [],$fields),
        'draftTypes'=>array_map(static fn(array $field): string=>$field['type'],$fields)];
    $keys=$tripDraft ? $tripGeneralDrafts : range(-1,-$draftRowCount);
    $rows = array_map(static fn(int $key): array=>array_replace($template,[
        'rowIndex'=>$key,'rowLabel'=>$tripDraft ? 'П'.abs($key) : '','draftSlot'=>true,'tripDraft'=>$tripDraft!==null,
        'rowActions'=>$tripDraftActions,'selectableDraft'=>$isAvtovyvoz && $tripDraft!==null,'rowToken'=>$tripDraft['baseHash']??null,'tripDate'=>$tripDraft ? 'general' : null,
    ]),$keys);
    require __DIR__.'/vitrine-rows.php';
})($columns,$tripDraft,$dayDraftTemplate ? [-1] : ($compactTripDrafts ? array_slice($tripGeneralDrafts,0,1) : $tripGeneralDrafts),
    $catalogGrid['draftFields']??[],$catalogGrid['draftRowCount']??3,$escape,$columnClass,$initialColumnHidden,
    $tripDraft!==null && ($isAvtovyvoz && (!empty($tripRowMenu['grey']) || !empty($tripRowMenu['delete']))),$isAvtovyvoz);
?>
<?php if ($dayDraftTemplate): ?></template><?php endif; ?>
</tbody>
