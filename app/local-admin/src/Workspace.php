<?php
declare(strict_types=1);
require_once __DIR__.'/WorkspaceCatalogs.php';
require_once __DIR__.'/WorkspaceEzz.php';
require_once __DIR__.'/WorkspaceRoleMatrix.php';
require_once __DIR__.'/WorkspaceAnalyticsAccess.php';
require_once __DIR__.'/WorkspaceReports.php';
require_once __DIR__.'/WorkspaceFleet.php';
require_once __DIR__.'/WorkspaceFleetDetails.php';
require_once __DIR__.'/WorkspaceFleetTripDocuments.php';
require_once __DIR__.'/WorkspaceClientCatalogGrid.php';
require_once __DIR__.'/WorkspaceEmployees.php';
require_once __DIR__.'/WorkspaceEmployeeGrid.php';
require_once __DIR__.'/WorkspaceDirectoryGrid.php';
require_once __DIR__.'/WorkspaceDirectoryActions.php';
require_once __DIR__.'/Format.php';
require_once __DIR__.'/WorkspaceTripDelivered.php';
require_once __DIR__.'/WorkspaceTableRowActions.php';
require_once __DIR__.'/WorkspaceRoleDirectory.php';
require_once __DIR__.'/WorkspaceCatalogDirectory.php';
require_once __DIR__.'/WorkspaceClientOrderStatuses.php';
require_once __DIR__.'/WorkspaceFlightStatusGrid.php';
require_once __DIR__.'/WorkspaceInternationalAccess.php';
require_once __DIR__.'/WorkspaceHistoryAccess.php';
require_once __DIR__.'/WorkspaceGridPreferences.php';
require_once __DIR__.'/WorkspaceColumnFilters.php';
require_once __DIR__.'/WorkspaceTripStorage.php';
require_once __DIR__.'/WorkspaceTripInitialWindow.php';
require_once __DIR__.'/WorkspaceUndo.php';
require_once __DIR__.'/WorkspaceActivity.php';
require_once __DIR__.'/WorkspaceTickets.php';

function workspace_database_dsn(array $config): string {
    $endpoint=($config['DB_SOCKET']??'')!==''?'unix_socket='.$config['DB_SOCKET']:'host='.$config['DB_HOST'].';port='.$config['DB_PORT'];
    return 'mysql:'.$endpoint.';dbname='.$config['DB_NAME'].';charset=utf8mb4';
}
function workspace_db(): PDO {
    static $db;
    if ($db instanceof PDO) return $db;
    $config=runtime_config();
    $dsn=workspace_database_dsn($config);
    $options = [PDO::ATTR_ERRMODE=>PDO::ERRMODE_EXCEPTION,PDO::ATTR_DEFAULT_FETCH_MODE=>PDO::FETCH_ASSOC,
        PDO::ATTR_EMULATE_PREPARES=>false,PDO::ATTR_TIMEOUT=>5];
    if (class_exists(DiagnosticsRequest::class, false) && DiagnosticsRequest::$active !== null) {
        require_once __DIR__.'/DiagnosticsPdo.php';
        $db = new DiagnosticsPdo($dsn, $config['DB_USER'], $config['DB_PASSWORD'], $options);
    } else {
        $db = new PDO($dsn, $config['DB_USER'], $config['DB_PASSWORD'], $options);
    }
    $db->exec("SET time_zone='+00:00'");
    if (json_decode((string)$db->query("SELECT value FROM workspace_meta WHERE `key`='marker'")->fetchColumn(),true)!=='dltk-workspace-v1') throw new ApiError('workspace_unavailable','Неожиданная рабочая БД.',503);
    return $db;
}
function wquery(string $sql,array $args=[]): PDOStatement { $q=workspace_db()->prepare($sql);$q->execute($args);return $q; }
function wjson(mixed $v): string {return json_encode($v,JSON_UNESCAPED_UNICODE|JSON_INVALID_UTF8_SUBSTITUTE|JSON_THROW_ON_ERROR);}
function wbody(int $limit=120000): array { $raw=file_get_contents('php://input',false,null,0,$limit);$body=json_decode((string)$raw,true);if(!is_array($body))throw new ApiError('invalid_body','Некорректный запрос.');return $body; }
function workspace_user(int $id): ?array {
    $u=wquery('SELECT u.id,u.login,u.name,u.active,u.auth_version,'.WORKSPACE_EMPLOYEE_ACCESS_PAUSED_SQL.
        ' AS access_paused FROM users u WHERE u.id=?',[$id])->fetch();if(!$u)return null;
    $u['id']=(int)$u['id'];$u['active']=(bool)$u['active'];$u['roles']=wquery('SELECT r.name FROM roles r JOIN user_roles ur ON ur.role_id=r.id WHERE ur.user_id=? ORDER BY r.id',[$id])->fetchAll(PDO::FETCH_COLUMN);
    return $u;
}
function workspace_current_user(bool $refresh=false): array {
    if (class_exists(WorkspaceVyvozDocumentBot::class,false) &&
        ($actor=WorkspaceVyvozDocumentBot::actor())!==null) return $actor;
    static $user;
    if($user && !$refresh)return $user;
    $u=isset($_SESSION['user_id'])?workspace_user((int)$_SESSION['user_id']):null;
    if(!$u||!$u['active']||$u['access_paused']||(int)$u['auth_version']!==(int)($_SESSION['auth_version']??0))throw new ApiError('unauthenticated','Войдите в систему.',401);
    return $user=$u;
}
function workspace_current_role_codes(bool $refresh=false): array {
    static $codes;
    if ($codes!==null && !$refresh) return $codes;
    $assigned=wquery('SELECT r.code FROM roles r JOIN user_roles ur ON ur.role_id=r.id WHERE ur.user_id=?',
        [workspace_current_user($refresh)['id']])->fetchAll(PDO::FETCH_COLUMN);
    $international=array_values(array_intersect($assigned,workspace_international_role_codes()));
    return $codes=$international ?: $assigned;
}
function trip_registry_allowed(): bool {
    return (bool)array_intersect(workspace_current_role_codes(),['logist','directory_senior_logist','superadmin']);
}

function workspace_announcements_can_send(): bool {
    return (bool)array_intersect(workspace_current_role_codes(),[
        'admin','superadmin','directory_analytics','directory_senior_logist','directory_senior_manager',
    ]);
}

function workspace_password_verify(string $password,string $hash): bool {
    if(str_starts_with($hash,'pbkdf2_sha256$')){ $p=explode('$',$hash);return count($p)===4&&hash_equals($p[3],hash_pbkdf2('sha256',$password,$p[2],(int)$p[1],64)); }
    return password_verify($password,$hash);
}
function workspace_diagnostics_login_query(array $input): array {
    $query = [];
    foreach (['period'=>['hour','day'], 'section'=>['summary','operations','incidents','server'], 'details'=>['1']] as $name=>$values) {
        if (in_array($input[$name]??null,$values,true)) $query[$name] = $input[$name];
    }
    $operation = $input['operation']??null;
    if (is_string($operation) && preg_match('/^[a-z_]{1,48}$/D',$operation)) $query['operation'] = $operation;
    return $query;
}
function workspace_auth_route(string $path): void {
    if($path==='/api/health'||str_starts_with($path,'/assets/'))return;
    if($path==='/login'){
        $diagnostics = ($_GET['diagnostics']??null)==='1';
        if($_SERVER['REQUEST_METHOD']==='POST'){
            $b=wbody();$login=mb_strtolower(trim((string)($b['login']??'')));$password=(string)($b['password']??'');
            if(strlen($login)>80||strlen($password)>256)throw new ApiError('invalid_login','Проверьте логин и пароль.',401);
            $attemptKey=hash('sha256',$login.'|'.($_SERVER['REMOTE_ADDR']??''));
            wquery('INSERT INTO login_attempts(login_key,attempts) VALUES(?,1) ON DUPLICATE KEY UPDATE attempts=IF(window_start<UTC_TIMESTAMP()-INTERVAL 5 MINUTE,1,attempts+1),window_start=IF(window_start<UTC_TIMESTAMP()-INTERVAL 5 MINUTE,UTC_TIMESTAMP(),window_start)',[$attemptKey]);
            $count=(int)wquery('SELECT attempts FROM login_attempts WHERE login_key=?',[$attemptKey])->fetchColumn();
            if($count>20)throw new ApiError('login_limited','Слишком много попыток. Повторите через 5 минут.',429);
            $u=wquery('SELECT u.id,u.active,u.auth_version,u.password_hash,'.WORKSPACE_EMPLOYEE_ACCESS_PAUSED_SQL.
                ' AS access_paused FROM users u WHERE u.login=?',[$login])->fetch();
            if(!$u||!$u['active']||$u['access_paused']||!workspace_password_verify($password,$u['password_hash']))throw new ApiError('invalid_login','Неверный логин или пароль.',401);
            wquery('DELETE FROM login_attempts WHERE login_key=?',[$attemptKey]);
            session_start();
            $ticketAfterLogin=$_SESSION['ticket_after_login']??null;
            unset($_SESSION['ticket_after_login']);
            session_regenerate_id(true);$_SESSION['user_id']=(int)$u['id'];$_SESSION['auth_version']=(int)$u['auth_version'];$_SESSION['csrf']=bin2hex(random_bytes(32));session_write_close();
            if ($diagnostics && workspace_role_matrix_can('diagnostics.view')) {
                $query = http_build_query(workspace_diagnostics_login_query($_GET));
                $report = '/system/diagnostics'.($query==='' ? '' : '?'.$query);
                json_response(['redirect'=>app_url_path($report),
                    'account'=>(int)$u['id'],'viewportCookie'=>workspace_trip_viewport_cookie()]);
            }
            if (is_int($ticketAfterLogin) && workspace_tickets_can_manage()) {
                json_response(['redirect'=>app_url_path(workspace_ticket_detail_path($ticketAfterLogin)),
                    'account'=>(int)$u['id'],'viewportCookie'=>workspace_trip_viewport_cookie()]);
            }
            $landing='/workspace?section=history';
            $loginTable = workspace_international_only()
                ? WORKSPACE_INTERNATIONAL_TABLE : (runtime_config()['APP_LOGIN_TABLE'] ?? null);
            $tables = wquery(
                "SELECT id,slug FROM table_definitions WHERE is_demo=FALSE OR slug=?
                 ORDER BY (slug=?) DESC,(slug='vyvoz') DESC,id",
                [$loginTable,$loginTable]
            );
            foreach ($tables as $table) {
                $id=(int)$table['id'];
                if (!workspace_can('table',(string)$id,'view',$id)) continue;
                $landing='/vitrine?table='.rawurlencode($table['slug']);
                if ($table['slug']==='vyvoz'
                    && array_intersect(WORKSPACE_ROLE_MATRIX_ADMIN,workspace_current_role_codes())
                    && workspace_role_matrix_can('analytics.view')
                    && workspace_can('field','F','view',$id)) {
                    $landing='/analytics?date='.workspace_trip_today()->format('Y-m-d');
                }
                break;
            }
            json_response(['redirect'=>app_url_path($landing),'account'=>(int)$u['id'],
                'viewportCookie'=>workspace_trip_viewport_cookie()]);
        }
        if($_SERVER['REQUEST_METHOD']!=='GET')throw new ApiError('method','Метод не поддерживается.',405);
        $ticket = filter_var($_GET['ticket']??null, FILTER_VALIDATE_INT, ['options'=>['min_range'=>1]]);
        if ($ticket!==false || isset($_SESSION['ticket_after_login'])) {
            session_start();
            unset($_SESSION['ticket_after_login']);
            if ($ticket!==false) $_SESSION['ticket_after_login']=$ticket;
            session_write_close();
        }
        $loginAction = $diagnostics
            ? '/login?'.http_build_query(['diagnostics'=>'1']+workspace_diagnostics_login_query($_GET))
            : '/login';
        header('Content-Type:text/html;charset=utf-8');require __DIR__.'/../views/login.php';exit;
    }
    if($path==='/logout'){
        if($_SERVER['REQUEST_METHOD']!=='POST')throw new ApiError('method','Выход выполняется кнопкой «Выйти».',405);
        session_start();$_SESSION=[];session_destroy();json_response(['redirect'=>app_url_path('/login')]);
    }
    try { workspace_current_user(); } catch (ApiError $e) {
        if ($e->httpStatus!==401 || str_starts_with($path,'/api/')) throw $e;
        $login='/login';
        if ($_SERVER['REQUEST_METHOD']==='GET' && $path==='/workspace' && ($_GET['section']??null)==='tickets') {
            $ticket = filter_var($_GET['ticket']??null, FILTER_VALIDATE_INT, ['options'=>['min_range'=>1]]);
            if ($ticket!==false) $login.='?ticket='.$ticket;
        }
        if ($path==='/system/diagnostics') {
            $login.='?'.http_build_query(['diagnostics'=>'1']+workspace_diagnostics_login_query($_GET));
        }
        header('Location: '.app_url_path($login), true, 302);
        exit;
    }
}
function workspace_can(string $type,string $resource,string $action,?int $tableId=null): bool {
    $u=workspace_current_user();
    if ($type==='system') {
        if ($resource==='roles' && !workspace_role_matrix_can($action==='edit'?'roles.edit':'roles.view')) return false;
        if (($status=workspace_role_matrix_status($resource))!==null &&
            (!workspace_role_matrix_can($status) || ($action==='edit' && !workspace_role_matrix_can('status.edit')))) return false;
    }
    if ($type==='table') {
        if ($action==='edit' && !workspace_role_matrix_can('trip.edit')) return false;
        if ($action==='view' && workspace_international_only() && !workspace_role_matrix_can('trip.main')) return false;
    }
    static $readRules=[];
    $readOnly=in_array($_SERVER['REQUEST_METHOD']??'',['GET','HEAD'],true);
    $rules=$GLOBALS['workspaceAccessSnapshot']??($readOnly
        ? ($readRules[$u['id']]??=workspace_access_rules($u['id'])) : workspace_access_rules($u['id']));
    if (!workspace_international_access_allowed($type,$resource,$action,$tableId,$rules)) return false;
    foreach($rules as $r){
        $object=$r['resource_type']===$type&&in_array($r['resource_id'],['*',$resource],true);
        $parent=$tableId!==null&&$r['resource_type']==='table'&&in_array($r['resource_id'],['*',(string)$tableId],true);
        if(($object||$parent)&&in_array($r['action'],['*',$action],true)&&$r['effect']==='deny')return false;
    }
    return true;
}
function workspace_access_rules(int $userId): array {
    return wquery('SELECT resource_type,resource_id,action,effect FROM access_rules WHERE user_id=? OR role_id IN (SELECT role_id FROM user_roles WHERE user_id=?)',[$userId,$userId])->fetchAll();
}
function workspace_with_access_snapshot(callable $operation): mixed {
    if (isset($GLOBALS['workspaceAccessSnapshot']) || in_array($_SERVER['REQUEST_METHOD']??'',['GET','HEAD'],true)) {
        return $operation();
    }
    $GLOBALS['workspaceAccessSnapshot']=workspace_access_rules(workspace_current_user()['id']);
    try { return $operation(); }
    finally { unset($GLOBALS['workspaceAccessSnapshot']); }
}
function workspace_require(string $type,string $id,string $action,?int $tableId=null): void {if(!workspace_can($type,$id,$action,$tableId))throw new ApiError('forbidden','Для этого действия нет доступа.',403);}
function workspace_table_display_title(string $slug,string $title): string {
    return $slug==='vyvoz' ? 'Автовывоз' : $title;
}

const WORKSPACE_TRIP_EXPENSES_OPERATION_ORDER=['CO','CP','CQ','CR','CS','BG','CJ','CK','BH','CL','CM','BI','CN'];
const WORKSPACE_TRIP_EXPENSES_SUMMARY_ORDER=['BJ',WORKSPACE_TRIP_SERVICE_EXTRAS_COLUMN,'BL'];
const WORKSPACE_TRIP_VIEW_COMMON_COLUMNS=['B','E','F','H','I'];
const WORKSPACE_TRIP_INVOICE_NUMBERS=[
    'CU'=>'Номер счета (К)','CW'=>'Номер счета (П)',
    'CY'=>'Номер счета ТО (К)','DA'=>'Номер счета ТО (П)',
    'DJ'=>'Номер выставленного счёта за простой','DL'=>'Номер полученного счёта за простой',
];
const WORKSPACE_TRIP_INVOICE_AMOUNTS=[
    'CV'=>'Сумма (К)','CX'=>'Сумма (П)',
    'CZ'=>'Сумма ТО (К)','DB'=>'Сумма ТО (П)',
    'DK'=>'Сумма выставленного счёта за простой','DM'=>'Сумма полученного счёта за простой',
];
const WORKSPACE_TRIP_TERMINAL_INVOICE_COLUMNS=['CY','CZ','DA','DB'];
const WORKSPACE_TRIP_TRANSPORT_INVOICE_COLUMNS=['CU','CV','CW','CX'];
const WORKSPACE_TRIP_IDLE_INVOICE_FACTS=['DJ','DK','DL','DM'];
const WORKSPACE_TRIP_IDLE_INVOICE_FIELDS=['DJ'=>'CU','DK'=>'CV','DL'=>'CW','DM'=>'CX'];
const WORKSPACE_TRIP_IDLE_INVOICE_COLUMN='DI';
const WORKSPACE_TRIP_INVOICE_COLUMNS=[...WORKSPACE_TRIP_TRANSPORT_INVOICE_COLUMNS,...WORKSPACE_TRIP_TERMINAL_INVOICE_COLUMNS,
    ...WORKSPACE_TRIP_IDLE_INVOICE_FACTS];
const WORKSPACE_TRIP_INVOICE_GROUPS=[
    'transport'=>['client'=>['number'=>'CU','amount'=>'CV','expected'=>'X'],
        'provider'=>['number'=>'CW','amount'=>'CX','expected'=>'Y']],
    'terminal'=>['client'=>['number'=>'CY','amount'=>'CZ','expected'=>'DC'],
        'provider'=>['number'=>'DA','amount'=>'DB','expected'=>'DD']],
    'idle'=>['client'=>['number'=>'DJ','amount'=>'DK'],'provider'=>['number'=>'DL','amount'=>'DM']],
];
const WORKSPACE_TRIP_INVOICE_EDIT_NOTE='Откройте ввод счетов по иконке в строке.';
const WORKSPACE_TRIP_INVOICE_MARGIN_FIELDS=[
    'DF'=>['label'=>'Взаиморасчёты перевозка','group'=>'transport','input'=>['CV','CX'],'opensInvoices'=>true],
    'DG'=>['label'=>'Взаиморасчёты ТО','group'=>'terminal','input'=>['CZ','DB'],'opensInvoices'=>true],
    'DH'=>['label'=>'Маржа ТО','group'=>'terminal','input'=>['CZ','DB'],'opensInvoices'=>false],
];
const WORKSPACE_TRIP_TERMINAL_TOTAL_LABELS=['DC'=>'Доход ТО','DD'=>'Расход ТО','DE'=>'Маржа ТО (расчёт)'];
const WORKSPACE_TRIP_TERMINAL_TOTAL_COLUMNS=['DC','DD','DE'];
const WORKSPACE_TRIP_SETTLEMENT_COLUMNS=[...WORKSPACE_TRIP_TRANSPORT_INVOICE_COLUMNS,'DF',
    ...WORKSPACE_TRIP_TERMINAL_TOTAL_COLUMNS,...WORKSPACE_TRIP_TERMINAL_INVOICE_COLUMNS,'DH','DG',
    WORKSPACE_TRIP_IDLE_INVOICE_COLUMN,...WORKSPACE_TRIP_IDLE_INVOICE_FACTS];
const WORKSPACE_TRIP_EXPENSES_DEFAULT_COLUMNS=[...WORKSPACE_TRIP_VIEW_COMMON_COLUMNS,'AZ','BA','BB','BC','BD','BE','BF',
    ...WORKSPACE_TRIP_EXPENSES_SUMMARY_ORDER,...WORKSPACE_TRIP_EXPENSES_OPERATION_ORDER,'BK','BM','BN','BO','BP','BQ','BR','BS','BT','BU','BV'];
const WORKSPACE_ETRN_TRIP_COLUMNS=['DW','F','H','B','S'];
const WORKSPACE_ETRN_LEGACY_COLUMNS=[...WORKSPACE_ETRN_TRIP_COLUMNS,'DY'];
const WORKSPACE_ETRN_SOURCE_COLUMNS=['DX','E','K','L','C','W','I','AI','J','AJ','AK','O','P','Q','R',
    'AA','AB','AC','AD','AE','AF','AG','DP'];
const WORKSPACE_TRIP_VIEW_COLUMNS=[
    'etrn'=>[...WORKSPACE_ETRN_TRIP_COLUMNS,'EZS','DY',...WORKSPACE_ETRN_SOURCE_COLUMNS],
    'ezz'=>WORKSPACE_EZZ_DEFAULT_COLUMNS,
    'terminal-expenses'=>WORKSPACE_TRIP_EXPENSES_DEFAULT_COLUMNS,
    'counterparty-settlements'=>[...WORKSPACE_TRIP_VIEW_COMMON_COLUMNS,'X','Y','Z','DF','CZ','DB','DH','DG',WORKSPACE_TRIP_IDLE_INVOICE_COLUMN],
];
const WORKSPACE_TRIP_VIEW_LABELS=[
    ''=>'Основное',
    'etrn'=>'ЭТрН',
    'ezz'=>'ЭЗЗ',
    'terminal-expenses'=>'Терминальные расходы',
    'client-billing'=>'Выставление счетов',
    'counterparty-settlements'=>'Взаиморасчёты с контрагентами',
];

function workspace_trip_settlement_columns_unavailable_to_tab(): array {
    $idle=[WORKSPACE_TRIP_IDLE_INVOICE_COLUMN,...WORKSPACE_TRIP_IDLE_INVOICE_FACTS];
    return match ($_GET['tripInvoiceColumns']??null) {
        '6'=>[],
        '5'=>$idle,
        '4'=>['DH',...$idle],
        '3'=>[...array_keys(WORKSPACE_TRIP_INVOICE_MARGIN_FIELDS),...$idle],
        '2'=>[...WORKSPACE_TRIP_TERMINAL_TOTAL_COLUMNS,...array_keys(WORKSPACE_TRIP_INVOICE_MARGIN_FIELDS),...$idle],
        '1'=>[...WORKSPACE_TRIP_TERMINAL_TOTAL_COLUMNS,...WORKSPACE_TRIP_TERMINAL_INVOICE_COLUMNS,...array_keys(WORKSPACE_TRIP_INVOICE_MARGIN_FIELDS),...$idle],
        default=>WORKSPACE_TRIP_SETTLEMENT_COLUMNS,
    };
}

function workspace_project_trip_api_columns(array $columns): array {
    if (($_GET['tripView']??null)==='etrn') {
        if (($_GET['tripEtrnAllColumns']??null)!=='1') {
            return array_values(array_filter($columns,static fn(array $column): bool=>
                in_array($column['letter'],WORKSPACE_ETRN_LEGACY_COLUMNS,true)));
        }
        return ($_GET['tripEtrnEzzColumn']??null)==='1' ? $columns : array_values(array_filter($columns,
            static fn(array $column): bool=>$column['letter']!=='EZS'));
    }
    $services=($_GET['tripServiceColumns']??null)==='1';
    $operations=($_GET['tripOperationColumns']??null)==='1';
    $ezz=($_GET['tripView']??null)==='ezz' || ($_GET['tripEzzColumn']??null)==='1';
    $unsupportedSettlementColumns=workspace_trip_settlement_columns_unavailable_to_tab();
    $projected=[];
    foreach ($columns as $column) {
        if ((!$ezz && $column['letter']==='EZS')
            || (!$services && !empty($column['tripService'])) || (!$operations && isset($column['tripServiceOperation']))
            || (($_GET['tripServiceSubtotals']??null)!=='1' && !empty($column['tripServiceSubtotal']))
            || (($_GET['tripManualServiceColumns']??null)!=='1' && in_array($column['letter'],WORKSPACE_TRIP_MANUAL_SERVICE_COLUMNS,true))
            || (($_GET['tripObserverEdo']??null)!=='1' && isset($column['tripObserverCatalog']))
            || in_array($column['letter'],$unsupportedSettlementColumns,true)) continue;
        if (!$services) unset($column['tripServicesCard']);
        $projected[]=$column;
    }
    return $projected;
}

function workspace_vitrine_field_visible(array $column,int $tableId): bool {
    return workspace_can('field',$column['letter'],'view',$tableId)
        && (!isset($column['tripServiceParent']) || workspace_can('field',$column['tripServiceParent'],'view',$tableId))
        && (!isset($column['tripObserverCatalog']) || (workspace_can('field','AG','view',$tableId)
            && workspace_can('catalog',(string)$column['tripObserverCatalog'],'view',$tableId)))
        && (!isset($column['tripInvoiceParent']) || workspace_can('field',$column['tripInvoiceParent'],'view',$tableId));
}

function workspace_trip_invoice_field_allowed(string $column,string $action,int $tableId): bool {
    $parent=WORKSPACE_TRIP_IDLE_INVOICE_FIELDS[$column]??null;
    return workspace_can('field',$column,$action,$tableId)
        && ($parent===null || workspace_can('field',$parent,$action,$tableId));
}

function workspace_trip_view_columns(array $columns,string $view,bool $includeAdditional=true): array {
    if ($view==='ezz') return workspace_ezz_columns($columns,$includeAdditional);
    $byLetter=array_column($columns,null,'letter');
    if ($view==='etrn') {
        $ordered=[];
        foreach (WORKSPACE_TRIP_VIEW_COLUMNS['etrn'] as $letter) {
            $column=match($letter) {
                'DW'=>['letter'=>'DW','label'=>'Рейс','filter'=>false],
                'EZS'=>workspace_ezz_status_column()+['displayLetter'=>'T'],
                'DY'=>isset($byLetter['U']) ? array_replace($byLetter['U'],
                    ['letter'=>'DY','displayLetter'=>'U','label'=>WORKSPACE_ETRN_STATUS_TITLE,'filter'=>false]) : null,
                default=>$byLetter[$letter]??null,
            };
            if ($column===null) continue;
            $ordered[$letter]=$column;
        }
        if ($includeAdditional) $ordered+=$byLetter;
        return array_values(array_map(static function(array $column): array {
            unset($column['tripEtrnIssuer']);
            return array_replace($column,['readOnly'=>'Данные рейса','export'=>false]);
        },$ordered));
    }
    $omitted=$view==='counterparty-settlements' ? WORKSPACE_TRIP_IDLE_INVOICE_FACTS : WORKSPACE_TRIP_SETTLEMENT_COLUMNS;
    if ($view!=='') array_push($omitted,WORKSPACE_TRIP_OBSERVER_EDO_COLUMN,'DX');
    $byLetter=array_diff_key($byLetter,array_fill_keys($omitted,true));
    $ordered=[];
    foreach (WORKSPACE_TRIP_VIEW_COLUMNS[$view]??[] as $letter) {
        if (isset($byLetter[$letter])) $ordered[$letter]=$byLetter[$letter];
    }
    return array_values($includeAdditional ? $ordered+$byLetter : $ordered);
}

function workspace_trip_view_grid(array $grid): array {
    if ($grid['slug']!=='vyvoz') return $grid;
    $requested=$_GET['tripView']??'';
    $view=is_string($requested) && isset(WORKSPACE_TRIP_VIEW_COLUMNS[$requested]) ? $requested : '';
    if ($view==='etrn') {
        require_once __DIR__.'/WorkspaceTripEtrn.php';
        workspace_trip_etrn_require($grid);
    } elseif ($view==='ezz') workspace_ezz_require($grid,($_GET['archive']??null)==='1');
    else workspace_role_matrix_require(workspace_role_matrix_trip_view($view));
    $etrnShowEzz=$view==='etrn' && workspace_ezz_can_view($grid) && workspace_can('field','EZS','view',$grid['id']);
    return workspace_trip_view_layout($grid,$view,$etrnShowEzz);
}

function workspace_trip_view_layout(array $grid,string $view,bool $etrnShowEzz=false): array {
    $grid['columns']=workspace_trip_view_columns($grid['columns'],$view);
    if ($grid['slug']==='vyvoz' && in_array($view,['','main'],true)
        && !in_array($_GET['archive']??null,['1','all'],true) && workspace_ezz_can_view($grid)
        && workspace_can('field','EZS','view',$grid['id'])) {
        $grid['columns']=workspace_ezz_main_columns($grid['columns']);
        $grid['ezzInMain']=true;
    }
    if ($view==='') return $grid;

    unset($grid['columnVisibilityVersion'],$grid['columnVisibilityNewHidden'],$grid['columnVisibilityAdditions']);
    $grid['tripView']=$view;
    $grid['directoryKey']='vyvoz-'.$view;
    $grid['defaultHiddenColumns']=array_values(array_diff(
        array_column($grid['columns'],'letter'),WORKSPACE_TRIP_VIEW_COLUMNS[$view]
    ));
    if ($view==='etrn') {
        $grid['ezzInEtrn']=$etrnShowEzz;
        if (!$grid['ezzInEtrn']) {
            $grid['columns']=array_values(array_filter($grid['columns'],static fn(array $column): bool=>$column['letter']!=='EZS'));
        }
        $grid['columnVisibilityVersion']=2;
        $grid['columnOrderVersion']=1;
        $grid['columnOrderBefore']=['DY'=>['EZS']];
    }
    if ($view==='ezz') $grid['columnVisibilityVersion']=1;
    if ($view==='terminal-expenses') {
        $grid['columnOrderVersion']=2;
        $grid['columnOrderBlock']=WORKSPACE_TRIP_EXPENSES_OPERATION_ORDER;
        $grid['columnOrderBefore']=['BL'=>['BJ',WORKSPACE_TRIP_SERVICE_EXTRAS_COLUMN]];
        $grid['columnVisibilityVersion']=1;
        if ($manualColumns=array_intersect(WORKSPACE_TRIP_MANUAL_SERVICE_COLUMNS,array_column($grid['columns'],'letter'))) {
            $grid['columnVisibilityVersion']=2;
            $grid['columnVisibilityNewHidden']=$grid['defaultHiddenColumns'];
            $grid['columnVisibilityAdditions']=[2=>$manualColumns];
        }
    }
    if ($view==='counterparty-settlements') {
        $grid['columnOrderVersion']=4;
        $grid['columnOrderBefore']=['CY'=>WORKSPACE_TRIP_TERMINAL_TOTAL_COLUMNS];
        $grid['columnOrderBeforeVersion']=1;
        $grid['columnOrderAfter']=['CX'=>['DF'],'DB'=>['DH','DG'],'DG'=>[WORKSPACE_TRIP_IDLE_INVOICE_COLUMN]];
    }
    return $grid;
}

function workspace_requested_table_slug(): string {
    return is_string($_GET['table']??null) ? $_GET['table']
        : (workspace_international_only() ? WORKSPACE_INTERNATIONAL_TABLE : 'vyvoz');
}

function workspace_table(?string $slug=null): array {
    $slug=$slug??workspace_requested_table_slug();
    $t=wquery('SELECT * FROM table_definitions WHERE slug=?',[$slug])->fetch();if(!$t)throw new ApiError('table_not_found','Таблица не найдена.',404);
    $t['id']=(int)$t['id'];workspace_require('table',(string)$t['id'],'view',$t['id']);$t['columns']=json_decode($t['columns_json'],true);
    $t['title']=workspace_table_display_title($t['slug'],$t['title']);
    $t['internationalRegisters']=workspace_international_table($t['slug']) &&
        isset(workspace_international_resources()['tables'][WORKSPACE_INTERNATIONAL_REQUESTS]);
    if ($t['internationalRegisters']) {
        require_once __DIR__.'/WorkspaceInternationalRegisters.php';
        $t=workspace_international_register_layout($t);
    }
    if ($t['slug']==='vyvoz') {
        $t['defaultHiddenColumns']=['AN'];
        $labels=['J'=>'Вес (брутто)','AI'=>'Вес груза (нетто)','AK'=>'Характеристики',
            'BF'=>'Хранен','BM'=>'В','BP'=>'Т','BV'=>'Итого'];
        foreach ($t['columns'] as &$column) {
            $column['label']=$labels[$column['letter']]??$column['label'];
        }
        unset($column);
        $issuerPosition=array_search('AA',array_column($t['columns'],'letter'),true);
        if ($issuerPosition!==false && !in_array($_GET['archive']??null,['1','all'],true) && workspace_role_matrix_can('trip.etrn')
            && workspace_can('field','AA','view',$t['id']) && workspace_can('field','U','view',$t['id'])
            && workspace_can('field','F','view',$t['id']) && workspace_can('field','H','view',$t['id'])) {
            array_splice($t['columns'],$issuerPosition+1,0,[['letter'=>'DX','label'=>'Оформитель ЭТрН',
                'tripEtrnIssuer'=>true,'filter'=>false,'export'=>false,'readOnly'=>'Откройте карточку оформителя.']]);
        }
        $observerPosition=array_search('AG',array_column($t['columns'],'letter'),true);
        if ($observerPosition!==false) {
            require_once __DIR__.'/WorkspaceVitrineCatalogLinks.php';
            $observerCatalog=vitrine_catalog_links($t)['AG']['id']??null;
            if ($observerCatalog!==null) {
                array_splice($t['columns'],$observerPosition+1,0,[[
                    'letter'=>WORKSPACE_TRIP_OBSERVER_EDO_COLUMN,'label'=>'Оператор ЭДО наблюдателя',
                    'tripObserverCatalog'=>$observerCatalog,
                ]]);
            }
        }
        $invoiceLabels=WORKSPACE_TRIP_INVOICE_NUMBERS+WORKSPACE_TRIP_INVOICE_AMOUNTS;
        foreach (WORKSPACE_TRIP_INVOICE_GROUPS as $group=>$sides) {
            foreach ($sides as $side=>$fields) {
                foreach (['number','amount'] as $kind) {
                    $letter=$fields[$kind];
                    $column=['letter'=>$letter,'label'=>$invoiceLabels[$letter],
                        'readOnly'=>WORKSPACE_TRIP_INVOICE_EDIT_NOTE,'tripInvoiceGroup'=>$group,'tripInvoiceSide'=>$side];
                    if ($kind==='amount') $column['compactInput']='decimalMoney';
                    if (isset(WORKSPACE_TRIP_IDLE_INVOICE_FIELDS[$letter])) {
                        $column['tripInvoiceParent']=WORKSPACE_TRIP_IDLE_INVOICE_FIELDS[$letter];
                    }
                    $t['columns'][]=$column;
                }
            }
        }
        foreach (WORKSPACE_TRIP_TERMINAL_TOTAL_LABELS as $letter=>$label) {
            $t['columns'][]=['letter'=>$letter,'label'=>$label,'tripServiceParent'=>'BL','compactInput'=>'decimalMoney'];
        }
        foreach (WORKSPACE_TRIP_INVOICE_MARGIN_FIELDS as $letter=>$field) {
            $t['columns'][]=['letter'=>$letter,'label'=>$field['label'],'compactInput'=>'decimalMoney',
                'readOnly'=>$field['opensInvoices'] ? WORKSPACE_TRIP_INVOICE_EDIT_NOTE : 'Рассчитывается по суммам счетов ТО.']
                + ($field['opensInvoices'] ? ['tripInvoiceGroup'=>$field['group'],'tripInvoiceResult'=>true] : []);
        }
        $t['columns'][]=['letter'=>WORKSPACE_TRIP_IDLE_INVOICE_COLUMN,'label'=>'Простои','tripInvoiceParent'=>'DF',
            'readOnly'=>WORKSPACE_TRIP_INVOICE_EDIT_NOTE,'tripInvoiceGroup'=>'idle','tripInvoiceResult'=>true];
        require_once __DIR__.'/WorkspaceTripServices.php';
        $operations=workspace_trip_service_operation_columns($t);
        if ($operations) {
            array_push($t['columns'],...$operations);
            $t['columnVisibilityVersion']=1;
            $t['columnVisibilityNewHidden']=array_column($operations,'letter');
            array_push($t['defaultHiddenColumns'],...$t['columnVisibilityNewHidden']);
        }
        if (workspace_trip_services_enabled($t) &&
            !in_array(WORKSPACE_TRIP_SERVICE_EXTRAS_COLUMN,array_column($t['columns'],'letter'),true)) {
            $t['columns'][]=['letter'=>WORKSPACE_TRIP_SERVICE_EXTRAS_COLUMN,'label'=>'Доп. услуги',
                'tripService'=>true,'tripServiceSubtotal'=>true];
            $t['columnVisibilityVersion']=2;
            $t['columnVisibilityAdditions']=[2=>[WORKSPACE_TRIP_SERVICE_EXTRAS_COLUMN]];
            $t['defaultHiddenColumns'][]=WORKSPACE_TRIP_SERVICE_EXTRAS_COLUMN;
        }
        if (workspace_trip_services_enabled($t)) {
            foreach (WORKSPACE_TRIP_SERVICES as [$letter,$label]) {
                if (in_array($letter,WORKSPACE_TRIP_MANUAL_SERVICE_COLUMNS,true)) {
                    $t['columns'][]=['letter'=>$letter,'label'=>$label,'tripService'=>true,
                        'tripServiceParent'=>'BL','compactInput'=>'decimalMoney'];
                }
            }
            array_push($t['defaultHiddenColumns'],...WORKSPACE_TRIP_MANUAL_SERVICE_COLUMNS);
            $t['columnVisibilityVersion']=3;
            $t['columnVisibilityAdditions'][3]=WORKSPACE_TRIP_MANUAL_SERVICE_COLUMNS;
        }
    }
    return $t;
}
const WORKSPACE_MANIFEST_LIMIT = 6000;

function workspace_archive_row_visible(): string {
    return "NOT EXISTS (SELECT 1 FROM workspace_meta WHERE `key`=CONCAT('directory_deleted_record_',r.id))";
}

function workspace_active_row_visible(): string {
    return "(r.metadata_zlib IS NULL OR REGEXP_LIKE(COALESCE(JSON_UNQUOTE(JSON_EXTRACT(r.values_json,?)),''),'[^[:space:] ]')
        OR EXISTS (SELECT 1 FROM cell_versions v WHERE v.record_id=r.id AND v.field_key=? AND v.revision>0 AND v.value=''))";
}

function workspace_vyvoz_filter(string $key): string {
    $value=$_GET[$key]??'';
    return is_string($value) ? mb_substr(trim($value),0,160) : '';
}

function workspace_vyvoz_manifest_index_visible(): bool {
    return (bool)wquery("SELECT 1 FROM information_schema.STATISTICS WHERE TABLE_SCHEMA=DATABASE() AND TABLE_NAME='records'
        AND INDEX_NAME='idx_vyvoz_manifest_scan' AND SEQ_IN_INDEX=1 AND IS_VISIBLE='YES'")->fetchColumn();
}

function workspace_manifest(array $t,bool $archive=false,bool $fullPeriod=false,bool $ignoreToolbar=false): array {
    if ($archive || ($_GET['archive']??null)==='all') workspace_require_table_archive($t['slug']);
    $query='';
    $toolbar=[];
    if ($t['slug']==='vyvoz' && !$ignoreToolbar) {
        $query=workspace_vyvoz_filter('q');
        foreach (['tripStatus'=>'A','tripClient'=>'B'] as $parameter=>$column) {
            $value=workspace_vyvoz_filter($parameter);
            if ($value!=='' && workspace_can('field',$column,'view',$t['id'])) $toolbar[$column]=mb_strtolower($value);
        }
    }
    $limit=$fullPeriod ? '' : ' LIMIT '.WORKSPACE_MANIFEST_LIMIT;
    if (!$archive && $t['slug']==='vyvoz' && $t['carrier_column']==='S' && $query==='' && !$toolbar &&
        workspace_vyvoz_manifest_index_visible()) {
        try {
            // The index covers the active list without fetching the trip JSON or the imported snapshot.
            $ids=wquery("SELECT row_num FROM records r FORCE INDEX (idx_vyvoz_manifest_scan)
                WHERE r.table_id=? AND r.archived=0 AND (r.vyvoz_manifest_visible
                    OR EXISTS (SELECT 1 FROM cell_versions v WHERE v.record_id=r.id AND v.field_key='S' AND v.revision>0 AND v.value=''))
                ORDER BY row_num DESC".$limit,[$t['id']])->fetchAll(PDO::FETCH_COLUMN);
            return array_reverse(array_map('intval',$ids));
        } catch (PDOException $error) {
            // The administrator may have made the index invisible after the check above.
            if (($error->errorInfo[1]??null)!==1176) throw $error;
        }
    }
    $filter='AND '.($archive ? workspace_archive_row_visible() : workspace_active_row_visible());
    $args=$archive ? [$t['id'],1] : [$t['id'],0,'$.'.$t['carrier_column'],$t['carrier_column']];
    $baseFilter="WHERE r.table_id=? AND r.archived=? $filter";
    $baseRows="FROM records r $baseFilter";
    $visibleRows="$baseRows ORDER BY row_num DESC".$limit;
    if (!$ignoreToolbar && workspace_international_table($t['slug']) && ($search=workspace_vyvoz_filter('q'))!=='') {
        return workspace_search_visible_grid($t,$baseRows,$args,$search,$archive,$fullPeriod ? null : WORKSPACE_MANIFEST_LIMIT);
    }
    $conditions=[];
    foreach ($toolbar as $column=>$value) {
        $conditions[]="LOWER(TRIM(COALESCE(JSON_UNQUOTE(JSON_EXTRACT(values_json,'$.$column')),'')))=?";
        $args[]=$value;
    }
    if ($query!=='') {
        require_once __DIR__.'/WorkspaceTripSearch.php';
        $scope=$archive ? "FROM (SELECT id,row_num,values_json $visibleRows) AS r" : 'FROM records r';
        $where=$archive ? 'WHERE TRUE' : $baseFilter;
        $extra=$conditions ? ' AND '.implode(' AND ',$conditions) : '';
        $records=null;
        if (!$archive && $t['carrier_column']==='S' && workspace_vyvoz_manifest_index_visible()) {
            try {
                $indexed="WHERE r.table_id=? AND r.archived=0 AND (r.vyvoz_manifest_visible OR EXISTS
                    (SELECT 1 FROM cell_versions v WHERE v.record_id=r.id AND v.field_key='S' AND v.revision>0 AND v.value=''))";
                $records=workspace_trip_search_records($t,'FROM records r FORCE INDEX (idx_vyvoz_manifest_scan)',
                    $indexed.$extra,[$t['id'],...array_slice($args,4)]);
            } catch (PDOException $error) {
                if (($error->errorInfo[1]??null)!==1176) throw $error;
            }
        }
        $records??=workspace_trip_search_records($t,$scope,$where.$extra,$args);
        $ids=workspace_trip_search_ids($t,$records,$query,$fullPeriod ? null : WORKSPACE_MANIFEST_LIMIT);
        return $archive ? $ids : array_reverse($ids);
    }
    $sql=$conditions ? "SELECT row_num FROM (SELECT row_num,values_json $visibleRows) AS visible_rows WHERE ".implode(' AND ',$conditions).' ORDER BY row_num DESC'
        : 'SELECT row_num '.$visibleRows;
    $ids=array_map('intval',wquery($sql,$args)->fetchAll(PDO::FETCH_COLUMN));
    return !$archive && $t['slug']==='vyvoz' ? array_reverse($ids) : $ids;
}

function workspace_search_visible_grid(array $table,string $rows,array $args,string $query,bool $archive,?int $limit): array {
    require_once __DIR__.'/WorkspaceTripSearch.php';
    $readable=array_filter($table['columns'],static fn(array $column): bool=>workspace_vitrine_field_visible($column,$table['id']));
    $fields=array_fill_keys(array_column($readable,'letter'),true);
    $recordNumber=ctype_digit($query) ? (int)$query : 0;
    $contains=static fn(string $value): bool=>mb_stripos($value,$query)!==false;
    $candidates=array_map('intval',wquery("SELECT r.row_num $rows ORDER BY r.row_num DESC",$args)->fetchAll(PDO::FETCH_COLUMN));
    $ids=[];
    foreach (workspace_column_filter_table_values($table,$candidates,$archive,$fields) as $number=>$values) {
        if ($number===$recordNumber || workspace_trip_search_matches_fields($values,$fields,$contains)) {
            $ids[]=$number;
            if ($limit!==null && count($ids)===$limit) break;
        }
    }
    return $ids;
}

function workspace_manifest_payload(array $table,bool $archive,?bool $groupTripsByDate=null): array {
    if (workspace_ezz_requested($table)) return workspace_ezz_manifest($table,$archive,$groupTripsByDate);
    $filters=workspace_column_filters($table);
    $terminalPickupFilter=workspace_terminal_pickup_filter($table);
    $ids=workspace_manifest($table,$archive,fullPeriod:(bool)$filters);
    if ($table['slug']==='vyvoz' && ($_GET['tripView']??null)==='etrn') {
        require_once __DIR__.'/WorkspaceTripEtrn.php';
        workspace_trip_etrn_require($table);
        $state=['columnFilters'=>(object)$filters];
        if ($archive) return ['rowIds'=>[]]+$state;
        if ($filters) $ids=workspace_filter_table_rows($table,$ids,$archive,$filters);
        $ids=workspace_trip_etrn_manifest($table,$ids);
        $grid=workspace_trip_view_layout($table,'etrn');
        $groupTripsByDate??=workspace_preferences($grid)['settings']['groupTripsByDate'];
        require_once __DIR__.'/WorkspaceTripDates.php';
        return workspace_trip_manifest_order($table,$ids,$groupTripsByDate,(bool)$filters,
            includeEmptyDays:false,preferLoadingDate:true)+$state;
    }
    if ($terminalPickupFilter==='depot') {
        $matching=[];
        foreach (workspace_column_filter_table_values($table,$ids,$archive,['E'=>true]) as $id=>$row) {
            $name=trim($row['E']??'');
            if (workspace_terminal_tariff_base($name)!==$name) $matching[$id]=true;
        }
        $ids=array_values(array_filter($ids,static fn(int $id): bool=>isset($matching[$id])));
    }
    if ($filters) $ids=workspace_filter_table_rows($table,$ids,$archive,$filters);
    $state=['columnFilters'=>(object)$filters];
    if ($terminalPickupFilter!==null) $state['terminalPickupFilter']=$terminalPickupFilter;
    if (!$archive && $table['slug']==='international') {
        require_once __DIR__.'/WorkspaceInternationalDates.php';
        $order=workspace_international_date_order($table,$ids);
        if (!empty($table['internationalRegisters']) && workspace_can('field','B','view',$table['id'])) {
            require_once __DIR__.'/WorkspaceInternationalRegisters.php';
            $order['internationalRequestChoices']=workspace_international_request_choices();
        }
        if (workspace_can('table',(string)$table['id'],'edit',$table['id'])) {
            $order['tripGeneralDrafts']=workspace_vitrine_flat_draft_slots($table);
        }
        return $order+$state;
    }
    if (!$archive && $table['slug']===WORKSPACE_INTERNATIONAL_REQUESTS && workspace_can('table',(string)$table['id'],'edit',$table['id'])) {
        $state['tripGeneralDrafts']=workspace_vitrine_flat_draft_slots($table);
    }
    if ($archive || $table['slug']!=='vyvoz') return ['rowIds'=>$ids]+$state;
    $grid=workspace_trip_view_grid($table);
    $groupTripsByDate ??= workspace_preferences($grid)['settings']['groupTripsByDate'];
    require_once __DIR__.'/WorkspaceTripDates.php';
    $canEditRows=workspace_can('table',(string)$table['id'],'edit',$table['id']);
    $allowTransitDrafts=$canEditRows && !isset($grid['tripView']);
    $order=workspace_trip_manifest_order($table,$ids,$groupTripsByDate,(bool)$filters,$allowTransitDrafts);
    if ($canEditRows && !isset($order['tripDateToday'])) {
        $order['tripGeneralDrafts']=workspace_vitrine_flat_draft_slots($table);
    }
    return $order+$state;
}


function workspace_vitrine_supports_row_selection(string $slug): bool {
    return $slug==='vyvoz' || workspace_international_table($slug);
}

function workspace_vitrine_flat_draft_slots(array $table): array {
    return match ($table['slug']) {
        'vyvoz'=>workspace_trip_general_draft_keys($table['id']),
        WORKSPACE_INTERNATIONAL_TABLE,WORKSPACE_INTERNATIONAL_REQUESTS=>range(-1,-10),
        default=>[],
    };
}

function workspace_vitrine_draft_key(array $table,int $key): bool {
    return $table['slug']==='vyvoz' ? workspace_trip_draft_key($key)
        : in_array($key,workspace_vitrine_flat_draft_slots($table),true);
}

function workspace_create_record(array $table,?string $tripDate=null,?string $displayDay=null,bool $intentionalBlank=false,
    ?array $tripStatus=null): int {
    $row=(int)wquery('SELECT COALESCE(MAX(row_num),1)+1 FROM records WHERE table_id=?',[$table['id']])->fetchColumn();
    $values=array_fill_keys(array_column($table['columns'],'letter'),'');
    if ($tripDate!==null) $values['F']=$tripDate;
    $current=$displayDay===null ? $values : $values+['tripClipboardDay'=>$displayDay];
    if ($intentionalBlank) $current['tripIntentionalBlank']=true;
    if ($tripStatus!==null) $current['A']=$tripStatus['name'];
    if ($table['slug']===WORKSPACE_INTERNATIONAL_REQUESTS) {
        require_once __DIR__.'/WorkspaceInternationalRegisters.php';
        $current=workspace_international_new_request($table,$current);
        $values=$current;
    }
    wquery('INSERT INTO records(table_id,row_num,values_json,baseline_json) VALUES(?,?,?,?)',[$table['id'],$row,wjson($current),wjson($values)]);
    $recordId=(int)workspace_db()->lastInsertId();
    workspace_audit(['tableId'=>$table['id'],'recordId'=>$recordId,'row'=>$row,'action'=>'create','category'=>'row','after'=>$values]);
    if ($tripStatus!==null) {
        wquery("INSERT INTO cell_versions(record_id,field_key,value,revision,active,status_id) VALUES(?,'A',?,1,TRUE,?)",
            [$recordId,$tripStatus['name'],$tripStatus['id']]);
        workspace_audit(['tableId'=>$table['id'],'recordId'=>$recordId,'row'=>$row,'column'=>'A',
            'label'=>next_label($table['columns'],'A'),'before'=>'','after'=>$tripStatus['name'],'action'=>'edit']);
    }
    return $row;
}
function workspace_begin(): void {
    workspace_db()->beginTransaction();
    // One short writer lock gives outbox IDs commit order. No locks while the user types.
    $diagnostics = class_exists(DiagnosticsRequest::class, false) ? DiagnosticsRequest::$active : null;
    $lockStart = $diagnostics ? hrtime(true) : null;
    try {
        wquery("SELECT value FROM workspace_meta WHERE `key`='marker' FOR UPDATE");
    } finally {
        $diagnostics?->add('writer_wait', $lockStart);
    }
    $diagnostics?->writerAcquired();
    workspace_undo_begin();
    WorkspaceActivityOperation::begin();
}
function workspace_commit(): void {
    workspace_undo_finish();
    WorkspaceActivityOperation::finish();
    workspace_db()->commit();
}
function workspace_transaction(callable $write,bool $stableAccess=false): mixed {
    $db = workspace_db();
    if ($db->inTransaction()) return $stableAccess ? workspace_with_access_snapshot($write) : $write();
    try {
        workspace_begin();
        $result = $stableAccess ? workspace_with_access_snapshot($write) : $write();
        workspace_commit();
        return $result;
    } catch (Throwable $error) {
        if ($db->inTransaction()) $db->rollBack();
        throw $error;
    }
}
function workspace_event(string $type,array $payload): int {
    if (!empty($_SESSION['user_id']) && workspace_international_only()) $payload['_internationalPrivate']=true;
    if (isset($GLOBALS['workspaceUndoBatch'])) $payload['_undoActor']=(int)$_SESSION['user_id'];
    wquery('INSERT INTO outbox_events(event_type,payload) VALUES(?,?)',[$type,wjson($payload)]);
    return (int)workspace_db()->lastInsertId();
}
const WORKSPACE_RAW_EVENTS_ALLOWED = 'NOT EXISTS (SELECT 1 FROM access_rules)';
const WORKSPACE_RAW_USER_ALLOWED = "NOT EXISTS (
    SELECT 1 FROM user_roles ur JOIN roles r ON r.id=ur.role_id
    WHERE ur.user_id=u.id AND r.code IN ('".WORKSPACE_INTERNATIONAL_SENIOR_MANAGER."','".WORKSPACE_INTERNATIONAL_LOGIST."','".WORKSPACE_INTERNATIONAL_GROUPAGE_LOGIST."'))";

function workspace_raw_event_visibility(): string {
    $sql=file_get_contents(__DIR__.'/../../../config/workspace_raw_event_visibility.sql');
    if ($sql===false) throw new RuntimeException('Workspace event visibility is unavailable.');
    return trim($sql);
}

function workspace_realtime_restricted(): bool {
    return workspace_international_only() || !(bool)wquery('SELECT '.WORKSPACE_RAW_EVENTS_ALLOWED)->fetchColumn();
}
function workspace_require_raw_events(): void {
    if (workspace_realtime_restricted()) {
        throw new ApiError('restricted_events_pending','Для текущей таблицы доступно обновление по запросам.',403);
    }
}
function workspace_publish_inserted_rows(array $table,array $rows,int $actorId,?string $requestId=null): void {
    workspace_event('row.changed',['tableSlug'=>$table['slug'],'row'=>$rows[0],
        'insertedRows'=>$rows,'actorId'=>$actorId,'requestId'=>$requestId]);
}
function workspace_audit(array $e): int {
    $u=workspace_current_user();
    if (!isset($e['tableId']) && ($tableId=workspace_international_audit_scope($e))) $e['tableId']=$tableId;
    wquery('INSERT INTO change_history(actor_id,actor_name,table_id,record_id,row_num,field_key,column_label,before_value,after_value,action,category,operation_id,request_id) VALUES(?,?,?,?,?,?,?,?,?,?,?,?,?)',[$u['id'],$u['name'],$e['tableId']??null,$e['recordId']??null,$e['row']??null,$e['column']??null,$e['label']??null,wjson($e['before']??null),wjson($e['after']??null),$e['action']??'edit',$e['category']??'cell',$e['operationId']??bin2hex(random_bytes(12)),$e['requestId']??null]);
    $id = (int)workspace_db()->lastInsertId();
    WorkspaceActivityOperation::$current?->audit($e);
    return $id;
}
function workspace_tables(): array {
    $tables=wquery('SELECT t.id,t.slug,t.title,t.is_demo,COUNT(r.id) AS rowCount
        FROM table_definitions t LEFT JOIN records r ON r.table_id=t.id AND r.archived=FALSE
        WHERE t.is_demo=FALSE OR t.slug=? GROUP BY t.id ORDER BY t.id',
        [workspace_international_only() ? WORKSPACE_INTERNATIONAL_TABLE : ''])->fetchAll();
    $visible=[];
    foreach ($tables as $table) {
        $id=(int)$table['id'];
        if (!workspace_can('table',(string)$id,'view',$id)) continue;
        $visible[]=['id'=>$id,'slug'=>$table['slug'],'title'=>workspace_table_display_title($table['slug'],$table['title']),
            'isDemo'=>(bool)$table['is_demo'],'rowCount'=>(int)$table['rowCount']];
    }
    return $visible;
}
function workspace_api(string $path): never {
    $method=$_SERVER['REQUEST_METHOD'];if(!in_array($method,['GET','POST'],true))throw new ApiError('method','Метод не поддерживается.',405);
    if ($path==='/api/workspace/ezz') workspace_ezz_endpoint($method);
    if ($path==='/api/workspace/ezz-fixture') workspace_ezz_fixture_endpoint($method);
    if ($path==='/api/workspace/tickets') workspace_ticket_endpoint($method);
    if ($path==='/api/workspace/ticket-file') workspace_ticket_file_response($method);
    if ($path==='/api/workspace/trip-cell-history' && $method==='GET') {
        require_once __DIR__.'/WorkspaceTripCellHistory.php';
        header('Cache-Control: no-store');
        json_response(workspace_trip_cell_history($_GET));
    }
    if ($path==='/api/workspace/activity-sample' && $method==='POST') workspace_activity_ingest();
    if ($path==='/api/workspace/employee-activity' && $method==='GET') workspace_activity_report();
    if ($path==='/api/workspace/analytics' && $method==='GET') {
        require_once __DIR__.'/WorkspaceAnalytics.php';
        header('Cache-Control: no-store');
        json_response(workspace_analytics_report($_GET));
    }
    if ($path==='/api/workspace/analytics-access') {
        if ($method!=='POST') throw new ApiError('method','Метод не поддерживается.',405);
        json_response(workspace_analytics_save_grant(wbody()));
    }
    if ($path==='/api/workspace/analytics-receivable-limit') {
        if ($method!=='POST') throw new ApiError('method','Метод не поддерживается.',405);
        require_once __DIR__.'/WorkspaceAnalytics.php';
        require_once __DIR__.'/WorkspaceAnalyticsReceivables.php';
        json_response(workspace_receivables_save_limit(wbody()));
    }
    if ($path==='/api/workspace/analytics-widths') {
        require_once __DIR__.'/WorkspaceAnalytics.php';
        header('Cache-Control: no-store');
        json_response(workspace_analytics_width_preferences($_GET,$method==='POST' ? wbody() : null));
    }
    if ($path==='/api/workspace/analytics-order') {
        require_once __DIR__.'/WorkspaceAnalytics.php';
        header('Cache-Control: no-store');
        json_response(workspace_analytics_column_order_preferences($_GET,$method==='POST' ? wbody() : null));
    }
    if($path==='/api/workspace/undo')workspace_undo_endpoint($method);
    if($path==='/api/workspace/column-filters')workspace_column_filters_endpoint($method);
    if($path==='/api/workspace/bootstrap'&&$method==='GET')json_response(['user'=>workspace_current_user(),'tables'=>workspace_tables(),'catalogs'=>workspace_catalogs(),'roles'=>workspace_can('system','roles','view') ? wquery('SELECT id,name FROM roles ORDER BY id')->fetchAll() : [],'policyMode'=>'open','googleSyncEnabled'=>false]);
    if($path==='/api/workspace/manifest'&&$method==='GET'){
        $directory=vitrine_directory_requested();
        header('Cache-Control: no-store');
        if ($directory) json_response(array_intersect_key(workspace_column_filtered_directory($directory,[]),
            ['rowIds'=>true,'columnFilters'=>true]));
        $table=workspace_table();
        $manifest=workspace_manifest_payload($table,($_GET['archive']??null)==='1');
        if (($_SERVER['HTTP_X_DLTK_SCOPED_LIVE']??'')==='1') {
            if ($table['slug']==='vyvoz') {
                $view=$_GET['tripView']??'';
                if ($view==='etrn') $table=workspace_trip_view_grid($table);
                elseif ($view==='' || $view==='main') $table=workspace_trip_view_layout($table,'');
            }
            $columns=workspace_ezz_requested($table) ? workspace_ezz_columns($table['columns']) : $table['columns'];
            $manifest['viewableColumns']=array_column(array_filter($columns,
                static fn(array $column): bool=>workspace_vitrine_field_visible($column,$table['id'])),'letter');
        }
        json_response($manifest);
    }
    if($path==='/api/workspace/preferences'){
        if (($_GET['table']??null)==='trip-registry') {
            require_once __DIR__.'/WorkspaceTripRegistry.php';
            header('Cache-Control: no-store');
            $grid=trip_registry_grid(trip_registry_source());
            json_response(trip_registry_preferences($grid,$method==='POST' ? wbody() : null));
        }
        if (($_GET['catalog']??null)==='invoice-templates' && in_array($_GET['tab']??null,['base','individual'],true)) {
            require_once __DIR__.'/WorkspaceClientInvoices.php';
            client_invoice_catalog();
            header('Cache-Control: no-store');
            $grid=$_GET['tab']==='individual' ? client_invoice_list_grid() : client_invoice_base_grid();
            json_response(workspace_preferences($grid,$method==='POST'?wbody():null)+['columns'=>$grid['columns']]);
        }
        if (in_array($_GET['table']??null,['carrier-registers','carrier-invoices','carrier-invoice-adjustments','carrier-received-inbox','diadoc-invoice-carriers','diadoc-invoice-unclassified','diadoc-invoice-sent','diadoc-invoice-archive'],true)) {
            $GLOBALS['workspaceCarrierInvoicesView']=true;
            $_GET['tab']=match ($_GET['table']) {
                'carrier-registers'=>'registers','carrier-invoice-adjustments'=>'adjustments',
                'carrier-received-inbox','diadoc-invoice-carriers','diadoc-invoice-unclassified','diadoc-invoice-sent','diadoc-invoice-archive'=>'incoming',default=>'invoices',
            };
            require_once __DIR__.'/WorkspaceCarrierRegisters.php';
            header('Cache-Control: no-store');
            $invoiceBucket=match ($_GET['table']) {
                'diadoc-invoice-carriers'=>'carriers','diadoc-invoice-unclassified'=>'unclassified',
                'diadoc-invoice-sent'=>'sent','diadoc-invoice-archive'=>'archive',default=>null,
            };
            if ($invoiceBucket!==null) {
                require_once __DIR__.'/WorkspaceDiadocRateAccess.php';
                diadoc_rate_require_tab($invoiceBucket);
                $table=workspace_table('vyvoz');
            } else {
                require_once __DIR__.'/WorkspaceCrone.php';
                crone_require_admin();
                $table=workspace_carrier_registers_access();
            }
            $grid=workspace_carrier_register_grid($table,$invoiceBucket);
            json_response(workspace_carrier_register_preferences($grid,$method==='POST' ? wbody() : null));
        }
        if (in_array($_GET['table']??null,['terminal-invoices','terminal-invoice-lines','terminal-received-invoices','diadoc-invoice-terminals'],true)) {
            $diadoc=$_GET['table']==='diadoc-invoice-terminals';
            if ($diadoc) {
                require_once __DIR__.'/WorkspaceDiadocRateAccess.php';
                diadoc_rate_require_tab('terminals');
            } else {
                require_once __DIR__.'/WorkspaceCrone.php';
                crone_require_admin();
            }
            require_once __DIR__.'/WorkspaceTerminalInvoiceGrids.php';
            header('Cache-Control: no-store');
            $grid=terminal_invoice_grid($_GET['table']==='terminal-invoice-lines',
                $diadoc || $_GET['table']==='terminal-received-invoices',$diadoc);
            json_response(terminal_invoice_preferences($grid,$method==='POST' ? wbody() : null));
        }
        if (($_GET['table']??null)==='vyvoz' && ($_GET['tripView']??null)==='client-billing' && !isset($_GET['catalog'])) {
            require_once __DIR__.'/WorkspaceTripBilling.php';
            $grid=trip_billing_grid(trip_billing_table());
            json_response(trip_billing_preferences($grid,$method==='POST'?wbody():null)+['columns'=>$grid['columns']]);
        }
        $directory=vitrine_directory_requested();
        $model=$directory ? workspace_directory_grid_model($directory) : workspace_trip_view_grid(workspace_table());
        $body=$method==='POST'?wbody():null;
        if (($model['catalogKind']??null)==='terminals-main' && ($_GET['tariffs']??null)==='1') {
            require_once __DIR__.'/WorkspaceTerminalTariffs.php';
            $model=workspace_terminal_tariff_grid($model);
            if (isset(($body['changes']??$body['settings']??[])['widths'])
                && (($_GET['layoutScope']??null)!=='system'
                    || !workspace_edits_layout_defaults(workspace_current_user()['id']))) {
                throw new ApiError('forbidden','Ширину столбцов тарифов настраивает суперадминистратор.',403);
            }
        }
        $preferences=workspace_preferences($model,$body);
        if ($body===null && !$directory && $model['slug']==='vyvoz') {
            $preferences['columns']=[];
            $columns=$model['columns'];
            $view=$model['tripView']??null;
            if ($view==='terminal-expenses' && ($_GET['tripExpensesAllColumns']??null)!=='1') {
                $columns=workspace_trip_view_columns($columns,'terminal-expenses',false);
            }
            if ($view!=='ezz') $columns=workspace_project_trip_api_columns($columns);
            foreach ($columns as $column) {
                if (workspace_vitrine_field_visible($column,$model['id'])) {
                    $preferences['columns'][]=array_intersect_key($column,array_fill_keys(['letter','label','displayLetter'],true));
                }
            }
        }
        json_response($preferences);
    }
    if($path==='/api/workspace/ws-ticket'&&$method==='POST'){
        workspace_require_raw_events();
        $ticket=bin2hex(random_bytes(32));
        $u=workspace_current_user();
        wquery('DELETE FROM ws_tickets WHERE expires_at<UTC_TIMESTAMP()-INTERVAL 1 HOUR');
        if (wquery('INSERT INTO ws_tickets(token_hash,user_id,expires_at)
            SELECT ?,u.id,UTC_TIMESTAMP(6)+INTERVAL 30 SECOND FROM users u
            WHERE u.id=? AND u.active=1 AND u.auth_version=? AND NOT '.WORKSPACE_EMPLOYEE_ACCESS_PAUSED_SQL.'
                AND '.WORKSPACE_RAW_EVENTS_ALLOWED.' AND '.WORKSPACE_RAW_USER_ALLOWED,
            [hash('sha256',$ticket),$u['id'],$u['auth_version']])->rowCount()!==1) {
            workspace_require_raw_events();
            throw new ApiError('unauthenticated','Войдите в систему.',401);
        }
        $cursor=(int)wquery('SELECT COALESCE(MAX(id),0) FROM outbox_events WHERE '.WORKSPACE_RAW_EVENTS_ALLOWED)->fetchColumn();
        workspace_require_raw_events();
        json_response(['ticket'=>$ticket,'url'=>runtime_config()['WS_URL'],'cursor'=>$cursor,'userId'=>$u['id']]);
    }
    if($path==='/api/workspace/events'&&$method==='GET'){
        $sessionToken = $_SERVER['HTTP_X_CSRF_TOKEN'] ?? null;
        if ($sessionToken !== null && !hash_equals(csrf_token(), $sessionToken)) {
            throw new ApiError('csrf','Сеанс Витрины изменился.',403);
        }
        workspace_require_raw_events();
        $after=max(0,(int)($_GET['after']??0));$events=[];$cursor=$after;
        $batch=wquery('SELECT id,event_type,payload,('.workspace_raw_event_visibility().') AS raw_visible
            FROM outbox_events e WHERE id>? AND '.WORKSPACE_RAW_EVENTS_ALLOWED.' ORDER BY id LIMIT 200',[$after])->fetchAll();
        workspace_require_raw_events();
        $userId=workspace_current_user()['id'];
        foreach ($batch as $event) {
            $cursor=(int)$event['id'];
            if (!$event['raw_visible']) continue;
            $payload=json_decode($event['payload'],true);
            if (isset($payload['userId']) && (int)$payload['userId']!==$userId) continue;
            unset($payload['_undoActor']);
            $events[]=['id'=>$cursor,'event'=>$event['event_type'],'data'=>$payload];
        }
        json_response(['events'=>$events,'cursor'=>$cursor]);
    }
    if($path==='/api/workspace/history'&&$method==='GET'){
        workspace_role_matrix_require('journal.history');
        $where=[workspace_employee_history_filter()];$args=[];
        if (!empty($_GET['table']) && $_GET['table']!=='all') {
            $table=workspace_table((string)$_GET['table']);
            $where[]='h.table_id=?';
            $args[]=$table['id'];
        } else {
            $tableIds=wquery('SELECT id FROM table_definitions')->fetchAll(PDO::FETCH_COLUMN);
            foreach ($tableIds as $tableId) {
                if (workspace_can('table',(string)$tableId,'view',(int)$tableId)) $args[]=(int)$tableId;
            }
            $placeholders=implode(',',array_fill(0,count($args),'?'));
            $where[]=$args ? "(h.table_id IS NULL OR h.table_id IN ($placeholders))" : 'h.table_id IS NULL';
        }
        foreach(['row'=>'h.row_num','user'=>'h.actor_id'] as $key=>$field)if(isset($_GET[$key])&&$_GET[$key]!==''){$where[]="$field=?";$args[]=(int)$_GET[$key];}
        if(!empty($_GET['before'])){$where[]='h.id<?';$args[]=(int)$_GET['before'];}
        if(!empty($_GET['column'])){$where[]='h.field_key=?';$args[]=(string)$_GET['column'];}
        if(!empty($_GET['category'])){$where[]='h.category=?';$args[]=(string)$_GET['category'];}
        if (!in_array('superadmin',workspace_current_role_codes(),true)) $where[]="h.category<>'diadoc-invoice-approval'";
        foreach(['from'=>'>=','to'=>'<='] as $key=>$op)if(!empty($_GET[$key])){ $date=(string)$_GET[$key];if(!preg_match('/^\d{4}-\d{2}-\d{2}$/D',$date))throw new ApiError('invalid_date','Некорректная дата фильтра.');$where[]="h.created_at $op ?";$args[]=$date.($key==='to'?' 23:59:59.999999':' 00:00:00'); }
        $limit=max(1,min(100,(int)($_GET['limit']??50)));$rows=wquery('SELECT h.*,t.title AS table_title,t.slug AS table_slug FROM change_history h LEFT JOIN table_definitions t ON t.id=h.table_id WHERE '.implode(' AND ',$where).' ORDER BY h.id DESC LIMIT '.($limit+1),$args)->fetchAll();$more=count($rows)>$limit;$rows=array_slice($rows,0,$limit);$events=[];
        $fleetDocuments=workspace_fleet_catalog('fleet-drivers')>0;
        foreach($rows as $r){if($r['table_id']&&!workspace_can('table',(string)$r['table_id'],'view',(int)$r['table_id']))continue;
            if ($r['category']==='trip-etrn-issuer' && (!workspace_role_matrix_can('trip.etrn')
                || !workspace_history_field_visible($r,'AA') || !workspace_history_field_visible($r,'DX'))) continue;
            $isInternational=$r['table_slug']===WORKSPACE_INTERNATIONAL_TABLE;
            if ($isInternational && $r['field_key']!==null && !workspace_history_field_visible($r,$r['field_key'])) continue;
            if ($r['table_slug']==='vyvoz') {
                if ($r['field_key']==='A' && !workspace_can('field','A','view',(int)$r['table_id'])) continue;
                if (in_array($r['field_key'],[...WORKSPACE_TRIP_INVOICE_COLUMNS,'X','Y'],true) &&
                    !workspace_trip_invoice_field_allowed($r['field_key'],'view',(int)$r['table_id'])) continue;
                $serviceFields=match ($r['category']) {
                    'terminal-services'=>['BL',...WORKSPACE_TRIP_SERVICE_FIELDS],
                    'terminal-service-commission','terminal-service-client-price'=>['BL','BK'],
                    'terminal-storage-terminal','terminal-storage-client'=>['BL',...WORKSPACE_TRIP_STORAGE_FIELDS,...WORKSPACE_TRIP_STORAGE_INPUTS],
                    default=>array_intersect([$r['field_key']],[...WORKSPACE_TRIP_SERVICE_FIELDS,...array_keys(WORKSPACE_TRIP_STORAGE_DATES)]),
                };
                foreach ($serviceFields as $field) {
                    if (!workspace_can('field',$field,'view',(int)$r['table_id'])) {
                        $r['before_value']=$r['after_value']=null;
                        break;
                    }
                }
                if (in_array($r['category'],['terminal-service-commission','terminal-service-client-price'],true) && $r['before_value']!==null) {
                    require_once __DIR__.'/WorkspaceTripServices.php';
                    if (workspace_trip_storage_client_catalog((int)$r['table_id'])===null) {
                        $r['before_value']=$r['after_value']=null;
                    }
                }
                if (in_array($r['category'],['terminal-storage-terminal','terminal-storage-client'],true) && $r['before_value']!==null) {
                    require_once __DIR__.'/WorkspaceTripServices.php';
                    $tableId=(int)$r['table_id'];
                    $terminalCatalog=vitrine_catalog_links(['id'=>$tableId,'slug'=>'vyvoz'])['E']['id']??null;
                    if ($terminalCatalog===null || !workspace_can('catalog',(string)$terminalCatalog,'view',$tableId)
                        || ($r['category']==='terminal-storage-client' && workspace_trip_storage_client_catalog($tableId)===null)) {
                        $r['before_value']=$r['after_value']=null;
                    }
                }
            }
            if ($fleetDocuments && $r['table_slug']==='vyvoz' && $r['field_key']==='R'
                && !workspace_fleet_trip_documents_can_view((int)$r['table_id'])) {
                $r['before_value']=$r['after_value']=null;
            }
            $before=workspace_history_catalog_requisites(json_decode($r['before_value']??'null',true));
            $after=workspace_history_catalog_requisites(json_decode($r['after_value']??'null',true));
            if ($isInternational && !workspace_history_catalog_visible($r,$before,$after)) continue;
            [$before,$after]=workspace_history_diadoc_posting_values($r,$before,$after);
            if ($isInternational && $r['category']==='catalog-order' && is_array($after['_historySource']??null)) {
                $after=$after['position'];
            }
            if ($r['table_id'] && $r['field_key']===null && $r['category']==='row'
                && ($isInternational || $r['table_slug']==='vyvoz')) {
                $hideTripDate=workspace_history_trip_date_hidden($r);
                $before=workspace_history_row_values($r,$before,$hideTripDate);
                $after=workspace_history_row_values($r,$after,$hideTripDate);
                if ($hideTripDate && workspace_history_dated_draft($r['row_num'])) $r['row_num']=null;
            }
            $events[]=['id'=>(int)$r['id'],'createdAt'=>utc_iso($r['created_at']),'actorName'=>$r['actor_name'],'actorId'=>$r['actor_id'],'tableTitle'=>$r['table_title']??'Система / справочники','rowNumber'=>$r['row_num'],'recordId'=>$r['record_id'],'columnLabel'=>$r['column_label'],'column'=>$r['field_key'],'beforeValue'=>$before,'afterValue'=>$after,'action'=>$r['action'],'category'=>$r['category'],'operationId'=>$r['operation_id']];}
        json_response(['events'=>$events,'nextCursor'=>$more&&$rows?(int)end($rows)['id']:null]);
    }
    if($path==='/api/workspace/users')workspace_employees_endpoint($method);
    if($path==='/api/workspace/employee-roster'){
        require_once __DIR__.'/Vitrine.php';
        require_once __DIR__.'/WorkspaceEmployeeRoster.php';
        workspace_employee_roster_endpoint($method);
    }
    if($path==='/api/workspace/catalogs')workspace_catalogs_endpoint($method);
    if($path==='/api/workspace/reports'&&$method==='GET'){
        workspace_role_matrix_require('journal.reports');
        json_response(workspace_reports(workspace_tables()));
    }
    if($path==='/api/workspace/row'&&$method==='POST'){
        $b=wbody();$t=workspace_table();workspace_require('table',(string)$t['id'],'edit',$t['id']);
        if (in_array($b['action']??null,['archive','restore'],true)) workspace_require_table_archive($t['slug']);
        workspace_begin();try{
            if(($b['action']??'')==='create'){$num=workspace_create_record($t);}
            else {
                $num=(int)($b['row']??0);
                $r=wquery('SELECT * FROM records WHERE table_id=? AND row_num=? FOR UPDATE',[$t['id'],$num])->fetch();
                if (!$r || workspace_row_deleted('directory_deleted_record_',(int)$r['id'])) {
                    throw new ApiError('not_found','Строка не найдена.',404);
                }
                $action=$b['action']??'';
                if (!in_array($action,['archive','restore'],true)) throw new ApiError('invalid_action','Неизвестное действие.');
                if (workspace_vitrine_supports_row_selection($t['slug'])) {
                    workspace_role_matrix_require('trip.'.$action);
                    workspace_write_table_row_state($t,$r,$action,null,publish:false);
                } else {
                    $archived=$action==='archive';
                    wquery('UPDATE records SET archived=? WHERE id=?',[(int)$archived,$r['id']]);
                    workspace_audit(['tableId'=>$t['id'],'recordId'=>(int)$r['id'],'row'=>$num,'action'=>$action,
                        'category'=>'row','before'=>['archived'=>(bool)$r['archived']],'after'=>['archived'=>$archived]]);
                }
            }
            if ($b['action']==='create') workspace_publish_inserted_rows($t,[$num],workspace_current_user()['id']);
            else workspace_event('row.changed',['tableSlug'=>$t['slug'],'row'=>$num]);
            workspace_commit();json_response(['row'=>$num]);
        }catch(Throwable $e){if(workspace_db()->inTransaction())workspace_db()->rollBack();throw $e;}
    }
    throw new ApiError('not_found','Раздел API не найден.',404);
}
