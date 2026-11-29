<dialog class="vitrine-catalog-dialog vitrine-trip-transport-dialog" id="trip-transport-dialog" aria-labelledby="trip-transport-title">
  <form>
    <header class="modal-head">
      <h2 class="modal-title" id="trip-transport-title">Транспорт рейса</h2>
      <span data-transport-container hidden></span>
    </header>
    <div class="modal-body">
      <p data-transport-status role="status"></p>
      <div data-transport-fields hidden>
        <div class="vitrine-editor-field-group" data-transport-carrier></div>
        <div class="vitrine-transport-pair">
          <div class="vitrine-editor-field-group" data-transport-tractor></div>
          <div class="vitrine-editor-field-group" data-transport-trailer></div>
        </div>
        <p data-transport-fleet-status role="status" hidden></p>
        <div class="vitrine-editor-field-group" data-transport-driver hidden></div>
      </div>
    </div>
    <footer class="modal-foot">
      <div class="vitrine-transport-summary" data-transport-summary hidden>
        <span class="field-label">Сцепка в рейсе</span>
        <strong data-transport-selection aria-live="polite">—</strong>
      </div>
      <div class="vitrine-transport-actions">
        <button class="btn btn-secondary" type="button" data-transport-cancel autofocus>Отмена</button>
        <button class="btn btn-primary" type="submit" disabled>Сохранить</button>
      </div>
    </footer>
  </form>
</dialog>
