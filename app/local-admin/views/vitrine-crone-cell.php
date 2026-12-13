<?php
declare(strict_types=1);
$job=$row['crone'];
$formId='crone-job-'.$job['key'];
$value=$row['values'][$letter]??'';
$integrationJob=!empty($job['integration']);
$stateField=($integrationJob ? ['D'=>'outcome'] : ['C'=>'next','D'=>'outcome','G'=>'last','H'=>'success'])[$letter]??null;
?>
<td data-edit-cell data-column="<?= $escape($letter) ?>" data-label="<?= $escape($column['label']) ?>"
    data-row="<?= (int)$row['rowIndex'] ?>" data-kind="text" data-readonly-cell="" aria-readonly="true"
    <?= in_array($letter,['B','E','F'],true) ? 'class="vitrine-control-cell"' : '' ?>
    <?= ($column['export']??true) ? '' : 'data-no-export' ?><?= ($column['copy']??true) ? '' : ' data-no-copy' ?>
    <?= isset($initialColumnHidden[$letter]) ? ' hidden' : '' ?> tabindex="-1">
  <?php if ($letter==='A'): ?>
  <span><?= $escape($job['title']) ?></span>
  <button type="button" class="vitrine-cell-icon" data-crone-toggle data-crone-control data-directory-command-target="toggle"
          data-employee-access-indicator="<?= $job['enabled'] ? 'active' : 'paused' ?>"
          aria-pressed="<?= $job['enabled'] ? 'true' : 'false' ?>"
          aria-label="<?= $escape(($job['enabled'] ? 'Отключить' : 'Включить').' автообновление · '.$job['title']) ?>"
          aria-keyshortcuts="Alt+Enter"><?php require __DIR__.'/vitrine-play-pause.php'; ?></button>
  <?php elseif ($letter==='B'): ?>
  <div class="vitrine-cell-controls" data-vitrine-embedded-field>
    <input class="field-input" type="number" name="minutes" min="1" max="1440" step="1" required
           data-crone-control data-directory-command-target="configure" form="<?= $escape($formId) ?>"
           value="<?= (int)$job['minutes'] ?>" aria-label="<?= $escape('Интервал, минут · '.$job['title']) ?>"
           aria-keyshortcuts="Alt+Enter">
    <?php if ($integrationJob): ?><span class="cell-muted" aria-hidden="true">мин.</span><?php endif; ?>
  </div>
  <?php elseif ($letter==='E'): ?>
  <div class="vitrine-cell-controls">
    <button type="button" class="btn btn-secondary" data-crone-run data-crone-control data-directory-command-target="run"
            aria-keyshortcuts="Alt+Enter"<?= $job['queued'] || $job['running'] ? ' disabled' : '' ?>>Запустить</button>
  </div>
  <?php elseif ($letter==='F'): ?>
  <form id="<?= $escape($formId) ?>" class="vitrine-cell-controls" method="post" novalidate
        data-crone-job="<?= $escape($job['key']) ?>" data-title="<?= $escape($job['title']) ?>"
        data-version="<?= (int)$job['version'] ?>" data-minutes="<?= (int)$job['minutes'] ?>"
        data-running="<?= $job['queued'] || $job['running'] ? 'true' : 'false' ?>"
        data-endpoint="<?= $escape(app_url_path('/api/system/crone?'.http_build_query(['job'=>$job['key']]))) ?>">
    <button class="btn btn-primary" type="submit" data-crone-control aria-keyshortcuts="Alt+Enter" disabled>Сохранить</button>
    <button class="btn btn-secondary" type="reset" data-crone-control disabled>Отмена</button>
  </form>
  <?php elseif ($stateField!==null): ?>
  <span data-crone-state="<?= $escape($stateField) ?>"
        <?= $letter==='D' ? ' role="status"' : '' ?>><?= $escape($value) ?></span>
  <?php else: ?>
  <span><?= $escape($value==='' ? '—' : $value) ?></span>
  <?php endif; ?>
</td>
