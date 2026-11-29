<dialog class="vitrine-catalog-dialog vitrine-trip-services-dialog" id="trip-services-dialog" aria-labelledby="trip-services-title">
  <form data-trip-services-form>
    <header class="modal-head"><h2 class="modal-title" id="trip-services-title">Услуги терминала</h2></header>
    <div class="modal-body">
      <p data-services-message role="status"></p>
      <div data-services-items hidden>
        <table class="vitrine-service-rates">
          <thead><tr><th scope="col">Услуга</th><th scope="col">Ставка, ₽</th><th scope="col">×</th><th scope="col">Сумма, ₽</th><th scope="col" aria-label="Действия"></th></tr></thead>
          <tbody></tbody>
        </table>
      </div>
    </div>
    <footer class="modal-foot">
      <div data-services-total hidden>Сумма услуг <strong></strong></div>
      <button type="button" class="btn btn-secondary" data-services-cancel autofocus>Отмена</button>
      <button type="submit" class="btn btn-primary" data-services-save disabled>Сохранить</button>
    </footer>
  </form>
</dialog>
