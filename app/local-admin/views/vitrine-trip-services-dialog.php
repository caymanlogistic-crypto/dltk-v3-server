<dialog class="vitrine-catalog-dialog vitrine-trip-services-dialog" id="trip-services-dialog"
        aria-labelledby="trip-services-title-fallback trip-services-title-terminal trip-services-title-details">
  <form data-trip-services-form>
    <header class="modal-head">
      <h2 class="modal-title" id="trip-services-title"
          aria-labelledby="trip-services-title-fallback trip-services-title-terminal trip-services-title-details">
        <span class="vitrine-sr-only" id="trip-services-title-fallback" data-services-title-fallback>Услуги терминала</span>
        <span data-services-context hidden><span id="trip-services-title-terminal"></span><button type="button" class="btn btn-secondary btn-icon" data-services-tariff-open
          aria-label="Настройки тарифов терминала" aria-haspopup="dialog"
          aria-controls="trip-services-tariff-dialog" aria-expanded="false" hidden>
            <?php require __DIR__.'/vitrine-settings-icon.php'; ?>
          </button><span id="trip-services-title-details"></span></span>
      </h2>
      <div class="vitrine-services-client" data-services-client hidden>
        <span data-services-client-name></span>
        <button type="button" class="btn btn-secondary btn-icon" data-services-client-open
                title="Настройки клиента" aria-label="Настройки клиента" aria-haspopup="dialog"
                aria-controls="trip-services-client-dialog" aria-expanded="false" hidden>
          <?php require __DIR__.'/vitrine-settings-icon.php'; ?>
        </button>
      </div>
    </header>
    <div class="modal-body">
      <p data-services-message role="status" hidden></p>
      <div class="vitrine-services-storage" data-services-storage role="group" aria-label="Хранение" hidden></div>
      <section class="vitrine-terminal-summaries" data-terminal-summaries aria-label="Итоги расчёта" hidden>
        <?php foreach (['storage'=>'Хранение', 'services'=>'Услуги'] as $group=>$caption): ?>
        <table class="vitrine-terminal-summary" data-terminal-summary="<?= $escape($group) ?>" hidden>
          <caption><?= $escape($caption) ?></caption>
          <thead>
            <tr>
              <th scope="col"><span class="vitrine-sr-only"><?= $group==='storage' ? 'Период' : 'Раздел' ?></span></th>
              <th scope="col" data-summary-side="terminal">Терминалу</th>
              <th scope="col" data-summary-side="client" hidden>Клиенту</th>
            </tr>
          </thead>
          <tbody></tbody>
        </table>
        <?php endforeach; ?>
      </section>
      <p class="cell-muted" data-storage-notice role="status" hidden></p>
      <div data-services-items hidden>
        <table class="vitrine-service-rates vitrine-storage-table" aria-label="Хранение" hidden>
          <thead>
            <tr>
              <th scope="col">Период</th>
              <th scope="col">Факт, дн.</th>
              <th scope="col" data-storage-scope="terminal">Терминалу</th>
              <th scope="col" data-storage-scope="client">Клиенту</th>
            </tr>
          </thead>
          <tbody data-storage-lines></tbody>
        </table>
        <table class="vitrine-service-rates" aria-label="Услуги рейса" hidden>
          <colgroup>
            <col>
            <col class="vitrine-service-rate-column">
            <col class="vitrine-service-quantity-column">
            <col class="vitrine-service-amount-column">
            <col class="vitrine-service-commission-column" hidden>
          </colgroup>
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
      <div data-services-pages hidden>
        <button type="button" class="btn btn-secondary btn-icon" data-services-step="-1" aria-label="Предыдущая страница услуг">‹</button>
        <span role="status"></span>
        <button type="button" class="btn btn-secondary btn-icon" data-services-step="1" aria-label="Следующая страница услуг">›</button>
      </div>
      <button type="button" class="btn btn-secondary" data-services-cancel autofocus>Отмена</button>
      <button type="submit" class="btn btn-primary" data-services-save disabled>Сохранить</button>
    </footer>
  </form>
</dialog>
<dialog class="vitrine-catalog-dialog vitrine-trip-tariff-dialog" id="trip-services-tariff-dialog" aria-labelledby="trip-services-tariff-title">
  <form novalidate>
    <header class="modal-head"><h2 class="modal-title" id="trip-services-tariff-title">Тарифы терминала</h2></header>
    <div class="modal-body">
      <p data-trip-tariff-message role="status">Загрузка…</p>
      <p data-trip-tariff-context hidden></p>
      <div data-trip-tariff-rows hidden></div>
    </div>
    <footer class="modal-foot">
      <button type="button" class="btn btn-secondary" data-trip-tariff-cancel autofocus>Отмена</button>
      <button type="submit" class="btn btn-primary" data-trip-tariff-save disabled>Сохранить</button>
    </footer>
  </form>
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
