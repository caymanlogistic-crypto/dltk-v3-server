<?php declare(strict_types=1); ?>
<dialog class="modal registry-ui-modal" id="edo-party-card" aria-labelledby="edo-party-title"
        data-url="<?= $escape($viewUrl('/api/vitrine/'.($carrierCard ? 'carrier' : 'edo-party').'?catalog=entries&id='.$catalogGrid['id'])) ?>">
  <form class="registry-ui-modal-form" data-edo-party-form<?= $carrierCard ? ' data-carrier-card' : '' ?>>
    <header class="modal-head">
      <h2 class="modal-title" id="edo-party-title"></h2>
      <button class="modal-close" type="button" aria-label="Закрыть" data-edo-close-icon>×</button>
    </header>
    <div class="modal-body">
      <section class="edo-party-section" aria-label="Заполнение по ИНН">
        <div class="edo-party-source">
          <label class="field"><span class="field-label">ИНН</span><input class="field-input" name="B" inputmode="numeric" maxlength="<?= $carrierCard ? 160 : 12 ?>"<?= $carrierCard ? '' : ' pattern="[0-9]{10}|[0-9]{12}"' ?>></label>
          <div class="field">
            <span class="field-label" id="edo-party-operator-label">Оператор ЭДО</span>
            <div data-edo-operator></div>
          </div>
          <button class="btn btn-secondary" type="button" data-edo-fill>Заполнить</button>
        </div>
      </section>
      <section class="edo-party-section" aria-labelledby="edo-party-requisites">
        <h3 class="section-title" id="edo-party-requisites">Реквизиты</h3>
        <div class="edo-party-contact">
          <label class="field"><span class="field-label"><?= $carrierCard ? 'Перевозчик' : 'Название' ?></span><input class="field-input" name="A" maxlength="160" required></label>
          <label class="field"><span class="field-label">Телефон</span><input class="field-input" name="K" type="tel" maxlength="100"></label>
        </div>
        <?php if ($carrierCard): ?>
        <label class="field"><span class="field-label">Официальное наименование</span><input class="field-input" name="G" maxlength="1000"></label>
        <?php endif; ?>
        <div class="<?= $carrierCard ? 'edo-party-contact' : 'edo-party-tax' ?>">
          <div class="field">
            <label class="field-label" for="edo-party-kpp">КПП</label>
            <input id="edo-party-kpp" class="field-input" name="C" inputmode="numeric" maxlength="9" pattern="[0-9]{9}" aria-describedby="edo-party-kpp-note">
            <span id="edo-party-kpp-note" class="field-msg" role="status" hidden>Найдено несколько организаций. Уточните КПП и нажмите «Заполнить».</span>
          </div>
          <?php if (!$carrierCard): ?>
          <label class="field"><span class="field-label">ОГРН</span><input class="field-input" name="D" inputmode="numeric" maxlength="15" pattern="[0-9]{13}|[0-9]{15}"></label>
          <?php endif; ?>
          <div class="field">
            <label class="field-label" for="edo-party-id">ID ЭДО</label>
            <input id="edo-party-id" class="field-input" name="F" maxlength="<?= $carrierCard ? 160 : 156 ?>" aria-describedby="edo-party-id-note">
            <p id="edo-party-id-note" class="field-msg is-error" hidden>Реквизиты изменились. Обновите ID ЭДО или очистите поле.</p>
          </div>
        </div>
      </section>
      <?php if ($carrierCard): ?>
      <section class="edo-party-section" data-carrier-links aria-label="Логисты и транспорт">
        <div class="checkbox-group is-horizontal">
          <button type="button" class="btn btn-secondary" data-carrier-logists></button>
          <button type="button" class="btn btn-secondary" data-carrier-vehicles></button>
        </div>
      </section>
      <?php else: ?>
      <section class="edo-party-section" aria-labelledby="edo-party-roles">
        <h3 class="section-title" id="edo-party-roles">Роли контрагента</h3>
        <div class="checkbox-group is-horizontal">
          <?php foreach (workspace_edo_party_roles() as $letter=>$label): ?>
          <label class="checkbox-item"><input type="checkbox" name="<?= $escape($letter) ?>"><span class="checkbox-mark" aria-hidden="true"></span><span class="checkbox-label"><?= $escape($label) ?></span></label>
          <?php endforeach; ?>
        </div>
      </section>
      <?php endif; ?>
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
