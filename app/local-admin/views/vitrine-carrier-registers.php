<?php
declare(strict_types=1);
$tripViewQuery=['table'=>'vyvoz'];
?>
<section class="vitrine-catalog-toolbar vitrine-avtovyvoz-toolbar" aria-label="Управление реестрами перевозчиков">
  <h1>Таблица: <strong>Автовывоз</strong></h1>
  <?php require __DIR__.'/vitrine-trip-view-tabs.php'; ?>
</section>
<section class="vitrine-grid-region" data-carrier-registers
         data-endpoint="<?= $escape($viewUrl('/api/carrier-registers')) ?>" aria-label="Реестры перевозчиков">
  <section class="vitrine-catalog-toolbar" aria-label="Действия с реестрами">
    <button class="btn btn-primary" type="button" data-register-new>Создать реестр</button>
    <button class="btn btn-secondary" type="button" data-register-back hidden>К списку реестров</button>
  </section>
  <div data-register-list class="table-card vitrine-table-card">
    <div class="table-scroll">
      <table class="table">
        <caption class="vitrine-sr-only">Список реестров перевозчиков</caption>
        <thead><tr><th>Реестр</th><th>Перевозчик</th><th>Период рейсов</th><th>Статус</th></tr></thead>
        <tbody data-register-list-rows></tbody>
      </table>
    </div>
  </div>
  <section data-register-create hidden aria-label="Новый реестр перевозчика">
    <form class="vitrine-catalog-toolbar" data-register-filters>
      <label id="carrier-register-carrier-label">Перевозчик</label><div data-register-carrier></div>
      <label>С <input class="field-input" type="date" name="from" required></label>
      <label>По <input class="field-input" type="date" name="to" required></label>
      <button class="btn btn-secondary" type="submit">Найти рейсы</button>
    </form>
    <form data-register-create-form>
      <div class="table-card vitrine-table-card"><div class="table-scroll">
        <table class="table">
          <caption class="vitrine-sr-only">Рейсы для включения в реестр</caption>
          <thead><tr><th><input type="checkbox" data-register-select-all aria-label="Выбрать все показанные рейсы"></th>
            <th>Рейс</th><th>Дата рейса</th><th>Номер КТК</th><th>Выгрузка</th><th>Ставка, ₽</th>
            <th>Простой, ₽</th><th>Перевес, ₽</th></tr></thead>
          <tbody data-register-trip-rows></tbody>
        </table>
      </div></div>
      <div class="vitrine-catalog-toolbar">
        <button class="btn btn-primary" type="submit" disabled>Сформировать реестр</button>
        <span data-register-selection role="status">Выбрано 0 рейсов</span>
      </div>
    </form>
  </section>
  <section data-register-detail hidden aria-label="Карточка реестра">
    <div class="vitrine-catalog-toolbar">
      <h2 class="vitrine-editor-title" data-register-title></h2>
      <strong data-register-state></strong>
      <button class="btn btn-secondary" type="button" data-register-export>Скачать Excel</button>
      <button class="btn btn-secondary" type="button" data-register-sent>Отметить отправку</button>
      <button class="btn btn-secondary" type="button" data-register-cancel>Отменить реестр</button>
    </div>
    <details class="vitrine-catalog-toolbar">
      <summary>Рейсы в отправляемом реестре</summary>
      <div class="table-card vitrine-table-card"><div class="table-scroll">
        <table class="table">
          <thead><tr><th>Рейс</th><th>Дата рейса</th><th>КТК</th><th>Ставка, ₽</th><th>Простой, ₽</th><th>Перевес, ₽</th></tr></thead>
          <tbody data-register-snapshot></tbody>
        </table>
      </div></div>
    </details>
    <section aria-label="Документы от перевозчика">
      <div class="vitrine-catalog-toolbar" data-register-file-actions>
        <form class="vitrine-catalog-actions" enctype="multipart/form-data" data-register-upload>
          <label>Файл <input class="field-input" required type="file" name="document" accept=".zip,.xlsx,.xml,.pdf,.png,.jpeg,.jpg,.webp,.sig,.sgn"></label>
          <button type="submit" class="btn btn-secondary">Загрузить документ</button>
        </form>
        <button class="btn btn-secondary" type="button" data-register-diadoc>Выбрать из Диадока</button>
      </div>
      <ul data-register-files></ul>
    </section>
    <section aria-label="Сверка с реестром" data-register-compare-section hidden>
      <form data-register-compare>
        <div class="vitrine-catalog-toolbar">
          <label id="carrier-register-file-label">Источник строк</label><div data-register-source></div>
          <label>Номер счёта <input class="field-input" name="invoice" maxlength="160" required></label>
          <label>Дата счёта <input class="field-input" name="invoiceDate" type="date" required></label>
          <label>Итого по счёту, ₽ <input class="field-input" name="total" inputmode="decimal" required></label>
          <label>Номер нашего реестра <input class="field-input" name="registerNumber" maxlength="40"></label>
          <label><input type="checkbox" name="scanReviewed"> Данные и подпись на скане проверены</label>
        </div>
        <div class="table-card vitrine-table-card"><div class="table-scroll">
          <table class="table">
            <caption class="vitrine-sr-only">Строки документа перевозчика для проверки</caption>
            <thead><tr><th>№ строки реестра</th><th>КТК</th><th>Дата по документу</th><th>Ставка, ₽</th><th>Простой и перевес, ₽</th><th>Действие</th></tr></thead>
            <tbody data-register-incoming></tbody>
          </table>
        </div></div>
        <div class="vitrine-catalog-toolbar">
          <button class="btn btn-secondary" type="button" data-register-add-line>Добавить строку</button>
          <button class="btn btn-primary" type="submit">Сверить</button>
        </div>
      </form>
    </section>
    <section aria-label="Результат сверки" data-register-result hidden>
      <div class="vitrine-catalog-toolbar">
        <strong role="status" data-register-summary></strong>
        <button class="btn btn-primary" type="button" data-register-post>Подтвердить и разнести</button>
      </div>
      <div class="table-card vitrine-table-card"><div class="table-scroll">
        <table class="table">
          <thead><tr><th>КТК</th><th>Дата</th><th>Ставка в ЛК</th><th>Ставка в счёте</th><th>Доплаты в ЛК</th>
            <th>Доплаты в счёте</th><th>Разница, ₽</th><th>Результат</th></tr></thead>
          <tbody data-register-result-rows></tbody>
        </table>
      </div></div>
    </section>
  </section>
  <dialog class="vitrine-status-dialog" data-register-dialog aria-labelledby="carrier-register-dialog-title">
    <form method="dialog">
      <header class="modal-head"><h2 class="modal-title" id="carrier-register-dialog-title"></h2>
        <button class="modal-close" type="submit" value="cancel" aria-label="Закрыть">×</button></header>
      <div class="modal-body" data-register-dialog-body></div>
      <footer class="modal-foot"><div class="modal-foot-actions">
        <button class="btn btn-primary" type="submit" value="confirm">Подтвердить</button>
        <button class="btn btn-secondary" type="submit" value="cancel">Отмена</button>
      </div></footer>
    </form>
  </dialog>
</section>
