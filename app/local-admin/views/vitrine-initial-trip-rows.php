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
            'rowIndex'=>$entry['draft'],'rowLabel'=>'','draftSlot'=>true,'tripDraft'=>true,
            'tripDraftDate'=>$entry['day'],'tripDraftAnchor'=>$entry['anchor'],'ariaRow'=>$entry['ariaRow'],
        ]);
    } elseif (isset($recordsByRow[$entry['row']])) {
        $day = $entry['day'] ?? null;
        $initialTripRows[] = array_replace($recordsByRow[$entry['row']],[
            'tripDate'=>workspace_trip_move_date_valid($day) ? $day : null,'ariaRow'=>$entry['ariaRow'],
        ]);
    }
}
?>
            <tr data-virtual-spacer data-initial-top-spacer aria-hidden="true" hidden><td colspan="<?= $visibleColspan ?>"></td></tr>
            <?php require __DIR__.'/vitrine-rows.php'; ?>
            <tr data-virtual-spacer data-initial-bottom-spacer aria-hidden="true" hidden><td colspan="<?= $visibleColspan ?>"></td></tr>
<?php unset($initialTripRows); ?>
