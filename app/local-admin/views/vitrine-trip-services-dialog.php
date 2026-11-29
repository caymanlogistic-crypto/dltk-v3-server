<dialog class="vitrine-catalog-dialog vitrine-trip-services-dialog" id="trip-services-dialog" aria-labelledby="trip-services-title" aria-describedby="trip-services-context">
  <form data-trip-services-form>
    <header class="modal-head"><h2 class="modal-title" id="trip-services-title">Услуги терминала</h2></header>
    <div class="modal-body">
      <p id="trip-services-context" data-services-context hidden></p>
      <p data-services-message role="status" hidden></p>
      <div class="vitrine-services-storage" data-services-storage role="group" aria-label="Хранение" hidden></div>
      <div class="vitrine-services-storage-quotes" data-services-storage-quotes role="group" aria-label="Расчёт хранения" hidden>
        <table class="vitrine-service-rates vitrine-storage-comparison" data-storage-comparison aria-label="Сравнение хранения" hidden>
          <thead><tr><th scope="col">Период</th><th scope="col">Факт, дн.</th>
            <th scope="col" data-storage-column="terminal">Терминалу</th>
            <th scope="col" data-storage-column="client">Клиенту</th></tr></thead>
          <tbody></tbody>
        </table>
        <details data-storage-rate-details hidden>
          <summary>Ставки хранения</summary>
          <table class="vitrine-service-rates vitrine-storage-rate-details" aria-label="Ставки хранения">
            <thead><tr><th scope="col">Период</th><th scope="col">Платно, дн.</th><th scope="col">Ставка, ₽/день</th>
              <th scope="col">Прайс с</th><th scope="col">Сумма, ₽</th></tr></thead>
            <tbody></tbody>
          </table>
        </details>
        <p class="cell-muted" data-storage-notice role="status" hidden></p>
      </div>
      <div data-services-items hidden>
        <table class="vitrine-service-rates" aria-label="Услуги рейса">
          <colgroup>
            <col>
            <col class="vitrine-service-rate-column">
            <col class="vitrine-service-quantity-column">
            <col class="vitrine-service-amount-column">
          </colgroup>
          <tbody></tbody>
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
