<?php
declare(strict_types=1);
$integration=$row['integration'];
$field=$integration['fields'][$letter]??null;
$formId='integration-'.$integration['provider'];
?>
<td data-edit-cell data-column="<?= $escape($letter) ?>" data-label="<?= $escape($column['label']) ?>"
    data-row="<?= (int)$row['rowIndex'] ?>" data-kind="<?= in_array($letter,['B','C'],true) ? 'password' : 'text' ?>"
    data-readonly-cell="Изменения доступны через настройки интеграции." aria-readonly="true"
    <?= $field || in_array($letter,['E','F'],true) ? 'class="vitrine-control-cell"' : '' ?>
    <?= ($column['export']??true) ? '' : 'data-no-export' ?><?= ($column['copy']??true) ? '' : ' data-no-copy' ?><?= isset($initialColumnHidden[$letter]) ? ' hidden' : '' ?>
    tabindex="-1"><?php if ($letter==='A'): ?>
  <span data-integration-public-value><?= $escape($integration['title']) ?></span><button type="button" class="vitrine-cell-icon"
      data-integration-toggle data-directory-command-target="toggle" data-employee-access-indicator="<?= $integration['enabled'] ? 'active' : 'paused' ?>"
      aria-label="<?= $escape(($integration['enabled'] ? 'Отключить ' : 'Включить ').$integration['title']) ?>"
      aria-pressed="<?= $integration['enabled'] ? 'true' : 'false' ?>"><?php require __DIR__.'/vitrine-play-pause.php'; ?></button>
  <?php elseif ($field): [$key,$label]=$field;
      $passwordEyeField=$formId.'-'.$key;
      $passwordEyeLabel='Показать значение: '.$label;
      $passwordEyeInline=true; ?>
  <div class="auth-password vitrine-cell-controls" data-vitrine-embedded-field>
    <input class="field-input" type="password" id="<?= $escape($passwordEyeField) ?>" form="<?= $escape($formId) ?>"
           autocomplete="new-password" spellcheck="false" maxlength="256" data-integration-key="<?= $escape($key) ?>"
           data-directory-command-target="configure" aria-label="<?= $escape($integration['title'].': '.$label) ?>"
           data-integration-key-label="<?= $escape($label) ?>" placeholder="<?= $integration['saved'][$key] ? 'Сохранён' : 'Не задан' ?>">
    <?php require __DIR__.'/password-eye.php'; unset($passwordEyeInline,$passwordEyeLabel); ?>
  </div>
  <?php elseif ($letter==='D'): $description=$row['values'][$letter]; ?>
  <span data-integration-status data-integration-public-value role="status" title="<?= $escape($description) ?>"><?= $escape($description) ?></span>
  <?php elseif ($letter==='E'): ?>
  <div class="vitrine-cell-controls">
    <button type="button" class="btn btn-secondary" data-integration-check data-directory-command-target="check"
            <?= $integration['canCheck'] ? '' : ' disabled' ?>>Проверить</button>
  </div>
  <?php elseif ($letter==='F'): ?>
  <div class="vitrine-cell-controls">
    <button type="submit" form="<?= $escape($formId) ?>" class="btn btn-primary" data-integration-save disabled>Сохранить</button>
    <button type="reset" form="<?= $escape($formId) ?>" class="btn btn-secondary" data-integration-cancel disabled>Отмена</button>
  </div>
  <?php else: ?>—<?php endif; ?></td>
