<?php
declare(strict_types=1);
$tariffs=$terminalTariffs;
$terminalDirectoryQuery=workspace_terminal_tariff_directory_query((int)$catalogGrid['id']);
$selectedTerminal=$tariffs['terminalOptions'][$tariffs['terminal']]??'';
$priceSince=$tariffs['priceSince'] ? (new DateTimeImmutable($tariffs['priceSince']))->format('d.m.Y') : null;
$canDownload=$tariffs['canDownload'];
$excelUrl=$viewUrl('/api/vitrine/terminal-tariff-excel?'.http_build_query([
    'id'=>(int)$catalogGrid['id'],'tariffDate'=>$tariffs['date'],'tariffTerminal'=>$tariffs['terminal']]));
$visibleExcelUrl=$excelUrl.'&'.http_build_query([
    'visibleColumns'=>1,'tariffSheet'=>$tariffs['sheet'],'tariffQuery'=>$tariffs['query']]);
?>
<section class="vitrine-catalog-toolbar<?= $showTerminalViews ? ' vitrine-terminal-toolbar' : '' ?>" aria-label="Терминальные тарифы">
  <?php if ($showTerminalViews): ?>
  <div class="vitrine-terminal-heading">
    <h1>Справочник: <strong><?= $escape(WORKSPACE_TERMINAL_DIRECTORY_TITLE) ?></strong></h1>
    <?php if ($selectedTerminal!==''): ?>
    <p><?= $escape($selectedTerminal) ?><?php if ($priceSince!==null): ?> с
      <time datetime="<?= $escape($tariffs['priceSince']) ?>"><?= $escape($priceSince) ?></time><?php endif; ?></p>
    <?php endif; ?>
  </div>
  <?php require __DIR__.'/vitrine-terminal-views.php'; ?>
  <?php else: ?>
  <h1><?php if ($selectedTerminal!==''): ?>Тарифы терминала: <strong><?= $escape($selectedTerminal) ?></strong><?php if ($tariffs['priceSince']): ?>
    (действуют тарифы с <time datetime="<?= $escape($tariffs['priceSince']) ?>"><?= $escape($priceSince) ?></time>)<?php endif; ?>
    <?php else: ?><strong>Тарифы терминалов</strong><?php endif; ?></h1>
  <?php if ($selectedTerminal!==''): ?>
  <a class="vitrine-tariff-back" href="<?= $escape($viewUrl('/vitrine?'.http_build_query($terminalDirectoryQuery))) ?>">
    <svg aria-hidden="true" viewBox="0 0 24 24" width="16" height="16" fill="none" stroke="currentColor" stroke-width="2" stroke-linecap="round" stroke-linejoin="round"><path d="M19 12H5m7 7-7-7 7-7"/></svg>
    Вернуться в справочник терминалов
  </a>
  <?php endif; ?>
  <?php endif; ?>
  <form class="vitrine-catalog-search" method="get" action="<?= $escape($viewUrl('/vitrine')) ?>" data-terminal-tariff-filters
        data-terminal="<?= $escape($tariffs['terminal']) ?>">
    <?php foreach ($terminalDirectoryQuery as $name=>$value): ?>
    <input type="hidden" name="<?= $escape($name) ?>" value="<?= $escape($value) ?>">
    <?php endforeach; ?>
    <input type="hidden" name="tariffs" value="1">
    <?php if ($systemLayout): ?><input type="hidden" name="layoutScope" value="system"><?php endif; ?>
    <?php if ($tariffs['scope']): ?><input type="hidden" name="tariffScope" value="<?= (int)$tariffs['scope'] ?>"><?php endif; ?>
    <?php if (!$tariffs['scope'] && $tariffs['terminal']!==''): ?><input type="hidden" name="tariffTerminal" value="<?= $escape($tariffs['terminal']) ?>"><?php endif; ?>
    <?php if ($tariffs['sheet']!==''): ?><input type="hidden" name="tariffSheet" value="<?= $escape($tariffs['sheet']) ?>"><?php endif; ?>
    <input type="hidden" name="tariffDate" value="<?= $escape($tariffs['date']) ?>">
    <div class="vitrine-tariff-edition" data-tariff-edition data-selected="<?= $escape($tariffs['editionDate']) ?>"
         data-options="<?= $escape(wjson($tariffs['editionOptions'])) ?>">
      <span id="tariff-edition-label">На дату</span>
    </div>
    <input class="field-input" type="search" name="tariffQuery" maxlength="160" value="<?= $escape($tariffs['query']) ?>"
           aria-label="Услуга или условие" placeholder="Услуга или условие">
    <?php if ($tariffs['needsPrice']): $tariffExcelUrl=$excelUrl; $terminalPriceDialog=true; ?>
    <button class="btn btn-primary" type="button" data-terminal-price-open data-terminal-name="<?= $escape($selectedTerminal) ?>"
            aria-haspopup="dialog" aria-controls="terminal-price-import">Добавить тарифы</button>
    <?php endif; ?>
    <?php require __DIR__.'/vitrine-undo-button.php'; ?>
    <?php if ($canDownload && !$tariffs['needsPrice']): ?>
    <button class="btn btn-secondary btn-icon vitrine-excel-button" type="button" data-tariff-export="<?= $escape($visibleExcelUrl) ?>" aria-label="Скачать Excel">
      <svg aria-hidden="true" viewBox="0 0 24 24" width="16" height="16" fill="none" stroke="currentColor" stroke-width="2" stroke-linecap="round" stroke-linejoin="round">
        <path d="M12 3v12m-4-4 4 4 4-4M4 16v4h16v-4"/>
      </svg>
    </button>
    <?php if ($tariffs['canEdit']): $tariffExcelUrl=$excelUrl; ?>
    <button class="btn btn-secondary btn-icon vitrine-excel-button" type="button" data-directory-import aria-label="Загрузить Excel">
      <svg aria-hidden="true" viewBox="0 0 24 24" width="16" height="16" fill="none" stroke="currentColor" stroke-width="2" stroke-linecap="round" stroke-linejoin="round">
        <path d="M12 15V3m-4 4 4-4 4 4M4 16v4h16v-4"/>
      </svg>
    </button>
    <?php endif; ?>
    <?php endif; ?>
  </form>
</section>
<?php
if (isset($tariffExcelUrl)) require __DIR__.'/vitrine-directory-import.php';
$showDraftRows=false;
require __DIR__.'/vitrine-terminal-tariff-matrix.php';
if ($tariffs['canEditDiscount']) {
    $discountEditor=['catalogId'=>(int)$catalogGrid['id'],'today'=>workspace_terminal_tariff_today(),
        'directory'=>false,'options'=>[]];
    require __DIR__.'/vitrine-terminal-discount-dialog.php';
}
?>
