<?php
declare(strict_types=1);

$visibleColspan = count($columns)-count($initialColumnHidden)+1;
$recordsByRow = array_column($rows,null,'rowIndex');
$initialTripRows = [];
foreach ($initialTripWindow['entries'] as $entry) {
    if (isset($entry['divider'])) {
        $initialTripRows[] = $entry;
    } elseif (isset($entry['draft'])) {
        $initialTripRows[] = array_replace($tripDraft,[
            'rowIndex'=>$entry['draft'],'rowLabel'=>'П'.$entry['draftLabel'],'draftSlot'=>true,'tripDraft'=>true,
            'rowActions'=>!empty($tripRowMenu['grey']) || !empty($tripRowMenu['delete']),
            'rowToken'=>$tripDraft['baseHash'],'tripDate'=>$entry['day'],
            'tripDraftDate'=>$entry['day'],'tripDraftAnchor'=>$entry['anchor'],'ariaRow'=>$entry['ariaRow'],
        ]);
    } elseif (isset($recordsByRow[$entry['row']])) {
        $day = $entry['day'] ?? null;
        $initialTripRows[] = array_replace($recordsByRow[$entry['row']],[
            'tripDate'=>$day ?? 'flat','ariaRow'=>$entry['ariaRow'],
        ]);
    }
}
?>
            <tr data-virtual-spacer data-initial-top-spacer aria-hidden="true" hidden><td colspan="<?= $visibleColspan ?>"></td></tr>
            <?php require __DIR__.'/vitrine-rows.php'; ?>
            <tr data-virtual-spacer data-initial-bottom-spacer aria-hidden="true" hidden><td colspan="<?= $visibleColspan ?>"></td></tr>
<?php unset($initialTripRows); ?>
