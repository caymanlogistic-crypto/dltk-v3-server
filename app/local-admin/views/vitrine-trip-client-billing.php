<?php
declare(strict_types=1);
$billing=$data['billing'];
$params=['table'=>'vyvoz','tripView'=>'client-billing'];
$filters=array_filter(['billingClient'=>$billing['client'],'q'=>$billing['search'],'billingGroup'=>$billing['group']]);
$billingUrl=static fn(array $query): string=>$viewUrl('/vitrine?'.http_build_query($query,'','&',PHP_QUERY_RFC3986));
$templateUrl=static fn(array $query): string=>$viewUrl('/accounting/invoice-templates?'.http_build_query($query,'','&',PHP_QUERY_RFC3986));
$labels=['A'=>TRIP_BILLING_COLUMNS['A']]+array_column($data['table']['columns'],'label','letter');
$serviceLabels=array_diff_key($labels,TRIP_BILLING_COLUMNS);
$amountPalette=array_column($data['palette'],'fill','name');
$amountColors=['issued'=>$amountPalette['Синий'],'paid'=>$amountPalette['Зелёный']];
$diadocLabels=['ready'=>'Ожидает','pending'=>'Проверяем результат','rejected'=>'Ошибка сохранения','saved'=>'Сохранён','recycled'=>'В корзине'];
?>
<section class="vitrine-catalog-toolbar vitrine-avtovyvoz-toolbar" data-billing-toolbar aria-label="Управление таблицей">
  <h1>Таблица: <strong><?= $escape($currentTable['title']) ?></strong></h1>
  <?php $tripViewQuery=['table'=>'vyvoz']+array_filter(['q'=>$billing['search']]); ?>
  <?php require __DIR__.'/vitrine-trip-view-tabs.php'; ?>
  <form class="vitrine-catalog-search" method="get" action="<?= $escape($viewUrl('/vitrine')) ?>" data-trip-billing-filter>
    <input type="hidden" name="table" value="vyvoz">
    <input type="hidden" name="tripView" value="client-billing">
    <?php if ($billing['group']==='terminal'): ?>
    <input type="hidden" name="billingGroup" value="terminal">
    <?php if ($billing['client']): ?>
    <input type="hidden" name="billingClient" value="<?= (int)$billing['client'] ?>">
    <?php endif; ?>
    <strong>Терминальные услуги</strong>
    <?php endif; ?>
    <?php if ($systemLayout): ?><input type="hidden" name="layoutScope" value="system"><?php endif; ?>
    <?php $searchValue=$billing['search']; $searchLabel=$billing['group'] ? 'Рейс или контейнер' : 'Название клиента'; $searchProgress='Обновляем список…';
      require __DIR__.'/vitrine-search-field.php'; ?>
    <?php if ($billing['canPrepare']): ?>
    <button class="btn btn-primary" type="button" data-trip-billing-prepare disabled>Подготовить черновик</button>
    <?php endif; ?>
  </form>
</section>
<?php if (!trip_billing_transport_enabled()): ?>
<p class="vitrine-message" role="status">Доступна подготовка счёта. Создание в 1С и сохранение черновика Диадока пока недоступны.</p>
<?php endif; ?>
<div class="vitrine-grid-region" data-trip-billing data-client="<?= (int)$billing['client'] ?>"
  data-draft="<?= (int)$billing['draft'] ?>" data-draft-client="<?= (int)$billing['draftClient'] ?>" data-actor="<?= (int)$currentUser['id'] ?>"
  data-billing-group="<?= $escape($billing['group']??'') ?>"
  data-grid-width="<?= $escape($gridWidth) ?>" data-grid-default-width="<?= $escape($defaultGridWidth) ?>">
  <section class="table-card vitrine-table-card" aria-label="Выставление счетов">
    <div class="table-scroll vitrine-table-scroll" tabindex="0" role="region" aria-label="Таблица, прокрутка по горизонтали и вертикали">
      <table class="table vitrine-table" aria-label="Выставление счетов" data-freeze-columns data-column-resize-keyboard
        data-original-columns="<?= $escape(implode(',',array_keys(array_slice($labels,1)))) ?>"
        <?php if ($initialLayout['widths']): ?>data-initial-widths="<?= $escape(wjson($initialLayout['widths'])) ?>"<?php endif; ?>>
        <colgroup><col class="vitrine-row-column"><?php foreach (array_slice($labels,1) as $letter=>$label): ?><col data-column="<?= $escape($letter) ?>"><?php endforeach; ?></colgroup>
        <thead><tr>
          <th scope="col" class="vitrine-row-number"><?= $escape($labels['A']) ?></th>
          <?php foreach (array_slice($labels,1) as $letter=>$label): ?>
          <th scope="col" data-column="<?= $escape($letter) ?>">
            <span class="vitrine-column-letter"><?= $escape($letter) ?></span>
            <div class="display-column-controls">
              <button type="button" class="display-column-hide" data-column-hide
                aria-label="<?= $escape('Скрыть столбец '.$label) ?>" aria-haspopup="dialog">
                <svg aria-hidden="true" viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="1.7" stroke-linecap="round" stroke-linejoin="round"><path d="m3 3 18 18M10.6 10.7a2 2 0 0 0 2.7 2.7M9.2 5.3a10.8 10.8 0 0 1 2.8-.4c6 0 10 7.1 10 7.1a17.4 17.4 0 0 1-2.7 3.4M6.3 6.3A18.3 18.3 0 0 0 2 12s4 7.1 10 7.1c1.6 0 3-.5 4.3-1.2"/></svg>
              </button>
              <button type="button" class="display-column-drag" data-column-drag
                aria-label="<?= $escape('Переместить столбец '.$label) ?>" aria-keyshortcuts="ArrowLeft ArrowRight">
                <?php require __DIR__.'/vitrine-drag-grip.php'; ?>
              </button>
              <button type="button" class="display-column-pin" data-column-pin aria-pressed="false"
                aria-label="<?= $escape('Закрепление столбца '.$label) ?>">
                <svg aria-hidden="true" viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="1.7" stroke-linecap="round" stroke-linejoin="round"><path d="M12 17v5m-7-5v-1a2 2 0 0 1 1.1-1.8l1.8-.9A2 2 0 0 0 9 11.5V6H8a2 2 0 0 1 0-4h8a2 2 0 0 1 0 4h-1v5.5a2 2 0 0 0 1.1 1.8l1.8.9A2 2 0 0 1 19 16v1z"/></svg>
              </button>
            </div>
            <span class="vitrine-column-label"><?= $escape($label) ?></span>
          </th>
          <?php endforeach; ?>
        </tr></thead>
        <tbody>
        <?php foreach ($billing['groups'] as $group): ?>
          <tr data-trip-date-divider data-billing-client-group="<?= (int)$group['id'] ?>">
            <td colspan="<?= count($labels) ?>"><span role="heading" aria-level="2"><?= $escape($group['name']) ?></span></td>
          </tr>
          <?php foreach ($group['rows'] as $row): ?>
          <tr data-trip-billing-row="<?= (int)$row['id'] ?>" data-billing-client="<?= (int)$group['id'] ?>" data-vitrine-row>
            <th class="vitrine-row-number" scope="row">
              <?php if ($billing['canPrepare'] && $row['ready']): ?>
              <label class="vitrine-billing-row-number">
                <input class="ui-checkbox" type="checkbox" data-billing-select value="<?= (int)$row['id'] ?>"
                  aria-label="<?= $escape('Выбрать рейс '.$row['row']) ?>">
                <span><?= (int)$row['row'] ?></span>
              </label>
              <?php else: ?>
              <span class="vitrine-billing-row-number"><span><?= (int)$row['row'] ?></span></span>
              <?php endif; ?>
            </th>
            <td data-column="B"><?= $escape($row['date'] ?: '—') ?></td>
            <td data-column="C"><?= $escape($row['container'] ?: '—') ?></td>
            <td data-column="D"><?= $escape($row['client']) ?></td>
            <td data-column="E" data-billing-readiness>
              <?php if (!$row['repairs'] && !$row['reason']): ?><?= $escape($row['status']) ?><?php endif; ?>
              <?php $templateRoute=$row['individual'] ? ['tab'=>'individual','client'=>(int)$group['id']] : ['tab'=>'base']; ?>
              <?php foreach ($row['repairs'] as $repair):
                  $action=$repair['action'];
                  $field=$repair['field'];
                  $message=$repair['message'];
                  $canRepair=$billing['canRepairTemplate'];
              ?>
                <?php if ($action==='trip' && $billing['canPrepare']):
                    $view=in_array($field,['BL','BO','BR','BM','BN','BP','BQ','BS','BT'],true) ? 'terminal-expenses' : 'main';
                    $query=['table'=>'vyvoz','q'=>$row['row'],'tripView'=>$view];
                    if ($view==='terminal-expenses') $query+=['tripExpensesAllColumns'=>1,'tripServiceColumns'=>1];
                    $href=$billingUrl($query).'#billing-trip-'.$row['row'].'-'.$field;
                ?>
                <a class="vitrine-cell-link" href="<?= $escape($href) ?>"><?= $escape($message) ?></a>
                <?php elseif ($canRepair && in_array($action,['requisites','service','template'],true)): ?>
                <button type="button" class="vitrine-client-relations-cell vitrine-cell-link" data-billing-repair="<?= $escape($action) ?>"
                  data-billing-repair-field="<?= $escape($field) ?>" data-billing-repair-product="<?= $escape($repair['product']??'') ?>"
                  data-billing-repair-reason="<?= $escape($message) ?>"
                  data-billing-template-url="<?= $escape($templateUrl($templateRoute)) ?>"
                  data-billing-client-url="<?= $escape($billingUrl(['catalog'=>'clients','q'=>$row['client']])) ?>"
                  aria-haspopup="dialog" aria-controls="trip-client-billing-repair"><?= $escape($action==='requisites' ? 'Исправить реквизиты' : $message) ?></button>
                <?php else: ?><span><?= $escape($message) ?></span><?php endif; ?>
              <?php endforeach; ?>
              <?php $handled=array_column($row['repairs'],'message'); ?>
              <?php foreach (array_diff($row['reason'],$handled) as $message): ?>
                <?php if (str_starts_with($message,'Для текста счёта заполните ')) continue; ?>
                <?php if ($row['status']==='Услуги зарезервированы' && $message==='Результат выставления счёта ещё проверяется'):
                  $pending=array_values(array_filter($row['documents'],static fn(array $item): bool=>$item['onec_status']==='pending'))[0]??null;
                  if ($pending): ?>
                    <button class="vitrine-client-relations-cell vitrine-cell-link" type="button" data-billing-open="<?= (int)$pending['draft_id'] ?>"
                      data-billing-open-client="<?= (int)$pending['draft_client_id'] ?>" aria-haspopup="dialog" aria-controls="trip-client-billing-dialog">Проверить счёт в 1С</button>
                  <?php else: ?><span><?= $escape($message) ?></span><?php endif; ?>
                <?php else: ?><span><?= $escape($message) ?></span><?php endif; ?>
              <?php endforeach; ?>
            </td>
            <td data-column="F" class="registry-ui-number"><?= $row['gross']===null ? '—' : $escape(workspace_trip_amount_label($row['gross']).' ₽') ?></td>
            <td data-column="G">
              <?php $bills=array_filter($row['documents'],static fn(array $item): bool=>empty($item['unnumbered'])); ?>
              <?php foreach ($bills as $document): ?>
              <button type="button" class="vitrine-client-relations-cell vitrine-cell-link" data-billing-open="<?= (int)$document['draft_id'] ?>"
                data-billing-open-client="<?= (int)$document['draft_client_id'] ?>"
                <?php if ($document['onec_status']==='pending'): ?>data-billing-reserved<?php endif; ?>
                <?php if ($document['onec_status']==='saved'): ?>data-billing-diadoc="<?= $escape($document['diadoc_status']) ?>"<?php endif; ?>
                aria-haspopup="dialog" aria-controls="trip-client-billing-dialog"><?= $escape($document['onec_number'] ?: 'Черновик №'.$document['draft_id']) ?></button>
              <?php endforeach; ?>
              <?php foreach ($row['legacy'] as $number): ?>
              <a class="vitrine-tariff-back analytics-tab"
                href="<?= $escape($billingUrl(['table'=>'vyvoz','tripView'=>'counterparty-settlements','q'=>$row['row']])) ?>"><?= $escape($number) ?></a>
              <?php endforeach; ?>
              <?php $historyNumbers=array_diff(array_unique(array_column($billing['historyInvoices'][$row['id']]??[],'number')),
                  $row['legacy'],array_column($bills,'onec_number')); ?>
              <?php foreach ($historyNumbers as $number): ?>
              <div><?= $escape($number) ?></div>
              <?php endforeach; ?>
              <?php if (!$bills && !$row['legacy'] && !$historyNumbers): ?>—<?php endif; ?>
            </td>
            <?php $issueDelays=$billing['issueDelays'][$row['id']]??[]; ?>
            <td data-column="I" class="registry-ui-number">
              <?php if (!$issueDelays): ?>—<?php endif; ?>
              <?php foreach ($issueDelays as $delay): ?>
              <div><?= count($issueDelays)>1 ? $escape($delay['number'].' · ') : '' ?><?= $delay['days']===null ? '—' : (int)$delay['days'] ?></div>
              <?php endforeach; ?>
            </td>
            <td data-column="H"><?php $issued=array_filter($row['documents'],static fn(array $item): bool=>$item['onec_status']==='saved'); ?>
              <?php $standalone=array_filter($row['documents'],static fn(array $item): bool=>!empty($item['unnumbered'])); ?>
              <?= $escape($issued ? implode(' · ',array_map(static fn(array $item): string=>$diadocLabels[$item['diadoc_status']],$issued)) : ($standalone ? '' : '—')) ?>
              <?php foreach ($standalone as $draft): ?>
              <button type="button" class="vitrine-client-relations-cell" data-billing-open="<?= (int)$draft['draft_id'] ?>"
                data-billing-open-client="<?= (int)$draft['draft_client_id'] ?>" data-billing-diadoc="<?= $escape($draft['diadoc_status']) ?>"
                aria-haspopup="dialog" aria-controls="trip-client-billing-dialog"><?= $escape($diadocLabels[$draft['diadoc_status']]) ?></button>
              <?php endforeach; ?>
            </td>
            <?php foreach ($serviceLabels as $letter=>$label):
                $amount=$row['serviceAmounts'][$letter]??0;
                $state=$billing['serviceInvoices'][$row['id']][$letter]??[];
                $color=$amountColors[$state['status']??'']??null;
                $statusLabel=match ($state['status']??null) {
                    'paid'=>'Оплачен', 'issued'=>'Выставлен', default=>null,
                };
            ?>
            <td data-column="<?= $escape($letter) ?>" class="registry-ui-number<?= $color ? ' has-status-color' : '' ?>"
              <?php if ($color): ?>data-status-color="<?= $escape($color) ?>"<?php endif; ?>>
              <?php if ($amount===0): ?>—
              <?php else: $amountLabel=workspace_trip_amount_label($amount).' ₽'; ?>
              <span class="inline-form" data-billing-toolbar>
                <button type="button" data-billing-amount-open
                  aria-haspopup="dialog" aria-controls="trip-client-billing-amount"
                  aria-label="<?= $escape($label.' · '.$amountLabel.($statusLabel ? ' · '.$statusLabel : '')) ?>"><?= $escape($amountLabel) ?></button>
              </span>
              <template>
                <p><?= $escape($label.' · '.$amountLabel) ?></p>
                <?php if (empty($state['invoices'])): ?><p>Счёт по этой услуге не подтверждён.</p><?php endif; ?>
                <?php foreach ($state['invoices']??[] as $invoice): ?>
                <section>
                  <strong><?= $escape('Счёт №'.$invoice['number'].($invoice['date'] ? ' от '.implode('.',array_reverse(explode('-',$invoice['date']))) : '')) ?></strong>
                  <?php if ($invoice['amount']!==$amount): ?>
                  <p><?= $escape('В счёте за услугу '.workspace_trip_amount_label($invoice['amount']).' ₽') ?></p>
                  <?php endif; ?>
                  <?php if ($invoice['total']!==null): ?>
                  <p><?= $escape('Сумма счёта '.workspace_trip_amount_label($invoice['total']).' ₽') ?></p>
                  <?php endif; ?>
                  <p><?= $escape(match (true) {
                      $invoice['removed']=>'Счёт в 1С больше не подтверждается.',
                      $invoice['paid']===null=>'Выставлен. Оплата не подтверждена.',
                      $invoice['paid']===$invoice['total']=>'Оплачен полностью',
                      default=>'Оплачен частично · '.workspace_trip_amount_label($invoice['paid']).' ₽',
                  }) ?></p>
                </section>
                <?php endforeach; ?>
              </template>
              <?php endif; ?>
            </td>
            <?php endforeach; ?>
          </tr>
          <?php endforeach; ?>
        <?php endforeach; ?>
        <?php if (!$billing['groups']): ?>
        <tr><td colspan="<?= count($labels) ?>"><?= $billing['group'] ? 'Нет подходящих рейсов.' : 'Нет рейсов для выставления счетов.' ?></td></tr>
        <?php endif; ?>
        </tbody>
      </table>
    </div>
  </section>
</div>
<dialog class="vitrine-status-dialog vitrine-catalog-dialog" id="trip-client-billing-amount" aria-labelledby="trip-client-billing-amount-title">
  <form method="dialog">
    <header class="modal-head"><h2 class="modal-title" id="trip-client-billing-amount-title">Данные счёта</h2></header>
    <div class="modal-body" data-billing-amount-details></div>
    <footer class="modal-foot" data-billing-toolbar><div class="modal-foot-actions">
      <button type="submit" class="btn btn-secondary" autofocus>Закрыть</button>
    </div></footer>
  </form>
</dialog>
<?php require __DIR__.'/vitrine-hide-column-dialog.php'; ?>
<?php if ($billing['group']): ?>
<nav class="vitrine-catalog-toolbar" aria-label="Страницы рейсов" data-trip-billing-pages<?= !$billing['next'] && !$billing['before'] ? ' hidden' : '' ?>>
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
      <div class="vitrine-invoice-party-fields" data-billing-invoice-date hidden>
        <label class="field"><span class="field-label">Дата счёта</span>
          <input class="field-input" id="trip-client-billing-date" inputmode="numeric" maxlength="10" required>
        </label>
      </div>
      <p data-billing-stage role="status" hidden></p>
      <?php if ($billing['canRepairTemplate']): ?>
        <a class="vitrine-cell-link" data-billing-template href="<?= $escape($templateUrl(['tab'=>'individual'])) ?>" hidden target="_blank" rel="noopener">Открыть шаблон счёта</a>
      <?php endif; ?>
      <div class="vitrine-invoice-party-fields" data-billing-group-choice hidden></div>
      <div class="vitrine-billing-progress" data-billing-progress hidden>
        <strong data-billing-operation role="status"></strong>
        <progress value="0" max="2" aria-label="Ход операции"></progress>
        <output data-billing-elapsed aria-label="Прошло времени"></output>
      </div>
      <div class="vitrine-client-relations-scroll" tabindex="0" role="region" aria-label="Строки счёта" data-billing-lines-scroll>
        <table class="vitrine-service-rates" aria-label="Услуги счёта">
          <colgroup>
            <col data-billing-selection-column hidden><col><col class="vitrine-billing-source-column">
            <col class="vitrine-service-rate-column"><col class="vitrine-service-amount-column">
            <col class="vitrine-service-rate-column"><col class="vitrine-service-amount-column">
          </colgroup>
          <thead><tr>
            <th scope="col" data-billing-selection-column hidden>В счёт</th>
            <?php foreach (['Услуга','Рейсы-источники','Количество','Цена без НДС','НДС','Сумма'] as $label): ?>
            <th scope="col"><?= $escape($label) ?></th>
            <?php endforeach; ?>
          </tr></thead>
          <tbody data-billing-lines></tbody>
        </table>
      </div>
      <details data-billing-manual hidden>
        <summary>Добавить ручную услугу из шаблона</summary>
        <div class="vitrine-invoice-party-fields" data-billing-manual-fields></div>
        <button class="btn btn-secondary" type="button" data-billing-manual-add>Добавить услугу</button>
      </details>
    </div>
    <footer class="modal-foot">
      <div class="vitrine-services-footer-actions" data-billing-result-actions hidden>
        <a class="btn btn-success-solid" data-billing-diadoc-pdf target="_blank" rel="noopener" hidden>Посмотреть счёт в Диадоке</a>
        <button class="btn btn-danger" type="button" data-billing-rollback hidden>Откатить счёт</button>
        <button class="btn btn-danger" type="button" data-billing-discard hidden aria-haspopup="dialog"
          aria-controls="trip-client-billing-discard">Удалить черновик</button>
      </div>
      <div data-billing-totals role="status"></div>
      <div class="vitrine-catalog-actions vitrine-services-footer-actions">
        <button class="btn btn-secondary" type="button" data-billing-back>К отбору</button>
        <button class="btn btn-secondary" type="button" data-billing-save hidden>Сохранить черновик</button>
        <button class="btn btn-primary" type="submit" data-billing-primary>Выставить счёт</button>
        <button class="btn btn-secondary" type="button" data-billing-close>Закрыть</button>
      </div>
    </footer>
  </form>
</dialog>
<dialog class="vitrine-status-dialog" id="trip-client-billing-discard" aria-labelledby="trip-client-billing-discard-title">
  <form method="dialog">
    <header class="modal-head"><h2 class="modal-title" id="trip-client-billing-discard-title">Удалить черновик?</h2></header>
    <div class="modal-body" data-billing-discard-description></div>
    <footer class="modal-foot"><div class="modal-foot-actions">
      <button class="btn btn-danger" type="submit">Удалить</button>
      <button class="btn btn-secondary" type="button" data-billing-discard-cancel autofocus>Отмена</button>
    </div></footer>
  </form>
</dialog>
<?php if ($billing['canRepairTemplate']): ?>
<dialog class="vitrine-status-dialog vitrine-catalog-dialog" id="trip-client-billing-repair" aria-labelledby="trip-client-billing-repair-title">
  <form novalidate>
    <header class="modal-head"><h2 class="modal-title" id="trip-client-billing-repair-title" tabindex="-1">Исправить счёт</h2></header>
    <div class="modal-body">
      <p data-billing-repair-reason></p>
      <div class="vitrine-invoice-party-fields" data-billing-repair-fields></div>
      <label class="checkbox-inline" data-billing-repair-replacement hidden>
        <input type="checkbox" class="ui-checkbox" data-billing-repair-confirm>
        <span data-billing-repair-replacement-text></span>
      </label>
      <a class="vitrine-cell-link" data-billing-repair-template hidden>Открыть шаблон счёта</a>
      <a class="vitrine-cell-link" data-billing-repair-client hidden>Проверить ИНН в карточке клиента</a>
      <a class="vitrine-cell-link" data-billing-repair-sync href="<?= $escape($viewUrl('/system/crone#crone-job-onec-sync')) ?>" hidden>Открыть синхронизацию с 1С</a>
    </div>
    <footer class="modal-foot"><div class="modal-foot-actions">
      <button type="submit" class="btn btn-primary" disabled>Сохранить</button>
      <button type="button" class="btn btn-secondary" data-billing-repair-close>Отмена</button>
    </div></footer>
  </form>
</dialog>
<?php endif; ?>
<script type="application/json" id="trip-billing-vat-options"><?= json_encode(WORKSPACE_EXPENSE_VAT_OPTIONS,
    JSON_HEX_TAG|JSON_HEX_AMP|JSON_HEX_APOS|JSON_HEX_QUOT|JSON_THROW_ON_ERROR) ?></script>
