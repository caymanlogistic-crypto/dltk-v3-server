<?php
declare(strict_types=1);
$access = $row['employeeAccess'];
$tag = $access['editable'] ? 'button' : 'span';
$state = $access['paused'] ? 'paused' : 'active';
$label = $access['paused'] ? 'Доступ приостановлен' : 'Доступ активен';
if ($access['editable']) $label .= $access['paused'] ? '. Возобновить доступ' : '. Приостановить доступ';
?>
<span data-employee-name-value><?= $escape($displayValue) ?></span><<?= $tag ?> class="vitrine-cell-icon" data-employee-access-indicator="<?= $state ?>" aria-label="<?= $escape($label) ?>"<?= $access['editable'] ? ' type="button" aria-keyshortcuts="Alt+Enter"' : ' role="img"' ?>><?php require __DIR__.'/vitrine-play-pause.php'; ?></<?= $tag ?>>
