<dialog class="vitrine-catalog-dialog vitrine-trip-services-dialog vitrine-trip-history-dialog" id="ezz-dialog" data-ezz-dialog
        data-ezz-help="<?= $escape(json_encode(require __DIR__.'/vitrine-ezz-field-help.php',JSON_UNESCAPED_UNICODE | JSON_THROW_ON_ERROR)) ?>"
        <?= !empty($currentTable['ezzInMain']) || !empty($currentTable['ezzInEtrn']) ? 'data-ezz-inline' : '' ?>
        data-endpoint="<?= $escape($viewUrl('/api/workspace/ezz')) ?>"
        data-ezz-signing-src="<?= $escape($viewUrl('/assets/vendor/cadesplugin_api.js')) ?>" aria-labelledby="ezz-title">
  <form data-trip-services-form data-ezz-form novalidate>
    <header class="modal-head">
      <div class="vitrine-services-heading">
        <h2 class="modal-title" id="ezz-title" title="Электронная заказ-заявка">ЭЗЗ · Т1</h2>
        <span class="vitrine-services-terminal" data-ezz-summary hidden></span>
      </div>
    </header>
    <div class="modal-body">
      <p data-ezz-status role="status" hidden>
        <span data-ezz-status-text></span><span data-ezz-provider-inline><span aria-hidden="true"> · </span></span><span data-ezz-status-detail></span>
      </p>
      <p class="vitrine-editor-error" data-ezz-error role="alert" hidden></p>
      <a class="vitrine-tariff-back" data-ezz-provider tabindex="0" target="_blank" rel="noopener" hidden>Открыть учебный черновик</a>
      <template data-ezz-compare-template>
        <section class="vitrine-invoice-party" data-ezz-compare aria-labelledby="ezz-compare-title">
          <h3 id="ezz-compare-title">Сверка с рейсом</h3>
          <div class="ws-scroll">
            <table class="ws-table" aria-labelledby="ezz-compare-title">
              <thead></thead>
              <tbody></tbody>
            </table>
          </div>
        </section>
      </template>
      <div data-ezz-fields></div>
      <section class="vitrine-invoice-party" data-ezz-history aria-labelledby="ezz-history-title" hidden>
        <h3 id="ezz-history-title">История ЭЗЗ</h3>
        <table class="ws-table" aria-labelledby="ezz-history-title">
          <thead><tr><th scope="col">Титул</th><th scope="col">Событие</th><th scope="col">Когда, МСК</th></tr></thead>
          <tbody data-ezz-events></tbody>
        </table>
      </section>
    </div>
    <footer class="modal-foot">
      <button class="btn btn-secondary" type="button" data-ezz-close data-cell-history-close autofocus>Закрыть</button>
      <button class="btn btn-secondary" type="button" data-ezz-action-cancel hidden>Отмена</button>
      <button class="btn btn-danger" type="button" data-ezz-rollback hidden>Откатить черновик</button>
      <button class="btn btn-secondary" type="submit" data-ezz-save hidden>Черновик</button>
      <button class="btn btn-primary" type="button" data-ezz-repeat hidden>Повторная отправка</button>
      <button class="btn btn-primary" type="button" data-ezz-send hidden>Отправить</button>
    </footer>
  </form>
</dialog>
