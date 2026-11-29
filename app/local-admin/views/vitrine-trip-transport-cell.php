<div class="vitrine-cell-with-action"><span <?= $letter==='P' ? 'data-trip-driver-value' : 'data-trip-vehicle-value' ?>><?= $escape($value) ?></span><button
    class="vitrine-cell-icon" type="button" tabindex="-1" aria-haspopup="dialog" aria-keyshortcuts="Alt+Enter"
    <?php if ($tripTransportCard): ?>data-trip-transport-button aria-controls="trip-transport-dialog" aria-label="Транспорт рейса"
    <?php else: ?>data-trip-driver-button aria-label="Карточка водителя"<?= $value==='' ? ' hidden' : '' ?><?php endif; ?>><svg
    viewBox="0 0 24 24" width="17" height="17" fill="none" stroke="currentColor" stroke-width="1.75" stroke-linecap="round" stroke-linejoin="round" aria-hidden="true"><?php
    if ($letter==='P'): ?><circle cx="12" cy="7" r="4"/><path d="M4 21v-2a4 4 0 0 1 4-4h8a4 4 0 0 1 4 4v2"/><?php
    else: ?><path d="M2 17V6h12v11M14 9h4l4 4v4h-2M2 17h2m4 0h8"/><circle cx="6" cy="17" r="2"/><circle cx="18" cy="17" r="2"/><?php
    endif; ?></svg></button></div><?php
