<?php
declare(strict_types=1);
require __DIR__.'/vitrine-undo-button.php';
?>
<button class="btn btn-secondary btn-icon vitrine-excel-button" type="button" data-vitrine-export="<?= $escape($tripView!=='' ? WORKSPACE_TRIP_VIEW_LABELS[$tripView] : $currentTable['title']) ?>"
        <?php if (($currentTable['catalogKind']??null)==='carrier-register-template'): ?>
        data-carrier-register-template="<?= $escape($viewUrl('/api/vitrine/carrier-register-template?id='.$currentTable['catalogId'].(!empty($systemLayout) ? '&layoutScope=system' : ''))) ?>"
        <?= !empty($currentTable['carrierTemplate']) ? 'data-carrier-register-visible' : '' ?>
        <?php endif; ?>aria-label="Скачать Excel">
  <svg aria-hidden="true" viewBox="0 0 24 24" width="16" height="16" fill="none" stroke="currentColor" stroke-width="2" stroke-linecap="round" stroke-linejoin="round">
    <path d="M12 3v12m-4-4 4 4 4-4M4 16v4h16v-4"/>
  </svg>
</button>
