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
        <fieldset class="vitrine-driver-add-section">
          <legend>Данные водителя</legend>
          <div class="vitrine-driver-add-fields">
            <label class="field"><span class="field-label">Фамилия</span><input class="field-input" name="A" maxlength="65" required></label>
            <label class="field"><span class="field-label">Имя</span><input class="field-input" name="B" maxlength="45" required></label>
            <label class="field"><span class="field-label">Отчество</span><input class="field-input" name="C" maxlength="45"></label>
            <label class="field"><span class="field-label">Телефон</span><input class="field-input" name="D" type="tel" maxlength="100"></label>
            <label class="field"><span class="field-label">Доп. телефон</span><input class="field-input" name="E" type="tel" maxlength="100"></label>
            <label class="field"><span class="field-label">Дата рождения</span><input class="field-input" id="trip-driver-new-F" name="F" data-calendar-kind="birth-date" maxlength="10"></label>
            <label class="field"><span class="field-label">ИНН</span><input class="field-input" name="N" inputmode="numeric" maxlength="12" placeholder="12 цифр"></label>
          </div>
        </fieldset>
        <fieldset class="vitrine-driver-add-section">
          <legend>Паспорт</legend>
          <div class="vitrine-driver-add-fields">
            <label class="field"><span class="field-label">Серия и номер паспорта</span><input class="field-input" name="G" maxlength="50" placeholder="00 00 000000"></label>
            <label class="field"><span class="field-label">Дата выдачи паспорта</span><input class="field-input" id="trip-driver-new-I" name="I" data-calendar-kind="passport-issued" maxlength="10"></label>
            <label class="field"><span class="field-label">Код подразделения</span><input class="field-input" name="J" inputmode="numeric" maxlength="7" placeholder="000-000"></label>
            <label class="field vitrine-driver-add-wide"><span class="field-label">Кем выдан паспорт</span><input class="field-input" name="H" maxlength="400"></label>
          </div>
        </fieldset>
        <fieldset class="vitrine-driver-add-section">
          <legend>Водительское удостоверение</legend>
          <div class="vitrine-driver-add-fields">
            <label class="field"><span class="field-label">Серия и номер ВУ</span><input class="field-input" name="K" maxlength="80"></label>
            <label class="field"><span class="field-label">Дата выдачи ВУ</span><input class="field-input" id="trip-driver-new-L" name="L" data-calendar-kind="license-issued" maxlength="10"></label>
            <label class="field"><span class="field-label">ВУ действует до</span><input class="field-input" id="trip-driver-new-M" name="M" data-calendar-kind="license-date" maxlength="10"></label>
          </div>
        </fieldset>
      </div>
      <p class="vitrine-editor-error" data-transport-add-error role="alert" hidden></p>
    </div>
    <footer class="modal-foot">
      <button class="btn btn-secondary" type="button" data-transport-add-cancel>Отмена</button>
      <button class="btn btn-primary" type="submit">Добавить</button>
    </footer>
  </form>
</dialog>
