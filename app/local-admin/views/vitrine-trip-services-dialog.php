<dialog class="vitrine-catalog-dialog vitrine-trip-services-dialog" id="trip-services-dialog"
        aria-labelledby="trip-services-title">
  <form data-trip-services-form>
    <header class="modal-head">
      <div class="vitrine-services-heading">
        <h2 class="modal-title" id="trip-services-title">
          <span data-services-title-fallback>Услуги терминала</span><span data-services-container hidden></span>
        </h2>
        <div class="vitrine-services-terminal" data-services-context hidden>
          <span id="trip-services-title-terminal"></span>
          <button type="button" class="btn btn-secondary btn-icon" data-services-tariff-open
                  title="Посмотреть тарифы терминала" aria-label="Посмотреть тарифы терминала" aria-haspopup="dialog"
                  aria-controls="trip-services-tariff-dialog" aria-expanded="false" hidden>
            <svg aria-hidden="true" viewBox="0 0 24 24" width="16" height="16" fill="none"
                 stroke="currentColor" stroke-width="1.75" stroke-linecap="round" stroke-linejoin="round">
              <path d="M2 12s3.6-6 10-6 10 6 10 6-3.6 6-10 6S2 12 2 12Z"/><circle cx="12" cy="12" r="2.75"/>
            </svg>
          </button>
          <span class="vitrine-services-tariff-edition" id="trip-services-title-details" hidden></span>
        </div>
      </div>
      <div class="vitrine-services-client" data-services-client hidden>
        <span data-services-client-name></span>
        <button type="button" class="btn btn-secondary btn-icon" data-services-client-open
                title="Настройки клиента" aria-label="Настройки клиента" aria-haspopup="dialog"
                aria-controls="trip-services-client-dialog" aria-expanded="false" hidden>
          <?php require __DIR__.'/vitrine-settings-icon.php'; ?>
        </button>
      </div>
      <div class="vitrine-services-storage" data-services-storage role="group" aria-label="Даты хранения" hidden></div>
    </header>
    <div class="modal-body">
      <p data-services-message role="status" hidden></p>
      <p class="cell-muted" data-storage-notice role="status" hidden></p>
      <div data-services-items hidden>
        <table class="vitrine-service-rates vitrine-storage-table" aria-label="Хранение" hidden>
          <colgroup>
            <col class="vitrine-storage-period-column">
            <col class="vitrine-storage-fact-column">
            <col data-storage-side-column="terminal">
            <col data-storage-side-column="client">
          </colgroup>
          <thead>
            <tr>
              <th scope="col">Период</th>
              <th scope="col">Факт, дн.</th>
              <th scope="col" data-storage-side="terminal">Терминалу</th>
              <th scope="col" data-storage-side="client">Клиенту</th>
            </tr>
          </thead>
          <tbody data-storage-lines></tbody>
        </table>
        <table class="vitrine-service-rates vitrine-service-lines-table" aria-label="Услуги рейса" hidden>
          <colgroup>
            <col>
            <col class="vitrine-service-rate-column">
            <col class="vitrine-service-quantity-column">
            <col class="vitrine-service-amount-column">
            <col class="vitrine-service-commission-column" hidden>
          </colgroup>
          <thead>
            <tr>
              <th scope="col">Услуга</th>
              <th scope="col">Ставка</th>
              <th scope="col">Количество</th>
              <th scope="col">Терминалу</th>
              <th scope="col" data-services-commission-heading hidden>Клиенту</th>
            </tr>
          </thead>
          <tbody data-service-lines></tbody>
        </table>
      </div>
    </div>
    <footer class="modal-foot">
      <div data-services-total hidden>
        <div data-services-subtotal>Сумма услуг <strong></strong></div>
        <div data-storage-total="terminal" hidden>К оплате терминалу <strong></strong></div>
        <div data-storage-total="client" hidden>К выставлению клиенту <strong></strong></div>
      </div>
      <div class="vitrine-services-footer-actions">
        <button type="button" class="btn btn-secondary" data-services-cancel autofocus>Отмена</button>
        <button type="submit" class="btn btn-primary" data-services-save disabled>Сохранить</button>
      </div>
    </footer>
  </form>
</dialog>
<dialog class="vitrine-catalog-dialog vitrine-trip-tariff-dialog" id="trip-services-tariff-dialog" aria-labelledby="trip-services-tariff-title">
  <header class="modal-head">
    <div class="vitrine-trip-tariff-heading">
      <h2 class="modal-title" id="trip-services-tariff-title">Тарифы терминала</h2>
      <p data-trip-tariff-context hidden></p>
      <p data-trip-tariff-editions hidden></p>
    </div>
  </header>
  <div class="modal-body" role="region" aria-label="Ставки услуг и хранения" tabindex="0">
    <p data-trip-tariff-message role="status">Загрузка…</p>
    <div data-trip-tariff-rows hidden></div>
  </div>
  <footer class="modal-foot">
    <button type="button" class="btn btn-secondary" data-trip-tariff-close autofocus>Закрыть</button>
  </footer>
</dialog>
<dialog class="vitrine-catalog-dialog" id="trip-services-client-dialog" aria-labelledby="trip-services-client-title">
  <form data-services-client-form novalidate>
    <header class="modal-head"><h2 class="modal-title" id="trip-services-client-title">Настройки клиента</h2></header>
    <div class="modal-body">
      <?php foreach (workspace_trip_services_client_settings_fields() as $letter=>$default): ?>
      <label class="vitrine-services-client-field">
        <span class="field-label"><?= $escape(WORKSPACE_CLIENT_REQUISITE_LABELS[$letter]) ?></span>
        <input class="field-input" type="text" name="<?= $escape($letter) ?>"
               inputmode="<?= $letter===WORKSPACE_CLIENT_TERMINAL_COMMISSION ? 'decimal' : 'numeric' ?>" maxlength="22">
      </label>
      <?php endforeach; ?>
    </div>
    <footer class="modal-foot">
      <button class="btn btn-secondary" type="button" data-services-client-cancel>Отмена</button>
      <button class="btn btn-primary" type="submit" data-services-client-save>Сохранить</button>
    </footer>
  </form>
</dialog>
