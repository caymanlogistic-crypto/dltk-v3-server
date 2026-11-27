<?php
declare(strict_types=1);

function vitrine_quick_catalog_role(): bool {
    static $allowed = null;
    if ($allowed !== null) return $allowed;
    $codes = wquery('SELECT r.code FROM roles r JOIN user_roles ur ON ur.role_id=r.id WHERE ur.user_id=?',
        [workspace_current_user()['id']])->fetchAll(PDO::FETCH_COLUMN);
    $eligible = array_intersect($codes,['directory_senior_manager','directory_senior_logist','admin','superadmin']);
    return $allowed = $eligible && (bool)array_intersect($eligible,array_column(workspace_employee_roles(),'code'));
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
        if (!workspace_can('field',$field,'view',$table['id']) || !workspace_can('field',$field,'edit',$table['id'])
            || !workspace_can('catalog',$id,'view',$table['id']) || !workspace_can('catalog',$id,'edit',$table['id'])) continue;
        $directory = match ($link['kind']) {'status'=>'flight-statuses','clients'=>'clients',default=>'entries'};
        $result[$field] = ['directory'=>$directory,'id'=>$link['id']];
    }
    if (workspace_can('field','B','view',$table['id']) && workspace_can('field','B','edit',$table['id'])
        && workspace_client_order_status_can_view($table) && workspace_can('system','client-order-statuses','edit',$table['id'])) {
        $result['orderStatus'] = ['directory'=>'client-order-statuses','id'=>0];
    }
    return $result;
}

function vitrine_quick_catalog_require(mixed $key): array {
    $catalog = is_string($key) ? (vitrine_quick_catalogs(workspace_table())[$key]??null) : null;
    if (!$catalog) throw new ApiError('forbidden','Быстрое редактирование недоступно.',403);
    return $catalog;
}

function vitrine_quick_catalog_options(): never {
    $key = $_GET['quickOptions'];
    vitrine_quick_catalog_require($key);
    if ($key==='orderStatus') json_response(['orderStatuses'=>workspace_active_client_order_statuses()]);
    $number = filter_var($_GET['ids']??null,FILTER_VALIDATE_INT);
    if ($number===false || $number===0) throw new ApiError('invalid_rows','Выберите один рейс.');
    $data = vitrine_data([$number]);
    $row = $data['rows'][0]??null;
    if (!$row) throw new ApiError('not_found','Строка не найдена.',404);
    if ($key==='A') json_response(['statuses'=>$data['statuses']]);
    $shared = $row['sharedChoices'][$key]??null;
    json_response([
        'choices'=>$shared===null ? ($row['choices'][$key]??[]) : ($data['sharedOptions'][$shared]??[]),
        'dropoffOptions'=>$key==='M' ? $data['dropoffOptions'] : null,
    ]);
}
