<?php declare(strict_types=1); ?>
<dialog class="modal registry-ui-modal" id="edo-party-card" aria-labelledby="edo-party-title"
        data-url="<?= $escape($viewUrl('/api/vitrine/edo-party?catalog=entries&id='.$catalogGrid['id'])) ?>">
  <form class="registry-ui-modal-form" data-edo-party-form>
    <header class="modal-head">
      <h2 class="modal-title" id="edo-party-title"></h2>
      <button class="modal-close" type="button" aria-label="Закрыть" data-edo-close-icon>×</button>
    </header>
    <div class="modal-body">
      <section class="edo-party-section" aria-labelledby="edo-party-requisites">
        <h3 class="section-title" id="edo-party-requisites">Реквизиты</h3>
        <div class="edo-party-contact">
          <label class="field"><span class="field-label">Название</span><input class="field-input" name="A" maxlength="160" required></label>
          <label class="field"><span class="field-label">Телефон</span><input class="field-input" name="K" type="tel" maxlength="100"></label>
        </div>
        <div class="edo-party-tax">
          <div class="field">
            <label class="field-label" for="edo-party-inn">ИНН</label>
            <div class="edo-party-lookup">
              <input id="edo-party-inn" class="field-input" name="B" inputmode="numeric" maxlength="12" pattern="[0-9]{10}|[0-9]{12}">
              <button class="btn btn-secondary" type="button" aria-label="Заполнить по DaData" data-edo-dadata>По DaData</button>
            </div>
          </div>
          <label class="field"><span class="field-label">КПП</span><input class="field-input" name="C" inputmode="numeric" maxlength="9" pattern="[0-9]{9}"></label>
          <label class="field"><span class="field-label">ОГРН</span><input class="field-input" name="D" inputmode="numeric" maxlength="15" pattern="[0-9]{13}|[0-9]{15}"></label>
        </div>
        <div class="form-alert edo-party-result" data-edo-dadata-choice hidden>
          <div class="field">
            <span class="field-label" id="edo-dadata-choice-label">Реквизиты из DaData</span>
            <div data-edo-choices></div>
          </div>
          <button class="btn btn-secondary" type="button" data-edo-use-choice>Подставить</button>
        </div>
      </section>
      <section class="edo-party-section" aria-labelledby="edo-party-channel">
        <h3 class="section-title" id="edo-party-channel">Электронный документооборот</h3>
        <div class="edo-party-channel">
          <div class="field">
            <span class="field-label" id="edo-party-operator-label">Оператор ЭДО</span>
            <div class="edo-party-lookup">
              <div data-edo-operator></div>
              <button class="btn btn-secondary" type="button" aria-label="Заполнить ID ЭДО по Контуру" data-edo-diadoc aria-describedby="edo-party-lookup-note">По Контуру</button>
            </div>
          </div>
          <div class="field">
            <label class="field-label" for="edo-party-id">ID ЭДО</label>
            <input id="edo-party-id" class="field-input" name="F" maxlength="156" aria-describedby="edo-party-id-note">
            <p id="edo-party-id-note" class="field-msg is-error" hidden>Реквизиты изменились. Обновите ID ЭДО или очистите поле.</p>
          </div>
        </div>
        <p id="edo-party-lookup-note" class="registry-ui-modal-text" hidden>Укажите КПП организации для поиска ID ЭДО.</p>
      </section>
      <section class="edo-party-section" aria-labelledby="edo-party-roles">
        <h3 class="section-title" id="edo-party-roles">Роли контрагента</h3>
        <div class="checkbox-group is-horizontal">
          <?php foreach (workspace_edo_party_roles() as $letter=>$label): ?>
          <label class="checkbox-item"><input type="checkbox" name="<?= $escape($letter) ?>"><span class="checkbox-mark" aria-hidden="true"></span><span class="checkbox-label"><?= $escape($label) ?></span></label>
          <?php endforeach; ?>
        </div>
      </section>
      <p class="form-alert registry-ui-modal-text" role="status" data-edo-status hidden></p>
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
