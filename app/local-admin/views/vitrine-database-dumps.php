<?php
$group=$data['dumpGroup'];
$label=DATABASE_DUMP_GROUPS[$group];
?>
<div class="ip-reports-page">
<section class="vitrine-catalog-toolbar" aria-label="Дамп БД">
  <h1><strong>Дамп БД</strong></h1>
  <nav class="vitrine-catalog-actions" aria-label="Виды резервных копий">
    <?php foreach (DATABASE_DUMP_GROUPS as $key=>$name): ?>
      <?php if ($key==='daily'): ?><span class="cell-muted" aria-hidden="true">│</span><?php endif; ?>
      <a class="vitrine-tariff-back analytics-tab" href="<?= $escape($viewUrl('/system/database-dumps?group='.$key)) ?>"<?= $key===$group ? ' aria-current="page"' : '' ?>>
        <?php if ($key===$group): ?><strong><?= $escape($name) ?></strong><?php else: ?><?= $escape($name) ?><?php endif; ?>
      </a>
    <?php endforeach; ?>
  </nav>
</section>
<?php if (($_GET['unavailable']??null)==='1'): ?>
  <span hidden data-database-dump-unavailable></span>
<?php endif; ?>
<section class="panel-section" aria-label="<?= $escape($label) ?>">
  <div class="ws-scroll">
    <table class="ws-table" aria-label="<?= $escape($label) ?>">
      <thead><tr>
        <th scope="col"><?= $group==='hourly' ? 'Дата и время, МСК' : 'Дата, МСК' ?></th>
        <th scope="col">Размер</th>
        <th scope="col">Архив</th>
      </tr></thead>
      <tbody>
      <?php foreach ($data['dumps'] as $name=>$file):
          $date=$file['date']->format($group==='hourly' ? 'd.m.Y H:i:s' : 'd.m.Y');
          $download=$viewUrl('/system/database-dumps/download?'.http_build_query(['group'=>$group,'file'=>$name]));
          $size=$file['size']>=1048576
              ? number_format($file['size']/1048576,1,',',' ').' МБ'
              : number_format($file['size']/1024,1,',',' ').' КБ';
      ?>
        <tr>
          <td><?= $escape($date) ?></td>
          <td><?= $escape($size) ?></td>
          <td><a class="btn btn-secondary analytics-tab" href="<?= $escape($download) ?>"
              aria-label="<?= $escape('Скачать архив за '.$date) ?>">Скачать</a></td>
        </tr>
      <?php endforeach; ?>
      <?php if (!$data['dumps']): ?>
        <tr><td class="ws-empty" colspan="3">Копий пока нет.</td></tr>
      <?php endif; ?>
      </tbody>
    </table>
  </div>
</section>
</div>
