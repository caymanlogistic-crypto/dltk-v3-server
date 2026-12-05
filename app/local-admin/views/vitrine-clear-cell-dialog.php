<?php
declare(strict_types=1);
?>
<dialog class="vitrine-catalog-dialog" data-clear-cell-dialog aria-labelledby="vitrine-clear-cell-title">
  <form>
    <header class="modal-head"><h2 class="modal-title" id="vitrine-clear-cell-title">Очистить ячейку?</h2></header>
    <div class="modal-body">
      <p data-clear-cell-message></p>
      <p data-clear-cell-consequence hidden></p>
      <p class="vitrine-editor-error" data-clear-cell-error role="alert" hidden></p>
    </div>
    <footer class="modal-foot">
      <button class="btn btn-primary" type="submit" autofocus>Очистить</button>
      <button class="btn btn-secondary" type="button" data-clear-cell-cancel>Отмена</button>
    </footer>
  </form>
</dialog>
