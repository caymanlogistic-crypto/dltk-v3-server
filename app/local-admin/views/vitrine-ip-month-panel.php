<?php
$dividerScope=['direction'=>'ip','report'=>$ipSelected,'part'=>'divider'];
if ($ipWidthScope==='system') $dividerScope['layoutScope']='system';
$ipInMonthPanel=true;
?>
<div class="analytics-panel-divider" data-ip-month-divider="<?= $escape(http_build_query($dividerScope)) ?>"
     data-ip-widths="<?= $escape(json_encode(workspace_analytics_width_preferences($dividerScope,null),JSON_THROW_ON_ERROR)) ?>"></div>
<aside id="analytics-panel" class="analytics-panel" aria-labelledby="analytics-panel-title">
  <header class="analytics-report-heading">
    <h2 id="analytics-panel-title" tabindex="-1"><?= $escape($monthPanelTitle) ?></h2>
    <a class="btn-toolbar" data-ip-month-close href="<?= $escape($ipUrl($ipSelected).'#ip-month-'.$ipPanelMonth) ?>">Закрыть</a>
  </header>
  <?php require __DIR__.'/'.$monthPanelView; ?>
</aside>
<?php $ipInMonthPanel=false; ?>
