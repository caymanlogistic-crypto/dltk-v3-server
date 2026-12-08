<?php
declare(strict_types=1);
$dataPage=onec_data_page($_GET);
$amountColumn=$dataPage['tab']==='clients' ? null : array_key_last($dataPage['columns']);
$tabUrl=static function (string $tab,int $page=1,array $record=[]) use ($viewUrl): string {
    return $viewUrl('/onec-data?'.http_build_query(['tab'=>$tab,'page'=>$page]+$record,'','&',PHP_QUERY_RFC3986));
};
?>
<div class="vitrine-role-access">
  <section class="vitrine-catalog-toolbar">
    <h1>Данные 1С</h1>
    <nav class="vitrine-catalog-actions" aria-label="Данные 1С">
      <?php $first=true; foreach (ONEC_DATA_TABS as $tab=>[$label]): $selected=$dataPage['tab']===$tab; ?>
      <?php if (!$first): ?><span class="cell-muted" aria-hidden="true">│</span><?php endif; $first=false; ?>
      <a class="vitrine-tariff-back" href="<?= $escape($tabUrl($tab)) ?>"<?= $selected ? ' aria-current="page"' : '' ?>>
        <?php if ($selected): ?><strong><?= $escape($label) ?></strong><?php else: ?><?= $escape($label) ?><?php endif; ?>
      </a>
      <?php endforeach; ?>
    </nav>
  </section>
  <div class="vitrine-role-access-scroll">
    <?php if ($dataPage['detail']!==null): ?>
    <section class="panel-section" aria-labelledby="onec-record-title">
      <div class="vitrine-catalog-toolbar">
        <h2 class="section-title" id="onec-record-title">Запись 1С</h2>
        <a class="btn btn-secondary" href="<?= $escape($tabUrl($dataPage['tab'],$dataPage['page'])) ?>">Закрыть</a>
      </div>
      <div class="ws-scroll">
        <table class="ws-table" aria-labelledby="onec-record-title"><tbody>
          <?php foreach ($dataPage['detail'] as $label=>$value): ?>
          <tr><th scope="row"><?= $escape($label) ?></th><td><?= $escape(is_scalar($value) && !is_bool($value) ? $value : wjson($value)) ?></td></tr>
          <?php endforeach; ?>
        </tbody></table>
      </div>
    </section>
    <?php endif; ?>
    <div class="ws-scroll">
      <table class="ws-table registry-ui-table registry-ui-data" aria-label="<?= $escape($dataPage['title']) ?>">
        <thead><tr>
          <?php foreach ($dataPage['columns'] as $index=>$label): ?><th scope="col"<?= $index===$amountColumn ? ' class="registry-ui-number"' : '' ?>><?= $escape($label) ?></th><?php endforeach; ?>
          <th scope="col">Подробности</th>
        </tr></thead>
        <tbody>
          <?php foreach ($dataPage['rows'] as $record): ?>
          <tr>
            <?php foreach (onec_page_row_values($record,$dataPage['tab']) as $index=>$value): ?><td<?= $index===$amountColumn ? ' class="registry-ui-number"' : '' ?>><?= $escape($value) ?></td><?php endforeach; ?>
            <td><a class="btn btn-secondary" href="<?= $escape($tabUrl($dataPage['tab'],$dataPage['page'],['resource'=>$record['resource'],'record'=>$record['record_key']])) ?>#onec-record-title">Подробнее</a></td>
          </tr>
          <?php endforeach; ?>
        </tbody>
      </table>
      <?php if (!$dataPage['total']): ?><p class="ws-empty">Данных пока нет.</p><?php endif; ?>
    </div>
  </div>
  <nav class="ws-toolbar" aria-label="Страницы данных 1С">
    <?php if ($dataPage['page']>1): ?><a class="btn btn-secondary" href="<?= $escape($tabUrl($dataPage['tab'],$dataPage['page']-1)) ?>">Назад</a><?php endif; ?>
    <span>Записей <?= (int)$dataPage['total'] ?></span>
    <?php if ($dataPage['page']<$dataPage['lastPage']): ?><a class="btn btn-secondary" href="<?= $escape($tabUrl($dataPage['tab'],$dataPage['page']+1)) ?>">Далее</a><?php endif; ?>
  </nav>
</div>
