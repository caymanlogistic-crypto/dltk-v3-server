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
<dialog class="vitrine-catalog-dialog vitrine-trip-transport-dialog" id="trip-transport-add-dialog" aria-labelledby="trip-transport-add-title">
  <form>
    <header class="modal-head">
      <h2 class="modal-title" id="trip-transport-add-title" data-transport-add-title></h2>
    </header>
    <div class="modal-body">
      <div class="vitrine-editor-field-group" data-transport-add-vehicle hidden>
        <p data-transport-add-carrier></p>
        <label class="field"><span class="field-label">Госномер</span><input class="field-input" name="plate" maxlength="40" required></label>
        <label class="field"><span class="field-label">Марка</span><input class="field-input" name="brand" maxlength="160"></label>
      </div>
      <div class="vitrine-editor-field-group" data-transport-add-driver hidden>
        <label class="field"><span class="field-label">Фамилия</span><input class="field-input" name="A" maxlength="65" required></label>
        <label class="field"><span class="field-label">Имя</span><input class="field-input" name="B" maxlength="45" required></label>
        <label class="field"><span class="field-label">Отчество</span><input class="field-input" name="C" maxlength="45"></label>
        <label class="field"><span class="field-label">Телефон</span><input class="field-input" name="D" type="tel" maxlength="32"></label>
      </div>
    </div>
    <footer class="modal-foot">
      <button class="btn btn-secondary" type="button" data-transport-add-cancel>Отмена</button>
      <button class="btn btn-primary" type="submit">Добавить</button>
    </footer>
  </form>
</dialog>
