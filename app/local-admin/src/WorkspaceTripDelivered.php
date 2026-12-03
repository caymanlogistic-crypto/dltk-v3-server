<?php
declare(strict_types=1);

const WORKSPACE_TRIP_DELIVERED_FIELDS=['A'=>true,'B'=>true,'S'=>true,'X'=>true,'Y'=>true];
const WORKSPACE_TRIP_DELIVERED_ROLES=['directory_senior_manager','directory_senior_logist'];

function workspace_trip_delivered_name(string $name): bool {
    return vitrine_status_key($name)==='сдан';
}

function workspace_trip_require_delivered_status_entry(array $current,?array $next): void {
    if (!workspace_trip_delivered_name($current['name']) || empty($current['active']) ||
        ($next && !empty($next['active']) && workspace_trip_delivered_name($next['name']))) return;
    $bound=wquery("SELECT 1 FROM catalog_bindings b
        JOIN table_definitions t ON t.id=b.table_id AND t.slug='vyvoz'
        JOIN catalogs c ON c.id=b.catalog_id AND c.kind='status'
        WHERE b.catalog_id=? AND b.field_key='A' LIMIT 1",[$current['catalog_id']])->fetchColumn();
    if ($bound!==false) {
        throw new ApiError('trip_delivered_status_required','Статус «Сдан» используется для защиты завершённых рейсов. Его можно перекрасить, сохранив название и активность.',409);
    }
}

function workspace_trip_delivered_can_confirm(): bool {
    return (bool)array_intersect(workspace_current_role_codes(),WORKSPACE_TRIP_DELIVERED_ROLES);
}

function workspace_trip_delivered_request(string $operation,array $body): array {
    $token=$body['deliveredConfirmation']??null;
    unset($body['deliveredConfirmation']);
    return ['operation'=>$operation,'payload'=>hash('sha256',wjson($body)),'token'=>$token,
        'id'=>$operation==='undo' ? ($body['action']??null) : ($body['requestId']??null)];
}

function workspace_trip_delivered_status(array $record,array $version): string {
    if (isset($version['status_name'])) return $version['status_name'];
    if (!empty($version['active'])) return workspace_string($version['value']);
    $metadata=blob_json($record['metadata_zlib']??null);
    $imported=display_cell($metadata[1]??[]);
    if ($imported!==null) return $imported;
    $stored=json_decode($version ? $record['baseline_json'] : $record['values_json'],true,512,JSON_THROW_ON_ERROR);
    return workspace_string($stored['A']??'');
}

/** Call under the workspace writer transaction, including when a caller already locked the records. */
function workspace_trip_require_delivered_confirmation(array $table,array $targets,?array $request,
    bool $byId=false,?array $records=null,bool $fieldRights=true): void {
    if ($table['slug']!=='vyvoz' || !$targets) return;
    $key=$byId ? 'id' : 'row_num';
    if ($records===null) {
        $slots=implode(',',array_fill(0,count($targets),'?'));
        $records=wquery("SELECT id,row_num,values_json,baseline_json,metadata_zlib FROM records
            WHERE table_id=? AND archived=FALSE AND $key IN ($slots) ORDER BY id FOR UPDATE",
            [$table['id'],...array_keys($targets)])->fetchAll();
    }
    if (!$records) return;
    $ids=array_column($records,'id');
    $slots=implode(',',array_fill(0,count($ids),'?'));
    $versions=array_column(wquery("SELECT v.record_id,v.value,v.active,v.status_id,v.revision,e.name AS status_name,
        e.revision AS status_revision FROM cell_versions v
        LEFT JOIN catalog_entries e ON e.id=v.status_id AND e.active=TRUE AND e.catalog_id=(
            SELECT c.id FROM catalogs c JOIN catalog_bindings b ON b.catalog_id=c.id
            WHERE b.table_id=? AND b.field_key='A' AND c.kind='status' LIMIT 1)
        WHERE v.field_key='A' AND v.record_id IN ($slots) FOR UPDATE",[$table['id'],...$ids])->fetchAll(),null,'record_id');
    $protected=[];
    foreach ($records as $record) {
        $version=$versions[$record['id']]??[];
        $name=workspace_trip_delivered_status($record,$version);
        if (!workspace_trip_delivered_name($name)) continue;
        $columns=array_keys(array_intersect_key($targets[$record[$key]]??[],WORKSPACE_TRIP_DELIVERED_FIELDS));
        if (!$columns) continue;
        sort($columns,SORT_STRING);
        $protected[(int)$record['row_num']]=[(int)$record['id'],$version['revision']??0,
            $version['status_id']??null,$version['status_revision']??null,$name,$columns];
    }
    if (!$protected) return;
    $userId=workspace_current_user()['id'];
    $actor=workspace_user($userId);
    if (!$actor || !$actor['active'] || $actor['access_paused'] || (int)$actor['auth_version']!==(int)($_SESSION['auth_version']??0)) {
        throw new ApiError('unauthenticated','Войдите в систему.',401);
    }
    workspace_require('table',(string)$table['id'],'view',$table['id']);
    workspace_require('table',(string)$table['id'],'edit',$table['id']);
    if ($fieldRights) foreach ($protected as $scope) foreach ($scope[5] as $column) {
        workspace_require('field',$column,'view',$table['id']);
        workspace_require('field',$column,'edit',$table['id']);
    }
    $roles=wquery('SELECT r.code FROM roles r JOIN user_roles ur ON ur.role_id=r.id WHERE ur.user_id=?',[$userId])->fetchAll(PDO::FETCH_COLUMN);
    if (!array_intersect($roles,WORKSPACE_TRIP_DELIVERED_ROLES) || $request===null) {
        if (!workspace_can('field','A','view',$table['id'])) {
            throw new ApiError('forbidden','Для этого действия нет доступа.',403);
        }
        throw new ApiError('trip_delivered_locked','Поле защищено. Обратитесь к старшему менеджеру или старшему логисту.',403);
    }
    if (!is_string($request['id'])) {
        throw new ApiError('invalid_request','Укажите идентификатор сохранения.',422);
    }
    ksort($protected,SORT_NUMERIC);
    $secret=vitrine_tab_lock_secret();
    if ($secret==='') throw new ApiError('trip_delivered_unavailable','Подтверждение изменения временно недоступно.',503);
    $claim=['dltk-trip-delivered-v1',$userId,csrf_token(),(int)$table['id'],$request['operation'],$request['payload'],$protected];
    $signature=static fn(int $expires): string=>hash_hmac('sha256',wjson([...$claim,$expires]),$secret);
    $now=time();
    $token=$request['token'];
    if (is_string($token) && preg_match('/^([1-9][0-9]{0,10})\.([a-f0-9]{64})$/D',$token,$parts)) {
        $expires=(int)$parts[1];
        if ($expires>=$now && $expires<=$now+300 && hash_equals($signature($expires),$parts[2])) return;
    }
    $expires=$now+300;
    throw new ApiError('trip_delivered_confirmation','Подтвердите изменение защищённых полей.',409,
        ['token'=>$expires.'.'.$signature($expires),'rows'=>array_keys($protected)]);
}
