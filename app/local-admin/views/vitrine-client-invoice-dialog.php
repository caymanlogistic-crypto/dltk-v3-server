<dialog class="vitrine-catalog-dialog vitrine-trip-services-dialog" id="client-invoice-dialog" aria-labelledby="client-invoice-title">
  <form data-trip-services-form novalidate>
    <header class="modal-head">
      <h2 class="modal-title" id="client-invoice-title" tabindex="-1">Шаблон счёта</h2>
    </header>
    <div class="modal-body">
      <p data-client-invoice-loading role="status">Загрузка…</p>
      <div data-client-invoice-content hidden>
        <p data-client-invoice-stage role="status" hidden></p>
        <div class="vitrine-invoice-party-fields" data-client-invoice-requisites></div>
        <div class="vitrine-invoice-party-fields">
          <label data-client-invoice-product>
            <span class="field-label">Добавить услугу из 1С</span>
          </label>
          <button class="btn btn-secondary" type="button" data-client-invoice-history hidden>Подставить услуги из счетов</button>
          <label data-client-invoice-draft-list hidden>
            <span class="field-label">Сохранённые черновики</span>
          </label>
        </div>
        <div class="vitrine-client-relations-scroll">
          <table class="vitrine-service-rates">
            <colgroup>
              <col>
              <col class="vitrine-service-rate-column" data-client-invoice-included>
              <col>
              <col class="vitrine-service-rate-column">
              <col class="vitrine-service-rate-column">
              <col class="vitrine-service-amount-column">
              <col class="vitrine-service-rate-column">
              <col width="41" data-client-invoice-edit-actions>
            </colgroup>
            <thead>
              <tr><th scope="col">Услуга 1С</th><th scope="col" data-client-invoice-included>В черновик</th>
              <th scope="col">Текст в счёте</th><th scope="col">Кол-во</th><th scope="col">Ед.</th>
              <th scope="col">Цена без НДС</th><th scope="col">НДС</th><th scope="col" data-client-invoice-edit-actions><span class="vitrine-sr-only">Действия</span></th></tr>
            </thead>
            <tbody data-client-invoice-lines></tbody>
          </table>
        </div>
        <p data-client-invoice-empty hidden>Добавьте услуги из номенклатуры 1С.</p>
        <p data-client-invoice-totals role="status" hidden></p>
        <p data-client-invoice-print hidden>Проверка данных черновика ЛК. Печатная форма 1С пока недоступна.</p>
      </div>
    </div>
    <footer class="modal-foot">
      <button class="btn btn-secondary" type="button" data-client-invoice-close autofocus>Закрыть</button>
      <button class="btn btn-secondary" type="button" data-client-invoice-back hidden>К шаблону</button>
      <a class="btn btn-secondary" data-client-invoice-list href="<?= $escape($viewUrl('/accounting/invoice-templates?tab=drafts')) ?>" hidden>К списку черновиков</a>
      <button class="btn btn-secondary" type="button" data-client-invoice-preview hidden>Проверить данные</button>
      <button class="btn btn-secondary" type="submit" data-client-invoice-save hidden>Сохранить шаблон</button>
      <button class="btn btn-primary" type="button" data-client-invoice-create hidden>Создать черновик</button>
    </footer>
  </form>
</dialog>
