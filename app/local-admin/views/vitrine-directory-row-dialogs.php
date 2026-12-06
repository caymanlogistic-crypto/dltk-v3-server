<?php
declare(strict_types=1);
?>
<dialog class="vitrine-catalog-dialog" data-directory-delete-dialog<?= $selectableOrderRows && $canDeleteRows && workspace_role_matrix_can('trip.delete') ? ' data-trip-selection-delete' : '' ?>
        aria-labelledby="directory-delete-title">
  <form>
    <header class="modal-head"><h2 class="modal-title" id="directory-delete-title"></h2></header>
    <div class="modal-body">
      <p data-directory-delete-text></p>
      <label class="field vitrine-editor-field-group" data-directory-reason-field hidden>
        <span class="field-label">Комментарий к удалению (необязательно)</span>
        <textarea class="field-input" name="reason" rows="3" maxlength="1000" disabled></textarea>
      </label>
    </div>
    <footer class="modal-foot"><button class="btn btn-primary" type="submit"></button><button class="btn btn-secondary" type="button" data-close autofocus>Отмена</button></footer>
  </form>
</dialog>
