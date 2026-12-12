<dialog class="vitrine-catalog-dialog vitrine-trip-invoice-dialog" data-ezz-dialog
        data-endpoint="<?= $escape($viewUrl('/api/workspace/ezz')) ?>" aria-labelledby="ezz-title">
  <form data-ezz-form novalidate>
    <header class="modal-head"><h2 class="modal-title" id="ezz-title">Электронная заказ-заявка</h2></header>
    <div class="modal-body">
      <p data-ezz-summary></p>
      <p data-ezz-status role="status"></p>
      <a data-ezz-provider target="_blank" rel="noopener" hidden>Открыть в испытательном контуре</a>
      <div data-ezz-fields></div>
    </div>
    <footer class="modal-foot">
      <button class="btn btn-secondary" type="button" data-ezz-close autofocus>Закрыть</button>
      <button class="btn btn-primary" type="submit" data-ezz-save hidden>Сохранить черновик</button>
    </footer>
  </form>
</dialog>
