<?php
declare(strict_types=1);
require_once __DIR__.'/../src/WorkspaceDiadocInvoiceApproval.php';

$workingInbox=!empty($diadocInvoiceInbox);
$invoiceTabs=array_filter(DIADOC_INVOICE_CONNECTION_TABS,
    $workingInbox ? 'diadoc_invoice_inbox_tab_allowed' : 'diadoc_rate_tab_allowed',ARRAY_FILTER_USE_KEY);
$firstInvoiceTab=array_key_first($invoiceTabs);
$invoiceLayout=$systemLayout ? ['layoutScope'=>'system'] : [];
$categoryTab=in_array($diadocInvoiceTab,['carriers','terminals'],true);
$summaryHidden=$categoryTab && ($_GET['hidden']??null)==='1';
$invoicePage=$workingInbox ? '/incoming-invoices' : '/diadoc-invoices';
$workingInvoiceList=$workingInbox && $categoryTab && !$connectionDetail;
$filterEnabled=$workingInbox && (runtime_config()['DIADOC_INCOMING_INVOICE_WORKFLOW_V2']??'')==='1';
$uploadEnabled=false;
if ($workingInvoiceList) {
    require_once __DIR__.'/../src/WorkspaceManualInvoiceImport.php';
    $uploadEnabled=manual_invoice_upload_allowed() && manual_invoice_storage_ready();
}
$inboxMode=$_GET['filter']??'all';
$inboxMode=$filterEnabled && in_array($inboxMode,['all','mine','different'],true) ? $inboxMode : 'all';
$inboxModeQuery=$inboxMode==='all' ? [] : ['filter'=>$inboxMode];
$batchTransfer=$categoryTab && !$connectionDetail && !$summaryHidden && diadoc_invoice_catalog_uses_registry($workingInbox);
$batchRecall=$diadocInvoiceTab==='sent' && diadoc_rate_full_archive_allowed() && diadoc_invoice_recall_enabled();
$batchAction=$batchRecall ? 'recall-approval-batch' : ($batchTransfer ? 'approve-batch' : null);
$batchLabel=$batchRecall ? 'Вернуть с работы' : 'Передать в работу';
?>
<?php if ($workingInbox): ?>
<section class="vitrine-catalog-toolbar vitrine-avtovyvoz-toolbar" aria-label="Виды и настройки Автовывоза">
  <h1>Таблица: <strong>Автовывоз</strong></h1>
  <?php require __DIR__.'/vitrine-trip-view-tabs.php'; ?>
  <?php if ($workingInvoiceList && ($filterEnabled || $uploadEnabled)): ?>
  <div class="vitrine-catalog-search" data-incoming-invoice-tools>
    <?php if ($filterEnabled): ?>
    <div data-incoming-invoice-filter="<?= $escape($inboxMode) ?>"
         data-incoming-invoice-mine-label="<?= $diadocInvoiceTab==='terminals' ? 'Только мои терминалы' : 'Только мои перевозчики' ?>"></div>
    <?php endif; ?>
    <?php if ($uploadEnabled): ?>
    <button class="btn btn-primary" type="button" aria-haspopup="dialog" data-incoming-invoice-upload-open>Загрузить счёт</button>
    <?php endif; ?>
  </div>
  <?php endif; ?>
</section>
<?php endif; ?>
<section class="vitrine-catalog-toolbar vitrine-avtovyvoz-toolbar vitrine-diadoc-toolbar" aria-label="<?= $workingInbox ? 'Входящие счета' : 'Контур.Диадок — Счета' ?>">
  <div class="vitrine-catalog-actions">
    <?php if (!$workingInbox): ?>
    <h1>Таблица: <strong>Контур.Диадок — Счета</strong></h1>
    <?php endif; ?>
    <?php if ($categoryTab && !$connectionDetail && ($workingInbox || $summaryHidden)): ?>
    <a class="vitrine-tariff-back vitrine-cell-link" data-diadoc-summary-toggle<?= $summaryHidden ? '' : ' hidden' ?>
       href="<?= $escape($viewUrl($invoicePage.'?'.http_build_query(
           ['tab'=>$diadocInvoiceTab]+$invoiceLayout+$inboxModeQuery+($summaryHidden ? [] : ['hidden'=>'1'])))) ?>">
      <?= $summaryHidden ? 'Вернуться к сводке' : 'Скрытые счета' ?>
    </a>
    <?php endif; ?>
  </div>
  <nav class="vitrine-catalog-actions" aria-label="Полученные счета">
    <?php foreach ($invoiceTabs as $kind=>$label): ?>
      <?php if ($kind!==$firstInvoiceTab): ?><span class="cell-muted" aria-hidden="true">│</span><?php endif; ?>
      <span class="vitrine-catalog-actions">
        <a class="vitrine-tariff-back vitrine-cell-link analytics-tab" href="<?= $escape($viewUrl($invoicePage.'?'.http_build_query(['tab'=>$kind]+$invoiceLayout+$inboxModeQuery))) ?>"<?= $diadocInvoiceTab===$kind ? ' aria-current="page"' : '' ?>>
          <?php if ($diadocInvoiceTab===$kind): ?><strong><?php endif; ?><?= $escape($label) ?><?php if ($kind==='unclassified'): ?><span data-diadoc-invoice-pending-count></span><?php elseif ($kind==='sent'): ?><span data-diadoc-invoice-sent-count aria-live="polite"></span><?php endif; ?><?php if ($diadocInvoiceTab===$kind): ?></strong><?php endif; ?>
        </a>
        <?php if ($diadocInvoiceTab===$kind && !$connectionDetail): ?>
          <?php $settingsViewLabel=$label; require __DIR__.'/vitrine-grid-settings-button.php'; ?>
        <?php endif; ?>
      </span>
    <?php endforeach; ?>
  </nav>
  <?php if ($batchAction!==null): ?>
  <div class="vitrine-grid-tools">
    <button class="btn btn-primary" type="button" data-diadoc-batch-open aria-haspopup="dialog" disabled><?= $escape($batchLabel) ?></button>
  </div>
  <?php endif; ?>
</section>
<?php if ($uploadEnabled) require __DIR__.'/vitrine-incoming-invoice-upload.php'; ?>
<?php if ($batchAction!==null): ?>
<dialog class="vitrine-status-dialog" data-diadoc-batch="<?= $escape($batchAction) ?>" aria-labelledby="diadoc-batch-title">
  <form>
    <header class="modal-head">
      <h2 class="modal-title" id="diadoc-batch-title"><?= $batchRecall ? 'Вернуть счета с работы?' : 'Передать счета в работу?' ?></h2>
    </header>
    <div class="modal-body vitrine-status-body">
      <ul data-diadoc-batch-documents></ul>
      <div data-diadoc-batch-error hidden></div>
    </div>
    <footer class="modal-foot"><div class="modal-foot-actions">
      <button class="btn btn-secondary" type="button" data-diadoc-batch-cancel autofocus>Отмена</button>
      <button class="btn btn-primary" type="submit"><?= $escape($batchLabel) ?></button>
    </div></footer>
  </form>
</dialog>
<?php endif; ?>
<?php if (!$connectionDetail): ?>
<dialog class="vitrine-status-dialog<?= $diadocInvoiceTab==='unclassified' ? '' : ' vitrine-diadoc-services-dialog' ?>" data-diadoc-invoice-selector data-detail-key="<?= $diadocInvoiceTab==='terminals' ? 'id' : 'document' ?>"
        aria-labelledby="diadoc-invoice-selector-title">
  <header class="modal-head">
    <div>
      <h2 class="modal-title" id="diadoc-invoice-selector-title">Документы к счёту</h2>
      <span class="registry-ui-secondary" data-diadoc-preview-party hidden></span>
    </div>
    <form method="dialog"><button class="modal-close" type="submit" aria-label="Закрыть" autofocus>×</button></form>
  </header>
  <div class="modal-body vitrine-status-body">
    <div role="status" data-diadoc-preview-status></div>
    <button class="btn btn-secondary" type="button" data-diadoc-preview-retry hidden>Повторить загрузку</button>
    <div<?= $workingInbox ? ' class="vitrine-diadoc-invoice-summary ui-detail-card" data-diadoc-invoice-summary' : '' ?>>
      <div role="status" data-diadoc-workflow-status<?= $workingInbox ? '' : ' data-diadoc-revocation-only' ?> hidden>
        <strong data-diadoc-workflow-state></strong>
        <div class="registry-ui-secondary" data-diadoc-workflow-signature hidden></div>
        <div data-diadoc-workflow-block hidden></div>
        <div class="registry-ui-secondary" data-diadoc-workflow-comment hidden></div>
        <?php if (!$workingInbox): ?><div data-diadoc-workflow-payment hidden></div><?php endif; ?>
      </div>
      <?php if ($workingInbox): ?>
      <dl class="vitrine-diadoc-invoice-payment" data-diadoc-workflow-payment aria-live="polite" hidden>
        <div>
          <dt class="registry-ui-secondary">Оплачено</dt>
          <dd><span data-diadoc-workflow-paid></span><span class="vitrine-sr-only" data-diadoc-workflow-paid-status hidden>Оплачен</span></dd>
        </div>
        <div><dt class="registry-ui-secondary">Остаток</dt><dd data-diadoc-workflow-balance></dd></div>
      </dl>
      <?php endif; ?>
      <ul class="<?= $workingInbox ? 'vitrine-diadoc-invoice-files' : 'vitrine-status-list' ?>"
          data-diadoc-preview-files<?= $workingInbox ? ' role="list" aria-label="Оригиналы"' : '' ?> hidden></ul>
    </div>
    <?php if ($diadocInvoiceTab!=='unclassified') require __DIR__.'/vitrine-diadoc-invoice-services.php'; ?>
    <?php if ($diadocInvoiceTab==='carriers' || in_array($diadocInvoiceTab,DIADOC_INVOICE_OVERVIEW_TABS,true)): ?>
    <section data-diadoc-preview-trips hidden>
      <h3 data-diadoc-preview-trips-heading></h3>
      <?php require __DIR__.'/vitrine-diadoc-trip-dates.php'; ?>
    </section>
    <?php endif; ?>
  </div>
  <footer class="modal-foot vitrine-diadoc-preview-footer" data-diadoc-preview-footer hidden>
    <a class="vitrine-cell-link" data-diadoc-preview-archive>Скачать комплект Диадока</a>
    <?php if (!$workingInbox): ?>
    <a class="vitrine-cell-link" data-diadoc-preview-bundle hidden>Скачать счёт и реестр</a>
    <?php endif; ?>
    <?php if ($diadocInvoiceTab!=='unclassified'): ?>
    <button class="btn btn-secondary" type="button" data-diadoc-summary-cancel hidden>Отмена</button>
    <button class="btn btn-secondary" type="button" data-diadoc-summary-action hidden>Скрыть из сводки</button>
    <?php if ($workingInbox): ?>
    <a class="vitrine-cell-link" data-diadoc-revocation-document target="_blank" rel="noopener" hidden>Открыть счёт в Диадоке</a>
    <a class="vitrine-cell-link" data-diadoc-revocation-document target="_blank" rel="noopener" hidden>Открыть реестр в Диадоке</a>
    <button class="btn btn-danger" type="button" data-diadoc-workflow-action="revoke" hidden>Аннулировать в Диадоке</button>
    <button class="btn btn-danger" type="button" data-diadoc-workflow-action="reject" hidden>Отклонить в Диадоке</button>
    <button class="btn btn-primary" type="button" data-diadoc-workflow-action="escalate" hidden>Передать на согласование</button>
    <button class="btn btn-primary" type="button" data-diadoc-workflow-action="prepare" hidden>Подготовить к подписи</button>
    <button class="btn btn-primary" type="button" data-diadoc-workflow-action="approve" hidden>Согласовать</button>
    <button class="btn btn-primary btn-success" type="button" data-diadoc-rate-post hidden>Разнести</button>
    <?php else: ?>
    <button class="btn btn-secondary" type="button" data-diadoc-review-return-cancel hidden>Отмена</button>
    <button class="btn btn-primary btn-success" type="button" data-diadoc-invoice-approve hidden>Передать в работу</button>
    <?php endif; ?>
    <?php endif; ?>
  </footer>
</dialog>
<?php endif; ?>
<?php if ($workingInbox && !$connectionDetail): ?>
<dialog class="vitrine-status-dialog" data-diadoc-workflow-dialog aria-labelledby="diadoc-workflow-title">
  <form>
    <header class="modal-head">
      <h2 class="modal-title" id="diadoc-workflow-title" data-diadoc-workflow-title></h2>
    </header>
    <div class="modal-body vitrine-status-body">
      <p data-diadoc-workflow-document></p>
      <p data-diadoc-workflow-revocation-hint hidden>ЛК сохранит решение и покажет ссылки на документы. Предложение нужно подписать в Диадоке.</p>
      <label class="vitrine-editor-field-group" data-diadoc-workflow-reason hidden>
        <span class="field-label" data-diadoc-workflow-reason-label></span>
        <textarea class="field-input vitrine-editor-field" name="comment" rows="3" maxlength="1000"></textarea>
      </label>
      <p data-diadoc-workflow-error role="alert" hidden></p>
    </div>
    <footer class="modal-foot">
      <div class="modal-foot-actions">
        <button class="btn btn-secondary" type="button" data-diadoc-workflow-cancel autofocus>Отмена</button>
        <button class="btn btn-primary" type="submit" data-diadoc-workflow-confirm></button>
      </div>
    </footer>
  </form>
</dialog>
<?php endif; ?>
<?php if ($diadocInvoiceTab==='unclassified' && !$connectionDetail): ?>
<dialog class="vitrine-status-dialog" data-diadoc-invoice-decision aria-labelledby="diadoc-invoice-decision-title">
  <form>
    <header class="modal-head">
      <h2 class="modal-title" id="diadoc-invoice-decision-title">Решение по счёту</h2>
    </header>
    <div class="modal-body vitrine-status-body">
      <p data-decision-document></p>
      <span id="diadoc-invoice-decision-scope" data-decision-scope-label>Применить к</span>
      <div data-decision-options></div>
      <p data-decision-description></p>
      <p data-decision-error role="alert" hidden></p>
    </div>
    <footer class="modal-foot"><div class="modal-foot-actions">
      <button class="btn btn-secondary" type="button" data-decision-cancel>Отмена</button>
      <button class="btn btn-primary" type="submit" data-decision-save>Применить</button>
    </div></footer>
  </form>
</dialog>
<?php endif; ?>
