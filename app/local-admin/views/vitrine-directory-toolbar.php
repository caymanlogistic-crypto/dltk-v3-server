<?php
declare(strict_types=1);
$employeePage = $directory === 'employees';
$archive = $catalogGrid['archive'];
$edoPartyCard=($currentTable['catalogKind']??'')==='edo-counterparties';
$canUploadExcel = !$edoPartyCard && !$embeddedCatalog && $catalogGrid['canEdit'] && !$archive && workspace_directory_excel_supported($directory,$currentTable['catalogKind']??null);
$staffDirectory = ($currentTable['catalogKind'] ?? '') === 'managers';
$systemDirectoryRoute=$isIntegrationDirectory || $isCroneDirectory || $isDatabaseDumpDirectory;
$templateGrid=!empty($currentTable['carrierTemplate']);
$visibilityLabel = $staffDirectory ? 'Все сотрудники' : ($directory === 'clients' ? 'Все клиенты' : null);
$terminalAddressCard=$terminalView==='main' && workspace_catalog_shows_terminal_requisites('terminals-main');
$visibilityAria = $staffDirectory ? 'Фильтр сотрудников' : ($directory === 'clients' ? 'Фильтр клиентов' : 'Фильтр записей');
$searchPlaceholder = match ($directory) {
    'clients'=>'Клиент или менеджер',
    'contracts'=>'Контрагент, ИНН или договор',
    'employees'=>'ФИО, логин или роль',
    'integrations'=>'Интеграция или результат проверки',
    'crone'=>'Задание или результат запуска',
    'database-dumps'=>'Дата или размер',
    'roles'=>'Название роли',
    'entries','terminal-discounts'=>'Поиск по справочнику',
    default=>'Название статуса',
};
$searchLabel = $directory === 'clients' ? 'Поиск по клиенту, ИНН или менеджеру' : 'Поиск в справочнике';
$unloadClientName = !empty($catalogGrid['unloadPoints']) ? ($catalogGrid['clientFilter']['name']??null) : null;
$hasImportedDetails = $directory==='entries' && !empty($catalogGrid['hasDetails']);
$showImportedDetails = $hasImportedDetails && ($currentTable['catalogKind']??null)!=='terminals-main';
$showUnkeyedDetails = $hasImportedDetails && !empty($catalogGrid['unkeyedCount']);
?>
<section class="vitrine-catalog-toolbar<?= $showTerminalViews ? ' vitrine-terminal-toolbar' : ($isDatabaseDumpDirectory ? ' vitrine-avtovyvoz-toolbar' : '') ?>" aria-label="Управление справочником"<?= isset($catalogGrid['id']) ? ' data-catalog-id="'.(int)$catalogGrid['id'].'"' : '' ?>>
  <?php if ($showTerminalViews): ?>
  <h1>Справочник: <strong><?= $escape(WORKSPACE_TERMINAL_DIRECTORY_TITLE) ?></strong></h1>
  <?php require __DIR__.'/vitrine-terminal-views.php'; ?>
  <?php elseif ($unloadClientName!==null): ?>
  <h1><strong>Точки выгрузки: <?= $escape($unloadClientName) ?></strong></h1>
  <?php else: ?>
  <h1>Справочник: <strong><?= $escape($currentTable['title']) ?></strong><?php if ($visibilityLabel): ?> (<span data-directory-row-count><?= count($data['rowIds'] ?? []) ?></span>)<?php endif; ?></h1>
  <?php endif; ?>
  <?php if ($isDatabaseDumpDirectory) require __DIR__.'/vitrine-database-dumps.php';
      elseif (!$templateGrid && !$showTerminalViews) require __DIR__.'/vitrine-grid-settings-button.php'; ?>
  <?php if (($currentTable['catalogKind']??null)==='carrier-register-template' && !$templateGrid): ?>
  <a class="btn btn-secondary" href="<?= $escape($viewUrl('/vitrine?catalog=entries&id='.$catalogGrid['id'])) ?>">К шаблону</a>
  <?php endif; ?>
  <?php if (!empty($catalogGrid['clientFilter'])): ?>
  <?php if ($unloadClientName===null): ?><span>Клиент: <strong><?= $escape($catalogGrid['clientFilter']['name']) ?></strong></span><?php endif; ?>
  <?php if (!$embeddedCatalog):
      $directoryFilters=$archive ? '&archive=1' : (!empty($catalogGrid['showAll']) ? '&archive=all' : '');
      if ($systemLayout) $directoryFilters.='&layoutScope=system';
  ?>
  <a href="<?= $escape($viewUrl($directoryUrl.$directoryFilters)) ?>"><?= $directory==='clients' ? 'Сбросить выбор клиента' : 'Все точки выгрузки' ?></a>
  <?php endif; ?>
  <?php endif; ?>
  <form class="vitrine-catalog-search" method="get" action="<?= $escape($viewUrl($systemDirectoryRoute ? $directoryUrl : '/vitrine')) ?>">
    <?php if (!$systemDirectoryRoute): ?><input type="hidden" name="catalog" value="<?= $escape($directory) ?>"><?php endif; ?>
    <?php if ($isDatabaseDumpDirectory): ?><input type="hidden" name="group" value="<?= $escape($catalogGrid['dumpGroup']) ?>"><?php endif; ?>
    <?php if ($systemLayout): ?><input type="hidden" name="layoutScope" value="system"><?php endif; ?>
    <?php if (($currentTable['catalogKind']??null)==='carrier-register-template' && empty($currentTable['carrierTemplate'])): ?><input type="hidden" name="columns" value="1"><?php endif; ?>
    <?php if (in_array($directory,['entries','terminal-discounts'],true)): ?><input type="hidden" name="id" value="<?= (int)$catalogGrid['id'] ?>"><?php endif; ?>
    <?php if ($embeddedCatalog): ?><input type="hidden" name="quickCatalog" value="<?= $escape($_GET['quickCatalog']) ?>"><?php endif; ?>
    <?php if ($directory === 'flight-statuses'): ?><input type="hidden" name="table" value="<?= $escape($managementTable) ?>"><?php endif; ?>
    <?php if ($archive): ?><input type="hidden" name="archive" value="1"><?php endif; ?>
    <?php if (!empty($catalogGrid['showAll'])): ?><input type="hidden" name="archive" value="all"><?php endif; ?>
    <?php if (!empty($catalogGrid['clientFilter'])): ?><input type="hidden" name="client" value="<?= (int)$catalogGrid['clientFilter']['id'] ?>"><?php endif; ?>
    <?php if (!$templateGrid && !$systemDirectoryRoute && $directory!=='contracts') require __DIR__.'/vitrine-archive-filter.php'; ?>
    <?php if (!empty($catalogGrid['partyRoles'])): ?>
    <div class="vitrine-directory-visibility" data-party-role="<?= $escape($catalogGrid['partyRole']) ?>"
         data-party-roles="<?= $escape(wjson($catalogGrid['partyRoles'])) ?>"></div>
    <?php endif; ?>
    <?php if (!$templateGrid): ?>
    <input class="field-input" type="search" name="q" maxlength="160" value="<?= $escape($catalogGrid['search']) ?>"
           aria-label="<?= $escape($searchLabel) ?>" placeholder="<?= $escape($searchPlaceholder) ?>">
    <?php endif; ?>
    <?php require __DIR__.'/vitrine-column-filter-reset.php'; ?>
    <?php if (!$isCroneDirectory && !$isDatabaseDumpDirectory) require __DIR__.($embeddedCatalog || $edoPartyCard ? '/vitrine-undo-button.php' : '/vitrine-export-button.php'); ?>
    <?php if ($edoPartyCard && $catalogGrid['canEdit'] && !$archive): ?>
    <button class="btn btn-primary" type="button" data-edo-party-add disabled>Добавить</button>
    <?php endif; ?>
    <?php if ($catalogGrid['canEdit'] && !$archive && (!empty($catalogGrid['unloadPoints']) || $terminalAddressCard)): ?>
    <button class="btn btn-primary" type="button" data-directory-address-add disabled>Добавить</button>
    <?php endif; ?>
    <?php if ($canUploadExcel): ?>
    <button class="btn btn-secondary btn-icon vitrine-excel-button" type="button" data-directory-import
            aria-label="Загрузить Excel">
      <svg aria-hidden="true" viewBox="0 0 24 24" width="16" height="16" fill="none" stroke="currentColor" stroke-width="2" stroke-linecap="round" stroke-linejoin="round">
        <path d="M12 15V3m-4 4 4-4 4 4M4 16v4h16v-4"/>
      </svg>
    </button>
    <?php endif; ?>
  </form>
  <?php if ($catalogGrid['canEdit'] && !$archive && !empty($catalogGrid['syncLabel'])): ?>
  <button class="btn" type="button" id="client-catalog-sync"><?= $escape($catalogGrid['syncLabel']) ?></button>
  <?php endif; ?>
  <?php if ($showImportedDetails): ?>
  <button class="btn" type="button" data-directory-details>Реквизиты</button>
  <?php endif; ?>
  <?php if ($showUnkeyedDetails): ?>
  <button class="btn" type="button" data-directory-details data-unkeyed>Строки без названия (<?= (int)$catalogGrid['unkeyedCount'] ?>)</button>
  <?php endif; ?>
</section>
<?php if ($edoPartyCard): ?>
<?php require __DIR__.'/vitrine-edo-party-card.php'; ?>
<?php endif; ?>
<?php
if ($terminalDiscountDirectory['canEdit']??false) {
    $discountEditor=['catalogId'=>$terminalDiscountDirectory['catalogId'],'today'=>$terminalDiscountDirectory['today'],
        'directory'=>true,'options'=>$terminalDiscountDirectory['options']];
    require __DIR__.'/vitrine-terminal-discount-dialog.php';
}
?>
<?php if ($canUploadExcel) require __DIR__.'/vitrine-directory-import.php'; ?>
<?php if (($currentTable['catalogKind']??'')==='terminals-main' && $catalogGrid['canEdit'] && !$archive): ?>
<?php $terminalPriceDialog=true; require __DIR__.'/vitrine-directory-import.php'; unset($terminalPriceDialog); ?>
<?php endif; ?>
<?php if ($employeePage && !empty($catalogGrid['passwordEdit'])): ?>
<?php if (!empty($catalogGrid['passwordEye'])): ?>
<template id="vitrine-password-inline-eye">
  <?php $passwordEyeField='vitrine-editor-field'; $passwordEyeInline=true; require __DIR__.'/password-eye.php'; unset($passwordEyeInline); ?>
</template>
<?php endif; ?>
<template id="vitrine-password-actions">
  <button class="vitrine-cell-icon" type="button" data-password-save aria-label="Сохранить пароль"><svg viewBox="0 0 24 24" aria-hidden="true"><path d="m5 12 4 4L19 6"/></svg></button>
  <button class="vitrine-cell-icon" type="button" data-password-cancel aria-label="Отмена"><svg viewBox="0 0 24 24" aria-hidden="true"><path d="m6 6 12 12M18 6 6 18"/></svg></button>
</template>
<?php endif; ?>

<?php if ($showImportedDetails || $showUnkeyedDetails): ?>
<dialog class="vitrine-catalog-dialog" data-directory-details-dialog aria-labelledby="directory-details-title">
  <header class="modal-head"><h2 class="modal-title" id="directory-details-title">Реквизиты записи</h2></header>
  <div class="modal-body"></div>
  <footer class="modal-foot"><button class="btn btn-secondary" type="button" data-close autofocus>Закрыть</button></footer>
</dialog>
<?php endif; ?>

<?php if (!empty($catalogGrid['carrierFleet'])) require __DIR__.'/vitrine-carrier-fleet-dialog.php'; ?>
<?php if (!empty($catalogGrid['clientUnloadCatalog'])) require __DIR__.'/vitrine-client-unload-dialog.php'; ?>
<?php if (!empty($catalogGrid['clientUnloadCatalog']) || !empty($catalogGrid['unloadPoints']) || $terminalAddressCard) {
    require __DIR__.'/vitrine-directory-address-card.php';
} ?>
<?php if (!empty($catalogGrid['clientManagers']) || !empty($catalogGrid['carrierFleet'])) require __DIR__.'/vitrine-client-managers-dialog.php'; ?>
<?php if (!empty($catalogGrid['unloadPoints'])): ?>
<dialog class="vitrine-catalog-dialog vitrine-unload-contacts-dialog" id="unload-contacts-dialog" data-catalog-id="<?= (int)$catalogGrid['id'] ?>" aria-labelledby="unload-contacts-title">
  <form>
    <header class="modal-head"><h2 class="modal-title" id="unload-contacts-title">Контакты точки</h2></header>
    <div class="modal-body">
      <div data-unload-contact-list></div>
      <?php if ($canManageDirectory && !$archive): ?>
      <button class="btn btn-secondary" type="button" data-unload-contact-add>Добавить контакт</button>
      <?php endif; ?>
    </div>
    <footer class="modal-foot">
      <?php if ($canManageDirectory && !$archive): ?><button class="btn btn-primary" type="submit">Сохранить</button><?php endif; ?>
      <button class="btn btn-secondary" type="button" data-close>Закрыть</button>
    </footer>
  </form>
</dialog>
<?php endif; ?>
