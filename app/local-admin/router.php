<?php
declare(strict_types=1);
require_once __DIR__.'/src/bootstrap.php';
try {
    $diagnosticsStart = (runtime_config()['DIAGNOSTICS_ENABLED'] ?? '') === '1' ? hrtime(true) : null;
    $path=app_route_path(parse_url($_SERVER['REQUEST_URI'],PHP_URL_PATH)??'/');
    $documentBot=in_array($path,[VYVOZ_DOCUMENT_BOT_LOOKUP,VYVOZ_DOCUMENT_BOT_MARKS],true);
    secure_request($documentBot);
    $workspaceSection = $_GET['section'] ?? 'history';
    if (!in_array($workspaceSection, ['history','reports','catalogs','users','activity','tickets','connections'], true)) $workspaceSection = 'history';
    // Nginx serves these directly; this branch supports PHP development tests.
    if(($path==='/assets/vendor/cadesplugin_api.js' || preg_match('~^/assets/(?:vitrine/)?[a-zA-Z0-9_.-]+\.(?:css|js|svg|ico|woff2)$~',$path))&&is_file(__DIR__.'/public'.$path))return false;
    $diagnosticsRoute = in_array($path, ['/system/diagnostics', '/api/diagnostics/report', '/api/diagnostics/client',
        '/api/diagnostics/live', '/api/diagnostics/live/authorize'], true);
    if ($diagnosticsRoute || $diagnosticsStart !== null) {
        require_once __DIR__.'/src/Diagnostics.php';
        if ($diagnosticsStart !== null && $path!=='/api/system/integrations/reveal' && diagnostics_enabled()) {
            DiagnosticsRequest::begin($path, $diagnosticsStart);
        }
    }
    require_once __DIR__.'/src/Workspace.php';
    if ($documentBot) {
        require_once __DIR__.'/src/WorkspaceVyvozDocumentBot.php';
        WorkspaceVyvozDocumentBot::route($path);
    }
    if ($diagnosticsRoute) {
        if ($path==='/system/diagnostics' && app_is_html_navigation()) workspace_auth_route($path);
        diagnostics_route($path);
    }
    if($path==='/api/health'){
        if(!in_array($_SERVER['REQUEST_METHOD'],['GET','HEAD'],true))throw new ApiError('method','Метод не поддерживается.',405);
        workspace_db()->query('SELECT 1');
        json_response(['marker'=>APP_MARKER,'status'=>'ok','database'=>'ready','googleSyncEnabled'=>false]);
    }
    $diagnostics = class_exists(DiagnosticsRequest::class, false) ? DiagnosticsRequest::$active : null;
    $authStart = $diagnostics ? hrtime(true) : null;
    workspace_auth_route($path);
    if ($diagnostics) {
        $diagnostics->authComplete($authStart);
        $diagnostics->startHandler();
    }
    if ($path==='/api/workspace/trip-etrn') {
        require_once __DIR__.'/src/WorkspaceTripEtrn.php';
        workspace_trip_etrn_endpoint();
    }
    if (in_array($path,['/api/vitrine/edo-party','/api/vitrine/carrier'],true)) {
        require_once __DIR__.'/src/WorkspaceEdoPartyCard.php';
        workspace_edo_party_card_endpoint($path==='/api/vitrine/carrier');
    }
    if ($path==='/api/vitrine/client') {
        require_once __DIR__.'/src/WorkspaceClientDirectoryCard.php';
        workspace_client_directory_card_endpoint();
    }
    if ($path==='/api/vitrine/driver') {
        require_once __DIR__.'/src/WorkspaceDriverDirectoryCard.php';
        workspace_driver_directory_card_endpoint();
    }
    if ($path==='/api/vitrine/directory-address') {
        require_once __DIR__.'/src/WorkspaceDirectoryAddressCard.php';
        workspace_directory_address_card_endpoint();
    }
    if ($path==='/analytics' || ($path==='/workspace' && ($_GET['section']??null)==='analytics')) {
        $scope=workspace_analytics_access_scope();
        $query=$_GET;
        unset($query['section']);
        $transferLink=($query['report']??null)==='logist-transfers' || isset($query['transfer']);
        if ($transferLink) {
            if ($scope!==null) throw new ApiError('analytics_access','Нет доступа к этому отчёту.',403);
            require_once __DIR__.'/src/WorkspaceAnalytics.php';
            if (!workspace_analytics_logist_transfers_enabled()) $query=array_intersect_key($query,['date'=>true]);
        }
        if ($scope!==null && !array_diff_key($query,['date'=>true])) {
            $firstDirection=$scope['freight'] ? 'freight' : 'terminal';
            $firstReport=$scope[$firstDirection][0]??null;
            if ($firstReport===null) throw new ApiError('analytics_access','Нет доступных отчётов.',403);
            if ($firstDirection==='terminal') $query['direction']='terminal';
            if ($firstReport!=='summary') $query['report']=$firstReport;
        }
        if ($scope!==null) {
            $report=is_string($query['report']??null) ? $query['report'] : 'summary';
            $direction=($query['direction']??null)==='terminal' || $report==='terminals' ? 'terminal' : 'freight';
            if ($direction==='terminal' && $report==='logists') $report='managers';
            workspace_analytics_require_tab($scope,$direction,$report);
        }
        if (($_SERVER['REQUEST_METHOD']??'')==='GET' && ($path==='/workspace' || $query!==$_GET)) {
            header('Location: '.app_url_path('/analytics').($query ? '?'.http_build_query($query) : ''),true,302);
            return;
        }
        require_once __DIR__.'/src/Vitrine.php';
        render_vitrine(analyticsView:true);
        return;
    }
    if ($path==='/ip-reports') {
        workspace_role_matrix_require('ip.reports.view');
        require_once __DIR__.'/src/Vitrine.php';
        header('Cache-Control: no-store');
        render_vitrine(ipReportsView:true);
        return;
    }
    if ($path==='/system/role-access') {
        if (!workspace_role_matrix_is_admin()) throw new ApiError('forbidden','Права настраивает суперадмин.',403);
        require_once __DIR__.'/src/Vitrine.php';
        render_vitrine(roleMatrixView:true);
        return;
    }
    if ($path==='/api/system/role-access') {
        if (($_SERVER['REQUEST_METHOD']??'')!=='POST') throw new ApiError('method','Метод не поддерживается.',405);
        if (!workspace_role_matrix_is_admin()) throw new ApiError('forbidden','Права настраивает суперадмин.',403);
        json_response(workspace_role_matrix_save(wbody()));
    }
    if (in_array($path,['/system/integrations','/api/system/integrations','/api/system/integrations/reveal'],true)) {
        require_once __DIR__.'/src/Integrations.php';
        integrations_route($path);
        return;
    }
    if (in_array($path,['/system/database-dumps','/system/database-dumps/download'],true)) {
        require_once __DIR__.'/src/WorkspaceDatabaseDumps.php';
        database_dump_route($path);
        return;
    }
    if (in_array($path,['/onec-data','/system/crone','/api/system/crone','/api/system/onec-receivables'],true)) {
        require_once __DIR__.'/src/WorkspaceOnecPages.php';
        onec_pages_route($path);
        return;
    }
    if ($path==='/api/carrier-received-inbox') {
        require_once __DIR__.'/src/WorkspaceCrone.php';
        crone_require_admin();
        $GLOBALS['workspaceCarrierInvoicesView']=true;
        require_once __DIR__.'/src/Vitrine.php';
        require_once __DIR__.'/src/WorkspaceCarrierRegisters.php';
        carrier_inbox_api(workspace_carrier_registers_access());
    }
    if (in_array($path,['/carrier-registers','/api/carrier-registers','/carrier-invoices','/api/carrier-invoices'],true)) {
        require_once __DIR__.'/src/WorkspaceCrone.php';
        crone_require_admin();
        $GLOBALS['workspaceCarrierInvoicesView']=true;
        require_once __DIR__.'/src/Vitrine.php';
        require_once __DIR__.'/src/WorkspaceCarrierRegisters.php';
        if (str_starts_with($path,'/api/')) {
            if (($_SERVER['REQUEST_METHOD']??'')!=='GET') throw new ApiError('method','Счета перевозчиков доступны для просмотра.',405);
            workspace_carrier_registers_api();
        }
        workspace_carrier_registers_access();
        if ($path==='/carrier-invoices' && workspace_carrier_register_manage_all()
            && !isset($_GET['tab']) && !isset($_GET['id']) && !isset($_GET['diadoc'])) $_GET['tab']='incoming';
        if (workspace_carrier_register_tab()==='incoming') carrier_inbox_require();
        if (workspace_carrier_register_tab()==='adjustments') workspace_role_matrix_require('trip.carrier-invoice-adjustments');
        render_vitrine(carrierRegisterView:true);
        return;
    }
    if (in_array($path,['/terminal-invoices','/api/terminal-invoices'],true)) {
        require_once __DIR__.'/src/WorkspaceCrone.php';
        crone_require_admin();
        require_once __DIR__.'/src/WorkspaceTerminalInvoices.php';
        $tab=$_GET['tab']??null;
        if ($path==='/api/terminal-invoices') {
            if ($tab==='received') {
                require_once __DIR__.'/src/WorkspaceTerminalReceived.php';
                terminal_received_api();
            }
            terminal_invoices_api();
        }
        terminal_invoices_access();
        require_once __DIR__.'/src/Vitrine.php';
        $received=$tab==='received' || ($tab===null && !isset($_GET['id']));
        render_vitrine(terminalInvoiceView:true,terminalReceivedView:$received);
        return;
    }
    if (in_array($path,['/diadoc-data','/diadoc-data/document','/diadoc-data/archive'],true)) {
        require_once __DIR__.'/src/WorkspaceDiadocPages.php';
        diadoc_data_route($path);
        return;
    }
    if (in_array($path,['/kontur-data','/kontur-data/transportation','/kontur-data/organization','/kontur-data/archive'],true)) {
        require_once __DIR__.'/src/WorkspaceKonturPages.php';
        kontur_data_route($path);
        return;
    }
    if ($path==='/api/workspace/client-invoices') {
        require_once __DIR__.'/src/WorkspaceClientInvoices.php';
        client_invoice_api($_SERVER['REQUEST_METHOD']??'');
    }
    if ($path==='/api/workspace/trip-client-billing') {
        require_once __DIR__.'/src/WorkspaceTripBilling.php';
        trip_billing_api($_SERVER['REQUEST_METHOD']??'');
    }
    if ($path==='/api/workspace/diadoc-invoice-notices') {
        require_once __DIR__.'/src/WorkspaceDiadocInvoiceNotices.php';
        diadoc_invoice_notice_api($_SERVER['REQUEST_METHOD']??'');
    }
    if ($path==='/api/workspace/announcements') {
        require_once __DIR__.'/src/WorkspaceAnnouncements.php';
        workspace_announcement_api($_SERVER['REQUEST_METHOD']??'');
    }
    if(str_starts_with($path,'/api/workspace/'))workspace_api($path);
    if ($path === '/api/vitrine/tab-session') {
        if ($_SERVER['REQUEST_METHOD'] !== 'GET') throw new ApiError('method','Метод не поддерживается.',405);
        if (!hash_equals(csrf_token(), $_SERVER['HTTP_X_CSRF_TOKEN'] ?? '')) {
            throw new ApiError('csrf','Сеанс Витрины изменился.',403);
        }
        http_response_code(204);
        return;
    }
    $tabIssue = $_GET['tabIssue'] ?? null;
    if ($_SERVER['REQUEST_METHOD'] === 'GET' && in_array($tabIssue, ['session-changed', 'startup-failed'], true)
        && (in_array($path, ['/vitrine', '/vitrine/', '/trip-registry', '/diadoc-invoices', '/incoming-invoices', '/accounting/invoice-templates'], true)
            || ($path === '/workspace' && $workspaceSection === 'catalogs'))) {
        if ($path === '/diadoc-invoices' || $path === '/incoming-invoices') {
            require_once __DIR__.'/src/Vitrine.php';
            require_once __DIR__.'/src/WorkspaceDiadocRateAccess.php';
            if ($path==='/diadoc-invoices') diadoc_invoice_require_registry();
            $bucket=$_GET['tab']??diadoc_rate_default_tab();
            if ($path==='/incoming-invoices' && !diadoc_invoice_inbox_tab_allowed(is_string($bucket) ? $bucket : '')) {
                throw new ApiError('forbidden','Эта вкладка входящих счетов недоступна.',403);
            }
            diadoc_rate_require_tab(is_string($bucket) ? $bucket : '');
        }
        if ($path==='/accounting/invoice-templates') {
            require_once __DIR__.'/src/WorkspaceClientInvoices.php';
            client_invoice_catalog();
        }
        $tabMessageEmbedded = $path !== '/workspace' && isset($_GET['quickCatalog']);
        if ($tabMessageEmbedded) {
            require_once __DIR__.'/src/Vitrine.php';
            vitrine_quick_catalog_validate_directory($_GET['quickCatalog'], vitrine_directory_requested());
            app_frame_headers(true);
        }
        $query = $_GET;
        unset($query['tabIssue']);
        $tabRetryUrl = app_url_path($path).($query ? '?'.http_build_query($query) : '');
        require __DIR__.'/views/vitrine.php';
        return;
    }
    if ($path === '/workspace' && $workspaceSection === 'users') {
        workspace_employee_require_view_scope();
        $url = '/vitrine?catalog=employees';
        header('Location: '.(function_exists('app_url_path') ? app_url_path($url) : $url),true,302);
        return;
    }
    if ($path==='/workspace') {
        $currentUser=workspace_current_user();
        if ($workspaceSection==='activity') workspace_activity_require_report();
        if ($workspaceSection==='connections') {
            require_once __DIR__.'/src/WorkspaceIntegrationGrid.php';
            workspace_role_matrix_require('integrations.view');
            workspace_integration_require();
            if ($_SERVER['REQUEST_METHOD']!=='GET') throw new ApiError('method','Метод не поддерживается.',405);
        }
        if (($permission=workspace_role_matrix_journal($workspaceSection))!==null) workspace_role_matrix_require($permission);
        if ($workspaceSection==='tickets') workspace_tickets_require_manage();
        require __DIR__.'/views/workspace.php';
        return;
    }
    if ($path==='/' || $path==='/index.php') {
        $defaultTable=workspace_international_only() ? WORKSPACE_INTERNATIONAL_TABLE : 'vyvoz';
        header('Location: '.app_url_path('/vitrine?table='.$defaultTable),true,302);
        return;
    }
    if ($path==='/trip-registry' || $path==='/api/trip-registry') {
        require_once __DIR__.'/src/Vitrine.php';
        require_once __DIR__.'/src/WorkspaceTripRegistry.php';
        if ($_SERVER['REQUEST_METHOD']!=='GET') throw new ApiError('method_not_allowed','Доступен только просмотр.',405);
        header('Cache-Control: no-store');
        $source=trip_registry_source();
        if ($path==='/api/trip-registry') json_response(trip_registry_rows($source,$_GET));
        render_vitrine(tripRegistrySource:$source);
        return;
    }
    if ($path==='/accounting/invoice-templates') {
        require_once __DIR__.'/src/WorkspaceClientInvoices.php';
        client_invoice_catalog();
        if (($_SERVER['REQUEST_METHOD']??'')!=='GET') throw new ApiError('method_not_allowed','Доступен только просмотр.',405);
        header('Cache-Control: no-store');
        if (($_GET['tab']??null)==='drafts' || isset($_GET['compose'])) {
            header('Location: '.app_url_path('/accounting/invoice-templates?tab=individual'),true,302);
            return;
        }
        require_once __DIR__.'/src/Vitrine.php';
        render_vitrine(invoiceTemplatesView:true);
        return;
    }
    if ($path==='/api/incoming-invoice-files') {
        require_once __DIR__.'/src/WorkspaceManualInvoiceImport.php';
        manual_invoice_upload_endpoint();
    }
    if (in_array($path,['/diadoc-invoices','/incoming-invoices','/api/diadoc-invoices'],true)) {
        require_once __DIR__.'/src/WorkspaceCrone.php';
        require_once __DIR__.'/src/WorkspaceDiadocInvoices.php';
        require_once __DIR__.'/src/Vitrine.php';
        require_once __DIR__.'/src/WorkspaceDiadocRateAccess.php';
        $inbox=$path==='/incoming-invoices';
        if ($path==='/diadoc-invoices') diadoc_invoice_require_registry();
        $bucket=$_GET['tab']??diadoc_rate_default_tab();
        if (!array_key_exists(is_string($bucket) ? $bucket : '',DIADOC_INVOICE_CONNECTION_TABS)) {
            throw new ApiError('not_found','Вкладка счетов Диадока не найдена.',404);
        }
        if ($inbox && !diadoc_invoice_inbox_tab_allowed($bucket)) {
            throw new ApiError('forbidden','Эта вкладка входящих счетов недоступна.',403);
        }
        diadoc_rate_require_tab($bucket);
        header('Cache-Control: no-store');
        if ($path==='/api/diadoc-invoices') {
            require_once __DIR__.'/src/WorkspaceDiadocInvoiceCatalog.php';
            diadoc_invoice_catalog_api($bucket);
        }
        $detailKey=$bucket==='terminals' ? 'id' : 'document';
        if ($inbox && array_key_exists($detailKey,$_GET)) {
            $id=filter_var($_GET[$detailKey],FILTER_VALIDATE_INT,['options'=>['min_range'=>1]]);
            if (!$id) throw new ApiError('not_found','Входящий счёт не найден.',404);
            require_once __DIR__.'/src/WorkspaceDiadocInvoiceCatalog.php';
            diadoc_invoice_catalog_find($id,$bucket,diadoc_invoice_catalog_directories(),workingInbox:true);
        }
        if ($bucket!=='terminals') {
            $GLOBALS['workspaceCarrierInvoicesView']=true;
            require_once __DIR__.'/src/WorkspaceCarrierRegisters.php';
            $_GET['tab']='incoming';
            render_vitrine(carrierRegisterView:true,diadocInvoiceTab:$bucket,diadocInvoiceInbox:$inbox);
        } else {
            require_once __DIR__.'/src/WorkspaceTerminalReceived.php';
            render_vitrine(terminalInvoiceView:true,terminalReceivedView:true,diadocInvoiceTab:$bucket,diadocInvoiceInbox:$inbox);
        }
        return;
    }
    if($path==='/api/vitrine/directory-excel') { require __DIR__.'/src/Vitrine.php'; workspace_directory_excel_endpoint(); }
    if($path==='/api/vitrine/terminal-tariff-excel') {
        require __DIR__.'/src/WorkspaceTerminalTariffExcel.php';
        workspace_terminal_tariff_excel_endpoint();
    }
    if($path==='/api/vitrine/terminal-tariff-discount') {
        require_once __DIR__.'/src/WorkspaceTerminalTariffs.php';
        workspace_terminal_tariff_discount_endpoint();
    }
    if(in_array($path,['/api/vitrine/rows','/api/vitrine/paste-check','/api/vitrine/statuses','/api/vitrine/cell','/vitrine','/vitrine/'],true)){
        require __DIR__.'/src/Vitrine.php';
        match($path){'/api/vitrine/rows'=>vitrine_rows_endpoint(),'/api/vitrine/paste-check'=>vitrine_paste_check(),'/api/vitrine/statuses'=>vitrine_statuses_endpoint(),'/api/vitrine/cell'=>vitrine_save_cell(),default=>render_vitrine()};return;
    }
    throw new ApiError('not_found','Страница не найдена.',404);
}catch(ApiError $e){
    if ($e->httpStatus===403 && $e->publicCode==='forbidden' && app_is_html_navigation()
        && !isset($_GET['quickCatalog'])
        && in_array($path??null,['/vitrine','/vitrine/','/trip-registry','/accounting/invoice-templates','/diadoc-invoices','/incoming-invoices','/workspace','/ip-reports','/system/diagnostics','/system/integrations','/system/role-access','/onec-data','/kontur-data','/system/crone','/system/database-dumps'],true)) {
        $workingTable=workspace_international_only() ? WORKSPACE_INTERNATIONAL_TABLE : 'vyvoz';
        $workingTableId=wquery('SELECT id FROM table_definitions WHERE slug=?',[$workingTable])->fetchColumn();
        $canOpenWorkingTable=$workingTableId!==false && workspace_can('table',(string)$workingTableId,'view',(int)$workingTableId)
            && workspace_role_matrix_can('trip.main');
        http_response_code(403);
        header('Content-Type: text/html; charset=utf-8');
        $vitrinePageMessage=[
            'title'=>'Доступ к разделу закрыт',
            'description'=>$e->publicMessage,
            'url'=>app_url_path($canOpenWorkingTable
                ? ($workingTable==='vyvoz' ? '/vitrine?table=vyvoz&tripView=main' : '/vitrine?table='.$workingTable)
                : '/login'),
            'link'=>$canOpenWorkingTable ? 'К рабочей таблице' : 'Войти под другой учётной записью',
        ];
        require __DIR__.'/views/vitrine.php';
        return;
    }
    $public=['code'=>$e->publicCode,'message'=>$e->publicMessage];
    if ($e->details) $public['details']=$e->details;
    json_response(['error'=>$public],$e->httpStatus);
}
catch(Throwable $e){json_response(['error'=>['code'=>'server_error','message'=>'Не удалось выполнить запрос. Проверьте рабочую БД сервера.']],503);}
