<dialog class="vitrine-catalog-dialog vitrine-trip-transport-dialog" id="trip-transport-dialog" aria-labelledby="trip-transport-title">
  <form>
    <header class="modal-head">
      <h2 class="modal-title" id="trip-transport-title">Транспорт рейса</h2>
    </header>
    <div class="modal-body">
      <p data-transport-status role="status"></p>
      <div data-transport-fields hidden>
        <div class="vitrine-editor-field-group" data-transport-carrier></div>
        <p data-transport-carrier-delivered hidden>Рейс в статусе «Сдан». Перевозчик доступен только для просмотра.</p>
        <div class="vitrine-transport-pair">
          <div class="vitrine-editor-field-group" data-transport-tractor></div>
          <div class="vitrine-editor-field-group" data-transport-trailer></div>
        </div>
        <p data-transport-fleet-status role="status" hidden></p>
        <div class="vitrine-editor-field-group" data-transport-driver hidden></div>
      </div>
    </div>
    <footer class="modal-foot is-spaced">
      <button class="btn btn-secondary" type="button" data-transport-copy-data disabled>Данные для копирования</button>
      <div class="vitrine-transport-actions">
        <button class="btn btn-secondary" type="button" data-transport-cancel autofocus>Отмена</button>
        <button class="btn btn-primary" type="submit" disabled>Сохранить</button>
      </div>
    </footer>
  </form>
</dialog>
