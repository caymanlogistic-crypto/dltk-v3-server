<?php
declare(strict_types=1);

function vitrine_quick_catalog_role(): bool {
    static $allowed = null;
    if ($allowed !== null) return $allowed;
    return $allowed = workspace_role_matrix_can('trip.quick') &&
        (bool)array_intersect(workspace_current_role_codes(),array_column(workspace_employee_roles(),'code'));
}

function vitrine_quick_catalogs(array $table): array {
    if ($table['slug']!=='vyvoz' || !vitrine_quick_catalog_role()
        || !workspace_can('table',(string)$table['id'],'edit',$table['id'])) return [];
    $links = vitrine_catalog_links($table);
    $status = workspace_status_catalog($table);
    if ($status['id']) $links['A'] = ['id'=>$status['id'],'kind'=>'status'];
    $result = [];
    foreach ($links as $field=>$link) {
        $id = (string)$link['id'];
        if (!workspace_catalog_matrix_can_edit($link['kind'])
            || !workspace_can('field',$field,'view',$table['id']) || !workspace_can('field',$field,'edit',$table['id'])
            || !workspace_can('catalog',$id,'view',$table['id']) || !workspace_can('catalog',$id,'edit',$table['id'])) continue;
        $directory = match ($link['kind']) {'status'=>'flight-statuses','clients'=>'clients',default=>'entries'};
        $result[$field] = ['directory'=>$directory,'id'=>$link['id']];
    }
    if (workspace_can('field','B','view',$table['id']) && workspace_can('field','B','edit',$table['id'])
        && workspace_client_order_status_can_view($table) && workspace_can('system','client-order-statuses','edit',$table['id'])) {
        $result['orderStatus'] = ['directory'=>'client-order-statuses','id'=>0];
    }
    foreach (workspace_trip_field_status_directories() as $column=>$details) {
        if (workspace_trip_field_status_can($table,$column,'view') && workspace_trip_field_status_can($table,$column,'edit')) {
            $result['fieldColor'.$column]=['directory'=>$details['directory'],'id'=>0];
        }
    }
    return $result;
}

function vitrine_analytics_margin_catalog(array $catalogs): ?int {
    $item=array_column($catalogs,null,'kind')['margin-rules']??null;
    return $item && workspace_role_matrix_can('analytics.view') && workspace_catalog_matrix_can_edit('margin-rules')
        && workspace_can('catalog',(string)$item['id'],'edit') ? (int)$item['id'] : null;
}

function vitrine_quick_catalog_require(mixed $key): array {
    if ($key==='marginRules') {
        $id=vitrine_analytics_margin_catalog(vitrine_bound_catalog_menu([workspace_table('vyvoz')]));
        if ($id!==null) return ['directory'=>'entries','id'=>$id];
        throw new ApiError('forbidden','Редактирование правил минимальной маржи недоступно.',403);
    }
    $catalog = is_string($key) ? (vitrine_quick_catalogs(workspace_table())[$key]??null) : null;
    if (!$catalog) throw new ApiError('forbidden','Быстрое редактирование недоступно.',403);
    return $catalog;
}

function vitrine_quick_catalog_validate_directory(mixed $key,?string $directory): array {
    $catalog = vitrine_quick_catalog_require($key);
    if ($directory!==$catalog['directory'] || ($directory==='entries' && (string)$catalog['id']!==($_GET['id']??null))) {
        throw new ApiError('forbidden','Этот справочник не связан с ячейкой.',403);
    }
    return $catalog;
}

function vitrine_quick_catalog_reorder(): never {
    if ($_SERVER['REQUEST_METHOD']!=='POST') throw new ApiError('method','Метод не поддерживается.',405);
    $directory = vitrine_directory_requested();
    $clientAlias = $directory==='clients' && ($_GET['catalog']??null)==='entries';
    $standalone = $directory!==null && ($_GET['quickOrder']===$directory ||
        ($clientAlias && $_GET['quickOrder']==='entries'));
    $employeeOrder = $standalone && $directory==='employees';
    $quick = $standalone ? null : vitrine_quick_catalog_validate_directory($_GET['quickOrder'],$directory);
    $move = wbody();
    $source = $move['source']??null;
    $target = $move['target']??null;
    $after = $move['after']??null;
    if (!is_int($source) || !is_int($target) || $source===$target || !is_bool($after)) {
        throw new ApiError('invalid_order','Выберите две разные строки справочника.');
    }
    if (in_array($_GET['archive']??null,['1','all'],true)) {
        throw new ApiError('invalid_order','Перенос доступен для активных записей.');
    }
    if (!$standalone) unset($_GET['q']);
    workspace_begin();
    try {
        $data = workspace_directory_grid_data($directory,[]);
        $grid = $data['catalogGrid'];
        if ($standalone && !($grid['canReorder'] ?? $grid['canEdit'])) {
            throw new ApiError('forbidden','Изменение порядка строк справочника недоступно.',403);
        }
        $visible = $data['rowIds'];
        if (!in_array($source,$visible,true) || !in_array($target,$visible,true)) {
            throw new ApiError('not_found','Строка справочника больше не доступна.',404);
        }
        $next = array_values(array_filter($visible,static fn(int $row): bool=>$row!==$source));
        $position = array_search($target,$next,true)+(int)$after;
        array_splice($next,$position,0,[$source]);
        $changed = $next!==$visible;
        if ($changed) {
            if ($employeeOrder || isset($_GET['q']) || isset($_GET['client']) || isset($_GET['partyRole'])) {
                if ($employeeOrder) {
                    $all = array_column(workspace_directory_order_entries(workspace_employee_records(active:true),'employees'),'id');
                } else {
                    unset($_GET['q'],$_GET['client'],$_GET['partyRole']);
                    $all = workspace_directory_grid_data($directory,[])['rowIds'];
                }
                $scoped = array_fill_keys($visible,true);
                $index = 0;
                foreach ($all as &$row) {
                    if (isset($scoped[$row])) $row = $next[$index++];
                }
                unset($row);
                $next = $all;
            }
            $orderKey = $quick ? ($quick['id'] ?: $directory) : ($grid['orderKey'] ?? $grid['id'] ?? $directory);
            $key = workspace_directory_row_order_key($orderKey);
            wquery('INSERT INTO workspace_meta(`key`,value) VALUES(?,?) ON DUPLICATE KEY UPDATE value=VALUES(value)',
                [$key,wjson($next)]);
            $previousPosition = array_search($source,$visible,true)+1;
            if ($employeeOrder) {
                workspace_audit(['label'=>'Сотрудник','before'=>['id'=>$source,'position'=>$previousPosition],
                    'after'=>['id'=>$source,'position'=>$position+1],'row'=>$source,'action'=>'reorder','category'=>'management']);
            } elseif ($directory==='terminal-discounts') {
                workspace_audit(['label'=>'Порядок строк скидок','before'=>['discountRow'=>$source,'position'=>$previousPosition],
                    'after'=>['discountRow'=>$source,'position'=>$position+1],'action'=>'reorder','category'=>'catalog-order']);
            } else {
                $catalogOwner=workspace_international_catalog_owner((int)$orderKey);
                $nextPosition=$position+1;
                if ($catalogOwner) {
                    $nextPosition=['position'=>$nextPosition,'_historySource'=>[
                        'directory'=>$directory,'catalogId'=>(int)$orderKey,'tableId'=>$catalogOwner,
                    ]];
                }
                workspace_audit(['label'=>'Порядок строк справочника','before'=>$previousPosition,
                    'after'=>$nextPosition,'row'=>$source,'action'=>'reorder','category'=>'catalog-order',
                    'tableId'=>$catalogOwner ?: null]);
            }
            workspace_event('directory.changed',['key'=>$orderKey]);
        }
        workspace_commit();
    } catch (Throwable $error) {
        if (workspace_db()->inTransaction()) workspace_db()->rollBack();
        throw $error;
    }
    json_response(['saved'=>true,'changed'=>$changed]);
}

function vitrine_quick_catalog_options(): never {
    $key = $_GET['quickOptions'];
    $catalog = vitrine_quick_catalog_require($key);
    if (workspace_order_status_directory($catalog['directory'])!==null) {
        json_response(['orderStatuses'=>workspace_active_client_order_statuses(false,$catalog['directory'])]);
    }
    $number = filter_var($_GET['ids']??null,FILTER_VALIDATE_INT);
    if ($number===false || $number===0) throw new ApiError('invalid_rows','Выберите один рейс.');
    $data = vitrine_data([$number]);
    $row = $data['rows'][0]??null;
    if (!$row) throw new ApiError('not_found','Строка не найдена.',404);
    if ($key==='A') json_response(['statuses'=>$data['statuses']]);
    $shared = $row['sharedChoices'][$key]??null;
    $related = array_filter($row['catalogBindings'],static fn(int $id): bool=>$id===$catalog['id']);
    $unloadOptions = $key==='K' ? $data['unloadOptions'] : null;
    $unloadClientId=$key==='K' && workspace_can('field','B','view',$data['table']['id'])
        ? (int)($row['references']['B']['id']??$data['unloadClients'][vitrine_catalog_key($row['values']['B']??'')]??0) : 0;
    $unloadClients = $unloadOptions !== null && isset($data['sharedOptionCatalogs']['B'])
        ? array_filter(
            $data['unloadClients'],
            static fn(int $id,string|int $name): bool=>isset($unloadOptions['id:'.$id]) || isset($unloadOptions['name:'.$name]),
            ARRAY_FILTER_USE_BOTH
        ) : null;
    json_response([
        'choices'=>$shared===null ? ($row['choices'][$key]??[]) : ($data['sharedOptions'][$shared]??[]),
        'relatedChoices'=>array_intersect_key($data['sharedOptions'],$related),
        'dropoffOptions'=>$key==='M' ? $data['dropoffOptions'] : null,
        'unloadOptions'=>$unloadOptions,
        'unloadClientId'=>$unloadClientId,
        'containerTypeRules'=>$key==='I' ? $data['containerTypeRules'] : null,
        'unloadClients'=>$unloadClients,
    ]);
}

function vitrine_field_status_options_endpoint(): never {
    $directories=workspace_trip_field_status_directories();
    $supported=['B'=>true]+$directories;
    $columns=$_GET['statusOptions'];
    $columns=is_string($columns) ? explode(',',$columns,count($supported)+1) : [];
    if (!$columns || count($columns)>count($supported) || array_diff($columns,array_keys($supported))) {
        throw new ApiError('invalid_fields','Выберите поля со статусами.');
    }
    $table=workspace_table();
    if ($table['slug']!=='vyvoz' || vitrine_directory_requested()!==null) {
        throw new ApiError('not_found','Справочник статусов не найден.',404);
    }
    $result=[];
    foreach (array_unique($columns) as $column) {
        if ($column==='B' ? workspace_client_order_status_can_view($table) && workspace_can('field','B','view',$table['id'])
                && isset(vitrine_catalog_links($table)['B'])
            : workspace_trip_field_status_can($table,$column,'view')) {
            $directory=$column==='B' ? 'client-order-statuses' : $directories[$column]['directory'];
            $result[$column]=(object)workspace_active_client_order_statuses(false,$directory);
        }
    }
    json_response(['statusOptions'=>(object)$result]);
}
