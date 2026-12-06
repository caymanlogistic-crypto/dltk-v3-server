<?php
declare(strict_types=1);
$quickCatalogLabel = $analyticsView ? 'Минимальная маржа' : 'Быстрое редактирование';
?>
<dialog class="vitrine-catalog-dialog vitrine-quick-catalog" data-vitrine-quick-catalog
        aria-label="<?= $escape($quickCatalogLabel) ?>"<?php if ($analyticsView): ?>
        data-analytics-margin-catalog="<?= $escape($viewUrl('/vitrine?catalog=entries&id='.$marginCatalogId.'&quickCatalog=marginRules')) ?>"<?php endif; ?>>
  <iframe title="<?= $escape($analyticsView ? $quickCatalogLabel : 'Справочник') ?>"></iframe>
  <footer class="modal-foot"><button type="button" class="btn btn-secondary" data-quick-close autofocus>Закрыть</button></footer>
</dialog>
