<dialog class="vitrine-catalog-dialog vitrine-trip-invoice-dialog" data-ezz-dialog
        data-endpoint="<?= $escape($viewUrl('/api/workspace/ezz')) ?>" aria-labelledby="ezz-title">
  <form data-ezz-form novalidate>
    <header class="modal-head"><h2 class="modal-title" id="ezz-title">Электронная заказ-заявка</h2></header>
    <div class="modal-body">
      <p data-ezz-summary></p>
      <p data-ezz-status role="status"></p>
      <a data-ezz-provider target="_blank" rel="noopener" hidden>Открыть в испытательном контуре</a>
      <section class="vitrine-invoice-party" data-ezz-history aria-labelledby="ezz-history-title" hidden>
        <h3 id="ezz-history-title">История ЭЗЗ</h3>
        <div class="ws-scroll">
          <table class="ws-table" aria-labelledby="ezz-history-title">
            <thead><tr><th scope="col">Титул</th><th scope="col">Событие</th><th scope="col">Когда, МСК</th></tr></thead>
            <tbody data-ezz-events></tbody>
          </table>
        </div>
      </section>
      <div data-ezz-fields></div>
    </div>
    <footer class="modal-foot">
      <button class="btn btn-secondary" type="button" data-ezz-close autofocus>Закрыть</button>
      <button class="btn btn-primary" type="submit" data-ezz-save hidden>Сохранить черновик</button>
    </footer>
  </form>
</dialog>
