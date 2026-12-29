<?php
declare(strict_types=1);
// This directory uses the existing carrier/EDO modal shell and its approved styles.
?>
<dialog class="modal registry-ui-modal is-driver-add" id="edo-party-card" data-driver-directory-card
        aria-labelledby="driver-directory-title"
        data-url="<?= $escape($viewUrl('/api/vitrine/driver?catalog=entries&id='.$catalogGrid['id'])) ?>">
  <form class="registry-ui-modal-form" autocomplete="off">
    <header class="modal-head">
      <h2 class="modal-title" id="driver-directory-title"></h2>
      <button class="btn btn-icon modal-close" type="button" aria-label="Закрыть" data-close>×</button>
    </header>
    <div class="modal-body">
      <div data-driver-fields data-transport-add-driver>
        <?php
        $driverFieldPrefix='directory-driver';
        $driverFormRequiredFields=WORKSPACE_DRIVER_DIRECTORY_REQUIRED_FIELDS;
        require __DIR__.'/vitrine-driver-fields.php';
        ?>
      </div>
      <p class="form-alert registry-ui-modal-text" role="status" data-discard-message hidden>Выйти из карточки без сохранения изменений?</p>
    </div>
    <footer class="modal-foot">
      <div class="modal-foot-actions" data-discard-actions hidden>
        <button class="btn btn-secondary" type="button" data-discard>Выйти без сохранения</button>
        <button class="btn btn-primary" type="button" data-continue>Продолжить редактирование</button>
      </div>
      <div class="modal-foot-actions" data-card-actions>
        <button class="btn btn-secondary" type="button" data-close>Отмена</button>
        <button class="btn btn-primary" type="submit">Сохранить</button>
      </div>
    </footer>
  </form>
</dialog>
