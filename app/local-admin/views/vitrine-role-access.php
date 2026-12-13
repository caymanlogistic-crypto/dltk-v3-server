<?php
declare(strict_types=1);
$roleMatrix=workspace_role_matrix_state();
$roleMatrixRoles=workspace_role_matrix_roles();
$roleMatrixSections=['menu'=>'Меню','actions'=>'Права'];
?>
<form class="vitrine-role-access" data-role-access data-version="<?= (int)$roleMatrix['version'] ?>" data-endpoint="<?= $escape($viewUrl('/api/system/role-access')) ?>">
  <section class="vitrine-catalog-toolbar">
    <h1>Права доступа</h1>
    <div class="vitrine-catalog-actions" role="tablist" aria-label="Настройки прав">
      <?php foreach ($roleMatrixSections as $key=>$label): ?>
      <button type="button" class="btn btn-secondary" role="tab" data-role-access-tab="<?= $escape($key) ?>"
        id="role-access-tab-<?= $escape($key) ?>" aria-controls="role-access-panel-<?= $escape($key) ?>"
        aria-selected="<?= $key==='menu'?'true':'false' ?>" tabindex="<?= $key==='menu'?0:-1 ?>"><?= $escape($label) ?></button>
      <?php endforeach; ?>
    </div>
  </section>
  <?php foreach (workspace_role_matrix_rows() as $section=>$groups): ?>
  <div class="vitrine-role-access-scroll" role="tabpanel" data-role-access-panel="<?= $escape($section) ?>"
    id="role-access-panel-<?= $escape($section) ?>" aria-labelledby="role-access-tab-<?= $escape($section) ?>"<?= $section==='menu'?'':' hidden' ?>>
    <table class="ws-table vitrine-role-access-table">
      <thead><tr>
        <th scope="col"><?= $section==='menu'?'Пункт меню':'Действие' ?></th>
        <?php foreach ($roleMatrixRoles as $roleName): ?><th scope="col"><?= $escape($roleName) ?></th><?php endforeach; ?>
      </tr></thead>
      <?php foreach ($groups as $group=>$rows): ?>
      <tbody>
      <tr class="vitrine-role-access-group"><th scope="rowgroup" colspan="<?= count($roleMatrixRoles)+1 ?>"><?= $escape($group) ?></th></tr>
      <?php foreach ($rows as $permission=>$definition): ?>
      <tr><th scope="row"><?= $escape($definition[0]) ?><?php if (isset($definition[2])): ?><small><?= $escape($definition[2]) ?></small><?php endif; ?></th>
        <?php foreach ($roleMatrixRoles as $role=>$roleName):
            $checked=workspace_role_matrix_value($permission,$role,$roleMatrix['overrides'])?'true':'false';
            $fixed=$permission==='account.logout' || workspace_role_matrix_billing_locked($permission,$role);
        ?>
        <td><button type="button" class="vitrine-role-access-check" role="checkbox" aria-checked="<?= $checked ?>"
          aria-label="<?= $escape($definition[0].' · '.$roleName) ?>" data-role="<?= $escape($role) ?>"
          data-permission="<?= $escape($permission) ?>"<?= $fixed?' disabled':'' ?>><span aria-hidden="true">×</span></button></td>
        <?php endforeach; ?>
      </tr>
      <?php endforeach; ?>
      </tbody>
      <?php endforeach; ?>
    </table>
  </div>
  <?php endforeach; ?>
  <div class="modal-foot">
    <button class="btn btn-secondary" type="reset" disabled>Отмена</button>
    <button class="btn btn-primary" type="submit" disabled>Сохранить</button>
  </div>
</form>
