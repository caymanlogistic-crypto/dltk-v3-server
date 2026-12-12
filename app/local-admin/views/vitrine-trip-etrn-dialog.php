<dialog class="vitrine-catalog-dialog vitrine-trip-invoice-dialog vitrine-trip-history-dialog" id="trip-etrn-dialog"
        aria-labelledby="trip-etrn-title" data-etrn-url="<?= $escape($viewUrl('/api/workspace/trip-etrn')) ?>">
  <form>
    <header class="modal-head">
      <h2 class="modal-title" id="trip-etrn-title">ЭТрН</h2>
    </header>
    <div class="modal-body">
      <p data-etrn-stage role="status" tabindex="-1"></p>
      <p class="vitrine-editor-error" data-etrn-error role="alert" tabindex="-1" hidden></p>
      <div data-etrn-fields></div>
      <ol data-etrn-history aria-label="История титулов" hidden></ol>
      <section data-etrn-title-detail aria-labelledby="trip-etrn-detail-title" hidden>
        <h3 id="trip-etrn-detail-title" tabindex="-1"></h3>
        <dl></dl>
        <a class="vitrine-tariff-back" tabindex="0" target="_blank" rel="noopener" hidden></a>
      </section>
    </div>
    <footer class="modal-foot">
      <button type="button" class="btn btn-secondary" data-etrn-back hidden>К истории</button>
      <button type="button" class="btn btn-secondary" data-cell-history-close>Закрыть</button>
      <button type="submit" class="btn btn-primary" data-etrn-save hidden>Сохранить черновик</button>
    </footer>
  </form>
</dialog>
