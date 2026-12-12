<?php
declare(strict_types=1);
$billing=$data['billing'];
$params=['table'=>'vyvoz','tripView'=>'client-billing'];
$filters=array_filter(['billingClient'=>$billing['client'],'q'=>$billing['search']]);
$billingUrl=static fn(array $query): string=>$viewUrl('/vitrine?'.http_build_query($query,'','&',PHP_QUERY_RFC3986));
$labels=['Рейс','Дата загрузки','Контейнер','Клиент','Готовность','Сумма клиенту','Счёт 1С','Черновик Диадока'];
$diadocLabels=['ready'=>'Ожидает','pending'=>'Проверяем результат','rejected'=>'Ошибка сохранения','saved'=>'Сохранён'];
?>
<section class="vitrine-catalog-toolbar vitrine-avtovyvoz-toolbar" data-trip-billing-toolbar aria-label="Управление таблицей">
  <h1>Таблица: <strong><?= $escape($currentTable['title']) ?></strong></h1>
  <nav class="vitrine-catalog-actions" aria-label="Виды Автовывоза">
    <?php $first=true; foreach (WORKSPACE_TRIP_VIEW_LABELS as $view=>$label):
      if (!workspace_role_matrix_can(workspace_role_matrix_trip_view($view))) continue;
      $selected=$view==='client-billing';
    ?>
      <?php if (!$first): ?><span class="cell-muted" aria-hidden="true">│</span><?php endif; $first=false; ?>
      <a class="vitrine-tariff-back analytics-tab" href="<?= $escape($billingUrl(['table'=>'vyvoz','tripView'=>$view?:'main'])) ?>"
        <?= $selected ? 'aria-current="page"' : '' ?>><?= $selected ? '<strong>'.$escape($label).'</strong>' : $escape($label) ?></a>
    <?php endforeach; ?>
  </nav>
  <form class="vitrine-catalog-search" method="get" action="<?= $escape($viewUrl('/vitrine')) ?>" data-trip-billing-filter>
    <input type="hidden" name="table" value="vyvoz">
    <input type="hidden" name="tripView" value="client-billing">
    <label data-trip-billing-client>
      <span class="vitrine-sr-only">Клиент</span>
      <select class="field-input" name="billingClient" aria-label="Клиент">
        <option value="">Выберите клиента</option>
        <?php foreach ($billing['clients'] as $entry): ?>
        <option value="<?= (int)$entry['id'] ?>"<?= (int)$entry['id']===$billing['client'] ? ' selected' : '' ?>><?= $escape($entry['name']) ?></option>
        <?php endforeach; ?>
      </select>
    </label>
    <?php $searchValue=$billing['search']; $searchLabel='Рейс или контейнер'; $searchProgress='Обновляем список…';
      require __DIR__.'/vitrine-search-field.php'; ?>
    <?php if ($billing['canPrepare']): ?>
    <button class="btn btn-primary" type="button" data-trip-billing-prepare disabled>Подготовить черновик</button>
    <?php endif; ?>
  </form>
</section>
<div class="vitrine-grid-region" data-trip-billing data-client="<?= (int)$billing['client'] ?>"
  data-draft="<?= (int)$billing['draft'] ?>" data-actor="<?= (int)$currentUser['id'] ?>"
  data-grid-width="<?= $escape($gridWidth) ?>" data-grid-default-width="<?= $escape($defaultGridWidth) ?>">
  <section class="table-card vitrine-table-card" aria-label="Выставление клиентам">
    <div class="table-scroll vitrine-table-scroll" tabindex="0" role="region" aria-label="Таблица, прокрутка по горизонтали и вертикали">
      <table class="table vitrine-table" aria-label="Выставление клиентам">
        <thead><tr>
          <?php foreach ($labels as $index=>$label): ?>
          <th scope="col"<?= $index===0 ? ' class="vitrine-row-number"' : '' ?>><span class="vitrine-column-label"><?= $escape($label) ?></span></th>
          <?php endforeach; ?>
        </tr></thead>
        <tbody>
        <?php foreach ($billing['rows'] as $row): ?>
          <tr data-trip-billing-row="<?= (int)$row['id'] ?>">
            <th class="vitrine-row-number" scope="row">
              <?php if ($billing['canPrepare'] && $row['ready']): ?>
              <label class="checkbox-item">
                <input type="checkbox" data-billing-select value="<?= (int)$row['id'] ?>" aria-label="<?= $escape('Выбрать рейс '.$row['row']) ?>">
                <span class="checkbox-mark" aria-hidden="true"></span><?= (int)$row['row'] ?>
              </label>
              <?php else: ?><?= (int)$row['row'] ?><?php endif; ?>
            </th>
            <td><?= $escape($row['date'] ?: '—') ?></td>
            <td><?= $escape($row['container'] ?: '—') ?></td>
            <td><?= $escape($row['client']) ?></td>
            <td>
              <?= $escape($row['status']) ?>
              <?php if ($row['reason']): ?><small class="vitrine-trip-tariff-source"><?= $escape(implode(' · ',$row['reason'])) ?></small><?php endif; ?>
            </td>
            <td class="registry-ui-number"><?= $row['gross']===null ? '—' : $escape(workspace_trip_amount_label($row['gross']).' ₽') ?></td>
            <td>
              <?php foreach ($row['documents'] as $document): ?>
              <button type="button" class="vitrine-client-relations-cell" data-billing-open="<?= (int)$document['draft_id'] ?>"
                aria-haspopup="dialog" aria-controls="trip-client-billing-dialog"><?= $escape($document['onec_number'] ?: 'Черновик №'.$document['draft_id']) ?></button>
              <?php endforeach; ?>
              <?php foreach ($row['legacy'] as $number): ?>
              <a class="vitrine-tariff-back analytics-tab"
                href="<?= $escape($billingUrl(['table'=>'vyvoz','tripView'=>'counterparty-settlements','q'=>$row['row']])) ?>"><?= $escape($number) ?></a>
              <?php endforeach; ?>
              <?php if (!$row['documents'] && !$row['legacy']): ?>—<?php endif; ?>
            </td>
            <td><?php $issued=array_filter($row['documents'],static fn(array $item): bool=>$item['onec_status']==='saved'); ?>
              <?= $escape($issued ? implode(' · ',array_map(static fn(array $item): string=>$diadocLabels[$item['diadoc_status']],$issued)) : '—') ?></td>
          </tr>
        <?php endforeach; ?>
        <?php if (!$billing['rows']): ?><tr><td colspan="8"><?= $billing['client'] ? 'Рейсы не найдены.' : 'Выберите клиента для отбора рейсов.' ?></td></tr><?php endif; ?>
        </tbody>
      </table>
    </div>
  </section>
</div>
<?php if ($billing['next'] || $billing['before']): ?>
<nav class="vitrine-catalog-toolbar" aria-label="Страницы рейсов">
  <?php if ($billing['before']): ?><a class="btn btn-secondary analytics-tab" href="<?= $escape($billingUrl($params+$filters)) ?>">К последним</a><?php endif; ?>
  <?php if ($billing['next']): ?><a class="btn btn-secondary analytics-tab" href="<?= $escape($billingUrl($params+$filters+['before'=>$billing['next']])) ?>">Показать более ранние</a><?php endif; ?>
</nav>
<?php endif; ?>
<dialog class="vitrine-editor vitrine-catalog-dialog vitrine-trip-services-dialog" id="trip-client-billing-dialog"
  aria-labelledby="trip-client-billing-title">
  <form data-trip-services-form novalidate>
    <header class="modal-head">
      <h2 class="modal-title" id="trip-client-billing-title" tabindex="-1">Черновик счёта</h2>
    </header>
    <div class="modal-body">
      <div class="vitrine-invoice-party-fields" data-billing-requisites></div>
      <p data-billing-stage role="status" hidden></p>
      <div class="vitrine-client-relations-scroll" tabindex="0" role="region" aria-label="Строки счёта">
        <table class="vitrine-service-rates" aria-label="Услуги счёта">
          <colgroup><col><col class="vitrine-service-rate-column"><col class="vitrine-service-rate-column">
            <col class="vitrine-service-amount-column"><col class="vitrine-service-rate-column"><col class="vitrine-service-amount-column"></colgroup>
          <thead><tr>
            <?php foreach (['Услуга','Рейсы-источники','Количество','Цена без НДС','НДС','Сумма'] as $label): ?>
            <th scope="col"><?= $escape($label) ?></th>
            <?php endforeach; ?>
          </tr></thead>
          <tbody data-billing-lines></tbody>
        </table>
      </div>
    </div>
    <footer class="modal-foot">
      <div data-billing-totals role="status"></div>
      <div class="vitrine-catalog-actions vitrine-services-footer-actions">
        <button class="btn btn-secondary" type="button" data-billing-back>К отбору</button>
        <button class="btn btn-primary" type="submit" data-billing-primary>Выставить счёт</button>
        <button class="btn btn-secondary" type="button" data-billing-close>Закрыть</button>
      </div>
    </footer>
  </form>
</dialog>
<script type="application/json" id="trip-billing-vat-options"><?= json_encode(WORKSPACE_EXPENSE_VAT_OPTIONS,
    JSON_HEX_TAG|JSON_HEX_AMP|JSON_HEX_APOS|JSON_HEX_QUOT|JSON_THROW_ON_ERROR) ?></script>
