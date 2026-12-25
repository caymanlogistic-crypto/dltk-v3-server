<dialog class="vitrine-catalog-dialog vitrine-trip-services-dialog vitrine-trip-history-dialog" id="trip-etrn-dialog"
        data-etrn-help="<?= $escape(json_encode(require __DIR__.'/vitrine-trip-etrn-field-help.php',JSON_UNESCAPED_UNICODE | JSON_THROW_ON_ERROR)) ?>"
        aria-labelledby="trip-etrn-title" data-etrn-url="<?= $escape($viewUrl('/api/workspace/trip-etrn')) ?>"
        data-etrn-signing-src="<?= $escape($viewUrl('/assets/vendor/cadesplugin_api.js')) ?>">
  <form data-trip-services-form data-etrn-form novalidate>
    <header class="modal-head">
      <div class="vitrine-services-heading">
        <h2 class="modal-title" id="trip-etrn-title" tabindex="-1">ЭТрН</h2>
        <span class="vitrine-services-terminal" data-etrn-summary hidden></span>
      </div>
    </header>
    <div class="modal-body">
      <p data-etrn-stage role="status" tabindex="-1" hidden></p>
      <p class="vitrine-editor-error" data-etrn-error role="alert" tabindex="-1" hidden></p>
      <p data-etrn-trial-question id="trip-etrn-trial-question" hidden></p>
      <div data-etrn-fields></div>
      <section data-etrn-history aria-labelledby="trip-etrn-history-title" hidden>
        <h3 id="trip-etrn-history-title">История титулов</h3>
        <ol></ol>
      </section>
    </div>
    <footer class="modal-foot">
      <small id="trip-etrn-draft-readiness" class="cell-muted" data-etrn-draft-readiness role="status" hidden></small>
      <div class="vitrine-transport-actions">
        <button type="button" class="btn btn-secondary" data-cell-history-close autofocus>Закрыть</button>
        <button type="button" class="btn btn-danger" data-etrn-discard hidden>Откатить черновик</button>
        <button type="button" class="btn btn-primary btn-primary-success" data-etrn-repeat hidden>Создать повторную ЭТрН</button>
        <button type="submit" class="btn btn-secondary" data-etrn-save hidden>Черновик</button>
        <button type="button" class="btn btn-primary" data-etrn-review aria-haspopup="dialog" hidden>Проверить заполнение</button>
        <button type="button" class="btn btn-primary btn-primary-success" data-etrn-send hidden>Подписать и отправить</button>
        <button type="button" class="btn btn-primary" data-etrn-trial-sign hidden>Учебная подпись</button>
        <button type="button" class="btn btn-primary" data-etrn-trial-confirm aria-describedby="trip-etrn-trial-question" hidden>Подтвердить учебную подпись</button>
      </div>
    </footer>
  </form>
</dialog>
<dialog class="vitrine-catalog-dialog" id="trip-etrn-review-dialog" aria-labelledby="trip-etrn-review-title">
  <header class="modal-head">
    <h2 class="modal-title" id="trip-etrn-review-title" tabindex="-1" autofocus>Проверка заполнения</h2>
    <span class="cell-muted" data-etrn-review-trip></span>
  </header>
  <div class="modal-body">
    <section aria-labelledby="trip-etrn-review-fields">
      <h3 id="trip-etrn-review-fields">Заполнение Т1 <span data-etrn-review-percent></span></h3>
      <div data-etrn-review-details role="status"></div>
    </section>
    <section aria-labelledby="trip-etrn-key-title">
      <h3 id="trip-etrn-key-title">Электронная подпись</h3>
      <div id="trip-etrn-key-status" data-etrn-key-status role="status" aria-live="polite"></div>
      <small class="cell-muted" data-etrn-certificate hidden></small>
      <small class="cell-muted" id="trip-etrn-key-help">КриптоПро подпишет только тестовый текст. ЭТрН не отправится.</small>
    </section>
  </div>
  <footer class="modal-foot">
    <button type="button" class="btn btn-secondary" data-etrn-review-close>Закрыть</button>
    <button type="button" class="btn btn-primary" data-etrn-key-check aria-describedby="trip-etrn-key-status trip-etrn-key-help">Проверить подпись</button>
  </footer>
</dialog>
<dialog class="vitrine-catalog-dialog" id="trip-etrn-send-dialog"
        aria-labelledby="trip-etrn-send-title" aria-describedby="trip-etrn-send-description">
  <header class="modal-head">
    <h2 class="modal-title" id="trip-etrn-send-title">Отправить ЭТрН?</h2>
  </header>
  <div class="modal-body">
    <p id="trip-etrn-send-description"></p>
    <ul data-etrn-send-times hidden></ul>
    <p class="vitrine-editor-error" data-etrn-send-error role="alert" tabindex="-1" hidden></p>
  </div>
  <footer class="modal-foot">
    <button type="button" class="btn btn-secondary" data-etrn-send-cancel autofocus>Отмена</button>
    <button type="button" class="btn btn-primary btn-primary-success" data-etrn-send-confirm aria-busy="false">
      <span data-etrn-send-label>Подписать и отправить</span>
      <span class="ui-spinner" aria-hidden="true" hidden></span>
    </button>
  </footer>
</dialog>
<dialog class="vitrine-catalog-dialog" id="trip-etrn-discard-dialog"
        aria-labelledby="trip-etrn-discard-title" aria-describedby="trip-etrn-discard-question">
  <header class="modal-head">
    <h2 class="modal-title" id="trip-etrn-discard-title">Откатить черновик?</h2>
  </header>
  <div class="modal-body">
    <p id="trip-etrn-discard-question"></p>
    <p class="vitrine-editor-error" data-etrn-discard-error role="alert" tabindex="-1" hidden></p>
  </div>
  <footer class="modal-foot">
    <button type="button" class="btn btn-secondary" data-etrn-discard-cancel autofocus>Отмена</button>
    <button type="button" class="btn btn-danger" data-etrn-discard-confirm>Откатить</button>
  </footer>
</dialog>
<dialog class="vitrine-catalog-dialog" id="trip-etrn-address-picker" aria-labelledby="trip-etrn-address-title">
  <form novalidate>
    <header class="modal-head">
      <h2 class="modal-title" id="trip-etrn-address-title"></h2>
    </header>
    <div class="modal-body">
      <p data-etrn-address-original hidden></p>
      <div class="field" data-etrn-address-search>
        <label class="field-label" for="trip-etrn-address-query">Адрес</label>
        <div data-etrn-address-control></div>
        <span class="vitrine-sr-only" id="trip-etrn-address-verified" role="status"></span>
        <div data-etrn-address-results>
          <p id="trip-etrn-address-message" data-etrn-address-message role="status" hidden></p>
        </div>
      </div>
    </div>
    <footer class="modal-foot">
      <button type="button" class="btn btn-secondary" data-etrn-address-cancel>Отмена</button>
      <button type="submit" class="btn btn-primary" data-etrn-address-submit aria-busy="false">
        <span data-etrn-address-submit-label>Проверить адрес</span>
        <span class="ui-spinner" aria-hidden="true"></span>
      </button>
    </footer>
  </form>
</dialog>
