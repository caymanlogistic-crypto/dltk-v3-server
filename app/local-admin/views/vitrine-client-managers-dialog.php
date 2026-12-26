<?php
declare(strict_types=1);
$carrierLogistDialog=!empty($catalogGrid['carrierFleet']);
$assignmentTitle=$carrierLogistDialog ? 'Логисты перевозчика' : 'Менеджеры клиента';
?>
<dialog class="vitrine-editor vitrine-client-relations-dialog<?= $carrierLogistDialog ? ' vitrine-consignee-editor' : '' ?>" id="client-managers-dialog"<?= $carrierLogistDialog ? ' data-carrier-catalog="'.(int)$catalogGrid['id'].'"' : '' ?> aria-labelledby="client-managers-title">
  <h2 class="vitrine-editor-title" id="client-managers-title"><?= $assignmentTitle ?></h2>
  <section data-client-manager-list>
    <div class="vitrine-client-relations-scroll" data-client-manager-scroll>
      <table class="vitrine-client-relations-table" aria-label="<?= $assignmentTitle ?>">
        <thead><tr><th scope="col" aria-label="Действия"></th><th scope="col">ФИО</th><th scope="col">Телефон</th><th scope="col">Email</th></tr></thead>
        <tbody data-client-manager-rows></tbody>
      </table>
    </div>
    <div class="vitrine-editor-actions">
      <button class="btn btn-primary" type="button" data-client-manager-add hidden><?= $carrierLogistDialog ? 'Добавить логиста' : 'Добавить менеджера' ?></button>
      <button class="btn btn-secondary" type="button" data-client-manager-create hidden>Новый сотрудник</button>
      <button class="btn btn-secondary" type="button" data-client-manager-close autofocus>Закрыть</button>
    </div>
  </section>
  <form data-client-manager-form hidden>
    <div class="vitrine-editor-field-group">
      <span class="field-label" id="client-manager-label"><?= $carrierLogistDialog ? 'Логист' : 'Менеджер' ?></span>
      <div data-client-manager-picker></div>
    </div>
    <div class="vitrine-editor-actions">
      <button class="btn btn-primary" type="submit">Сохранить</button>
      <button class="btn btn-secondary" type="button" data-client-manager-cancel>Отмена</button>
    </div>
  </form>
  <form data-client-manager-create-form hidden>
    <label class="vitrine-editor-field-group"><span class="field-label">Фамилия</span><input class="field-input vitrine-editor-field" name="surname" maxlength="160" autocomplete="off"></label>
    <label class="vitrine-editor-field-group"><span class="field-label">Имя</span><input class="field-input vitrine-editor-field" name="name" maxlength="160" required autocomplete="off"></label>
    <label class="vitrine-editor-field-group"><span class="field-label">Отчество</span><input class="field-input vitrine-editor-field" name="patronymic" maxlength="160" autocomplete="off"></label>
    <label class="vitrine-editor-field-group"><span class="field-label">Телефон</span><input class="field-input vitrine-editor-field" type="tel" name="phone" maxlength="100" autocomplete="off"></label>
    <label class="vitrine-editor-field-group"><span class="field-label">Email</span><input class="field-input vitrine-editor-field" type="email" name="email" maxlength="254" autocomplete="off"></label>
    <div class="vitrine-editor-actions">
      <button class="btn btn-primary" type="submit">Сохранить</button>
      <button class="btn btn-secondary" type="button" data-client-manager-cancel>Отмена</button>
    </div>
  </form>
  <form data-client-manager-remove-form hidden>
    <p data-client-manager-confirm></p>
    <div class="vitrine-editor-actions">
      <button class="btn btn-primary" type="submit">Удалить</button>
      <button class="btn btn-secondary" type="button" data-client-manager-cancel>Отмена</button>
    </div>
  </form>
  <div class="ctx-menu vitrine-directory-row-menu" data-client-manager-menu role="menu" aria-label="<?= $carrierLogistDialog ? 'Действия с логистом' : 'Действия с менеджером' ?>" hidden>
    <button class="ctx-item" type="button" role="menuitem" data-client-manager-edit-profile hidden>Редактировать сотрудника</button>
    <button class="ctx-item is-danger" type="button" role="menuitem" data-client-manager-remove>Удалить строку</button>
  </div>
</dialog>
