<dialog class="vitrine-catalog-dialog vitrine-trip-services-dialog vitrine-trip-history-dialog" id="trip-etrn-dialog"
        aria-labelledby="trip-etrn-title" data-etrn-url="<?= $escape($viewUrl('/api/workspace/trip-etrn')) ?>">
  <form data-trip-services-form novalidate>
    <header class="modal-head">
      <div class="vitrine-services-heading">
        <h2 class="modal-title" id="trip-etrn-title">ЭТрН</h2>
        <span class="vitrine-services-terminal" data-etrn-summary hidden></span>
      </div>
    </header>
    <div class="modal-body">
      <p data-etrn-stage role="status" tabindex="-1" hidden></p>
      <p class="vitrine-editor-error" data-etrn-error role="alert" tabindex="-1" hidden></p>
      <p id="trip-etrn-discard-question" data-etrn-discard-question hidden>Удалить черновик Т1? Рейс снова будет доступен для подготовки. Введённые в черновике значения будут удалены.</p>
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
      <button type="button" class="btn btn-secondary" data-etrn-discard hidden>Удалить черновик</button>
      <button type="button" class="btn btn-secondary" data-etrn-kontur-placeholder disabled hidden>Передать в Контур.Логистику</button>
      <button type="button" class="btn btn-secondary" data-cell-history-close autofocus>Закрыть</button>
      <button type="submit" class="btn btn-primary" data-etrn-save hidden>Сохранить черновик</button>
      <button type="button" class="btn btn-danger" data-etrn-discard-confirm aria-describedby="trip-etrn-discard-question" hidden>Удалить</button>
    </footer>
  </form>
</dialog>
