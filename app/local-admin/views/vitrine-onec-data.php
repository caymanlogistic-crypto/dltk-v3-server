<?php
declare(strict_types=1);
?>
<section class="vitrine-catalog-toolbar vitrine-avtovyvoz-toolbar" aria-label="Управление таблицей">
  <h1>Таблица: <strong>Данные 1С</strong></h1>
  <?php
    $connectionTabs=array_map(static fn(array $tab): string=>$tab[0],ONEC_DATA_TABS);
    $activeConnectionTab=$data['onecTab'];
    $connectionTabPath='onec_data_path';
    $dataTabsLabel='Данные 1С';
    require __DIR__.'/vitrine-connection-data-tabs.php';
  ?>
</section>
