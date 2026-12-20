<?php
require_once __DIR__.'/../src/WorkspaceManualInvoiceImport.php';
if (!manual_invoice_upload_allowed() || !manual_invoice_storage_ready()) return;
?>
<div class="vitrine-grid-tools">
  <button class="btn btn-primary" type="button" aria-haspopup="dialog" data-incoming-invoice-upload-open>Загрузить счёт</button>
</div>
<dialog class="vitrine-status-dialog" id="incoming-invoice-upload" aria-labelledby="incoming-invoice-upload-title"
        data-incoming-invoice-upload="<?= $escape($viewUrl('/api/incoming-invoice-files')) ?>">
  <form>
    <header class="modal-head">
      <h2 class="modal-title" id="incoming-invoice-upload-title">Загрузить входящий счёт</h2>
    </header>
    <div class="modal-body vitrine-status-body">
      <p id="incoming-invoice-upload-help">Приложите счёт и УПД или акт. Приложите реестр, если он указан в счёте.</p>
      <label class="req">Файлы комплекта
        <input class="field-input" type="file" name="files[]" multiple required autofocus accept=".pdf,.xml,.xlsx"
               aria-describedby="incoming-invoice-upload-help">
      </label>
      <p data-incoming-invoice-upload-result role="status" hidden></p>
    </div>
    <footer class="modal-foot"><div class="modal-foot-actions">
      <button class="btn btn-secondary" type="button" data-incoming-invoice-upload-cancel>Отмена</button>
      <button class="btn btn-primary" type="submit" disabled>Загрузить</button>
    </div></footer>
  </form>
</dialog>
<script defer src="<?= $escape($viewUrl('/assets/vitrine-incoming-invoice-upload.js?v=3')) ?>"></script>
