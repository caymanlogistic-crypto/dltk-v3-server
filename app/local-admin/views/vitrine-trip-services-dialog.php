<dialog class="vitrine-catalog-dialog vitrine-trip-services-dialog" id="trip-services-dialog" aria-labelledby="trip-services-title">
  <form data-trip-services-form>
    <header class="modal-head">
      <h2 class="modal-title" id="trip-services-title">Услуги терминала<span data-services-context hidden></span></h2>
    </header>
    <div class="modal-body">
      <p data-services-message role="status" hidden></p>
      <div class="vitrine-services-storage" data-services-storage role="group" aria-label="Хранение" hidden></div>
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
