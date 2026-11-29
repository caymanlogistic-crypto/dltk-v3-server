<div class="vitrine-cell-with-action"><span data-trip-vehicle-value<?= !empty($column['tripVehicleDriver']) ? ' data-trip-vehicle-driver' : '' ?>><?= $escape($value) ?></span><button
    class="vitrine-cell-icon" type="button" tabindex="-1" aria-haspopup="dialog" aria-keyshortcuts="Alt+Enter"
    <?php if ($tripTransportCard && $row['rowIndex']<0): ?>data-trip-transport-button aria-controls="trip-transport-dialog" aria-label="Транспорт рейса"
    <?php elseif (!empty($column['tripDriverCard'])): ?>data-trip-driver-button data-trip-details-always aria-controls="trip-driver-dialog" aria-label="Данные рейса"<?= $row['rowIndex']<0 ? ' hidden' : '' ?>
    <?php else: ?>data-trip-driver-button aria-controls="trip-driver-dialog" aria-label="Карточка водителя"<?= $value==='' ? ' hidden' : '' ?><?php endif; ?>><svg
    viewBox="0 0 24 24" width="17" height="17" fill="none" stroke="currentColor" stroke-width="1.75" stroke-linecap="round" stroke-linejoin="round" aria-hidden="true"><path d="M2 17V6h12v11M14 9h4l4 4v4h-2M2 17h2m4 0h8"/><circle cx="6" cy="17" r="2"/><circle cx="18" cy="17" r="2"/></svg></button></div><?php
