<?php
declare(strict_types=1);
$priceImport=!empty($terminalPriceDialog);
$tariffImport=$priceImport || isset($tariffExcelUrl);
$importId=$priceImport ? 'terminal-price-import' : 'directory-import';
?>
<dialog class="vitrine-catalog-dialog" id="<?= $importId ?>" data-directory-import-dialog
        <?= isset($tariffExcelUrl) ? 'data-tariff-excel="'.$escape($tariffExcelUrl).'"' : '' ?>
        <?= $priceImport ? 'data-terminal-price-dialog' : '' ?>
        aria-labelledby="<?= $importId ?>-title" aria-describedby="<?= $importId ?>-warning">
  <form class="vitrine-directory-import-form">
    <header class="modal-head">
      <h2 class="modal-title" id="<?= $importId ?>-title"><?php if ($priceImport): ?>Добавить прайс<span data-price-title></span><?php else: ?>Загрузка Excel<?php endif; ?></h2>
    </header>
    <div class="modal-body">
      <?php if ($priceImport): ?>
      <p id="<?= $importId ?>-warning">Единый шаблон — одна ставка для ГТД и ВТТ. Раздельный — своя ставка для каждого режима.</p>
      <div class="vitrine-catalog-actions">
        <button class="btn btn-secondary" type="button" data-price-template="unified">Скачать единый шаблон</button>
        <button class="btn btn-secondary" type="button" data-price-template="split">Скачать шаблон ГТД/ВТТ</button>
      </div>
      <?php endif; ?>
      <div class="vitrine-import-file">
        <input name="workbook" type="file" accept=".xlsx" hidden>
        <button class="btn btn-secondary" type="button" data-import-pick autofocus>Выбрать .xlsx</button>
        <span data-import-filename role="status">Файл не выбран</span>
      </div>
      <?php if ($tariffImport): ?>
      <label>Действуют с <input name="effectiveFrom" type="date" class="field-input" required></label>
      <?php if (!$priceImport): ?><p class="vitrine-import-warning" id="<?= $importId ?>-warning">Excel задаёт полную редакцию для каждого включённого терминала. Укажите положительные суммы или прочерки. Дата начала обязательна.</p><?php endif; ?>
      <?php else: ?>
      <p class="vitrine-import-warning" id="<?= $importId ?>-warning"><strong>Полная замена справочника.</strong> После подтверждения в активном списке будут только строки из Excel, в том же порядке. Остальные записи уйдут в архив.</p>
      <?php endif; ?>
      <?php if ($directory==='employees'): ?><p>Пароль для входа задаётся в карточке сотрудника.</p><?php endif; ?>
      <p data-import-result role="status" hidden></p>
    </div>
    <footer class="modal-foot">
      <button class="btn btn-primary" type="submit" data-import-submit disabled>Проверить файл</button>
      <button class="btn btn-secondary" type="button" data-import-close>Отмена</button>
    </footer>
  </form>
</dialog>
