<section class="vitrine-diadoc-services" data-diadoc-preview-services hidden>
  <h3><?= match ($diadocInvoiceTab) {'terminals'=>'Услуги терминала','sent','archive'=>'Услуги по счёту',default=>'Услуги перевозчика'} ?></h3>
  <p data-diadoc-preview-service-note hidden></p>
  <div class="table-scroll" tabindex="0" role="region" aria-label="Распознанные услуги">
    <table class="registry-ui-data registry-ui-table vitrine-diadoc-services-table">
      <thead><tr><th scope="col">Услуга</th><th scope="col" data-diadoc-preview-service-container>Контейнер</th><th scope="col">Дата услуги</th>
        <th scope="col" class="registry-ui-number">Сумма по счёту</th>
        <th scope="col" class="registry-ui-number">Стоимость из рейса</th>
        <th scope="col" class="registry-ui-number">Разница</th><th scope="col">Поле ЛК</th><th scope="col">Рейс в ЛК</th>
        <th scope="col">Проверка</th></tr></thead>
      <tbody data-diadoc-preview-service-list></tbody>
    </table>
  </div>
  <p data-diadoc-rate-message role="status" hidden></p>
  <ul class="vitrine-status-list" aria-label="Оплата по рейсам" data-diadoc-trip-payments hidden></ul>
  <p data-diadoc-rate-error role="alert" hidden></p>
</section>
