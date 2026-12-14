<section class="vitrine-diadoc-services" data-diadoc-preview-services hidden>
  <h3><?= $diadocInvoiceTab==='terminals' ? 'Услуги терминала' : 'Услуги перевозчика' ?></h3>
  <p data-diadoc-preview-service-note hidden></p>
  <div class="table-scroll" tabindex="0" role="region" aria-label="Распознанные услуги">
    <table class="registry-ui-data registry-ui-table vitrine-diadoc-services-table">
      <thead><tr><th scope="col">Услуга</th><th scope="col" data-diadoc-preview-service-container>Контейнер</th><th scope="col">Дата услуги</th>
        <th scope="col" class="registry-ui-number">Сумма</th><th scope="col">Поле ЛК</th><th scope="col">Рейс в ЛК</th>
        <th scope="col">Проверка</th></tr></thead>
      <tbody data-diadoc-preview-service-list></tbody>
    </table>
  </div>
</section>
