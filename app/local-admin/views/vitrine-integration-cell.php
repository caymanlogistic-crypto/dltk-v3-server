<?php
declare(strict_types=1);
$integration=$row['integration'];
$field=$integration['fields'][$letter]??null;
$formId='integration-'.$integration['provider'];
?>
<td data-edit-cell data-column="<?= $escape($letter) ?>" data-label="<?= $escape($column['label']) ?>"
    data-row="<?= (int)$row['rowIndex'] ?>" data-kind="<?= in_array($letter,['B','C'],true) ? 'password' : 'text' ?>"
    data-readonly-cell="Изменения доступны через настройки интеграции." aria-readonly="true"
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
  <div class="auth-password" data-vitrine-embedded-field>
    <input class="field-input" type="password" id="<?= $escape($passwordEyeField) ?>" form="<?= $escape($formId) ?>"
           autocomplete="new-password" spellcheck="false" maxlength="256" data-integration-key="<?= $escape($key) ?>"
           data-directory-command-target="configure" aria-label="<?= $escape($integration['title'].': '.$label) ?>"
           data-integration-key-label="<?= $escape($label) ?>" placeholder="<?= $integration['saved'][$key] ? 'Сохранён' : 'Не задан' ?>">
    <?php require __DIR__.'/password-eye.php'; unset($passwordEyeInline,$passwordEyeLabel); ?>
  </div>
  <?php elseif ($letter==='D'): $description=$row['values'][$letter]; ?>
  <span data-integration-status data-integration-public-value role="status" title="<?= $escape($description) ?>"><?= $escape($description) ?></span>
  <?php elseif ($letter==='E'): ?>
  <button type="button" class="btn btn-secondary" data-integration-check data-directory-command-target="check"
          <?= $integration['canCheck'] ? '' : ' disabled' ?>>Проверить</button>
  <?php if ($integration['provider']==='onec-demo'): ?>
  <a class="btn btn-secondary" data-integration-journal href="<?= $escape(app_url_path('/workspace?section=connections')) ?>"
     aria-label="Журнал подключений" title="Журнал подключений">
    <svg width="16" height="16" viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="1.6"
         stroke-linecap="round" stroke-linejoin="round" aria-hidden="true"><circle cx="12" cy="12" r="9"/><path d="M12 7v5l3 2"/></svg>
  </a>
  <?php endif; ?>
  <?php elseif ($letter==='F'): ?>
  <button type="submit" form="<?= $escape($formId) ?>" class="btn btn-primary" data-integration-save disabled>Сохранить</button>
  <button type="reset" form="<?= $escape($formId) ?>" class="btn btn-secondary" data-integration-cancel disabled>Отмена</button>
  <?php else: ?>—<?php endif; ?></td>
