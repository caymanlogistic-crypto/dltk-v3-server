<?php
declare(strict_types=1);
$cardUrl=$clientCard ? '/api/vitrine/client' : '/api/vitrine/driver?catalog=entries&id='.$catalogGrid['id'];
$cardTitleId=$clientCard ? 'client-directory-title' : 'driver-directory-title';
?>
<dialog class="modal registry-ui-modal is-driver-add" id="edo-party-card"
        <?= $clientCard ? 'data-client-directory-card' : 'data-driver-directory-card' ?>
        aria-labelledby="<?= $cardTitleId ?>" data-url="<?= $escape($viewUrl($cardUrl)) ?>">
  <form class="registry-ui-modal-form" autocomplete="off">
    <header class="modal-head">
      <h2 class="modal-title" id="<?= $cardTitleId ?>"></h2>
      <button class="btn btn-icon modal-close" type="button" aria-label="Закрыть" data-close>×</button>
    </header>
    <div class="modal-body">
      <?php if ($clientCard): ?>
      <div data-client-fields data-transport-add-driver>
        <p class="registry-ui-modal-text">Поля со звёздочкой обязательны.</p>
        <fieldset class="vitrine-driver-add-section">
          <legend>Данные клиента</legend>
          <div class="vitrine-driver-add-fields">
            <label class="field vitrine-driver-add-wide"><span class="field-label">Клиент <span aria-hidden="true">*</span></span><input class="field-input" name="A" maxlength="160" required></label>
            <div class="vitrine-driver-add-wide edo-party-source edo-party-contact" role="group" aria-label="Заполнение по ИНН">
              <label class="field"><span class="field-label"><?= $escape(WORKSPACE_CLIENT_REQUISITE_LABELS['D']) ?></span><input class="field-input" name="D" inputmode="numeric"></label>
              <button class="btn btn-secondary" type="button" data-client-fill hidden>Заполнить</button>
            </div>
            <label class="field vitrine-driver-add-wide"><span class="field-label"><?= $escape(WORKSPACE_CLIENT_REQUISITE_LABELS['E']) ?></span><input class="field-input" name="E" maxlength="160"></label>
            <?php if ($catalogGrid['clientManagerText']): ?>
            <label class="field"><span class="field-label">Менеджер</span><input class="field-input" name="B" maxlength="160"></label>
            <?php endif; ?>
          </div>
        </fieldset>
        <fieldset class="vitrine-driver-add-section">
          <legend>Условия терминала</legend>
          <div class="vitrine-driver-add-fields">
            <?php foreach (['F','G','H'] as $column): ?>
            <label class="field"><span class="field-label"><?= $escape(WORKSPACE_CLIENT_REQUISITE_LABELS[$column]) ?></span><input class="field-input" name="<?= $column ?>" inputmode="<?= $column==='H' ? 'decimal' : 'numeric' ?>"></label>
            <?php endforeach; ?>
          </div>
        </fieldset>
      </div>
      <?php else: ?>
      <div data-driver-fields data-transport-add-driver>
        <?php
        $driverFieldPrefix='directory-driver';
        $driverFormRequiredFields=WORKSPACE_DRIVER_DIRECTORY_REQUIRED_FIELDS;
        require __DIR__.'/vitrine-driver-fields.php';
        ?>
      </div>
      <?php endif; ?>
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
