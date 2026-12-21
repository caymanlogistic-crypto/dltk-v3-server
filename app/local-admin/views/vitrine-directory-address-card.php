<?php declare(strict_types=1); ?>
<dialog class="modal registry-ui-modal registry-ui-modal--warehouse-directory" id="directory-address-card" aria-labelledby="directory-address-title"
        data-url="<?= $escape($viewUrl('/api/vitrine/directory-address')) ?>"
        data-catalog="<?= (int)(!empty($catalogGrid['clientUnloadCatalog']) ? $catalogGrid['clientUnloadCatalog'] : $catalogGrid['id']) ?>"
        data-client="<?= (int)($catalogGrid['clientFilter']['id']??0) ?>"
        data-edit-column="<?= $catalogGrid['canEdit'] && !$archive ? (!empty($catalogGrid['unloadPoints']) ? 'B' : ($terminalAddressCard ? 'E' : '')) : '' ?>">
  <form class="registry-ui-modal-form">
    <header class="modal-head">
      <h2 class="modal-title" id="directory-address-title"></h2>
      <button class="modal-close" type="button" aria-label="Закрыть" data-address-cancel>×</button>
    </header>
    <div class="modal-body registry-ui-modal-grid">
      <section class="registry-ui-modal-grid">
        <label class="field" data-address-terminal hidden><span class="field-label">Терминал</span><input class="field-input" name="name" maxlength="160"></label>
        <div class="field" data-address-client hidden><span class="field-label" id="directory-address-client-label">Клиент</span><div data-address-client-select></div></div>
        <label class="field-label" id="directory-address-source-label" for="directory-address-source" data-address-label>Адрес</label>
        <div class="registry-ui-modal-address-row">
          <textarea class="field-input" id="directory-address-source" name="address" rows="2" required></textarea>
          <button class="btn btn-secondary" type="button" data-address-check>Проверить в Контуре</button>
        </div>
        <label class="field" data-address-contact hidden><span class="field-label" data-address-contact-label>Контакты</span><input class="field-input" name="contact" maxlength="6000"></label>
      </section>
      <section class="registry-ui-modal-grid registry-ui-modal-geo" aria-labelledby="directory-address-edo-label">
        <h3 class="section-title" id="directory-address-edo-label">Адрес для ЭДО</h3>
        <div class="field" data-address-message>
          <p class="field-msg" role="status">
            <span data-address-status>Проверьте адрес в Контуре, чтобы сохранить карточку.</span>
            <strong data-address-confirmed hidden>Контур подтвердил формат адреса.</strong>
          </p>
        </div>
        <div data-address-index-action hidden><button class="btn btn-secondary" type="button" data-address-index>Использовать индекс Контура</button></div>
        <div class="field" data-address-choices hidden><span class="field-label" id="directory-address-choices-label">Адрес из DaData</span><div data-address-choice-select></div></div>
        <dl class="registry-ui-modal-grid registry-ui-modal-grid--reading" data-address-result hidden>
          <?php foreach (['Zip'=>'Индекс','Region'=>'Код региона','City'=>'Населённый пункт','Street'=>'Улица или территория','Building'=>'Дом и строение','fiasId'=>'Код ФИАС'] as $name=>$label): ?>
          <div class="field"><dt class="field-label"><?= $escape($label) ?></dt><dd class="registry-ui-modal-text" data-address-value="<?= $escape($name) ?>"></dd></div>
          <?php endforeach; ?>
        </dl>
      </section>
    </div>
    <footer class="modal-foot">
      <div class="modal-foot-actions" data-address-leave hidden>
        <button class="btn btn-secondary" type="button" data-address-discard>Выйти без сохранения</button>
        <button class="btn btn-primary" type="button" data-address-stay>Продолжить редактирование</button>
      </div>
      <div class="modal-foot-actions" data-address-actions>
        <button class="btn btn-secondary" type="button" data-address-cancel>Отмена</button>
        <button class="btn btn-primary" type="submit" disabled>Сохранить</button>
      </div>
    </footer>
  </form>
</dialog>
