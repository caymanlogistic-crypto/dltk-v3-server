<dialog class="vitrine-catalog-dialog vitrine-trip-transport-dialog" id="trip-transport-dialog" aria-labelledby="trip-transport-title">
  <form>
    <header class="modal-head">
      <h2 class="modal-title" id="trip-transport-title">Транспорт рейса</h2>
    </header>
    <div class="modal-body">
      <p data-transport-status role="status"></p>
      <div data-transport-fields hidden>
        <div class="vitrine-transport-party">
          <div class="vitrine-editor-field-group" data-transport-carrier></div>
          <div data-transport-party-status="S" hidden></div>
        </div>
        <p data-transport-carrier-delivered hidden>Рейс в статусе «Сдан». Перевозчик доступен только для просмотра.</p>
        <div class="vitrine-transport-pair">
          <div class="vitrine-editor-field-group" data-transport-tractor></div>
          <div class="vitrine-editor-field-group" data-transport-trailer></div>
        </div>
        <p data-transport-fleet-status role="status" hidden></p>
        <div class="vitrine-transport-party" data-transport-driver-row hidden>
          <div class="vitrine-editor-field-group" data-transport-driver></div>
          <div data-transport-party-status="P" hidden></div>
        </div>
        <button class="btn btn-secondary" type="button" data-transport-clear-assignment aria-haspopup="dialog" hidden>Снять машину и водителя</button>
        <button class="btn btn-secondary" type="button" data-transport-clear-expense aria-haspopup="dialog" hidden>Снять перевозчика и очистить расход</button>
      </div>
      <p class="vitrine-editor-error" data-transport-error role="alert" hidden></p>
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
  <form autocomplete="off">
    <header class="modal-head">
      <h2 class="modal-title" id="trip-transport-add-title" data-transport-add-title></h2>
    </header>
    <div class="modal-body">
      <div class="vitrine-editor-field-group" data-transport-add-vehicle hidden>
        <p data-transport-add-carrier></p>
        <label class="field"><span class="field-label">Госномер</span><input class="field-input" name="plate" maxlength="40" required></label>
        <label class="field"><span class="field-label">Марка</span><input class="field-input" name="brand" maxlength="160"></label>
      </div>
      <div data-transport-add-driver hidden>
        <?php $driverFieldPrefix='trip-driver-new'; require __DIR__.'/vitrine-driver-fields.php'; ?>
      </div>
      <p class="vitrine-editor-error" data-transport-add-error role="alert" hidden></p>
    </div>
    <footer class="modal-foot">
      <button class="btn btn-secondary" type="button" data-transport-add-cancel>Отмена</button>
      <button class="btn btn-primary" type="submit">Добавить</button>
    </footer>
  </form>
</dialog>
