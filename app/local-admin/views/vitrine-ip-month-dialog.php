<dialog class="vitrine-catalog-dialog vitrine-ticket-drawer analytics-page" data-ip-month-dialog aria-labelledby="ip-month-title">
  <header class="modal-head">
    <h2 class="modal-title" id="ip-month-title" tabindex="-1"><?= $escape($monthDialogTitle) ?></h2>
    <a class="btn btn-ghost ws-ticket-compact" data-ip-month-close href="<?= $escape($monthDialogClose) ?>">Закрыть</a>
  </header>
  <div class="modal-body">
    <?php $renderIpTable('Сводка за месяц',['Показатель','Значение'],$monthDialogRows,[1],
        alertAmounts:$monthDialogWarnings,layoutPart:'month-detail',minimumColumnWidths:[180,115]); ?>
    <?php foreach ($monthDialogNotes as $note): ?>
      <p class="analytics-note"><?= $escape($note) ?></p>
    <?php endforeach; ?>
  </div>
  <footer class="modal-foot">
    <a class="btn btn-ghost" href="<?= $escape($monthDialogDetails) ?>"><?= $escape($monthDialogDetailsLabel) ?></a>
  </footer>
</dialog>
