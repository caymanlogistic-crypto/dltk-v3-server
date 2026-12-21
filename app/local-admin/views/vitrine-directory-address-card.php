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
        <div class="registry-ui-modal-address-row">
          <textarea class="field-input" id="directory-address-source" name="address" rows="2" aria-labelledby="directory-address-title" required></textarea>
          <button class="btn btn-secondary" type="button" data-address-check>Проверить в Контуре</button>
        </div>
      </section>
      <section class="registry-ui-modal-grid registry-ui-modal-geo">
        <div class="field" data-address-message>
          <p class="field-msg" role="status">
            <span data-address-status>Проверьте адрес в Контуре, чтобы сохранить карточку.</span>
            <b data-address-confirmed hidden>Контур подтвердил формат адреса.</b>
          </p>
        </div>
        <div data-address-index-action hidden><button class="btn btn-secondary" type="button" data-address-index>Использовать индекс Контура</button></div>
        <div class="field" data-address-choices hidden><span class="field-label" id="directory-address-choices-label">Варианты адреса</span><div data-address-choice-select></div></div>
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
