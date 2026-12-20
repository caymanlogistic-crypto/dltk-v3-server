<?php
declare(strict_types=1);
$searchValue=workspace_carrier_register_search_query();
$connectionView=isset($diadocInvoiceTab);
$inboxLabel=$connectionView ? DIADOC_INVOICE_CONNECTION_TABS[$diadocInvoiceTab] : 'Полученные счета перевозчиков';
$inboxPath=!empty($diadocInvoiceInbox) ? '/incoming-invoices' : ($connectionView ? '/diadoc-invoices' : '/carrier-invoices');
$inboxTab=$connectionView ? $diadocInvoiceTab : 'incoming';
$endpoint=$connectionView ? '/api/diadoc-invoices?tab='.$inboxTab.(!empty($diadocInvoiceInbox) ? '&inbox=1' : '')
    : '/api/carrier-received-inbox';
$filter=!$connectionView && ($_GET['fromTrip']??null)==='1';
$document=!in_array($inboxTab,['sent','archive'],true) && array_key_exists('document',$_GET);
$connectionDetail=$connectionView && $document;
$documentId=filter_var($_GET['document']??null,FILTER_VALIDATE_INT,['options'=>['min_range'=>1]]);
$query=['tab'=>$inboxTab];
if ($searchValue!=='') $query['q']=$searchValue;
if ($filter) $query['fromTrip']='1';
if ($systemLayout) $query['layoutScope']='system';
$back=$query;
if (!empty($diadocInvoiceInbox) && in_array($_GET['filter']??null,['mine','different'],true)) $back['filter']=$_GET['filter'];
$before=filter_var($_GET['before']??null,FILTER_VALIDATE_INT,['options'=>['min_range'=>1]]);
if ($before) $back['before']=$before;
$toggle=$query;
if ($filter) unset($toggle['fromTrip']); else $toggle['fromTrip']='1';
$carrierInboxView=true;
require __DIR__.'/vitrine-hide-column-dialog.php';
?>
<section class="vitrine-grid-region" data-carrier-received-inbox
    data-endpoint="<?= $escape($viewUrl($endpoint)) ?>" data-inbox-tab="<?= $escape($inboxTab) ?>"
    data-page="<?= $escape($viewUrl($inboxPath)) ?>" data-reconciliation-page="<?= $escape($viewUrl('/carrier-invoices')) ?>"
    data-trip-page="<?= $escape($viewUrl('/vitrine')) ?>" aria-label="<?= $escape($inboxLabel) ?>">
  <?php if ($connectionView): ?>
  <?php require __DIR__.'/vitrine-diadoc-invoice-navigation.php'; ?>
  <?php else: ?>
  <section class="vitrine-catalog-toolbar vitrine-avtovyvoz-toolbar" aria-label="Виды Автовывоза">
    <h1>Таблица: <strong>Автовывоз</strong></h1>
    <?php require __DIR__.'/vitrine-trip-view-tabs.php'; ?>
  </section>
  <?php endif; ?>
  <?php if (!$connectionView || $connectionDetail): ?>
  <section class="vitrine-catalog-toolbar" aria-label="<?= $escape($inboxLabel) ?>">
    <?php if (!$connectionView): ?>
    <nav class="vitrine-catalog-actions" aria-label="Счета и реестры">
      <a class="vitrine-cell-link analytics-tab" href="<?= $escape($viewUrl('/carrier-invoices?tab=incoming')) ?>" aria-current="page"><strong>Полученные счета</strong></a>
      <a class="vitrine-cell-link analytics-tab" href="<?= $escape($viewUrl('/carrier-invoices?tab=invoices')) ?>">Счета</a>
      <a class="vitrine-cell-link analytics-tab" href="<?= $escape($viewUrl('/carrier-invoices?tab=registers')) ?>">Реестры</a>
      <?php if (workspace_role_matrix_can('trip.carrier-invoice-adjustments')): ?>
      <a class="vitrine-cell-link analytics-tab" href="<?= $escape($viewUrl('/carrier-invoices?tab=adjustments')) ?>">Согласованные превышения</a>
      <?php endif; ?>
    </nav>
    <?php endif; ?>
    <?php if ($document): ?>
    <a class="vitrine-cell-link analytics-tab" href="<?= $escape($viewUrl($inboxPath.'?'.http_build_query($back)).($documentId ? '#carrier-inbox-document-'.$documentId : '')) ?>">К полученным счетам</a>
    <?php else: ?>
    <form class="vitrine-catalog-search" method="get" action="<?= $escape($viewUrl($inboxPath)) ?>" data-carrier-inbox-search>
      <input type="hidden" name="tab" value="<?= $escape($inboxTab) ?>">
      <?php if ($systemLayout): ?><input type="hidden" name="layoutScope" value="system"><?php endif; ?>
      <?php if ($filter): ?><input type="hidden" name="fromTrip" value="1"><?php endif; ?>
      <?php $searchLabel=$connectionView ? 'Документ, поставщик или ИНН' : 'Документ, перевозчик или контейнер'; $searchProgress='Поиск…'; require __DIR__.'/vitrine-search-field.php'; ?>
      <button class="btn btn-secondary" type="submit">Найти</button>
      <?php if (!$connectionView): ?>
      <a class="btn <?= $filter ? 'btn-primary' : 'btn-secondary' ?> analytics-tab" data-carrier-inbox-cutoff
         href="<?= $escape($viewUrl('/carrier-invoices?'.http_build_query($toggle))) ?>">
        <?= $filter ? 'Показать все даты' : 'Рейсы с 09.12.2026' ?>
      </a>
      <?php endif; ?>
      <?php $settingsViewLabel=$connectionView ? $inboxLabel : 'Полученные счета'; require __DIR__.'/vitrine-grid-settings-button.php'; ?>
    </form>
    <?php endif; ?>
  </section>
  <?php endif; ?>
  <?php if ($document): ?>
  <section class="vitrine-catalog-toolbar" aria-label="Входящий документ">
    <h2 tabindex="-1" data-carrier-inbox-title>Входящий документ</h2>
    <span data-carrier-inbox-meta></span>
    <?php if (!$connectionView): ?>
    <div class="vitrine-grid-tools">
      <button class="btn btn-primary" type="button" data-carrier-inbox-recognize hidden>Распознать документ</button>
    </div>
    <?php endif; ?>
  </section>
  <div class="vitrine-message" data-carrier-inbox-message role="status" hidden></div>
  <div class="vitrine-catalog-toolbar" data-carrier-inbox-files hidden aria-label="Оригинал и приложения"></div>
  <?php if ($connectionView && $inboxTab==='carriers'): ?>
  <section class="vitrine-status-body" data-carrier-inbox-trip-reading hidden>
    <h3 data-carrier-inbox-trip-heading></h3>
    <?php require __DIR__.'/vitrine-diadoc-trip-dates.php'; ?>
  </section>
  <?php require __DIR__.'/vitrine-diadoc-invoice-services.php'; ?>
  <?php endif; ?>
  <?php if (!$connectionView): ?>
  <section class="table-card vitrine-table-card" aria-label="Возможные рейсы">
    <div class="table-scroll vitrine-table-scroll" tabindex="0" role="region" aria-label="Строки документа">
      <table class="table vitrine-table">
        <thead><tr><th scope="col">Строка</th><th scope="col">Контейнер</th><th scope="col">Дата по документу</th>
          <th scope="col">Возможный рейс</th><th scope="col">Результат</th></tr></thead>
        <tbody data-carrier-inbox-lines></tbody>
      </table>
    </div>
  </section>
  <?php endif; ?>
  <?php else: ?>
  <?php if ($filter): ?><p class="vitrine-message" role="status">Скрыты документы, которые относятся только к рейсам до 09.12.2026. Сомнительные связи остаются на проверке.</p><?php endif; ?>
  <div class="vitrine-message" data-carrier-inbox-message role="status" hidden></div>
  <?php require __DIR__.'/vitrine-table.php'; ?>
  <nav class="vitrine-catalog-toolbar" data-carrier-inbox-more hidden aria-label="Следующая страница">
    <a class="btn btn-secondary analytics-tab">Следующие документы</a>
  </nav>
  <?php endif; ?>
</section>
