<?php
declare(strict_types=1);
$tripViewQuery=['table'=>'vyvoz'];
$registerTab=workspace_carrier_register_tab();
$registerGrid=static function(string $body,string $caption,array $columns,bool $selectable=false,?string $empty=null) use ($escape): void {
    ?>
    <div class="table-card vitrine-table-card">
      <div class="table-scroll vitrine-table-scroll" role="region" aria-label="<?= $escape($caption) ?>" tabindex="0">
        <table class="table vitrine-table" data-register-grid data-initial-widths="<?= $escape(wjson(array_combine(range('A',chr(64+count($columns))),array_column($columns,1)))) ?>">
          <caption class="vitrine-sr-only"><?= $escape($caption) ?></caption>
          <colgroup><?php foreach ($columns as $index=>$column): ?><col data-column="<?= chr(65+$index) ?>"><?php endforeach; ?></colgroup>
          <thead><tr>
          <?php foreach ($columns as $index=>[$label,$width,$align]): ?>
            <th scope="col" data-column="<?= chr(65+$index) ?>"<?= $align ? ' class="'.$escape($align).'"' : '' ?>>
              <?php if ($index===0 && $selectable): ?>
              <label class="vitrine-catalog-actions"><input class="ui-checkbox" type="checkbox" data-register-select-all aria-label="Выбрать все показанные рейсы">
                <span class="vitrine-column-label"><?= $escape($label) ?></span></label>
              <?php else: ?>
              <span class="vitrine-column-letter" aria-hidden="true"><?= chr(65+$index) ?></span>
              <span class="vitrine-column-label"><?= $escape($label) ?></span>
              <?php endif; ?>
            </th>
          <?php endforeach; ?>
          </tr></thead>
          <tbody data-register-<?= $body ?>></tbody>
        </table>
        <?php if ($empty!==null): ?>
        <div class="vitrine-message vitrine-empty" role="status" data-register-<?= $body ?>-empty><?= $escape($empty) ?></div>
        <?php endif; ?>
      </div>
    </div>
    <?php
};
?>
<?php require __DIR__.'/vitrine-hide-column-dialog.php'; ?>
<section class="vitrine-grid-region" data-carrier-registers data-tab="<?= $escape($registerTab) ?>"
         data-register-page="<?= $escape($viewUrl('/carrier-invoices')) ?>"
         data-endpoint="<?= $escape($viewUrl('/api/carrier-invoices')) ?>" aria-label="Счета перевозчиков">
  <section class="vitrine-catalog-toolbar vitrine-avtovyvoz-toolbar" aria-label="Управление реестрами перевозчиков">
    <h1>Таблица: <strong>Автовывоз</strong></h1>
    <?php require __DIR__.'/vitrine-trip-view-tabs.php'; ?>
    <nav class="vitrine-catalog-actions" aria-label="Счета и реестры">
      <?php foreach (['invoices'=>'Счета','registers'=>'Реестры','adjustments'=>'Согласованные превышения'] as $tab=>$label):
          if ($tab==='adjustments' && !workspace_role_matrix_can('trip.carrier-invoice-adjustments')) continue; ?>
        <a class="vitrine-cell-link" href="<?= $escape($viewUrl('/carrier-invoices?tab='.$tab)) ?>"
           <?= $tab===$registerTab ? 'aria-current="page"' : '' ?> data-register-tab-link>
          <?php if ($tab===$registerTab): ?><strong><?= $escape($label) ?></strong><?php else: ?><?= $escape($label) ?><?php endif; ?>
        </a>
      <?php endforeach; ?>
    </nav>
    <form class="vitrine-catalog-search" method="get" action="<?= $escape($viewUrl('/carrier-invoices')) ?>" data-register-list-actions>
      <input type="hidden" name="tab" value="<?= $escape($registerTab) ?>">
      <?php if ($systemLayout): ?><input type="hidden" name="layoutScope" value="system"><?php endif; ?>
      <?php
      $searchValue=workspace_carrier_register_search_query();
      $searchLabel='Номер счёта, реестр или перевозчик';
      $searchProgress='Поиск…';
      require __DIR__.'/vitrine-search-field.php';
      $settingsViewLabel=$currentTable['title'];
      require __DIR__.'/vitrine-grid-settings-button.php';
      ?>
      <?php if ($registerTab==='invoices' && workspace_role_matrix_can('trip.carrier-invoice-review')): ?>
        <input type="file" data-register-intake-file hidden accept=".zip,.xlsx,.xml,.pdf,.png,.jpeg,.jpg,.webp">
        <button class="btn btn-primary" type="button" data-register-intake>Загрузить документы</button>
      <?php endif; ?>
    </form>
  </section>
    <div class="vitrine-catalog-toolbar" data-register-selection-toolbar hidden
      <?= $registerTab==='registers' && workspace_carrier_invoice_can_prepare() ? 'data-register-preparation' : '' ?>>
      <button class="btn btn-secondary" type="button" data-register-back data-register-back-from-create hidden>К списку реестров</button>
      <form class="vitrine-catalog-actions" data-register-filters>
        <div class="vitrine-tariff-edition">
          <span class="field-label" id="carrier-register-carrier-label">Перевозчик</span><div data-register-carrier></div>
        </div>
        <label class="vitrine-tariff-edition"><span class="field-label">С</span><input class="field-input" type="date" name="from" required></label>
        <label class="vitrine-tariff-edition"><span class="field-label">По</span><input class="field-input" type="date" name="to" required></label>
        <button class="btn btn-secondary" type="submit">Найти рейсы</button>
      </form>
      <div class="vitrine-grid-tools">
        <span class="cell-muted" role="status" data-register-selection-count hidden></span>
        <button class="btn btn-primary" type="button" data-register-new disabled>Создать реестр</button>
        <button class="btn btn-primary" type="submit" form="carrier-register-create-form" data-register-create-submit disabled hidden>Сформировать реестр</button>
      </div>
    </div>
    <div class="vitrine-message vitrine-empty" role="status" data-register-selection hidden></div>
  <section data-register-list class="vitrine-grid-region" aria-label="Список реестров">
    <div class="vitrine-message vitrine-empty" role="status" data-register-search-limit hidden>Показано 200 последних реестров. Уточните номер или перевозчика, чтобы найти нужный.</div>
    <?php require __DIR__.'/vitrine-table.php'; ?>
  </section>
  <section data-register-create class="vitrine-grid-region" hidden aria-label="Новый реестр перевозчика">
    <form class="vitrine-grid-region" id="carrier-register-create-form" data-register-create-form>
      <?php $registerGrid('trip-rows','Рейсы для включения в реестр',[
          ['Рейс',85,''],['Дата рейса',113,''],['Номер КТК',145,''],['Выгрузка',248,''],
          ['Ставка, ₽',110,'registry-ui-number'],['Простой, ₽',112,'registry-ui-number'],['Перевес, ₽',112,'registry-ui-number'],
      ],true,'Выберите перевозчика и период, затем нажмите «Найти рейсы».'); ?>
    </form>
  </section>
  <section data-register-detail class="table-card vitrine-table-card" hidden aria-label="Карточка реестра">
    <div class="table-scroll">
    <div class="vitrine-catalog-toolbar">
      <button class="btn btn-secondary" type="button" data-register-back><?= $registerTab==='invoices' ? 'К списку счетов' : 'К списку реестров' ?></button>
      <h1><strong data-register-title tabindex="-1"></strong></h1>
      <strong data-register-state></strong>
      <div class="vitrine-grid-tools">
        <button class="btn btn-secondary" type="button" data-register-export>Скачать Excel</button>
        <button class="btn btn-secondary" type="button" data-register-sent>Отметить отправку</button>
        <button class="btn btn-secondary" type="button" data-register-cancel>Отменить реестр</button>
      </div>
    </div>
    <section aria-label="Результат сверки" data-register-result hidden>
      <div class="vitrine-catalog-toolbar">
        <strong role="status" data-register-summary></strong>
        <div class="vitrine-grid-tools">
          <button class="btn btn-primary" type="button" data-register-post>Подтвердить и разнести</button>
          <button class="btn btn-primary" type="button" data-register-adjust hidden>Принять с корректировкой</button>
        </div>
      </div>
      <?php $registerGrid('result-rows','Строки сверки счёта перевозчика',[
          ['Строка счёта',175,''],['Предложенный рейс',220,''],['Ожидали, ₽',124,'registry-ui-number'],
          ['Предъявлено, ₽',132,'registry-ui-number'],['Разница, ₽',112,'registry-ui-number'],['Результат',220,''],
      ]); ?>
    </section>
    <div class="vitrine-catalog-toolbar" data-register-snapshot-container>
      <details>
        <summary>Рейсы в отправляемом реестре</summary>
        <?php $registerGrid('snapshot','Рейсы в отправляемом реестре',[
            ['Рейс',85,''],['Дата рейса',115,''],['КТК',145,''],['Ставка, ₽',115,'registry-ui-number'],
            ['Простой, ₽',115,'registry-ui-number'],['Перевес, ₽',115,'registry-ui-number'],
        ]); ?>
      </details>
    </div>
    <section aria-label="Документы от перевозчика">
      <div class="vitrine-catalog-toolbar" data-register-file-actions>
        <form class="vitrine-catalog-actions" enctype="multipart/form-data" data-register-upload>
          <label class="vitrine-tariff-edition"><span class="field-label">Файл</span>
            <input class="field-input" required type="file" name="document" accept=".zip,.xlsx,.xml,.pdf,.png,.jpeg,.jpg,.webp,.sig,.sgn"></label>
          <button type="submit" class="btn btn-secondary">Загрузить документ</button>
        </form>
        <button class="btn btn-secondary" type="button" data-register-diadoc>Выбрать из Диадока</button>
      </div>
      <div class="vitrine-catalog-toolbar" data-register-files hidden></div>
    </section>
    <section aria-label="Сверка с реестром" data-register-compare-section hidden>
      <form data-register-compare>
        <div class="vitrine-catalog-toolbar">
          <div class="vitrine-tariff-edition" data-register-intake-carrier-field hidden>
            <span class="field-label" id="carrier-invoice-intake-carrier">Перевозчик</span><div data-register-intake-carrier></div>
          </div>
          <div class="vitrine-tariff-edition" data-register-source-field><span class="field-label" id="carrier-register-file-label">Источник строк</span><div data-register-source></div></div>
          <label class="vitrine-tariff-edition"><span class="field-label">Номер счёта</span><input class="field-input" name="invoice" maxlength="160" size="13" required></label>
          <label class="vitrine-tariff-edition"><span class="field-label">Дата счёта</span><input class="field-input" name="invoiceDate" type="date" required></label>
          <label class="vitrine-tariff-edition"><span class="field-label">Итого по счёту, ₽</span><input class="field-input vitrine-money-input" name="total" inputmode="decimal" size="10" required></label>
          <label class="vitrine-tariff-edition" data-register-number-field><span class="field-label">Номер нашего реестра</span><input class="field-input" name="registerNumber" maxlength="40" size="11"></label>
          <label class="vitrine-tariff-edition"><input class="ui-checkbox" type="checkbox" name="scanReviewed"><span class="field-label">Данные и подпись на скане проверены</span></label>
          <button class="btn btn-secondary" type="button" data-register-save-header hidden>Сохранить реквизиты счёта</button>
        </div>
        <p class="vitrine-message vitrine-empty" data-register-invoice-conflict hidden></p>
        <div data-register-compare-editor>
        <p class="vitrine-message vitrine-empty" data-register-snapshot-source-note hidden>Для точного итога используются рейсы и суммы отправленного реестра.</p>
        <?php $registerGrid('incoming','Строки документа перевозчика для проверки',[
            ['№ строки реестра',119,''],['КТК',148,''],['Дата по документу',139,''],['Ставка, ₽',139,'registry-ui-number'],
            ['Простой и перевес, ₽',155,'registry-ui-number'],['Действие',123,''],
        ]); ?>
        <div class="vitrine-catalog-toolbar">
          <button class="btn btn-secondary" type="button" data-register-add-line>Добавить строку</button>
          <span class="cell-muted" role="status" data-register-incoming-limit hidden>Достигнут предел 500 строк. Уберите строку, чтобы добавить другую.</span>
          <div class="vitrine-grid-tools"><button class="btn btn-primary" type="submit">Сверить</button></div>
        </div>
        </div>
      </form>
    </section>
    <section aria-label="Оплата счёта" data-register-payments hidden>
      <div class="vitrine-catalog-toolbar">
        <button class="btn btn-secondary" type="button" data-register-load-payments>Показать оплату</button>
        <span data-register-payment-summary role="status"></span>
      </div>
      <?php $registerGrid('payment-rows','Распределённые платежи и совпадения из 1С',[
          ['Платёж',105,''],['Дата',112,''],['Назначение',245,''],['Сумма платежа, ₽',130,'registry-ui-number'],
          ['На этот счёт, ₽',125,'registry-ui-number'],['Нераспределено, ₽',132,'registry-ui-number'],['Результат',210,''],
      ]); ?>
    </section>
    </div>
  </section>
  <section class="vitrine-grid-region" data-register-adjustment-detail hidden aria-label="Карточка согласованного превышения">
    <div class="vitrine-catalog-toolbar">
      <button class="btn btn-secondary" type="button" data-register-adjustment-back>К списку превышений</button>
      <h1><strong data-register-adjustment-title></strong></h1>
      <a class="vitrine-cell-link" data-register-adjustment-original hidden>Открыть карточку счёта</a>
    </div>
    <div class="vitrine-catalog-toolbar" data-register-adjustment-decision></div>
    <?php $registerGrid('adjustment-rows','Ставки по рейсам',[
        ['Рейс',85,''],['Контейнер',148,''],['Дата загрузки',130,''],['Прежняя ставка',140,'registry-ui-number'],
        ['Новая ставка',140,'registry-ui-number'],['Разница',112,'registry-ui-number'],['Маржа до',132,'registry-ui-number'],
        ['Маржа после',132,'registry-ui-number'],['Изменение',130,''],
    ]); ?>
  </section>
  <dialog class="vitrine-status-dialog" data-register-dialog aria-labelledby="carrier-register-dialog-title">
    <form method="dialog">
      <header class="modal-head"><h2 class="modal-title" id="carrier-register-dialog-title"></h2>
        <button class="modal-close" type="submit" value="cancel" aria-label="Закрыть">×</button></header>
      <div class="modal-body" data-register-dialog-body></div>
      <footer class="modal-foot"><div class="modal-foot-actions">
        <button class="btn btn-primary" type="submit" value="confirm">Подтвердить</button>
        <button class="btn btn-secondary" type="submit" value="cancel" data-register-dialog-cancel>Отмена</button>
      </div></footer>
    </form>
  </dialog>
</section>
