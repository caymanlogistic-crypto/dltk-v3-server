<?php
declare(strict_types=1);
$connectionTabs=KONTUR_DATA_TABS;
$activeConnectionTab=$data['konturTab'];
$connectionTabPath='kontur_data_path';
$dataTabsLabel=INTEGRATION_KONTUR_TITLE;
$selectedDocument=$catalogGrid['selectedRecord']??null;
?>
<section class="vitrine-catalog-toolbar vitrine-avtovyvoz-toolbar" aria-label="Управление таблицей">
  <h1>Таблица: <strong><?= $escape($dataTabsLabel) ?></strong></h1>
  <?php require __DIR__.'/vitrine-connection-data-tabs.php'; ?>
  <?php if ($selectedDocument!==null):
      $downloadQuery='?'.http_build_query(['tab'=>$activeConnectionTab,'id'=>(int)$selectedDocument['id']]);
  ?>
    <a class="btn btn-secondary" href="<?= $escape($viewUrl('/kontur-data/transportation'.$downloadQuery)) ?>">Скачать данные <?= $activeConnectionTab==='etrn' ? 'ЭТрН' : 'документа' ?></a>
    <?php if ($selectedDocument['archive']): ?>
    <a class="btn btn-secondary" href="<?= $escape($viewUrl('/kontur-data/archive'.$downloadQuery)) ?>">Скачать архив <?= $activeConnectionTab==='etrn' ? 'ЭТрН' : 'документа' ?></a>
    <?php endif; ?>
  <?php endif; ?>
  <?php if ($activeConnectionTab==='etrn' && $catalogGrid['hasOrganization']): ?>
    <a class="btn btn-secondary" href="<?= $escape($viewUrl('/kontur-data/organization')) ?>">Данные организации</a>
  <?php endif; ?>
  <form class="vitrine-catalog-search" method="get" action="<?= $escape($viewUrl('/kontur-data')) ?>">
    <input type="hidden" name="tab" value="<?= $escape($activeConnectionTab) ?>">
    <?php if ($systemLayout): ?><input type="hidden" name="layoutScope" value="system"><?php endif; ?>
    <input class="field-input" type="search" name="q" maxlength="160" value="<?= $escape($catalogGrid['search']) ?>"
           aria-label="Поиск по документам" placeholder="Номер, статус, участник или ID">
    <?php require __DIR__.'/vitrine-column-filter-reset.php'; ?>
    <?php require __DIR__.'/vitrine-export-button.php'; ?>
  </form>
</section>
<?php if (!empty($catalogGrid['notice'])): ?>
<section class="vitrine-message"><p><?= $escape($catalogGrid['notice']) ?></p></section>
<?php endif; ?>
