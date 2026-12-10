<?php
declare(strict_types=1);
$connectionTabs=diadoc_data_tabs();
$activeConnectionTab=$data['diadocTab'];
$connectionTabPath='diadoc_data_path';
$dataTabsLabel=INTEGRATION_DIADOC_TITLE;
$selectedDocument=$catalogGrid['selectedRecord']??null;
?>
<section class="vitrine-catalog-toolbar vitrine-diadoc-toolbar" aria-label="Управление таблицей">
  <h1>Таблица: <strong><?= $escape($dataTabsLabel) ?></strong></h1>
  <?php if ($selectedDocument!==null):
      $downloadQuery='?'.http_build_query(['tab'=>$activeConnectionTab,'id'=>(int)$selectedDocument['id']]);
  ?>
    <a class="btn btn-secondary" href="<?= $escape($viewUrl('/diadoc-data/document'.$downloadQuery)) ?>">Скачать данные документа</a>
    <?php if ($selectedDocument['archive']): ?>
    <a class="btn btn-secondary" href="<?= $escape($viewUrl('/diadoc-data/archive'.$downloadQuery)) ?>">Скачать архив документа</a>
    <?php endif; ?>
  <?php endif; ?>
  <form class="vitrine-catalog-search" method="get" action="<?= $escape($viewUrl('/diadoc-data')) ?>">
    <input type="hidden" name="tab" value="<?= $escape($activeConnectionTab) ?>">
    <?php if ($systemLayout): ?><input type="hidden" name="layoutScope" value="system"><?php endif; ?>
    <input class="field-input" type="search" name="q" maxlength="160" value="<?= $escape($catalogGrid['search']) ?>"
           aria-label="Поиск по документам" placeholder="Номер, статус, участник или ID">
    <?php require __DIR__.'/vitrine-column-filter-reset.php'; ?>
    <?php require __DIR__.'/vitrine-export-button.php'; ?>
  </form>
  <?php require __DIR__.'/vitrine-connection-data-tabs.php'; ?>
</section>
<?php if (!empty($catalogGrid['notice'])): ?>
<section class="vitrine-message"><p><?= $escape($catalogGrid['notice']) ?></p></section>
<?php endif; ?>
