<?php
declare(strict_types=1);
?>
<div id="directory-row-menu" class="ctx-menu vitrine-directory-row-menu" data-directory-row-actions<?= $rowArchive ? ' data-archive' : '' ?> role="menu" aria-label="Действия со строкой" tabindex="-1" hidden>
  <?php if ($canUseClientInvoice): ?>
  <button class="ctx-item" type="button" role="menuitem" data-directory-client-invoice aria-haspopup="dialog" aria-controls="client-invoice-dialog">Шаблон счёта</button>
  <?php endif; ?>
  <?php if ($canManageDiscountRows): ?>
  <button class="ctx-item" type="button" role="menuitem" data-directory-command="edit-discount">Редактировать</button>
  <button class="ctx-item is-danger" type="button" role="menuitem" data-discount-row-change hidden>Снять скидку</button>
  <?php endif; ?>
  <?php if ($isIntegrationDirectory || $isCroneDirectory): ?>
  <button class="ctx-item" type="button" role="menuitem" data-directory-command="configure">Настроить</button>
  <?php if ($isCroneDirectory): ?>
  <button class="ctx-item" type="button" role="menuitem" data-directory-command="run">Запустить</button>
  <button class="ctx-item" type="button" role="menuitem" data-directory-command="toggle">Изменить автообновление</button>
  <?php else: ?>
  <button class="ctx-item" type="button" role="menuitem" data-directory-command="check">Проверить</button>
  <button class="ctx-item" type="button" role="menuitem" data-directory-command="toggle">Изменить подключение</button>
  <?php endif; ?>
  <?php endif; ?>
  <?php if ($rowRelatedLabel): ?>
  <a class="ctx-item" role="menuitem" data-directory-related hidden><?= $escape($rowRelatedLabel) ?></a>
  <?php endif; ?>
  <?php if ($tripRowMenu['archiveToggle']??$canManageRows): ?>
  <button class="ctx-item" type="button" role="menuitem" data-directory-archive-toggle></button>
  <?php endif; ?>
  <?php if (!empty($tripRowMenu['grey'])): ?>
  <button class="ctx-item" type="button" role="menuitem" data-trip-row-grey-toggle hidden>Закрасить строку серым</button>
  <?php endif; ?>
  <?php if ($tripRowMenu['delete']??$canDeleteRows): ?>
  <button class="ctx-item is-danger" type="button" role="menuitem" data-directory-delete>Удалить строку</button>
  <?php endif; ?>
</div>
