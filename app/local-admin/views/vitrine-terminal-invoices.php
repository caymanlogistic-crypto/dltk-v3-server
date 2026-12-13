<?php
declare(strict_types=1);
if ($terminalReceivedView) {
    require __DIR__.'/vitrine-terminal-received.php';
    return;
}
$terminalDetail=isset($_GET['id']);
$searchValue=is_string($_GET['q']??null) ? mb_substr(trim($_GET['q']),0,160) : '';
$terminalAdmin=in_array('superadmin',workspace_current_role_codes(),true);
$backToReceived=$terminalAdmin && ($_GET['returnTo']??null)==='received';
$terminalQuery=$searchValue==='' ? [] : ['q'=>$searchValue];
if ($systemLayout) $terminalQuery['layoutScope']='system';
if ($backToReceived) {
    if (($_GET['current']??null)==='1') $terminalQuery['current']='1';
} else {
    $terminalQuery=['tab'=>'saved']+$terminalQuery;
    if ($terminalDetail && is_string($_GET['id'])) $terminalQuery['from']=$_GET['id'];
}
$terminalList='/terminal-invoices'.($terminalQuery ? '?'.http_build_query($terminalQuery) : '');
$tripViewQuery=['table'=>'vyvoz'];
if ($systemLayout) $tripViewQuery['layoutScope']='system';
$receivedList='/terminal-invoices'.($systemLayout ? '?layoutScope=system' : '');
require __DIR__.'/vitrine-hide-column-dialog.php';
?>
<section class="vitrine-grid-region" data-terminal-invoices data-page="<?= $escape($viewUrl('/terminal-invoices')) ?>"
    data-endpoint="<?= $escape($viewUrl('/api/terminal-invoices')) ?>" aria-label="Счета терминалов">
  <section class="vitrine-catalog-toolbar vitrine-avtovyvoz-toolbar" aria-label="Виды и настройки Автовывоза">
    <h1>Таблица: <strong>Автовывоз</strong></h1>
    <?php require __DIR__.'/vitrine-trip-view-tabs.php'; ?>
    <?php if (!$terminalDetail): ?>
    <form class="vitrine-catalog-search" method="get" action="<?= $escape($viewUrl('/terminal-invoices')) ?>" data-terminal-invoice-search data-terminal-invoice-tools>
      <input type="hidden" name="tab" value="saved">
      <?php if ($systemLayout): ?><input type="hidden" name="layoutScope" value="system"><?php endif; ?>
      <?php $searchLabel='Номер счёта или терминал'; $searchProgress='Поиск счетов…'; require __DIR__.'/vitrine-search-field.php'; ?>
      <?php $settingsViewLabel=$currentTable['title']; require __DIR__.'/vitrine-grid-settings-button.php'; ?>
    </form>
    <?php endif; ?>
  </section>
  <?php if (!$terminalDetail && $terminalAdmin): ?>
  <section class="vitrine-catalog-toolbar" aria-label="Сверка счетов терминалов">
    <a class="btn btn-secondary" href="<?= $escape($viewUrl($receivedList)) ?>">Входящие из Диадока</a>
  </section>
  <?php endif; ?>
  <?php if ($terminalDetail): ?>
  <section class="vitrine-catalog-toolbar" aria-label="Карточка счёта терминала">
    <a class="vitrine-cell-link" href="<?= $escape($viewUrl($terminalList)) ?>">К списку счетов</a>
    <h2 tabindex="-1" data-terminal-invoice-title>Счёт терминала</h2>
    <span data-terminal-invoice-meta></span>
    <div class="vitrine-grid-tools">
      <?php $settingsViewLabel=$currentTable['title']; require __DIR__.'/vitrine-grid-settings-button.php'; ?>
      <button class="btn btn-primary" type="button" data-terminal-invoice-approve hidden>Согласовать счёт</button>
    </div>
  </section>
  <div class="vitrine-catalog-toolbar" data-terminal-invoice-comparison hidden>
    <strong data-terminal-invoice-status></strong>
    <span data-terminal-invoice-totals></span>
    <span role="status" data-terminal-invoice-reason></span>
  </div>
  <div class="vitrine-catalog-toolbar" data-terminal-invoice-files hidden aria-label="Оригинал и приложения"></div>
  <?php endif; ?>
  <div class="vitrine-message" data-terminal-invoice-error role="alert" hidden>
    <span data-terminal-invoice-error-text></span>
    <button class="btn btn-secondary" type="button" data-terminal-invoice-retry>Повторить загрузку</button>
  </div>
  <?php require __DIR__.'/vitrine-table.php'; ?>
  <?php if (!$terminalDetail): ?>
  <div class="vitrine-catalog-toolbar" data-terminal-invoice-pagination hidden>
    <button class="btn btn-secondary" type="button" data-terminal-invoice-more>Показать ещё счета</button>
  </div>
  <?php endif; ?>
  <?php if ($terminalDetail): ?>
  <dialog class="vitrine-status-dialog" data-terminal-invoice-dialog aria-labelledby="terminal-invoice-dialog-title">
    <form method="dialog" data-terminal-invoice-dialog-form>
      <header class="modal-head">
        <h2 class="modal-title" id="terminal-invoice-dialog-title"></h2>
        <button class="modal-close" type="submit" value="cancel" aria-label="Закрыть">×</button>
      </header>
      <div class="modal-body" data-terminal-invoice-dialog-body></div>
      <footer class="modal-foot"><div class="modal-foot-actions">
        <button class="btn btn-primary" type="submit" value="confirm">Подтвердить</button>
        <button class="btn btn-secondary" type="submit" value="cancel">Отмена</button>
      </div></footer>
    </form>
  </dialog>
  <?php endif; ?>
</section>
