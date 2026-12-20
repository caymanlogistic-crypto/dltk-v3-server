<?php declare(strict_types=1); ?>
<dialog class="modal registry-ui-modal registry-ui-modal--reading" id="edo-party-card" aria-labelledby="edo-party-title"
        data-url="<?= $escape($viewUrl('/api/vitrine/edo-party?catalog=entries&id='.$catalogGrid['id'])) ?>">
  <form class="registry-ui-modal-form" data-edo-party-form>
    <header class="modal-head">
      <h2 class="modal-title" id="edo-party-title"></h2>
      <button class="modal-close" type="button" aria-label="Закрыть" data-edo-close-icon>×</button>
    </header>
    <div class="modal-body registry-ui-modal-grid">
      <label class="field"><span class="field-label">Название</span><input class="field-input" name="A" maxlength="160" required></label>
      <div class="registry-ui-modal-grid registry-ui-modal-grid--reading">
        <div class="field">
          <label class="field-label" for="edo-party-inn">ИНН</label>
          <div class="registry-ui-modal-address-row">
            <input id="edo-party-inn" class="field-input" name="B" inputmode="numeric" maxlength="12" pattern="[0-9]{10}|[0-9]{12}">
            <button class="btn btn-secondary" type="button" data-edo-dadata>Заполнить по DaData</button>
          </div>
        </div>
        <label class="field"><span class="field-label">КПП</span><input class="field-input" name="C" inputmode="numeric" maxlength="9" pattern="[0-9]{9}"></label>
      </div>
      <div class="field" data-edo-dadata-choice hidden>
        <span class="field-label" id="edo-dadata-choice-label">Реквизиты из DaData</span>
        <div data-edo-choices></div>
        <button class="btn btn-secondary" type="button" data-edo-use-choice>Подставить реквизиты</button>
      </div>
      <div class="registry-ui-modal-grid registry-ui-modal-grid--reading">
        <label class="field"><span class="field-label">ОГРН</span><input class="field-input" name="D" inputmode="numeric" maxlength="15" pattern="[0-9]{13}|[0-9]{15}"></label>
        <label class="field"><span class="field-label">Телефон</span><input class="field-input" name="K" type="tel" maxlength="100"></label>
      </div>
      <fieldset class="registry-ui-modal-grid">
        <legend class="field-label">Электронный документооборот</legend>
        <div class="registry-ui-modal-grid registry-ui-modal-grid--reading">
          <div class="field">
            <span class="field-label" id="edo-party-operator-label">Оператор ЭДО</span>
            <div class="registry-ui-modal-grid" data-edo-operator></div>
            <div class="registry-ui-modal-quality"><button class="btn btn-secondary" type="button" data-edo-diadoc aria-describedby="edo-party-lookup-note">Заполнить ID ЭДО по Контуру</button></div>
          </div>
          <div class="field">
            <label class="field-label" for="edo-party-id">ID ЭДО</label>
            <input id="edo-party-id" class="field-input" name="F" maxlength="156" aria-describedby="edo-party-id-note">
            <p id="edo-party-id-note" class="field-msg is-error" hidden>Реквизиты изменились. Обновите ID ЭДО или очистите поле.</p>
          </div>
        </div>
        <p id="edo-party-lookup-note" class="registry-ui-modal-text" hidden>Укажите КПП организации для поиска ID ЭДО.</p>
      </fieldset>
      <fieldset class="registry-ui-modal-grid">
        <legend class="field-label">Роли контрагента</legend>
        <div class="checkbox-group is-horizontal">
          <?php foreach (workspace_edo_party_roles() as $letter=>$label): ?>
          <label class="checkbox-item"><input type="checkbox" name="<?= $escape($letter) ?>"><span class="checkbox-mark" aria-hidden="true"></span><span class="checkbox-label"><?= $escape($label) ?></span></label>
          <?php endforeach; ?>
        </div>
      </fieldset>
      <p class="registry-ui-modal-text" role="status" data-edo-status hidden></p>
    </div>
    <footer class="modal-foot">
      <div class="modal-foot-actions" data-edo-leave hidden>
        <button class="btn btn-secondary" type="button" data-edo-discard>Выйти без сохранения</button>
        <button class="btn btn-primary" type="button" data-edo-stay>Продолжить редактирование</button>
      </div>
      <div class="modal-foot-actions" data-edo-actions>
        <button class="btn btn-secondary" type="button" data-edo-close>Отмена</button>
        <button class="btn btn-primary" type="submit">Сохранить</button>
      </div>
    </footer>
  </form>
</dialog>
