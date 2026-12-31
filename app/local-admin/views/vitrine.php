<?php
declare(strict_types=1);
$escape = static fn(mixed $value): string => htmlspecialchars((string)$value, ENT_QUOTES | ENT_SUBSTITUTE, 'UTF-8');
$vitrineStylesheet = static function(): void {
?>
    <link rel="stylesheet" href="<?= htmlspecialchars(app_url_path('/assets/vitrine.css?driver-add-focus=1&edo-card-layout=6&v=unload-client-menu-position&role-access=1&trip-transport-add-fleet=1&ticket-workflow=3&trip-driver-full-form=1&activity-day-chart=1&nav-overflow=1&unload-contact-count=1&dropoff-release=1&ticket-attachments=1&transport-statuses=3&display-scope-menu=2&margin-override=1&international-day-band=3&order-row-grey=1&executive-week=9&international-summary=1&expense-distance-formula=2&ticket-42-trip-copy=3&status-menu-scroll=1&unload-contact-extension=2&margin-color=1&two-day-slot=1&diagnostics-report-header=1&margin-rule-tiers=1&analytics-directions=1&margin-popup-width=1&analytics-column-width=1&analytics-divider=1&analytics-unload-points=1&full-cell-controls=1&onec-grid=2&analytics-access=2&expense-vat-layout=3&dropoff-copy-button=1&cancelled-carrier=2&trip-vat-display=3&terminal-pickup-filter=4&terminal-processing-pending=1&diadoc-layout=4&all-analytics-column-order=1&observer-labels=1&cancelled-status=4&transport-expense-clear-focus=1&transport-assignment-clear-focus=1&analytics-receivables=11&dropoff-keyboard=1&consignee-editor-focus=1&cell-history=1&ip-reports=6&terminal-invoice-tools=4&carrier-received-inbox=1&etrn-diadoc=1&invoice-templates=2&etrn-diadoc=6&etrn-party-rows=1&international-registers=4&client-billing-queue=2&billing-row-number=1&ezz-dialog=20&ezz-cell-ellipsis=1&ezz-source-columns=3&ezz-readiness=1&etrn-ezz-layout=3&billing-result-actions=2&billing-wide-dialog=1&diadoc-services-table=3&diadoc-rate-posting=1&diadoc-comparison-popup=5&diadoc-invoice-summary=3&billing-print-repair=2&diadoc-invoice-notice=3&announcement-focus=1&announcement-tone=1&notice-actions=1&diadoc-batch-toolbar=1&diadoc-invoice-actions=4&diadoc-difference-tone=4&incoming-toolbar=1&etrn-edo-address=1&etrn-directory-fields=1&etrn-source-colors=2&etrn-address-picker=9&etrn-directory-review=2&etrn-observers=1&etrn-status-view=3&etrn-send-t1=3&etrn-key=5&etrn-datetime=3&analytics-period=149'),ENT_QUOTES,'UTF-8') ?>">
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
$terminalInvoiceView=$terminalInvoiceView??false;
$billingView=$billingView??false;
$invoiceTemplatesView=$invoiceTemplatesView??false;
$carrierRegisterView=$carrierRegisterView??false;
$directory = $directory ?? null;
$isIntegrationDirectory = $directory==='integrations';
$isCroneDirectory = $directory==='crone';
$isDatabaseDumpDirectory = $directory==='database-dumps';
$isOnecData = $directory==='onec-data';
$isKonturData = $directory==='kontur-data';
$isDiadocData = $directory==='diadoc-data';
$clientCatalog = $directory === 'clients';
$tripRegistryView = $tripRegistryView ?? false;
$ezzView=($data['table']['tripView']??null)==='ezz';
$catalogGrid = $data['catalogGrid'] ?? null;
$terminalTariffs = $data['terminalTariffs'] ?? null;
$terminalDiscountDirectory = $data['terminalDiscountDirectory'] ?? null;
$canManageDiscountRows = !empty($terminalDiscountDirectory['canEdit']);
$canManageDirectory = $catalogGrid['canEdit'] ?? false;
$canReorderCatalogRows = ($catalogGrid['canReorder'] ?? $canManageDirectory)
    && !in_array($_GET['archive']??null,['1','all'],true);
$canManageRows = $canManageDirectory || (!$ezzView && !$tripRegistryView && !$carrierRegisterView && !$terminalInvoiceView && !$billingView && !$directory && !empty($data['table']['id']) &&
    workspace_can('table',(string)$data['table']['id'],'edit',$data['table']['id']));
$canDeleteRows = $canManageRows || !empty($catalogGrid['canDelete']);
$rowArchive = $catalogGrid['archive'] ?? (($_GET['archive']??null)==='1');
$isInternational = !$directory && workspace_international_table($data['table']['slug']??null);
$internationalDates = ($data['table']['slug']??null)===WORKSPACE_INTERNATIONAL_TABLE && $isInternational && !$rowArchive && isset($data['tripDateToday']);
$tripRowMenu = $data['tripRowMenu'] ?? null;
$rowRelatedLabel = $directory ? ($catalogGrid['relatedLabel']??null)
    : (($tripRowMenu['history']??workspace_role_matrix_can('journal.history'))?'История строки':null);
$showRowActions = $tripRowMenu===null ? ($canManageRows || $canDeleteRows || $rowRelatedLabel
    || $isIntegrationDirectory || $canManageDiscountRows) : in_array(true,$tripRowMenu,true);
if ($tripRowMenu!==null) {
    $canDeleteRows = $canDeleteRows && ($_GET['archive']??null)!=='all' && workspace_role_matrix_can('trip.delete');
}
$showRowDialog = $canDeleteRows || $canManageDiscountRows || !empty($tripRowMenu['archiveToggle']);
$showDraftRows = ($catalogGrid['canAdd'] ?? $canManageDirectory) && !$catalogGrid['archive']
    && !in_array($data['table']['catalogKind']??null,['edo-counterparties','carriers'],true);
// Version these entry points independently of the order of adjacent feature scripts.
$viewUrl = static function(string $path): string {
    $asset=explode('?',$path,2)[0];
    if ($asset==='/assets/vitrine-editor.js') $path.=(str_contains($path,'?') ? '&' : '?').'terminal-requisites=1';
    if (in_array($asset,[
        '/assets/vitrine-diadoc-invoice-preview.js',
        '/assets/vitrine-terminal-invoices.js',
        '/assets/vitrine-carrier-received-inbox.js',
    ],true)) {
        $path.=(str_contains($path,'?') ? '&' : '?').'invoice-cells=1';
    }
    return function_exists('app_url_path') ? app_url_path($path) : $path;
};
$currentTable = $data['table'] ?? ($directory ? ['id'=>0,'slug'=>'catalog-'.$directory,'title'=>workspace_order_status_directory($directory)['title']
    ?? ['clients'=>'Клиенты','employees'=>'Учётные записи','roles'=>'Роли','flight-statuses'=>'Статусы рейса','entries'=>'Справочник','integrations'=>'Интеграции','crone'=>'CRONE','database-dumps'=>'Дамп БД','onec-data'=>'Данные 1С','kontur-data'=>'Контур.Логистика','terminal-discounts'=>'Скидки терминалов'][$directory]] : workspace_table());
$managementTable = $currentTable['sourceTable'] ?? ($directory ? 'vyvoz' : $currentTable['slug']);
$directoryUrl = $catalogGrid ? '/vitrine?catalog='.$directory.match ($directory) {
    'entries','terminal-discounts' => '&id='.$catalogGrid['id'],
    'flight-statuses' => '&table='.$managementTable,
    default => '',
} : null;
if ($isIntegrationDirectory) $directoryUrl='/system/integrations';
if ($isCroneDirectory) $directoryUrl='/system/crone';
if ($isDatabaseDumpDirectory) $directoryUrl='/system/database-dumps';
if ($isOnecData) $directoryUrl='/onec-data';
if ($isKonturData) $directoryUrl='/kontur-data';
if ($isDiadocData) $directoryUrl='/diadoc-data';
$workspaceTables=workspace_tables();
$catalogFolders = [
    'Контрагенты' => [
        'clients' => workspace_role_matrix_can('catalog.clients') && workspace_client_grid_catalog()
            ? ['title'=>'Клиенты','url'=>'/vitrine?catalog=clients','current'=>$clientCatalog] : null,
        'carriers' => null,
        'fleet-drivers' => null,
        'edo-counterparties' => null,
        'trip-registry'=>trip_registry_allowed() && in_array('vyvoz',array_column($workspaceTables,'slug'),true)
            ? ['title'=>'Реестр рейсов','url'=>'/trip-registry','current'=>$tripRegistryView] : null,
    ],
    'Тех. справочники' => array_fill_keys(WORKSPACE_TECHNICAL_CATALOG_KINDS,null),
];
$boundCatalogMenu = $documentColorMenu = [];
$isGroupedCatalog = $clientCatalog;
$currentCatalogId = in_array($directory,['entries','terminal-discounts'],true) ? (int)($catalogGrid['id'] ?? 0) : 0;
$previewTable = vitrine_login_preview_table();
if ($previewTable && !in_array($previewTable['id'],array_column($workspaceTables,'id'),true)) $workspaceTables[] = $previewTable;
$catalogContextTable = $previewTable;
$requestedDirectoryTable=is_string($_GET['table']??null) ? $_GET['table'] : null;
if ($directory==='flight-statuses') $requestedDirectoryTable=$managementTable;
foreach ($workspaceTables as $availableTable) {
    $id=$availableTable['id'];
    if ($availableTable['slug']===$requestedDirectoryTable && workspace_international_table($requestedDirectoryTable) &&
        ($directory==='flight-statuses' || ($currentCatalogId && isset(workspace_international_resources()['catalogs'][$currentCatalogId]['tables'][$id])))) {
        $catalogContextTable=$availableTable;
        break;
    }
}
foreach ($workspaceTables as $availableTable) {
    if (!workspace_international_table($availableTable['slug'])) continue;
    if ($availableTable['id'] === $currentTable['id']
        || (!$catalogContextTable && $currentCatalogId && workspace_international_catalog_owner($currentCatalogId) === $availableTable['id'])) {
        $catalogContextTable = $availableTable;
        break;
    }
}
$internationalCatalogSlug=$catalogContextTable && workspace_international_table($catalogContextTable['slug'])
    ? $catalogContextTable['slug'] : null;
if ($internationalCatalogSlug!==null) $managementTable=$internationalCatalogSlug;
$onContextTable = $catalogContextTable && ($currentTable['id'] === $catalogContextTable['id'] || $directory==='flight-statuses');
$contextCatalogs = $catalogContextTable && ($onContextTable || $currentCatalogId !== 0)
    ? vitrine_attached_catalog_menu($catalogContextTable['id']) : [];
$inCatalogContext = $onContextTable || in_array($currentCatalogId, array_column($contextCatalogs, 'id'), true);
if ($inCatalogContext && workspace_international_table($catalogContextTable['slug']??null)) $catalogFolders=[];
$menuCatalogs = $inCatalogContext ? $contextCatalogs : vitrine_bound_catalog_menu($workspaceTables);

foreach ($menuCatalogs as $item) {
    $kind = $item['kind'];
    if ($kind==='carrier-register-template') continue;
    if (workspace_is_document_status_catalog($kind) || $kind==='international-order-statuses') {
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
if (!$inCatalogContext && workspace_role_matrix_can('catalog.contracts')) {
    $boundCatalogMenu[]=['kind'=>'contracts','title'=>'Договоры',
        'url'=>'/vitrine?catalog=contracts','current'=>$directory==='contracts'];
}
$invoiceCatalog=!$inCatalogContext && workspace_role_matrix_can('accounting.templates.view')
    && workspace_role_matrix_can('catalog.clients') ? workspace_client_grid_catalog() : null;
if ($invoiceCatalog && workspace_can('catalog',(string)$invoiceCatalog['id'],'view')) {
    $boundCatalogMenu[]=['kind'=>'invoice-templates','title'=>'Шаблоны счетов',
        'url'=>'/accounting/invoice-templates','current'=>$invoiceTemplatesView];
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
$analyticsView=$analyticsView??false;
$ipReportsView=$ipReportsView??false;
$showIpReportsMenu=workspace_role_matrix_can('ip.reports.view');
$showRoleMatrix=workspace_role_matrix_is_admin();
$showOnecMenu=in_array('superadmin',workspace_current_role_codes(),true);
require_once __DIR__.'/../src/WorkspaceDiadocRateAccess.php';
$isSystemDirectory = $isCroneDirectory || $isDatabaseDumpDirectory || $roleMatrixView || isset($systemDirectoryLinks[$directory]);
$showDiagnostics = function_exists('diagnostics_enabled') && diagnostics_enabled();
$showDiagnosticsMenu = $showDiagnostics && diagnostics_superadmin();
$showActivityMenu = workspace_role_matrix_can('activity.top');
$showAnalyticsMenu = workspace_analytics_can_enter();
$canOpenStatuses = workspace_role_matrix_can('status.trips') &&
    (!$directory || $inCatalogContext || in_array('vyvoz',array_column($workspaceTables,'slug'),true));
$canViewClientColors = !$inCatalogContext && workspace_can('system','client-order-statuses','view');
$tripTable = null;
foreach ($workspaceTables as $availableTable) if ($availableTable['slug']==='vyvoz') { $tripTable=$availableTable; break; }
$tripFieldColorMenu = $tripTable && !$inCatalogContext ? array_filter(workspace_trip_field_status_directories(),
    static fn(string $column): bool=>workspace_trip_field_status_can($tripTable,$column,'view'),ARRAY_FILTER_USE_KEY) : [];
$tripStatusNavLabels = ['C'=>'Слот', 'K'=>'Выгрузка', 'M'=>'Сдача', 'N'=>'Слот/заявка', 'P'=>'Водитель', 'S'=>'Перевозчик', 'F'=>'Дата загрузки', 'G'=>'Время загрузки',
    'H'=>'Номер КТК', 'I'=>'Тип контейнера', 'X'=>'Доход', 'Y'=>'Расход', 'AC'=>'Заказчик', 'AE'=>'Грузополучатель'];
$documentStatusNavLabels = [
    'international-order-statuses'=>'Заявки по перевозкам',
    'assignment-statuses'=>'Поручения', 'etrn-statuses'=>'ЭТрН', 'etrn-signing-statuses'=>'Подписание ЭТРН', WORKSPACE_EZZ_STATUS_CATALOG=>WORKSPACE_EZZ_STATUS_TITLE,
    WORKSPACE_ETRN_STATUS_CATALOG=>WORKSPACE_ETRN_STATUS_TITLE,
];
$isColorDirectory = $directory==='flight-statuses' || ($directory!==null && workspace_order_status_directory($directory)!==null) ||
    ($directory==='entries' && (workspace_is_document_status_catalog($catalogKind) || $catalogKind==='international-order-statuses'));
$preferences=empty($error) ? ($data['preferences']??workspace_preferences($currentTable)) : [];
$systemLayout=!empty($preferences['editsLayoutDefaults']);
$isAvtovyvoz = !$carrierRegisterView && !$directory && $currentTable['slug']==='vyvoz';
$tripClientCopy = !$ezzView && $isAvtovyvoz && vitrine_trip_client_copy_allowed();
$selectableOrderRows = !$ezzView && !$directory && !$carrierRegisterView && !$terminalInvoiceView && !$billingView && !in_array($_GET['archive']??null,['1','all'],true)
    && workspace_vitrine_supports_row_selection($currentTable['slug']);
$tripView = $currentTable['tripView'] ?? '';
$tripEtrnView=$tripView==='etrn';
$tripViewFragment = $tripViewFragment ?? false;
$showTripRowOrder = !$tripEtrnView && $selectableOrderRows && empty($error) && ($internationalDates ||
    ($isAvtovyvoz && in_array('F',array_column($data['columns']??[],'letter'),true)));
$orderDateField = workspace_vitrine_order_date_field($currentTable['slug']);
$canReorderTripRows = $showTripRowOrder && $canManageRows;
$quickCatalogs = !$ezzView && $isAvtovyvoz && !$billingView && !$rowArchive && empty($error) ? vitrine_quick_catalogs($currentTable) : [];
$restoreOrderViewport = ($isAvtovyvoz || $isInternational) && !$billingView && !$rowArchive && empty($error);
$loginArrival = $restoreOrderViewport && ($_GET['from']??null)==='login';
$defaultGridWidth = $currentTable['defaultGridWidth'] ?? 'full';
$gridWidth = $preferences['settings']['layoutWidth'] ?? $defaultGridWidth;
$columns = $data['columns'] ?? [];
$invoiceResults = array_filter($columns,static fn(array $column): bool=>!empty($column['tripInvoiceResult']));
$invoiceGroups = array_values(array_unique(array_column($invoiceResults,'tripInvoiceGroup')));
$initialLayout = workspace_grid_initial_columns($columns,$preferences);
$columnFilters = (array)($data['columnFilters'] ?? []);
$filterColumns = $columns && !$tripRegistryView && !$carrierRegisterView && !$terminalInvoiceView ? workspace_column_filter_columns($currentTable) : [];
$rows = $data['rows'] ?? [];
$initialTripWindow = $data['initialTripWindow'] ?? null;
$tripDraft = $data['tripDraft'] ?? null;
$columnClass='vitrine_column_class';
$navFolder = '<svg class="nav-icon" viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="2" stroke-linecap="round" stroke-linejoin="round" aria-hidden="true"><path d="M5 4h4l3 3h7a2 2 0 0 1 2 2v9a2 2 0 0 1 -2 2H5a2 2 0 0 1 -2 -2V6a2 2 0 0 1 2 -2z"/></svg>';
$navChevron = '<svg class="nav-chevron" viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="2" stroke-linecap="round" stroke-linejoin="round" aria-hidden="true"><path d="m9 6 6 6 -6 6"/></svg>';
if ($analyticsView) {
    require __DIR__.'/vitrine-analytics.php';
    return;
}
if ($ipReportsView) {
    require __DIR__.'/vitrine-ip-reports.php';
    return;
}
if ($tripViewFragment) ob_start();
?>
<!doctype html>
<html lang="ru" data-color-preset="<?= ($preferences['colorPreset']['value']??$preferences['defaultColorPreset']['value']??null)==='night' ? 'night' : 'light' ?>">
<head><meta name="app-base-path" content="<?= htmlspecialchars(runtime_config()['APP_BASE_PATH'],ENT_QUOTES,'UTF-8') ?>">
  <meta charset="utf-8">
  <?php require __DIR__.'/favicon.php'; ?>
  <meta name="viewport" content="width=device-width, initial-scale=1">
  <meta name="csrf-token" content="<?= $escape(csrf_token()) ?>">
  <meta name="workspace-activity-clock" content="<?= (int)(microtime(true)*1000) ?>" data-session="<?= workspace_activity_session_key() ?>">
  <meta name="vitrine-navigation-account" content="<?= (int)$currentUser['id'] ?>" data-viewport-cookie="<?= $escape(workspace_trip_viewport_cookie()) ?>"<?= $restoreOrderViewport ? ' data-initialize-trip' : '' ?>>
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
  <meta id="vitrine-trip-date-groups" data-date-column="<?= $escape($orderDateField) ?>" data-days-ahead="<?= $internationalDates ? 0 : WORKSPACE_TRIP_DAYS_AHEAD ?>"<?= $internationalDates ? ' data-group-by-month' : '' ?> data-today="<?= $escape($data['tripDateToday']??'') ?>" content="<?= $escape(wjson($data['tripDateGroups']??[])) ?>">
  <?php endif; ?>
  <?php if ($initialTripWindow!==null): ?>
  <meta id="vitrine-trip-startup" data-view="<?= $escape($isInternational ? WORKSPACE_INTERNATIONAL_TABLE : $tripView) ?>" data-account="<?= (int)$currentUser['id'] ?>" content="<?= $escape(workspace_trip_viewport_cookie()) ?>">
  <?php endif; ?>
  <?php if (!empty($data['containerTypeRules'])): ?>
  <meta id="vitrine-container-type-rules" content="<?= $escape(wjson($data['containerTypeRules'])) ?>">
  <?php endif; ?>
  <script src="<?= $escape($viewUrl('/assets/vitrine-page-navigation.js?v=terminal-views-handoff&viewport-import=1&trip-opening=2&international-position=1&trip-transit=1&trip-etrn=1')) ?>"<?= !$embeddedCatalog ? ' data-await-tab' : '' ?>></script>
  <script src="<?= $escape($viewUrl('/assets/vitrine-theme.js?v=ticket-palette&trip-opening=2&international-day-band=2')) ?>"<?= !$terminalTariffs && ($initialLayout['widths'] || $initialLayout['visiblePinned']) ? ' data-prepare-grid-layout' : '' ?>></script>
  <meta id="workspace-preferences" name="workspace-preferences" content="<?= $escape(wjson($preferences)) ?>">
  <meta name="workspace-event-cursor" content="<?= (int)$eventCursor ?>">
  <?php if ($internationalCatalogSlug!==null || workspace_international_table($currentTable['slug'])): ?>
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
  <script defer blocking="render" data-vitrine-gate-script src="<?= $escape($viewUrl('/assets/vitrine-tab-gate.js?v=document-ready-frame&analytics-margin-lock=1&billing-focus=1&parallel-workspaces=1&diagnostic-steps=1')) ?>"></script>
  <template id="vitrine-startup-scripts">
  <script data-src="<?= $escape($viewUrl('/assets/workspace-activity.js?v=legacy-tables')) ?>"></script>
  <script data-src="<?= $escape($viewUrl('/assets/vitrine-view-lifecycle.js?v=tab-ownership')) ?>"></script>
  <script data-src="<?= $escape($viewUrl('/assets/vitrine-field-help.js?v=3')) ?>"></script>
  <script data-src="<?= $escape($viewUrl('/assets/vitrine-ezz.js?v=93')) ?>"></script>
  <?php if ($quickCatalogs || $isAvtovyvoz): ?>
  <script data-src="<?= $escape($viewUrl('/assets/vitrine-quick-catalog.js?v=analytics-margin-popup&history=1')) ?>"></script>
  <?php endif; ?>
  <?php if (!empty($data['dropoffEnabled']) || $isAvtovyvoz): ?>
  <script data-src="<?= $escape($viewUrl('/assets/vitrine-dropoff.js?view-mount=1&dropoff-copy-button=1&dropoff-whole-row=1&dropoff-trip-copy=1&ticket-84-copy=1&dropoff-summary=1')) ?>"></script>
  <script data-src="<?= $escape($viewUrl('/assets/vitrine-trip-unload.js?view-mount=1&contacts=1&point-color=1&observers=3&consignees=1')) ?>"></script>
  <?php endif; ?>
  <?php if ($showDiagnostics): ?><script data-src="<?= $escape($viewUrl('/assets/vitrine-diagnostics.js?v=device-profile&coverage=1&opening-steps=1')) ?>"></script><?php endif; ?>
  <?php if (in_array($currentTable['catalogKind']??null,['edo-counterparties','carriers'],true)): ?>
  <script data-src="<?= $escape($viewUrl('/assets/vitrine-edo-party-card.js?v=13')) ?>"></script>
  <?php endif; ?>
  <?php if (in_array($currentTable['catalogKind']??null,['clients','terminals-main','unload-points'],true) || $directory==='clients'): ?>
  <script data-src="<?= $escape($viewUrl('/assets/vitrine-directory-address-card.js?v=13')) ?>"></script>
  <?php endif; ?>
  <script data-src="<?= $escape($viewUrl('/assets/vitrine-grid-scope.js?kontur-tabs=1&onec-grid=3&idle-invoices=1&v=terminal-requisites&view-mount=1&invoice-actual-margins=1&settlement-margin=1&carrier-fleet=1&shared-search=1&ticket-44-client-copy=1&manual-service-amount=1&expense-vat=1&observer-edo=1&diadoc-tabs=1&invoice-template-layout=2&database-dump-group=1&etrn-columns=1&trip-client-billing=1&ezz-filter-scope=1&ezz-main-column=1&etrn-ezz-column=1')) ?>"></script>
  <script data-src="<?= htmlspecialchars(app_url_path('/assets/workspace-paths.js'),ENT_QUOTES,'UTF-8') ?>"></script><script data-src="<?= htmlspecialchars(app_url_path('/assets/vitrine-notifications.js?v=invoice-overlay-8&announcements=2'),ENT_QUOTES,'UTF-8') ?>"></script>
  <?php if (diadoc_invoice_inbox_available()): ?>
  <script data-src="<?= $escape($viewUrl('/assets/vitrine-diadoc-invoice-notices.js?v=15')) ?>"></script>
  <?php endif; ?>
  <?php if ($isDatabaseDumpDirectory && ($_GET['unavailable']??null)==='1'): ?><script data-src="<?= $escape($viewUrl('/assets/vitrine-database-dumps.js')) ?>"></script><?php endif; ?>
  <?php if ($roleMatrixView): ?><script data-src="<?= $escape($viewUrl('/assets/vitrine-role-access.js?v=1')) ?>"></script><?php endif; ?>
  <?php if ($isCroneDirectory): ?><script data-src="<?= $escape($viewUrl('/assets/vitrine-onec-crone.js?v=invoice-connection')) ?>"></script><?php endif; ?>
  <?php if (!empty($data['onecReceivables'])): ?>
  <script data-src="<?= $escape($viewUrl('/assets/vitrine-onec-receivables.js?v=1')) ?>"></script>
  <?php endif; ?>
  <?php if (!$embeddedCatalog && workspace_tickets_can_create()): ?>
  <script data-src="<?= $escape($viewUrl('/assets/vitrine-tickets.js?v=attachments-highlight&reopen=1&close-message=2')) ?>"></script>
  <?php endif; ?>
  <script data-src="<?= $escape($viewUrl('/assets/vitrine-clipboard-menu.js?v=protected-columns&container-paste=1&numbered-rows=2&unload-points=1&unload-row-menu=1&carrier-fleet=1&transport-copy=1&shared-row-operations=1&trip-formula-copy=1&expense-editor-paste=1&dropoff-menu-paste=1&table-copy=1&cell-history=1&terminal-services-copy=1&invoice-row-shortcut=1&carrier-logists=1')) ?>"></script>
  <script data-src="<?= htmlspecialchars(app_url_path('/assets/vitrine.js?v=topbar-opens-right&time-range=1'),ENT_QUOTES,'UTF-8') ?>"></script>
  <script data-src="<?= $escape($viewUrl('/assets/vitrine-column-resize.js?v=2')) ?>"></script>
  <script data-src="<?= $escape($viewUrl('/assets/vitrine-display.js?carrier-registers=2&column-resize=1&v=initial-grid-layout&view-mount=1&delivered-row=1&column-drag=1&settlement-system-colors=2&unload-points=1&undo-scopes=1&ticket-palette=1&trip-row-number-fit=1&margin-color=1&margin-rule-tiers=1&expense-vat-layout=1&cancelled-carrier=2&trip-vat-display=3&consignees=1&terminal-invoice-resize=1&international-display-letter=3&client-billing-layout=2&diadoc-check-color=1&ezz-column-search=2&etrn-edo-address=1&etrn-directory-fields=1&etrn-source-colors=1')) ?>"></script>
  <?php if ($isAvtovyvoz && workspace_role_matrix_can('trip.cell-history')): ?>
  <script data-src="<?= $escape($viewUrl('/assets/vitrine-trip-cell-history.js?v=3')) ?>"></script>
  <?php endif; ?>
  <?php if (!empty($data['containerTypeRules']) || $isAvtovyvoz): ?>
  <script data-src="<?= $escape($viewUrl('/assets/vitrine-container-rules.js?view-mount=1')) ?>"></script>
  <?php endif; ?>
  <?php if (!$directory): ?>
  <script data-src="<?= htmlspecialchars(app_url_path('/assets/vitrine-statuses.js?view-mount=1&live-window=2'),ENT_QUOTES,'UTF-8') ?>"></script>
  <?php endif; ?>
  <script data-src="<?= $escape($viewUrl('/assets/vitrine-select.js?v=filter-field-anchor&option-display=1')) ?>"></script>
  <?php if ($filterColumns || $isAvtovyvoz): ?>
  <script data-src="<?= $escape($viewUrl('/assets/vitrine-column-filters.js?v=filter-layer-field&view-mount=2&async-window=1')) ?>"></script>
  <?php endif; ?>
  <script data-src="<?= htmlspecialchars(app_url_path('/assets/vitrine-slot.js?v=counterparty-invoice-columns&decimal-weight=2&time-range=1&cargo-weights=1&driver-documents=3&two-day-slot=1&round-trip-margin=1&cargo-value-decimals=1'),ENT_QUOTES,'UTF-8') ?>"></script>
  <script data-src="<?= $escape($viewUrl('/assets/vitrine-time-picker.js?v=load-time-range&two-day-slot=1&etrn-datetime=1&announcements=1')) ?>"></script>
  <script data-src="<?= $escape($viewUrl('/assets/vitrine-calendar.js?v=slot-date-window-removed&full-year-grid=1&driver-documents=2&two-day-slot=1&ezz-dates=1&etrn-datetime=1')) ?>"></script>
  <?php if (($currentTable['catalogKind']??null)==='fleet-drivers' || $isAvtovyvoz || in_array(true,array_column($columns,'tripTransportCard'),true)): ?>
  <script data-src="<?= $escape($viewUrl('/assets/vitrine-driver-fields.js?v=1')) ?>"></script>
  <?php endif; ?>
  <?php if ($directory==='clients' || ($currentTable['catalogKind']??null)==='fleet-drivers'): ?>
  <script data-src="<?= $escape($viewUrl('/assets/vitrine-driver-directory-card.js?v=7')) ?>"></script>
  <?php endif; ?>
  <?php if (!$embeddedCatalog): ?>
  <script data-src="<?= $escape($viewUrl('/assets/vitrine-announcements.js?v=9')) ?>"></script>
  <?php endif; ?>
  <?php if ($isAvtovyvoz): ?>
  <script data-src="<?= $escape($viewUrl('/assets/vitrine-person-names.js?v=trip-card-expense')) ?>"></script>
  <?php endif; ?>
  <script data-src="<?= $escape($viewUrl('/assets/vitrine-undo.js?v=history-targets&view-mount=1&delivered-trip-lock=1&undo-scopes=5&terminal-services-focus=2&parallel-workspaces=2')) ?>"></script>
  <script data-src="<?= $escape($viewUrl('/assets/vitrine-trip-delivered.js?v=trip-order-structured&view-mount=2&carrier-only=1&inline-expense-hint=1&cancelled-transport-clear=2&transport-expense-clear=4')) ?>"></script>
  <?php if ($isInternational && !empty($currentTable['internationalRegisters'])): ?>
  <script data-src="<?= $escape($viewUrl('/assets/vitrine-international-editor.js?v=7')) ?>"></script>
  <?php endif; ?>
  <script data-src="<?= $escape($viewUrl('/assets/vitrine-editor.js?v=grid-embedded-field&view-mount=1&container-paste=1&trip-status=normal&numbered-rows=2&row-feedback=2&invoice-forms=1&settlement-amounts=1&delivered-trip-lock=2&unload-points=2&deferred-drafts=2&live-color-options=3&carrier-fleet=1&trip-opening=2&dropoff-copy=1&decimal-weight=3&terminal-fields=1&clear-range=3&cargo-places-text=1&unload-contacts=2&transport-copy=1&transport-statuses=3&trip-expense-hints=3&trip-logist=1&margin-override=1&international-order-date=1&shared-order-draft=1&shared-row-operations=1&international-summary=1&expense-distance-formula=2&time-range=1&cargo-weights=1&trip-formula-copy=1&column-status-catalogs=1&driver-documents=2&two-day-slot=1&margin-rule-tiers=1&expense-vat=11&dropoff-copy-button=1&trip-vat-display=1&virtual-range-copy=1&terminal-pickup-filter=1&ticket-80-copy=1&round-trip-margin=1&observers=2&cancelled-status=3&cargo-value-decimals=1&trip-transit=1&transit-draft-status=1&dropoff-keyboard=1&consignees=2&table-copy=4&terminal-services-copy=4&international-registers=6&international-toolbar=1&database-dump-link=1&international-requests-staff=1&parallel-workspaces=2&terminal-address-draft=1&edo-address-card=1&ticket-138-copy=1&ezz-double-click=1&carrier-logists=1')) ?>"></script>
  <?php if ($isAvtovyvoz || in_array(true,array_column($columns,'tripTransportCard'),true)): ?>
  <script data-src="<?= $escape($viewUrl('/assets/vitrine-trip-transport.js?driver-fields=1&v=trip-order-structured-2&view-mount=1&trip-status=normal&delivered-trip-lock=1&add-fleet=3&transport-statuses=3&inline-expense-hint=1&driver-documents=2&cancelled-transport-clear=1&transport-expense-clear=1&transit-draft-status=1')) ?>"></script>
  <?php if ($isAvtovyvoz && isset($currentTable['id'])):
      require_once __DIR__.'/../src/WorkspaceTripEtrn.php';
      if (workspace_trip_etrn_can_view($currentTable)): ?>
      <script data-src="<?= $escape($viewUrl('/assets/vitrine-trip-etrn.js?v=107&key-check=8')) ?>"></script>
      <?php endif; ?>
  <?php endif; ?>
  <?php endif; ?>
  <?php if ($isAvtovyvoz || in_array(true,array_column($columns,'tripDriverCard'),true)): ?>
  <script data-src="<?= $escape($viewUrl('/assets/vitrine-trip-driver.js?v=trip-copy-preview&view-mount=1&carrier-only=1&ticket-25=1')) ?>"></script>
  <?php endif; ?>
  <?php if ($isAvtovyvoz || in_array(true,array_column($columns,'tripServicesCard'),true)): ?>
  <script data-src="<?= $escape($viewUrl('/assets/vitrine-trip-services.js?v=terminal-tariff-dates&view-mount=1&discount-ink=1&terminal-fields=1&manual-service-amount=2&terminal-client-price=1&diagnostics-coverage=1&fill-empty-rate=1&stored-gtd-storage=1')) ?>"></script>
  <?php endif; ?>
  <?php if ($isAvtovyvoz || $invoiceGroups): ?>
  <script data-src="<?= $escape($viewUrl('/assets/vitrine-trip-invoices.js?v=invoice-comparison&view-mount=2&billing-links=1&carrier-idle-plan=1')) ?>"></script>
  <?php endif; ?>
  <?php if (($isAvtovyvoz && !$rowArchive) || $internationalDates): ?>
  <script data-src="<?= $escape($viewUrl('/assets/vitrine-trip-date-groups.js?v=stable-trip-drop&numbered-rows=3&undated-drafts=1&live-window=2&order-proof=1&days-ahead=1&trip-opening=2&international-months=2&trip-transit=1')) ?>"></script>
  <?php endif; ?>
  <script data-src="<?= $escape($viewUrl('/assets/vitrine-rows.js?v=stable-trip-drop&integration-grid=1&trip-status=normal&row-token=1&numbered-rows=3&row-feedback=2&undated-drafts=1&invoice-actual-margins=3&invoice-comparison=1&settlement-amounts=1&delivered-trip-lock=1&unload-points=1&undo-scopes=1&live-window=2&deferred-drafts=3&row-ranges=1&latest-query=2&trip-opening=2&decimal-weight=1&terminal-fields=1&unload-contacts=1&live-driver-phone=1&carrier-only=1&international-months=1&international-position=2&shared-row-operations=1&compact-order-geometry=2&international-summary=1&ticket-42-trip-copy=1&cargo-weights=1&margin-color=1&diagnostics-coverage=1&margin-rule-tiers=1&unload-point-color=1&row-ordinals=1&virtual-range-copy=1&terminal-pickup-filter=2&round-trip-margin=1&terminal-processing-pending=1&cancelled-status=3&stored-gtd-storage=1&transit-draft-status=1&terminal-services-copy=2&international-registers=6&international-toolbar=1&parallel-workspaces=2')) ?>"></script>
  <?php if (($isAvtovyvoz && !$rowArchive) || $internationalDates): ?>
  <script data-src="<?= $escape($viewUrl('/assets/vitrine-day-jump.js?v=calendar-today&view-mount=2')) ?>"></script>
  <?php endif; ?>
  <?php if ($canReorderCatalogRows || $showTripRowOrder || ($isAvtovyvoz && !$rowArchive) || ($invoiceTemplatesView && $data['invoiceTemplates']['canEdit'])): ?>
  <script data-src="<?= $escape($viewUrl('/assets/vitrine-catalog-order.js?v=stable-trip-drop-edge&view-mount=1&numbered-rows=2&discount-rows=1&live-window=2&order-proof=1&trip-opening=2&compact-order-geometry=2&ticket-42-trip-copy=1&row-ordinals=1&trip-vat-display=1&margin-day=1&selected-trip-move=4&trip-transit=3&invoice-template-order=2')) ?>"></script>
  <?php endif; ?>
  <script data-src="<?= htmlspecialchars(app_url_path('/assets/workspace-live.js?v=read-only-polling&scoped-http=1&international-live=1'),ENT_QUOTES,'UTF-8') ?>"></script>
  <script data-src="<?= $escape($viewUrl('/assets/vitrine-grid-range.js?v=protected-columns&view-mount=1&container-paste=1&numbered-rows=2&row-feedback=2&invoice-forms=1&selected-delete=1&delivered-trip-lock=1&unload-points=1&dropoff-copy=1&clear-range=3&transport-copy=1&shared-row-operations=1&copy-source-table=1&ticket-42-trip-copy=3&ticket-44-client-copy=1&trip-formula-copy=1&client-status-copy=1&trip-copy-profile=1&expense-editor-paste=1&dropoff-whole-row=1&dropoff-trip-copy=1&virtual-range-copy=1&ticket-80-copy=1&ticket-84-copy=1&round-trip-margin=1&clipboard-empty-selection=1&observers=2&consignees=1&table-copy=4&preserve-inspection-range=1&terminal-services-copy=1&ticket-138-copy=1')) ?>"></script>
  <script data-src="<?= $escape($viewUrl('/assets/vitrine-range-paste.js?v=remember-trip-selection&view-mount=1&container-paste=1&trip-status=normal&numbered-rows=2&delivered-trip-lock=1&dropoff-copy=1&clear-range=3&transport-copy=1&trip-order-dialog=2&carrier-only=1&shared-row-operations=1&flat-draft-slots=2&expense-copy=2&dropoff-whole-row=2&observers=2&transit-draft-status=1&consignees=1&carrier-logists=1')) ?>"></script>
  <script data-src="<?= $escape($viewUrl('/assets/workspace-grid.js?v=row-clipboard-tab-ownership&trip-row-actions=1&row-feedback=2&invoice-forms=1&reorder-event=1&live-window=2&trip-range-events=1&carrier-only=1&international-order-date=1&margin-color=1&terminal-pickup-filter=1&observers=2&trip-transit=1&consignees=1&international-toolbar=1&parallel-workspaces=1')) ?>"></script>
  <?php if ($selectableOrderRows): ?>
  <script data-src="<?= $escape($viewUrl('/assets/vitrine-row-clipboard.js?v=context-paste-anchor&view-mount=1&trip-status=normal&numbered-rows=2&selected-delete=1&shared-row-operations=1&expense-editor-paste=1')) ?>"></script>
  <?php endif; ?>
  <?php if (!$directory): ?>
  <script data-src="<?= htmlspecialchars(app_url_path('/assets/workspace-presence.js?v=short-names-1&view-mount=1'),ENT_QUOTES,'UTF-8') ?>"></script>
  <?php endif; ?>
  <script data-src="<?= $escape($viewUrl('/assets/vitrine-catalog-search.js?v=analytics-margin-popup&terminal-pickup-filter=1&terminal-invoices=1&carrier-registers=1&trip-billing-search=1&incoming-filter=2&manual-origin=1')) ?>"></script>
  <?php if (isset($diadocInvoiceTab)): ?>
  <script data-src="<?= $escape($viewUrl('/assets/vitrine-diadoc-invoice-preview.js?v=72&hub-trip-check=1&idle-comparison=1&invoice-recovery=1&recovery-status=2&register-review=1&document-status-columns=1')) ?>"></script>
  <?php endif; ?>
  <?php if ($carrierRegisterView && workspace_carrier_register_tab()==='incoming'): ?>
  <script data-src="<?= $escape($viewUrl('/assets/vitrine-carrier-received-inbox.js?v=49&hub-trip-check=1&incoming-filter=1&manual-origin=1&recovery-status=1&register-review=1')) ?>"></script>
  <?php elseif ($carrierRegisterView): ?>
  <script data-src="<?= $escape($viewUrl('/assets/vitrine-carrier-registers.js?v=carrier-invoices-18&shared-amounts=1')) ?>"></script>
  <?php endif; ?>
  <?php if ($terminalInvoiceView): ?>
  <script data-src="<?= $escape($viewUrl('/assets/vitrine-terminal-invoices.js?v=38&hub-trip-check=1&incoming-filter=1&manual-origin=1&recovery-status=1&register-review=1')) ?>"></script>
  <?php endif; ?>
  <?php if ($terminalTariffs !== null): ?>
  <script data-src="<?= $escape($viewUrl('/assets/vitrine-terminal-tariffs.js?v=tariff-price-dialog&discounts=1&undo-scopes=1')) ?>"></script>
  <?php endif; ?>
  <?php if (($terminalTariffs['canEditDiscount']??false) || ($terminalDiscountDirectory['canEdit']??false)): ?>
  <script data-src="<?= $escape($viewUrl('/assets/vitrine-terminal-discounts.js?v=grid-drafts&tab-ownership=1&row-actions=1')) ?>"></script>
  <?php endif; ?>
  <script data-src="<?= $escape($viewUrl('/assets/vitrine-table-export.js?v=directory-visible-columns&view-mount=1&trip-registry=1')) ?>"></script>
  <?php if ($tripRegistryView): ?>
  <script data-src="<?= $escape($viewUrl('/assets/vitrine-trip-registry.js?v=2')) ?>"></script>
  <?php endif; ?>

  <?php if (($directory!=='clients' && $canManageDirectory && workspace_directory_excel_supported($directory,$currentTable['catalogKind']??null)) || ($terminalTariffs['canEdit']??false)): ?>
  <script data-src="<?= $escape($viewUrl('/assets/vitrine-directory-import.js?v=terminal-tariff-labels&discounts=1')) ?>"></script>
  <?php endif; ?>
  <?php if ($invoiceTemplatesView || $showRowDialog || $showRowActions || $showDraftRows || !empty($catalogGrid['canSetEmployeeAccess'])): ?>
  <script data-src="<?= $escape($viewUrl('/assets/vitrine-directory-actions.js?v=crone-row-menu&carrier-kpp=1&fixed-integration-rows=1&trip-status=normal&numbered-rows=2&row-feedback=2&selected-delete=1&discount-rows=1&trip-opening=2&trip-row-menu=1&shared-row-operations=1&cancelled-status=3&transit-draft-status=1&invoice-template-menu=1')) ?>"></script>
  <?php endif; ?>
  <?php if ($invoiceTemplatesView || $billingView): ?>
  <script data-src="<?= $escape($viewUrl('/assets/vitrine-client-invoice.js?v=template-grid&client-grid=13&invoice-tokens=2&billing-repair=5&unit=1&groups=1')) ?>"></script>
  <?php endif; ?>
  <?php if ($isAvtovyvoz && !$billingView && !$directory && workspace_role_matrix_can('trip.billing.view')
      && workspace_role_matrix_can('trip.billing.prepare')): ?>
  <script data-src="<?= $escape($viewUrl('/assets/vitrine-billing-repair-route.js?v=2')) ?>"></script>
  <?php endif; ?>
  <?php if ($billingView): ?>
  <script data-src="<?= $escape($viewUrl('/assets/vitrine-trip-client-billing.js?v=48&confirm-gross=1&row-number=1')) ?>"></script>
  <?php endif; ?>
  <?php if ($isIntegrationDirectory): ?>
  <script data-src="<?= $escape($viewUrl('/assets/vitrine-integrations.js?v=journal-menu&check-result-reconcile=1&failed-save-draft=2&check-keyboard=4')) ?>"></script>
  <?php endif; ?>
  <?php if (!empty($catalogGrid['unloadPoints'])): ?>
  <script data-src="<?= $escape($viewUrl('/assets/vitrine-unload-contacts.js?v=phone-extension-2')) ?>"></script>
  <?php endif; ?>
  <?php if ($billingView || $terminalInvoiceView || !empty($catalogGrid['clientUnloadCatalog']) || !empty($catalogGrid['clientManagers']) || !empty($catalogGrid['carrierFleet'])): ?>
  <script data-src="<?= $escape($viewUrl('/assets/vitrine-client-relations-keyboard.js')) ?>"></script>
  <?php endif; ?>
  <?php if (!empty($catalogGrid['clientUnloadCatalog'])): ?>
  <script data-src="<?= $escape($viewUrl('/assets/vitrine-client-unload-points.js?v=edo-address-edit-2&unload-row-menu-role=1')) ?>"></script>
  <?php endif; ?>
  <?php if (!empty($catalogGrid['clientManagers']) || !empty($catalogGrid['carrierFleet'])): ?>
  <script data-src="<?= $escape($viewUrl('/assets/vitrine-client-managers.js?v=carrier-logists-1')) ?>"></script>
  <?php endif; ?>
  <?php if (!empty($catalogGrid['carrierFleet'])): ?>
  <script data-src="<?= $escape($viewUrl('/assets/vitrine-carrier-fleet.js?v=transport-search-1')) ?>"></script>
  <?php endif; ?>
  <?php if ($clientCatalog || $directory === 'entries'): ?>
  <script data-src="<?= $escape($viewUrl('/assets/vitrine-client-catalog.js?v=carrier-fleet-cell')) ?>"></script>
  <?php elseif ($directory === 'employees'): ?>
  <script data-src="<?= $escape($viewUrl('/assets/workspace-auth.js?v=document-navigation')) ?>"></script>
  <?php endif; ?>
  <?php if ($isAvtovyvoz && empty($error)): ?>
  <script data-src="<?= $escape($viewUrl('/assets/vitrine-view-switch.js?v=tab-ownership-checked&terminal-pickup-filter=1&opening-steps=1')) ?>"></script>
  <?php endif; ?>
  </template>
</head>
<?php if ($tripViewFragment): $tripViewHead=ob_get_clean(); ob_start(); else: ?>
<body class="vitrine<?= $clientCatalog ? ' vitrine-catalog-page' : '' ?>"<?php if ($directory): ?> data-vitrine-catalog="<?= $escape($directory) ?>" data-vitrine-catalog-kind="<?= $escape($currentTable['catalogKind']??'') ?>"<?php endif; ?><?php if (($currentTable['catalogKind']??'')==='margin-rules'): ?> data-margin-global-label="<?= $escape(WORKSPACE_MARGIN_GLOBAL_LABEL) ?>"<?php endif; ?><?= $isAvtovyvoz && vitrine_copy_diagnostics_enabled() ? ' data-copy-diagnostics' : '' ?> <?php if ($isAvtovyvoz): ?>data-expense-vat-options="<?= $escape(wjson(WORKSPACE_EXPENSE_VAT_OPTIONS)) ?>"<?= workspace_expense_vat_can_choose() ? ' data-expense-vat-can-choose' : '' ?><?= workspace_expense_vat_can_complete_legacy() ? ' data-expense-vat-can-complete-legacy' : '' ?> <?php endif; ?>data-workspace-user="<?= (int)$currentUser['id'] ?>" data-workspace-table="<?= $escape($currentTable['slug']) ?>"<?= $selectableOrderRows ? ' data-vitrine-row-selection' : '' ?>>
<?php require __DIR__.'/vitrine-tab-message.php'; ?>
<a class="vitrine-skip" href="#workspace" data-vitrine-tab-skip hidden>К таблице</a>
<div class="app app--workspace<?= $embeddedCatalog ? ' vitrine-embedded-catalog' : '' ?>" data-vitrine-tab-workspace<?php if ($embeddedCatalog): ?>
     data-vitrine-tab-embedded="<?= ($_GET['quickCatalog']??null)==='marginRules' ? 'analytics' : '' ?>"<?php endif; ?> hidden inert>
  <?php if (!$embeddedCatalog): ?>
  <?php require __DIR__.'/vitrine-topbar.php'; ?>
  <?php endif; ?>
  <?php endif; ?>
  <main class="content ui-detail-card" id="workspace" tabindex="-1">
    <?php if ($roleMatrixView && empty($error)): ?>
    <?php require __DIR__.'/vitrine-role-access.php'; ?>
    <?php elseif (!empty($error)): ?>
    <section class="vitrine-message" role="alert"><h2>Не удалось загрузить таблицу</h2><p><?= $escape($error) ?></p><p>Обновите страницу, чтобы повторить загрузку.</p></section>
    <?php elseif ($tripRegistryView): ?>
    <?php require __DIR__.'/vitrine-trip-registry.php'; ?>
    <?php elseif ($invoiceTemplatesView): ?>
    <?php require __DIR__.'/vitrine-invoice-templates.php'; ?>
    <?php elseif ($terminalInvoiceView): ?>
    <?php require __DIR__.'/vitrine-terminal-invoices.php'; ?>
    <?php elseif ($billingView): ?>
    <?php require __DIR__.'/vitrine-trip-client-billing.php'; ?>
    <?php elseif ($carrierRegisterView): ?>
    <?php require __DIR__.'/vitrine-carrier-registers.php'; ?>
    <?php else: ?>
    <?php if ($terminalTariffs !== null): ?>
      <?php require __DIR__.'/vitrine-terminal-tariffs.php'; ?>
    <?php else: ?>
    <?php if ($isOnecData): ?>
      <?php require __DIR__.'/vitrine-onec-data.php'; ?>
    <?php elseif ($isKonturData): ?>
      <?php require __DIR__.'/vitrine-kontur-data.php'; ?>
    <?php elseif ($isDiadocData): ?>
      <?php require __DIR__.'/vitrine-diadoc-data.php'; ?>
    <?php elseif ($directory): ?>
      <?php require __DIR__.'/vitrine-directory-toolbar.php'; ?>
    <?php else: ?>
    <section class="vitrine-catalog-toolbar<?= $isAvtovyvoz || ($isInternational && !empty($currentTable['internationalRegisters'])) ? ' vitrine-avtovyvoz-toolbar' : '' ?>" aria-label="Управление таблицей">
      <h1>Таблица: <strong><?= $escape($isInternational ? 'Международка' : $currentTable['title']) ?></strong></h1>
      <?php if ($isAvtovyvoz):
          $tripViewQuery=['table'=>'vyvoz']+($rowArchive ? ['archive'=>'1'] : []);
          if ($systemLayout) $tripViewQuery['layoutScope']='system';
          foreach (['q','tripStatus','tripClient'] as $filter) {
              $value=workspace_vyvoz_filter($filter);
              if ($value!=='') $tripViewQuery[$filter]=$value;
          }
      ?>
      <?php require __DIR__.'/vitrine-trip-view-tabs.php'; ?>
      <form class="vitrine-catalog-search" method="get" action="<?= $escape($viewUrl('/vitrine')) ?>">
        <input type="hidden" name="table" value="vyvoz">
        <?php if ($systemLayout): ?><input type="hidden" name="layoutScope" value="system"><?php endif; ?>
        <?php if ($tripView!==''): ?><input type="hidden" name="tripView" value="<?= $escape($tripView) ?>"><?php endif; ?>
        <?php if ($rowArchive): ?><input type="hidden" name="archive" value="1"><?php endif; ?>
        <?php foreach (['tripStatus','tripClient'] as $filter): ?>
          <?php if (isset($tripViewQuery[$filter])): ?><input type="hidden" name="<?= $escape($filter) ?>" value="<?= $escape($tripViewQuery[$filter]) ?>"><?php endif; ?>
        <?php endforeach; ?>
        <?php if (isset($data['terminalPickupFilter'])): ?>
          <div class="vitrine-directory-visibility" data-terminal-pickup-filter="<?= $escape($data['terminalPickupFilter']) ?>"></div>
        <?php endif;
        $searchValue=workspace_vyvoz_filter('q'); $searchLabel='Поиск по рейсам'; $searchProgress='Поиск рейсов…';
        require __DIR__.'/vitrine-search-field.php'; ?>
        <?php require __DIR__.'/vitrine-column-filter-reset.php'; ?>
        <?php if (!$ezzView && !$tripEtrnView): ?>
        <?php if (!$rowArchive): ?>
        <div class="vitrine-catalog-actions" role="group" aria-label="Действия с рейсами">
          <?php require __DIR__.'/vitrine-undo-button.php'; ?>
          <?php require __DIR__.'/vitrine-day-jump-button.php'; ?>
        </div>
        <?php else: ?>
        <?php require __DIR__.'/vitrine-undo-button.php'; ?>
        <?php endif; ?>
        <?php endif; ?>
      </form>
      <?php else: ?>
      <?php if ($isInternational && !empty($currentTable['internationalRegisters'])): ?>
        <?php $registers=array_column($workspaceTables,null,'slug'); ?>
        <nav class="vitrine-catalog-actions" aria-label="Вкладки Международки">
          <?php $firstView=true; foreach (WORKSPACE_INTERNATIONAL_VIEWS as $slug=>$settingsViewLabel):
              if (!isset($registers[$slug])) continue;
              $selected=$currentTable['slug']===$slug;
              $query=['table'=>$slug]+($systemLayout ? ['layoutScope'=>'system'] : []);
          ?>
          <?php if (!$firstView): ?><span class="cell-muted" aria-hidden="true">│</span><?php endif; $firstView=false; ?>
          <span class="vitrine-catalog-actions">
            <a class="vitrine-tariff-back" data-international-view href="<?= $escape($viewUrl('/vitrine?'.http_build_query($query))) ?>"<?= $selected ? ' aria-current="page"' : '' ?>>
              <?php if ($selected): ?><strong><?= $escape($settingsViewLabel) ?></strong><?php else: ?><?= $escape($settingsViewLabel) ?><?php endif; ?>
            </a>
            <?php if ($selected) require __DIR__.'/vitrine-grid-settings-button.php'; ?>
          </span>
          <?php endforeach; ?>
        </nav>
      <?php else: ?>
        <?php require __DIR__.'/vitrine-grid-settings-button.php'; ?>
      <?php endif; ?>
      <?php if ($isInternational): ?>
      <form class="vitrine-catalog-search" method="get" action="<?= $escape($viewUrl('/vitrine')) ?>">
        <input type="hidden" name="table" value="<?= $escape($currentTable['slug']) ?>">
        <?php if ($systemLayout): ?><input type="hidden" name="layoutScope" value="system"><?php endif; ?>
        <?php $searchValue=workspace_vyvoz_filter('q'); $searchLabel=$currentTable['slug']===WORKSPACE_INTERNATIONAL_REQUESTS ? 'Поиск по запросам' : 'Поиск по заявкам'; $searchProgress=$currentTable['slug']===WORKSPACE_INTERNATIONAL_REQUESTS ? 'Поиск запросов…' : 'Поиск заявок…';
        require __DIR__.'/vitrine-search-field.php'; ?>
        <div class="vitrine-catalog-actions" role="group" aria-label="Действия с заявками">
          <?php require __DIR__.'/vitrine-column-filter-reset.php'; ?>
          <?php require __DIR__.'/vitrine-export-button.php'; ?>
          <?php if ($internationalDates) require __DIR__.'/vitrine-day-jump-button.php'; ?>
        </div>
      </form>
      <?php else: ?>
      <div class="vitrine-grid-tools">
        <?php require __DIR__.'/vitrine-archive-filter.php'; ?>
        <?php require __DIR__.'/vitrine-column-filter-reset.php'; ?>
        <?php require __DIR__.'/vitrine-export-button.php'; ?>
      </div>
      <?php endif; ?>
      <?php endif; ?>
    </section>
    <?php endif; ?>
    <?php if ($showRowActions) require __DIR__.'/vitrine-directory-row-actions.php';
    if ($showRowDialog) require __DIR__.'/vitrine-directory-row-dialogs.php';
    require __DIR__.'/vitrine-clear-cell-dialog.php';
    require __DIR__.'/vitrine-trip-delivered-dialog.php';
    if ($ezzView || !empty($currentTable['ezzInMain']) || !empty($currentTable['ezzInEtrn'])) require __DIR__.'/vitrine-ezz-dialog.php';
    if (!$ezzView && $isAvtovyvoz) require __DIR__.'/vitrine-trip-order-dialog.php';
    if ($tripView==='etrn' || ($isAvtovyvoz && in_array(true,array_column($columns,'tripEtrnIssuer'),true))) {
        require __DIR__.'/vitrine-trip-etrn-dialog.php';
    }
    if ($isAvtovyvoz && workspace_role_matrix_can('trip.cell-history')) require __DIR__.'/vitrine-trip-cell-history-dialog.php';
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
    <?php if ($quickCatalogs) require __DIR__.'/vitrine-quick-catalog-dialog.php'; ?>
    <?php endif; ?>
    <?php endif; ?>
  </main>
  <?php if (!$tripViewFragment && !$embeddedCatalog && workspace_tickets_can_create()) require __DIR__.'/vitrine-ticket-form.php'; ?>
  <?php if (!$tripViewFragment && !$embeddedCatalog) require __DIR__.'/vitrine-announcements.php'; ?>
  <?php if ($tripViewFragment) {
      json_response(['version'=>1,'view'=>$tripView,'cursor'=>$eventCursor,
          'userId'=>(int)$currentUser['id'],'session'=>hash('sha256','vitrine-view:'.csrf_token()),
          'head'=>$tripViewHead,'workspace'=>ob_get_clean()]);
  } ?>
</div>
</body>
</html>
