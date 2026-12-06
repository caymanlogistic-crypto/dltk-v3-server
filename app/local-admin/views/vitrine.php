<?php
declare(strict_types=1);
$escape = static fn(mixed $value): string => htmlspecialchars((string)$value, ENT_QUOTES | ENT_SUBSTITUTE, 'UTF-8');
$vitrineStylesheet = static function(): void {
?>
  <link rel="stylesheet" href="<?= htmlspecialchars(app_url_path('/assets/vitrine.css?v=trip-transport-add-fleet&ticket-workflow=3&trip-driver-full-form=1&activity-day-chart=1&role-access=1&nav-overflow=1&unload-contact-count=1&dropoff-release=1&ticket-attachments=1&transport-statuses=3&display-scope-menu=2&margin-override=1&international-day-band=3&order-row-grey=1'),ENT_QUOTES,'UTF-8') ?>">
<?php
};
if (isset($tabRetryUrl) || isset($vitrinePageMessage)) {
    require __DIR__.'/vitrine-tab-passive.php';
    return;
}
if (!empty($diagnosticsReportView)) {
    require __DIR__.'/diagnostics.php';
    return;
}
$currentUser=workspace_current_user();
$directory = $directory ?? null;
$isIntegrationDirectory = $directory==='integrations';
$clientCatalog = $directory === 'clients';
$catalogGrid = $data['catalogGrid'] ?? null;
$terminalTariffs = $data['terminalTariffs'] ?? null;
$terminalDiscountDirectory = $data['terminalDiscountDirectory'] ?? null;
$canManageDiscountRows = !empty($terminalDiscountDirectory['canEdit']);
$canManageDirectory = $catalogGrid['canEdit'] ?? false;
$canReorderCatalogRows = ($catalogGrid['canReorder'] ?? $canManageDirectory)
    && !in_array($_GET['archive']??null,['1','all'],true);
$canManageRows = $canManageDirectory || (!$directory && !empty($data['table']['id']) &&
    workspace_can('table',(string)$data['table']['id'],'edit',$data['table']['id']));
$canDeleteRows = $canManageRows || !empty($catalogGrid['canDelete']);
$rowArchive = $catalogGrid['archive'] ?? (($_GET['archive']??null)==='1');
$internationalDates = !$directory && !$rowArchive && ($data['table']['slug']??null)==='international'
    && isset($data['tripDateToday']);
$tripRowMenu = $data['tripRowMenu'] ?? null;
$rowRelatedLabel = $directory ? ($catalogGrid['relatedLabel']??null)
    : (($tripRowMenu['history']??workspace_role_matrix_can('journal.history'))?'История строки':null);
$showRowActions = $tripRowMenu===null ? ($canManageRows || $canDeleteRows || $rowRelatedLabel
    || $isIntegrationDirectory || $canManageDiscountRows) : in_array(true,$tripRowMenu,true);
if ($tripRowMenu!==null) {
    $canDeleteRows = $canDeleteRows && ($_GET['archive']??null)!=='all' && workspace_role_matrix_can('trip.delete');
}
$showRowDialog = $canDeleteRows || $canManageDiscountRows || !empty($tripRowMenu['archiveToggle']);
$showDraftRows = ($catalogGrid['canAdd'] ?? $canManageDirectory) && !$catalogGrid['archive'];
$viewUrl = static fn(string $path): string => function_exists('app_url_path') ? app_url_path($path) : $path;
$currentTable = $data['table'] ?? ($directory ? ['id'=>0,'slug'=>'catalog-'.$directory,'title'=>workspace_order_status_directory($directory)['title']
    ?? ['clients'=>'Клиенты','employees'=>'Учётные записи','roles'=>'Роли','flight-statuses'=>'Статусы рейса','entries'=>'Справочник','integrations'=>'Интеграции','terminal-discounts'=>'Скидки терминалов'][$directory]] : workspace_table());
$managementTable = $currentTable['sourceTable'] ?? ($directory ? 'vyvoz' : $currentTable['slug']);
$directoryUrl = $catalogGrid ? '/vitrine?catalog='.$directory.match ($directory) {
    'entries','terminal-discounts' => '&id='.$catalogGrid['id'],
    'flight-statuses' => '&table='.$managementTable,
    default => '',
} : null;
if ($isIntegrationDirectory) $directoryUrl='/system/integrations';
$workspaceTables=workspace_tables();
$catalogFolders = [
    'Контрагенты' => [
        'clients' => workspace_role_matrix_can('catalog.clients') && workspace_client_grid_catalog()
            ? ['title'=>'Клиенты','url'=>'/vitrine?catalog=clients','current'=>$clientCatalog] : null,
        'carriers' => null,
        'fleet-drivers' => null,
        'edo-counterparties' => null,
    ],
    'Тех. справочники' => array_fill_keys(WORKSPACE_TECHNICAL_CATALOG_KINDS,null),
];
$boundCatalogMenu = $documentColorMenu = [];
$isGroupedCatalog = $clientCatalog;
$currentCatalogId = in_array($directory,['entries','terminal-discounts'],true) ? (int)($catalogGrid['id'] ?? 0) : 0;
$previewTable = vitrine_login_preview_table();
if ($previewTable && !in_array($previewTable['id'],array_column($workspaceTables,'id'),true)) $workspaceTables[] = $previewTable;
$catalogContextTable = $previewTable;
foreach ($workspaceTables as $availableTable) {
    if ($availableTable['slug'] !== WORKSPACE_INTERNATIONAL_TABLE) continue;
    if ($availableTable['id'] === $currentTable['id']
        || ($currentCatalogId && workspace_international_catalog_owner($currentCatalogId) === $availableTable['id'])) {
        $catalogContextTable = $availableTable;
    }
    break;
}
$onContextTable = $catalogContextTable && $currentTable['id'] === $catalogContextTable['id'];
$contextCatalogs = $catalogContextTable && ($onContextTable || $currentCatalogId !== 0)
    ? vitrine_attached_catalog_menu($catalogContextTable['id']) : [];
$inCatalogContext = $onContextTable || in_array($currentCatalogId, array_column($contextCatalogs, 'id'), true);
$menuCatalogs = $inCatalogContext ? $contextCatalogs : vitrine_bound_catalog_menu($workspaceTables);

foreach ($menuCatalogs as $item) {
    $kind = $item['kind'];
    if (workspace_is_document_status_catalog($kind)) {
        $documentColorMenu[] = $item;
        continue;
    }
    foreach ($catalogFolders as $folder => $links) {
        if (!array_key_exists($kind,$links)) continue;
        $current = $currentCatalogId===(int)$item['id'];
        $catalogFolders[$folder][$kind] = [
            'title'=>$item['title'],
            'url'=>'/vitrine?catalog=entries&id='.$item['id'],
            'current'=>$current,
        ];
        $isGroupedCatalog = $isGroupedCatalog || $current;
        continue 2;
    }
    if ($kind==='terminals-main' && !workspace_role_matrix_can('terminal.main')) {
        $item['url']=workspace_role_matrix_can('terminal.tariffs')
            ? '/vitrine?catalog=entries&id='.$item['id'].'&tariffs=1'
            : '/vitrine?catalog=terminal-discounts&id='.$item['id'];
    }
    $boundCatalogMenu[] = $item;
}
$catalogKind = $currentTable['catalogKind'] ?? '';
$terminalView = $terminalDiscountDirectory!==null ? 'discounts' : ($catalogKind==='terminals-main'
    ? ($terminalTariffs!==null ? 'tariffs' : 'main') : null);
$showTerminalViews = $terminalView!==null && !$embeddedCatalog;
$terminalViewLabels = ['main'=>'Основное','tariffs'=>'Тарифы','discounts'=>'Скидки'];
$systemDirectoryLinks = array_filter(
    ['employees'=>'Учётные записи', 'roles'=>'Роли', 'integrations'=>'Интеграции'],
    static fn(string $key): bool => match ($key) {
        'employees'=>workspace_role_matrix_can('users.view') && workspace_employee_view_scope()!==null,
        'integrations'=>workspace_role_matrix_can('integrations.view'),
        default=>workspace_can('system','roles','view'),
    },
    ARRAY_FILTER_USE_KEY
);
$roleMatrixView=$roleMatrixView??false;
$showRoleMatrix=workspace_role_matrix_is_admin();
$isSystemDirectory = $roleMatrixView || isset($systemDirectoryLinks[$directory]);
$showDiagnostics = function_exists('diagnostics_enabled') && diagnostics_enabled();
$showDiagnosticsMenu = $showDiagnostics && diagnostics_superadmin();
$showActivityMenu = workspace_role_matrix_can('activity.top');
$canOpenStatuses = workspace_role_matrix_can('status.trips') &&
    (!$directory || in_array('vyvoz',array_column($workspaceTables,'slug'),true));
$canViewClientColors = workspace_can('system','client-order-statuses','view');
$tripTable = null;
foreach ($workspaceTables as $availableTable) if ($availableTable['slug']==='vyvoz') { $tripTable=$availableTable; break; }
$tripFieldColorMenu = $tripTable ? array_filter(workspace_trip_field_status_directories(),
    static fn(string $column): bool=>workspace_trip_field_status_can($tripTable,$column,'view'),ARRAY_FILTER_USE_KEY) : [];
$tripStatusNavLabels = ['C'=>'Слот', 'K'=>'Выгрузка', 'M'=>'Сдача', 'N'=>'Слот/заявка', 'P'=>'Водитель', 'S'=>'Перевозчик', 'F'=>'Дата загрузки', 'G'=>'Время загрузки',
    'X'=>'Доход', 'Y'=>'Расход'];
$documentStatusNavLabels = [
    'assignment-statuses'=>'Поручения', 'etrn-statuses'=>'ЭТрН', 'etrn-signing-statuses'=>'Подписание ЭТРН',
];
$isColorDirectory = $directory==='flight-statuses' || ($directory!==null && workspace_order_status_directory($directory)!==null) ||
    ($directory==='entries' && workspace_is_document_status_catalog($catalogKind));
$preferences=empty($error) ? ($data['preferences']??workspace_preferences($currentTable)) : [];
$systemLayout=!empty($preferences['editsLayoutDefaults']);
$isAvtovyvoz = !$directory && $currentTable['slug']==='vyvoz';
$selectableOrderRows = !$directory && !in_array($_GET['archive']??null,['1','all'],true)
    && workspace_vitrine_supports_row_selection($currentTable['slug']);
$tripView = $currentTable['tripView'] ?? '';
$tripViewFragment = $tripViewFragment ?? false;
$showTripRowOrder = $selectableOrderRows && empty($error) && ($internationalDates ||
    ($isAvtovyvoz && in_array('F',array_column($data['columns']??[],'letter'),true)));
$orderDateField = workspace_vitrine_order_date_field($currentTable['slug']);
$canReorderTripRows = $showTripRowOrder && $canManageRows;
$quickCatalogs = $isAvtovyvoz && !$rowArchive && empty($error) ? vitrine_quick_catalogs($currentTable) : [];
$loginArrival = $isAvtovyvoz && !$rowArchive && empty($error) && ($_GET['from']??null)==='login';
$defaultGridWidth = $currentTable['defaultGridWidth'] ?? 'full';
$gridWidth = $preferences['settings']['layoutWidth'] ?? $defaultGridWidth;
$columns = $data['columns'] ?? [];
$invoiceResults = array_filter($columns,static fn(array $column): bool=>!empty($column['tripInvoiceResult']));
$invoiceGroups = array_values(array_unique(array_column($invoiceResults,'tripInvoiceGroup')));
$initialLayout = workspace_grid_initial_columns($columns,$preferences);
$columnFilters = (array)($data['columnFilters'] ?? []);
$filterColumns = $columns ? workspace_column_filter_columns($currentTable) : [];
$rows = $data['rows'] ?? [];
$initialTripWindow = $data['initialTripWindow'] ?? null;
$tripDraft = $data['tripDraft'] ?? null;
$columnClass = static fn(array $column): string => mb_strtolower(trim($column['label'])) === 'время' ? ' vitrine-time-column' : '';
$navFolder = '<svg class="nav-icon" viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="2" stroke-linecap="round" stroke-linejoin="round" aria-hidden="true"><path d="M5 4h4l3 3h7a2 2 0 0 1 2 2v9a2 2 0 0 1 -2 2H5a2 2 0 0 1 -2 -2V6a2 2 0 0 1 2 -2z"/></svg>';
$navChevron = '<svg class="nav-chevron" viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="2" stroke-linecap="round" stroke-linejoin="round" aria-hidden="true"><path d="m9 6 6 6 -6 6"/></svg>';
if ($tripViewFragment) ob_start();
?>
<!doctype html>
<html lang="ru" data-color-preset="<?= ($preferences['colorPreset']['value']??$preferences['defaultColorPreset']['value']??null)==='night' ? 'night' : 'light' ?>">
<head><meta name="app-base-path" content="<?= htmlspecialchars(runtime_config()['APP_BASE_PATH'],ENT_QUOTES,'UTF-8') ?>">
  <meta charset="utf-8">
  <meta name="viewport" content="width=device-width, initial-scale=1">
  <meta name="csrf-token" content="<?= $escape(csrf_token()) ?>">
  <meta name="workspace-activity-clock" content="<?= (int)(microtime(true)*1000) ?>" data-session="<?= workspace_activity_session_key() ?>">
  <meta name="vitrine-navigation-account" content="<?= (int)$currentUser['id'] ?>" data-viewport-cookie="<?= $escape(workspace_trip_viewport_cookie()) ?>"<?= $isAvtovyvoz && !$rowArchive && empty($error) ? ' data-initialize-trip' : '' ?>>
  <?php if ($isAvtovyvoz): ?>
  <meta id="workspace-view-session" content="<?= hash('sha256','vitrine-view:'.csrf_token()) ?>">
  <?php endif; ?>
  <?php if ($showTerminalViews && $currentCatalogId > 0 && empty($error)): ?>
  <meta name="vitrine-terminal-navigation" content="<?= $currentCatalogId ?>" data-view="<?= $escape($terminalView) ?>" data-session="<?= hash('sha256','vitrine-terminal-view:'.csrf_token()) ?>">
  <?php endif; ?>
  <meta id="vitrine-status-data" name="vitrine-status-data" content="<?= $escape(json_encode(['statuses'=>$data['statuses'] ?? [], 'palette'=>$data['palette'] ?? []], JSON_UNESCAPED_UNICODE | JSON_HEX_TAG | JSON_HEX_AMP | JSON_HEX_APOS | JSON_HEX_QUOT | JSON_INVALID_UTF8_SUBSTITUTE)) ?>">
  <?php if (!empty($data['orderStatusEnabled'])): ?>
  <meta id="vitrine-order-statuses" content="<?= $escape(wjson(workspace_active_client_order_statuses())) ?>">
  <?php endif; ?>
  <?php if (!empty($data['fieldColorLists'])): ?>
  <meta id="vitrine-field-color-statuses" content="<?= $escape(wjson($data['fieldColorLists'])) ?>">
  <?php endif; ?>
  <?php if ($quickCatalogs): ?>
  <meta id="vitrine-quick-catalogs" content="<?= $escape(wjson($quickCatalogs)) ?>">
  <?php endif; ?>
  <?php if (($currentTable['catalogKind']??null)==='fleet-vehicles'): ?>
  <meta id="vitrine-fleet-edit-groups" content="<?= $escape(wjson(workspace_fleet_edit_groups())) ?>">
  <?php endif; ?>
  <?php if (!empty($data['dropoffEnabled'])): ?>
  <meta id="vitrine-dropoff-options" content="<?= $escape(wjson($data['dropoffOptions'])) ?>">
  <?php endif; ?>
  <?php if (!empty($data['sharedOptions'])): ?>
  <meta id="vitrine-shared-options" data-catalogs="<?= $escape(wjson($data['sharedOptionCatalogs']??[])) ?>" content="<?= $escape(wjson($data['sharedOptions'])) ?>">
  <?php endif; ?>
  <meta id="vitrine-row-manifest" name="vitrine-row-manifest" content="<?= $escape(json_encode($data['rowIds'] ?? [])) ?>">
  <?php if ($directory && $catalogGrid): ?>
  <meta id="vitrine-directory-live" content="<?= $escape(wjson([
      'key'=>$catalogGrid['orderKey']??$catalogGrid['id']??$directory,
      'catalogId'=>$catalogGrid['id']??($directory==='flight-statuses' ? $catalogGrid['orderKey'] : null),
      'unloadCatalogId'=>$catalogGrid['clientUnloadCatalog']??null,
  ])) ?>">
  <?php endif; ?>
  <meta id="vitrine-column-filters" content="<?= $escape(wjson((object)$columnFilters)) ?>">
  <?php if (($isAvtovyvoz && !$rowArchive) || $internationalDates): ?>
  <meta id="vitrine-trip-date-groups" data-date-column="<?= $escape($orderDateField) ?>" data-days-ahead="<?= $internationalDates ? 0 : WORKSPACE_TRIP_DAYS_AHEAD ?>"<?= $internationalDates ? ' data-divider-height="'.WORKSPACE_INTERNATIONAL_DAY_DIVIDER_HEIGHT.'"' : '' ?> data-today="<?= $escape($data['tripDateToday']??'') ?>" content="<?= $escape(wjson($data['tripDateGroups']??[])) ?>">
  <?php endif; ?>
  <?php if ($initialTripWindow!==null): ?>
  <meta id="vitrine-trip-startup" data-view="<?= $escape($internationalDates ? 'international' : $tripView) ?>" data-account="<?= (int)$currentUser['id'] ?>" content="<?= $escape(workspace_trip_viewport_cookie()) ?>">
  <?php endif; ?>
  <?php if (!empty($data['containerTypeRules'])): ?>
  <meta id="vitrine-container-type-rules" content="<?= $escape(wjson($data['containerTypeRules'])) ?>">
  <?php endif; ?>
  <script src="<?= $escape($viewUrl('/assets/vitrine-page-navigation.js?v=terminal-views-handoff&viewport-import=1&trip-opening=2')) ?>"<?= !$embeddedCatalog ? ' data-await-tab' : '' ?>></script>
  <script src="<?= $escape($viewUrl('/assets/vitrine-theme.js?v=ticket-palette&trip-opening=2&international-day-band=2')) ?>"<?= !$terminalTariffs && ($initialLayout['widths'] || $initialLayout['visiblePinned']) ? ' data-prepare-grid-layout' : '' ?>></script>
  <meta id="workspace-preferences" name="workspace-preferences" content="<?= $escape(wjson($preferences)) ?>">
  <meta name="workspace-event-cursor" content="<?= (int)$eventCursor ?>">
  <?php if ($currentTable['slug']===WORKSPACE_INTERNATIONAL_TABLE
      || (isset($catalogGrid['id']) && isset(workspace_international_resources()['catalogs'][(int)$catalogGrid['id']]))): ?>
  <meta name="workspace-scoped-live" content="1">
  <?php endif; ?>
  <meta name="vitrine-tab-key" content="<?= $escape(vitrine_tab_account_key((int)$currentUser['id'])) ?>">
  <meta name="workspace-user" content="<?= (int)$currentUser['id'] ?>">
  <meta name="workspace-table" content="<?= $escape($currentTable['slug']) ?>">
  <meta name="vitrine-load-error" content="<?= $escape($error ?? '') ?>">
  <meta name="workspace-date-restrictions" content="<?= WORKSPACE_ENFORCE_DATE_RESTRICTIONS ? 'on' : 'off' ?>">
  <title><?= $escape($showTerminalViews && $terminalView!=='main' ? WORKSPACE_TERMINAL_DIRECTORY_TITLE.' · '.$terminalViewLabels[$terminalView] : $currentTable['title']) ?> — ЛК ДЛТК</title>
  <?php $vitrineStylesheet(); ?>
  <?php if ($loginArrival): ?>
  <link rel="expect" href="#workspace" blocking="render">
  <?php endif; ?>
  <?php if (!$embeddedCatalog && workspace_tickets_can_create()): ?>
  <meta name="workspace-ticket-colors" content="<?= $escape(wjson(['palette'=>workspace_palette(),'groups'=>WORKSPACE_TICKET_STATUS_GROUPS])) ?>"
        data-preset="<?= $escape($preferences['colorPreset']['value']??$preferences['defaultColorPreset']['value']??'base') ?>">
  <?php endif; ?>
  <script defer blocking="render" data-vitrine-gate-script src="<?= $escape($viewUrl('/assets/vitrine-tab-gate.js?v=document-ready-frame&audit-v1=1')) ?>"></script>
  <template id="vitrine-startup-scripts">
  <script data-src="<?= $escape($viewUrl('/assets/workspace-activity.js?v=legacy-tables')) ?>"></script>
  <script data-src="<?= $escape($viewUrl('/assets/vitrine-view-lifecycle.js?v=tab-ownership')) ?>"></script>
  <?php if ($quickCatalogs || $isAvtovyvoz): ?>
  <script data-src="<?= $escape($viewUrl('/assets/vitrine-quick-catalog.js?v=quick-catalog-2&view-mount=1&transport-statuses=2')) ?>"></script>
  <?php endif; ?>
  <?php if (!empty($data['dropoffEnabled']) || $isAvtovyvoz): ?>
  <script data-src="<?= $escape($viewUrl('/assets/vitrine-dropoff.js?view-mount=1&dropoff-release=1')) ?>"></script>
  <script data-src="<?= $escape($viewUrl('/assets/vitrine-trip-unload.js?view-mount=1&contacts=1')) ?>"></script>
  <?php endif; ?>
  <?php if ($showDiagnostics): ?><script data-src="<?= $escape($viewUrl('/assets/vitrine-diagnostics.js?v=tab-ownership&audit-v1=1')) ?>"></script><?php endif; ?>
  <script data-src="<?= $escape($viewUrl('/assets/vitrine-grid-scope.js?idle-invoices=1&v=terminal-requisites&view-mount=1&invoice-actual-margins=1&settlement-margin=1&carrier-fleet=1&audit-v1=1&shared-search=1')) ?>"></script>
  <script data-src="<?= htmlspecialchars(app_url_path('/assets/workspace-paths.js'),ENT_QUOTES,'UTF-8') ?>"></script><script data-src="<?= htmlspecialchars(app_url_path('/assets/vitrine-notifications.js?v=feedback-tickets'),ENT_QUOTES,'UTF-8') ?>"></script>
  <?php if (!$embeddedCatalog && workspace_tickets_can_create()): ?>
  <script data-src="<?= $escape($viewUrl('/assets/vitrine-tickets.js?v=attachments-highlight&reopen=1&close-message=2')) ?>"></script>
  <?php endif; ?>
  <script data-src="<?= $escape($viewUrl('/assets/vitrine-clipboard-menu.js?v=protected-columns&container-paste=1&numbered-rows=2&unload-points=1&unload-row-menu=1&carrier-fleet=1&transport-copy=1&shared-row-operations=1')) ?>"></script>
  <?php if ($roleMatrixView): ?><script data-src="<?= $escape($viewUrl('/assets/vitrine-role-access.js?v=1')) ?>"></script><?php endif; ?>
  <script data-src="<?= htmlspecialchars(app_url_path('/assets/vitrine.js?v=topbar-opens-right&audit-v1=1'),ENT_QUOTES,'UTF-8') ?>"></script>
  <script data-src="<?= $escape($viewUrl('/assets/vitrine-display.js?v=initial-grid-layout&view-mount=1&delivered-row=1&column-drag=1&settlement-system-colors=2&unload-points=1&undo-scopes=1&ticket-palette=1&audit-v1=1')) ?>"></script>
  <?php if (!empty($data['containerTypeRules']) || $isAvtovyvoz): ?>
  <script data-src="<?= $escape($viewUrl('/assets/vitrine-container-rules.js?view-mount=1')) ?>"></script>
  <?php endif; ?>
  <?php if (!$directory): ?>
  <script data-src="<?= htmlspecialchars(app_url_path('/assets/vitrine-statuses.js?view-mount=1&live-window=2'),ENT_QUOTES,'UTF-8') ?>"></script>
  <?php endif; ?>
  <script data-src="<?= $escape($viewUrl('/assets/vitrine-select.js?v=filter-field-anchor&option-display=1&audit-v1=1')) ?>"></script>
  <?php if ($filterColumns || $isAvtovyvoz): ?>
  <script data-src="<?= $escape($viewUrl('/assets/vitrine-column-filters.js?v=filter-layer-field&view-mount=2&async-window=1')) ?>"></script>
  <?php endif; ?>
  <script data-src="<?= htmlspecialchars(app_url_path('/assets/vitrine-slot.js?v=counterparty-invoice-columns&decimal-weight=2'),ENT_QUOTES,'UTF-8') ?>"></script>
  <script data-src="<?= $escape($viewUrl('/assets/vitrine-time-picker.js')) ?>"></script>
  <script data-src="<?= $escape($viewUrl('/assets/vitrine-calendar.js?v=slot-date-window-removed&full-year-grid=1')) ?>"></script>
  <?php if ($isAvtovyvoz): ?>
  <script data-src="<?= $escape($viewUrl('/assets/vitrine-person-names.js?v=trip-card-expense')) ?>"></script>
  <?php endif; ?>
  <script data-src="<?= $escape($viewUrl('/assets/vitrine-undo.js?v=history-targets&view-mount=1&delivered-trip-lock=1&undo-scopes=5')) ?>"></script>
  <script data-src="<?= $escape($viewUrl('/assets/vitrine-trip-delivered.js?v=trip-order-structured&view-mount=2&carrier-only=1&inline-expense-hint=1')) ?>"></script>
  <script data-src="<?= $escape($viewUrl('/assets/vitrine-editor.js?v=grid-embedded-field&view-mount=1&container-paste=1&trip-status=normal&numbered-rows=2&row-feedback=2&invoice-forms=1&settlement-amounts=1&delivered-trip-lock=2&unload-points=2&deferred-drafts=2&live-color-options=3&carrier-fleet=1&trip-opening=2&dropoff-copy=1&unload-contacts=2&decimal-weight=3&terminal-fields=1&clear-range=3&cargo-places-text=1&transport-copy=1&transport-statuses=3&trip-expense-hints=3&trip-logist=1&audit-v1=1&margin-override=1&international-order-date=1&shared-order-draft=1&shared-row-operations=1')) ?>"></script>
  <?php if ($isAvtovyvoz || in_array(true,array_column($columns,'tripTransportCard'),true)): ?>
  <script data-src="<?= $escape($viewUrl('/assets/vitrine-trip-transport.js?v=trip-order-structured-2&view-mount=1&trip-status=normal&delivered-trip-lock=1&add-fleet=3&transport-statuses=3&inline-expense-hint=1')) ?>"></script>
  <?php endif; ?>
  <?php if ($isAvtovyvoz || in_array(true,array_column($columns,'tripDriverCard'),true)): ?>
  <script data-src="<?= $escape($viewUrl('/assets/vitrine-trip-driver.js?v=trip-copy-preview&view-mount=1&carrier-only=1&ticket-25=1')) ?>"></script>
  <?php endif; ?>
  <?php if ($isAvtovyvoz || in_array(true,array_column($columns,'tripServicesCard'),true)): ?>
  <script data-src="<?= $escape($viewUrl('/assets/vitrine-trip-services.js?v=terminal-tariff-dates&view-mount=1&discount-ink=1&terminal-fields=1')) ?>"></script>
  <?php endif; ?>
  <?php if ($isAvtovyvoz || $invoiceGroups): ?>
  <script data-src="<?= $escape($viewUrl('/assets/vitrine-trip-invoices.js?v=invoice-comparison&view-mount=2')) ?>"></script>
  <?php endif; ?>
  <?php if (($isAvtovyvoz && !$rowArchive) || $internationalDates): ?>
  <script data-src="<?= $escape($viewUrl('/assets/vitrine-trip-date-groups.js?v=stable-trip-drop&numbered-rows=3&undated-drafts=1&live-window=2&order-proof=1&days-ahead=1&trip-opening=2&international-day-band=2&compact-order-geometry=2')) ?>"></script>
  <?php endif; ?>
  <script data-src="<?= $escape($viewUrl('/assets/vitrine-rows.js?v=stable-trip-drop&integration-grid=1&trip-status=normal&row-token=1&numbered-rows=3&row-feedback=2&undated-drafts=1&invoice-actual-margins=3&invoice-comparison=1&settlement-amounts=1&delivered-trip-lock=1&unload-points=1&undo-scopes=1&live-window=2&deferred-drafts=3&row-ranges=1&latest-query=2&trip-opening=2&unload-contacts=1&decimal-weight=1&terminal-fields=1&live-driver-phone=1&carrier-only=1&audit-v1=1&international-day-band=2&shared-row-operations=1&compact-order-geometry=2')) ?>"></script>
  <?php if (($isAvtovyvoz && !$rowArchive) || $internationalDates): ?>
  <script data-src="<?= $escape($viewUrl('/assets/vitrine-day-jump.js?v=calendar-today&view-mount=2')) ?>"></script>
  <?php endif; ?>
  <?php if ($canReorderCatalogRows || $showTripRowOrder || ($isAvtovyvoz && !$rowArchive)): ?>
  <script data-src="<?= $escape($viewUrl('/assets/vitrine-catalog-order.js?v=stable-trip-drop-edge&view-mount=1&numbered-rows=2&discount-rows=1&live-window=2&order-proof=1&trip-opening=2&compact-order-geometry=2')) ?>"></script>
  <?php endif; ?>
  <script data-src="<?= htmlspecialchars(app_url_path('/assets/workspace-live.js?v=read-only-polling&scoped-http=1&international-live=1'),ENT_QUOTES,'UTF-8') ?>"></script>
  <script data-src="<?= $escape($viewUrl('/assets/vitrine-grid-range.js?v=protected-columns&view-mount=1&container-paste=1&numbered-rows=2&row-feedback=2&invoice-forms=1&selected-delete=1&delivered-trip-lock=1&unload-points=1&dropoff-copy=1&clear-range=3&transport-copy=1&audit-v1=1&shared-row-operations=1&copy-source-table=1')) ?>"></script>
  <script data-src="<?= $escape($viewUrl('/assets/vitrine-range-paste.js?v=remember-trip-selection&view-mount=1&container-paste=1&trip-status=normal&numbered-rows=2&delivered-trip-lock=1&dropoff-copy=1&clear-range=3&transport-copy=1&trip-order-dialog=2&carrier-only=1&audit-v1=1&shared-row-operations=1&flat-draft-slots=2')) ?>"></script>
  <script data-src="<?= $escape($viewUrl('/assets/workspace-grid.js?v=row-clipboard-tab-ownership&trip-row-actions=1&row-feedback=2&invoice-forms=1&reorder-event=1&live-window=2&trip-range-events=1&carrier-only=1&international-order-date=1')) ?>"></script>
  <?php if ($selectableOrderRows): ?>
  <script data-src="<?= $escape($viewUrl('/assets/vitrine-row-clipboard.js?v=context-paste-anchor&view-mount=1&trip-status=normal&numbered-rows=2&selected-delete=1&shared-row-operations=1')) ?>"></script>
  <?php endif; ?>
  <?php if (!$directory): ?>
  <script data-src="<?= htmlspecialchars(app_url_path('/assets/workspace-presence.js?v=short-names-1&view-mount=1'),ENT_QUOTES,'UTF-8') ?>"></script>
  <?php endif; ?>
  <script data-src="<?= $escape($viewUrl('/assets/vitrine-catalog-search.js?v=avtovyvoz-toolbar&view-mount=1')) ?>"></script>
  <?php if ($terminalTariffs !== null): ?>
  <script data-src="<?= $escape($viewUrl('/assets/vitrine-terminal-tariffs.js?v=tariff-price-dialog&discounts=1&undo-scopes=1')) ?>"></script>
  <?php endif; ?>
  <?php if (($terminalTariffs['canEditDiscount']??false) || ($terminalDiscountDirectory['canEdit']??false)): ?>
  <script data-src="<?= $escape($viewUrl('/assets/vitrine-terminal-discounts.js?v=grid-drafts&tab-ownership=1&row-actions=1')) ?>"></script>
  <?php endif; ?>
  <script data-src="<?= $escape($viewUrl('/assets/vitrine-table-export.js?v=directory-visible-columns&view-mount=1')) ?>"></script>
  <?php if (($canManageDirectory && workspace_directory_excel_supported($directory)) || ($terminalTariffs['canEdit']??false)): ?>
  <script data-src="<?= $escape($viewUrl('/assets/vitrine-directory-import.js?v=terminal-tariff-labels&discounts=1')) ?>"></script>
  <?php endif; ?>
  <?php if ($showRowDialog || $showRowActions || $showDraftRows || !empty($catalogGrid['canSetEmployeeAccess'])): ?>
  <script data-src="<?= $escape($viewUrl('/assets/vitrine-directory-actions.js?v=fixed-integration-rows&trip-status=normal&numbered-rows=2&row-feedback=2&selected-delete=1&discount-rows=1&trip-opening=2&trip-row-menu=1&audit-v1=1&shared-row-operations=1')) ?>"></script>
  <?php endif; ?>
  <?php if ($isIntegrationDirectory): ?>
  <script data-src="<?= $escape($viewUrl('/assets/vitrine-integrations.js?v=check-result-reconcile')) ?>"></script>
  <?php endif; ?>
  <?php if (!empty($catalogGrid['unloadPoints'])): ?>
  <script data-src="<?= $escape($viewUrl('/assets/vitrine-unload-contacts.js')) ?>"></script>
  <?php endif; ?>
  <?php if (!empty($catalogGrid['clientUnloadCatalog']) || !empty($catalogGrid['clientManagers']) || !empty($catalogGrid['carrierFleet'])): ?>
  <script data-src="<?= $escape($viewUrl('/assets/vitrine-client-relations-keyboard.js')) ?>"></script>
  <?php endif; ?>
  <?php if (!empty($catalogGrid['clientUnloadCatalog'])): ?>
  <script data-src="<?= $escape($viewUrl('/assets/vitrine-client-unload-points.js?v=unload-row-menu-role')) ?>"></script>
  <?php endif; ?>
  <?php if (!empty($catalogGrid['clientManagers'])): ?>
  <script data-src="<?= $escape($viewUrl('/assets/vitrine-client-managers.js?v=row-deletion-1')) ?>"></script>
  <?php endif; ?>
  <?php if (!empty($catalogGrid['carrierFleet'])): ?>
  <script data-src="<?= $escape($viewUrl('/assets/vitrine-carrier-fleet.js')) ?>"></script>
  <?php endif; ?>
  <?php if ($clientCatalog || $directory === 'entries'): ?>
  <script data-src="<?= $escape($viewUrl('/assets/vitrine-client-catalog.js?v=carrier-fleet-cell')) ?>"></script>
  <?php elseif ($directory === 'employees'): ?>
  <script data-src="<?= $escape($viewUrl('/assets/workspace-auth.js?v=document-navigation')) ?>"></script>
  <?php endif; ?>
  <?php if ($isAvtovyvoz && empty($error)): ?>
  <script data-src="<?= $escape($viewUrl('/assets/vitrine-view-switch.js?v=tab-ownership-checked')) ?>"></script>
  <?php endif; ?>
  </template>
</head>
<?php if ($tripViewFragment): $tripViewHead=ob_get_clean(); ob_start(); else: ?>
<body class="vitrine<?= $clientCatalog ? ' vitrine-catalog-page' : '' ?>"<?php if ($directory): ?> data-vitrine-catalog="<?= $escape($directory) ?>" data-vitrine-catalog-kind="<?= $escape($currentTable['catalogKind']??'') ?>"<?php endif; ?><?= $isAvtovyvoz && vitrine_copy_diagnostics_enabled() ? ' data-copy-diagnostics' : '' ?> data-workspace-user="<?= (int)$currentUser['id'] ?>" data-workspace-table="<?= $escape($currentTable['slug']) ?>"<?= $selectableOrderRows ? ' data-vitrine-row-selection' : '' ?>>
<?php require __DIR__.'/vitrine-tab-message.php'; ?>
<a class="vitrine-skip" href="#workspace" data-vitrine-tab-skip hidden>К таблице</a>
<div class="app app--workspace<?= $embeddedCatalog ? ' vitrine-embedded-catalog' : '' ?>" data-vitrine-tab-workspace<?= $embeddedCatalog ? ' data-vitrine-tab-embedded' : '' ?> hidden inert>
  <?php if (!$embeddedCatalog): ?>
  <?php $account = workspace_employee_records((int)$currentUser['id'])[0] ?? []; ?>
  <header class="vitrine-topbar">
    <a class="sidebar-brand vitrine-brand" href="<?= htmlspecialchars(app_url_path('/vitrine'),ENT_QUOTES,'UTF-8') ?>"><span class="logo-mark" aria-hidden="true"></span><span class="brand-name">ЛК ДЛТК</span></a>
    <nav class="vitrine-topnav" aria-label="Основная навигация">
      <div class="vitrine-nav-start">
      <?php foreach($workspaceTables as $table): ?>
        <a class="nav-item <?= $currentTable['id']===$table['id']?'is-active':'' ?>" href="<?= htmlspecialchars(app_url_path('/vitrine?table='),ENT_QUOTES,'UTF-8') ?><?= $escape($table['slug']) ?>"><svg class="nav-icon" viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="2" stroke-linecap="round" stroke-linejoin="round" aria-hidden="true"><path d="M3 5a2 2 0 0 1 2-2h14a2 2 0 0 1 2 2v14a2 2 0 0 1-2 2H5a2 2 0 0 1-2-2zM3 10h18M10 3v18"/></svg><span class="nav-label"><?= $escape($table['title']) ?></span></a>
      <?php endforeach; ?>
      </div>
      <?php if ($systemDirectoryLinks || $showDiagnosticsMenu || $showActivityMenu || $showRoleMatrix): ?>
      <details class="vitrine-folder">
        <summary class="nav-item is-parent<?= $isSystemDirectory ? ' is-active' : '' ?>"><?= $navFolder ?><span class="nav-label">Система</span><?= $navChevron ?></summary>
        <div class="vitrine-dropdown" aria-label="Система">
          <?php foreach ($systemDirectoryLinks as $key => $label): ?>
          <a class="nav-sub-item<?= $directory === $key ? ' is-active' : '' ?>" href="<?= $escape($viewUrl($key==='integrations' ? '/system/integrations' : '/vitrine?catalog='.$key)) ?>"<?= $directory === $key ? ' aria-current="page"' : '' ?>><?= $escape($label) ?></a>
          <?php endforeach; ?>
          <?php if ($showRoleMatrix): ?><a class="nav-sub-item<?= $roleMatrixView ? ' is-active' : '' ?>" href="<?= $escape($viewUrl('/system/role-access')) ?>"<?= $roleMatrixView ? ' aria-current="page"' : '' ?>>Права доступа</a><?php endif; ?>
          <?php if ($showDiagnosticsMenu): ?><a class="nav-sub-item" href="<?= $escape($viewUrl('/system/diagnostics')) ?>">Производительность</a><?php endif; ?>
          <?php if ($showActivityMenu): ?><a class="nav-sub-item" href="<?= $escape($viewUrl('/workspace?section=activity')) ?>">Активность сотрудников</a><?php endif; ?>
          <?php if (workspace_tickets_can_manage()): ?><a class="nav-sub-item" href="<?= $escape($viewUrl('/workspace?section=tickets')) ?>">Тикеты</a><?php endif; ?>
        </div>
      </details>
      <?php endif; ?>
      <details class="vitrine-folder" id="vitrine-display-menu">
        <summary class="nav-item is-parent"><?= $navFolder ?><span class="nav-label">Отображение данных</span><?= $navChevron ?></summary>
        <div class="vitrine-dropdown" aria-label="Отображение данных">
          <?php if (!$roleMatrixView && $preferences && workspace_role_matrix_can('display.system')):
              $layoutQuery=$_GET;
              unset($layoutQuery['layoutScope'],$layoutQuery['from'],$layoutQuery['viewport'],$layoutQuery['columnSettings']);
              if (!$systemLayout) $layoutQuery['layoutScope']='system';
              if ($isIntegrationDirectory) unset($layoutQuery['catalog']);
              $layoutUrl=($isIntegrationDirectory ? '/system/integrations' : '/vitrine')
                  .($layoutQuery ? '?'.http_build_query($layoutQuery) : '');
              foreach (['personal'=>'Только для меня','system'=>'Общие настройки'] as $scope=>$label):
                  $current=$scope===($systemLayout ? 'system' : 'personal');
          ?>
          <?php if ($current): ?>
          <span class="nav-sub-item" aria-current="true"><?= $escape($label) ?></span>
          <?php else: ?>
          <a class="nav-sub-item" href="<?= $escape($viewUrl($layoutUrl)) ?>" data-grid-layout-switch="<?= $scope ?>"><?= $escape($label) ?></a>
          <?php endif; ?>
          <?php endforeach; endif; ?>
          <?php if (workspace_role_matrix_can('display.colors')): ?><a class="nav-sub-item" href="#color-presets" data-display-open="colors">Цветовые пресеты</a><?php endif; ?>
          <?php if (workspace_role_matrix_can('display.lines')): ?><a class="nav-sub-item" href="#table-lines" data-display-open="lines">Линии таблицы</a><?php endif; ?>
          <?php if (workspace_role_matrix_can('display.width')): ?><a class="nav-sub-item" href="#grid-width" data-display-open="width">Ширина блока</a><?php endif; ?>
        </div>
      </details>
      <?php if ($canOpenStatuses || $canViewClientColors || $tripFieldColorMenu || $documentColorMenu): ?>
      <details class="vitrine-folder" id="vitrine-cell-colors">
        <summary class="nav-item is-parent<?= $isColorDirectory ? ' is-active' : '' ?>"><?= $navFolder ?><span class="nav-label">Статусы</span><?= $navChevron ?></summary>
        <div class="vitrine-dropdown" aria-label="Статусы">
          <?php if ($canOpenStatuses): ?>
          <a class="nav-sub-item<?= $directory === 'flight-statuses' ? ' is-active' : '' ?>" href="<?= $escape($viewUrl('/vitrine?catalog=flight-statuses&table='.$managementTable)) ?>"<?= $directory === 'flight-statuses' ? ' aria-current="page"' : '' ?>>Рейсы</a>
          <?php endif; ?>
          <?php if ($canViewClientColors): ?>
          <a class="nav-sub-item<?= $directory === 'client-order-statuses' ? ' is-active' : '' ?>" href="<?= $escape($viewUrl('/vitrine?catalog=client-order-statuses')) ?>"<?= $directory === 'client-order-statuses' ? ' aria-current="page"' : '' ?>>Клиенты</a>
          <?php endif; ?>
          <?php foreach ($tripFieldColorMenu as $column => $item): ?>
          <a class="nav-sub-item<?= $directory === $item['directory'] ? ' is-active' : '' ?>" href="<?= $escape($viewUrl('/vitrine?catalog='.$item['directory'])) ?>"<?= $directory === $item['directory'] ? ' aria-current="page"' : '' ?>><?= $escape($tripStatusNavLabels[$column]) ?></a>
          <?php endforeach; ?>
          <?php foreach ($documentColorMenu as $item): $current=$currentCatalogId===(int)$item['id']; ?>
          <a class="nav-sub-item<?= $current ? ' is-active' : '' ?>" href="<?= $escape($viewUrl('/vitrine?catalog=entries&id='.$item['id'])) ?>"<?= $current ? ' aria-current="page"' : '' ?>><?= $escape($documentStatusNavLabels[$item['kind']]) ?></a>
          <?php endforeach; ?>
        </div>
      </details>
      <?php endif; ?>
      <details class="vitrine-folder" id="vitrine-catalogs">
        <summary class="nav-item is-parent<?= $directory && !$isColorDirectory && !$isSystemDirectory && !$isGroupedCatalog ? ' is-active' : '' ?>"><?= $navFolder ?><span class="nav-label">Справочники</span><?= $navChevron ?></summary>
        <div class="vitrine-dropdown" aria-label="Справочники">
          <?php $managerCatalog = $inCatalogContext ? 0 : workspace_manager_catalog_id(); if ($managerCatalog && workspace_can('catalog',(string)$managerCatalog,'view')):
              $managerCurrent=$directory==='entries'&&($catalogGrid['id']??0)===$managerCatalog; ?>
          <a class="nav-sub-item<?= $managerCurrent ? ' is-active' : '' ?>" href="<?= $escape($viewUrl('/vitrine?catalog=entries&id='.$managerCatalog)) ?>"<?= $managerCurrent ? ' aria-current="page"' : '' ?>>Сотрудники</a>
          <?php endif; ?>
          <?php foreach ($boundCatalogMenu as $item):
            $current=$currentCatalogId===(int)$item['id'];
          ?>
          <a class="nav-sub-item<?= $current ? ' is-active' : '' ?>" href="<?= $escape($viewUrl($item['url']??('/vitrine?catalog=entries&id='.$item['id']))) ?>"<?= $current ? ' aria-current="page"' : '' ?>><?= $escape($item['title']) ?></a>
          <?php endforeach; ?>
        </div>
      </details>
      <?php foreach ($catalogFolders as $folder => $links):
          $links = array_filter($links);
          if (!$links) continue;
          $folderCurrent = in_array(true,array_column($links,'current'),true);
      ?>
      <details class="vitrine-folder">
        <summary class="nav-item is-parent<?= $folderCurrent ? ' is-active' : '' ?>"><?= $navFolder ?><span class="nav-label"><?= $escape($folder) ?></span><?= $navChevron ?></summary>
        <div class="vitrine-dropdown" aria-label="<?= $escape($folder) ?>">
          <?php foreach ($links as $link): ?>
          <a class="nav-sub-item<?= $link['current'] ? ' is-active' : '' ?>" href="<?= $escape($viewUrl($link['url'])) ?>"<?= $link['current'] ? ' aria-current="page"' : '' ?>><?= $escape($link['title']) ?></a>
          <?php endforeach; ?>
        </div>
      </details>
      <?php endforeach; ?>
    </nav>
    <details class="vitrine-folder vitrine-account">
      <summary class="nav-item is-parent">
        <span class="user-info">
          <strong><?= $escape($currentUser['name'] ?: $currentUser['login']) ?></strong>
          <?php if (!empty($account['roles'])): ?><span><?= $escape(implode(', ', array_column($account['roles'],'name'))) ?></span><?php endif; ?>
        </span>
        <?= $navChevron ?>
      </summary>
      <div class="vitrine-dropdown" aria-label="Учётная запись">
        <button class="nav-sub-item" type="button" id="workspace-logout">Выйти</button>
      </div>
    </details>
    <span class="vitrine-sr-only" data-workspace-live data-live-status aria-live="polite"></span>
  </header>
  <?php endif; ?>
  <?php endif; ?>
  <main class="content ui-detail-card" id="workspace" tabindex="-1">
    <?php if ($roleMatrixView && empty($error)): ?>
    <?php require __DIR__.'/vitrine-role-access.php'; ?>
    <?php elseif (!empty($error)): ?>
    <section class="vitrine-message" role="alert"><h2>Не удалось загрузить таблицу</h2><p><?= $escape($error) ?></p><p>Обновите страницу, чтобы повторить загрузку.</p></section>
    <?php else: ?>
    <?php if ($terminalTariffs !== null): ?>
      <?php require __DIR__.'/vitrine-terminal-tariffs.php'; ?>
    <?php else: ?>
    <?php if ($directory): ?>
      <?php require __DIR__.'/vitrine-directory-toolbar.php'; ?>
    <?php else: ?>
    <section class="vitrine-catalog-toolbar<?= $isAvtovyvoz ? ' vitrine-avtovyvoz-toolbar' : '' ?>" aria-label="Управление таблицей">
      <h1>Таблица: <strong><?= $escape($currentTable['title']) ?></strong></h1>
      <?php if ($isAvtovyvoz):
          $tripViewQuery=['table'=>'vyvoz']+($rowArchive ? ['archive'=>'1'] : []);
          if ($systemLayout) $tripViewQuery['layoutScope']='system';
          foreach (['q','tripStatus','tripClient'] as $filter) {
              $value=workspace_vyvoz_filter($filter);
              if ($value!=='') $tripViewQuery[$filter]=$value;
          }
      ?>
      <nav class="vitrine-catalog-actions" aria-label="Виды Автовывоза">
        <?php $firstView=true; foreach (WORKSPACE_TRIP_VIEW_LABELS as $view=>$label):
          if (!workspace_role_matrix_can(workspace_role_matrix_trip_view($view))) continue;
          $selected=$tripView===$view;
          $query=$tripViewQuery+['tripView'=>$view==='' ? 'main' : $view];
          $settingsViewLabel=$label;
        ?>
        <?php if (!$firstView): ?><span class="cell-muted" aria-hidden="true">│</span><?php endif; $firstView=false; ?>
        <span class="vitrine-catalog-actions">
          <a class="vitrine-tariff-back" data-trip-view-link="<?= $escape($view) ?>"
             href="<?= $escape($viewUrl('/vitrine?'.http_build_query($query))) ?>"<?= $selected ? ' aria-current="page"' : '' ?>>
            <?php if ($selected): ?><strong><?= $escape($label) ?></strong><?php else: ?><?= $escape($label) ?><?php endif; ?>
          </a>
          <?php if ($selected) require __DIR__.'/vitrine-grid-settings-button.php'; ?>
        </span>
        <?php endforeach; ?>
      </nav>
      <form class="vitrine-catalog-search" method="get" action="<?= $escape($viewUrl('/vitrine')) ?>">
        <input type="hidden" name="table" value="vyvoz">
        <?php if ($systemLayout): ?><input type="hidden" name="layoutScope" value="system"><?php endif; ?>
        <?php if ($tripView!==''): ?><input type="hidden" name="tripView" value="<?= $escape($tripView) ?>"><?php endif; ?>
        <?php if ($rowArchive): ?><input type="hidden" name="archive" value="1"><?php endif; ?>
        <?php foreach (['tripStatus','tripClient'] as $filter): ?>
          <?php if (isset($tripViewQuery[$filter])): ?><input type="hidden" name="<?= $escape($filter) ?>" value="<?= $escape($tripViewQuery[$filter]) ?>"><?php endif; ?>
        <?php endforeach; ?>
        <?php $searchValue=workspace_vyvoz_filter('q'); $searchLabel='Поиск по рейсам'; $searchProgress='Поиск рейсов…';
        require __DIR__.'/vitrine-search-field.php'; ?>
        <?php require __DIR__.'/vitrine-column-filter-reset.php'; ?>
        <?php if (!$rowArchive): ?>
        <div class="vitrine-catalog-actions" role="group" aria-label="Действия с рейсами">
          <?php require __DIR__.'/vitrine-undo-button.php'; ?>
          <?php require __DIR__.'/vitrine-day-jump-button.php'; ?>
        </div>
        <?php else: ?>
        <?php require __DIR__.'/vitrine-undo-button.php'; ?>
        <?php endif; ?>
      </form>
      <?php else: ?>
      <?php require __DIR__.'/vitrine-grid-settings-button.php'; ?>
      <?php if ($currentTable['slug']===WORKSPACE_INTERNATIONAL_TABLE): ?>
      <form class="vitrine-catalog-search" method="get" action="<?= $escape($viewUrl('/vitrine')) ?>">
        <input type="hidden" name="table" value="<?= WORKSPACE_INTERNATIONAL_TABLE ?>">
        <?php if ($systemLayout): ?><input type="hidden" name="layoutScope" value="system"><?php endif; ?>
        <?php if ($rowArchive): ?><input type="hidden" name="archive" value="1"><?php endif; ?>
        <?php $searchValue=workspace_vyvoz_filter('q'); $searchLabel='Поиск по заявкам'; $searchProgress='Поиск заявок…';
        require __DIR__.'/vitrine-search-field.php'; ?>
      </form>
      <?php endif; ?>
      <div class="vitrine-grid-tools">
        <?php require __DIR__.'/vitrine-archive-filter.php'; ?>
        <?php require __DIR__.'/vitrine-column-filter-reset.php'; ?>
        <?php require __DIR__.'/vitrine-export-button.php'; ?>
        <?php if ($internationalDates) require __DIR__.'/vitrine-day-jump-button.php'; ?>
      </div>
      <?php endif; ?>
    </section>
    <?php endif; ?>
    <?php if ($showRowActions) require __DIR__.'/vitrine-directory-row-actions.php';
    if ($showRowDialog) require __DIR__.'/vitrine-directory-row-dialogs.php';
    require __DIR__.'/vitrine-clear-cell-dialog.php';
    require __DIR__.'/vitrine-trip-delivered-dialog.php';
    if ($isAvtovyvoz) require __DIR__.'/vitrine-trip-order-dialog.php';
    require __DIR__.'/vitrine-hide-column-dialog.php';
    if (in_array(true,array_column($columns,'tripTransportCard'),true)) require __DIR__.'/vitrine-trip-transport-dialog.php';
    if (in_array(true,array_column($columns,'tripDriverCard'),true)) require __DIR__.'/vitrine-trip-driver-dialog.php';
    if (in_array(true,array_column($columns,'tripUnloadContacts'),true)) require __DIR__.'/vitrine-trip-unload-contacts-dialog.php';
    if (in_array(true,array_column($columns,'tripServicesCard'),true)) require __DIR__.'/vitrine-trip-services-dialog.php'; ?>
    <?php if ($invoiceGroups) require __DIR__.'/vitrine-trip-invoices-dialog.php'; ?>
    <?php if ($isIntegrationDirectory): foreach (WORKSPACE_INTEGRATION_ROWS as $integrationRow): ?>
    <form id="integration-<?= $escape($integrationRow['provider']) ?>" method="post" autocomplete="off" hidden></form>
    <?php endforeach; endif; ?>
    <?php require __DIR__.'/vitrine-table.php'; ?>
    <?php if ($quickCatalogs): ?>
    <dialog class="vitrine-catalog-dialog vitrine-quick-catalog" data-vitrine-quick-catalog aria-label="Быстрое редактирование">
      <iframe title="Справочник"></iframe>
      <footer class="modal-foot"><button type="button" class="btn btn-secondary" data-quick-close autofocus>Закрыть</button></footer>
    </dialog>
    <?php endif; ?>
    <?php endif; ?>
    <?php endif; ?>
  </main>
  <?php if (!$tripViewFragment && !$embeddedCatalog && workspace_tickets_can_create()) require __DIR__.'/vitrine-ticket-form.php'; ?>
  <?php if ($tripViewFragment) {
      json_response(['version'=>1,'view'=>$tripView,'cursor'=>$eventCursor,
          'userId'=>(int)$currentUser['id'],'session'=>hash('sha256','vitrine-view:'.csrf_token()),
          'head'=>$tripViewHead,'workspace'=>ob_get_clean()]);
  } ?>
</div>
</body>
</html>
