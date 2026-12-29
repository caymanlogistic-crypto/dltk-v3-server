<?php
declare(strict_types=1);

function workspace_driver_directory_card_endpoint(): never {
    $method=$_SERVER['REQUEST_METHOD'];
    if (!in_array($method,['GET','POST'],true)) throw new ApiError('method','Метод не поддерживается.',405);
    $model=workspace_catalog_directory_model();
    $catalog=$model['catalogId'];
    if ($model['catalogKind']!=='fleet-drivers' || $catalog!==workspace_fleet_catalog('fleet-drivers')) {
        throw new ApiError('not_found','Справочник не найден.',404);
    }
    $row=filter_var($_GET['row']??0,FILTER_VALIDATE_INT,['options'=>['min_range'=>0]]);
    if ($row===false) throw new ApiError('invalid_edit','Выберите водителя.');
    header('Cache-Control: no-store');
    if ($method==='GET') {
        $state=workspace_driver_directory_card_data($catalog,$row);
        unset($state['profile']);
        json_response($state);
    }
    $body=wbody();
    if (!is_int($body['revision']??null) || !is_int($body['documentRevision']??null) || !is_array($body['values']??null)) {
        throw new ApiError('invalid_edit','Проверьте данные карточки.');
    }
    json_response(workspace_transaction(static function() use ($catalog,$row,$body): array {
        workspace_current_role_codes(true);
        workspace_role_matrix_state(true);
        workspace_require_catalog_directory('fleet-drivers');
        workspace_require('catalog',(string)$catalog,'view');
        $state=workspace_driver_directory_card_data($catalog,$row);
        if (!$state['canEdit']) throw new ApiError('forbidden','Запись доступна только для просмотра.',403);
        if ($body['revision']!==$state['revision'] || $body['documentRevision']!==$state['documentRevision']) {
            workspace_directory_conflict();
        }
        $values=$body['values'];
        if (array_diff_key($values,$state['values']) || array_filter($values,static fn($value): bool=>!is_string($value))) {
            throw new ApiError('invalid_driver','Проверьте поля водителя.');
        }
        $submitted=array_replace($state['values'],$values);
        foreach (WORKSPACE_DRIVER_DIRECTORY_REQUIRED_FIELDS as $column=>$label) {
            $value=trim($submitted[$column]);
            if (!preg_match('/\S/u',$value) || ($column==='G' && workspace_fleet_passport_format($value)==='')) {
                throw new ApiError('required_driver_field','Заполните поле «'.$label.'».',400,['field'=>$column]);
            }
        }
        if (!$row) return workspace_fleet_create_driver_from_trip($catalog,$values);

        $profileFields=array_fill_keys(['A','B','C','D','E'],true);
        $profile=array_intersect_key($values,$profileFields);
        if ($profile) {
            $saved=workspace_fleet_write_entry('fleet-drivers',$catalog,array_replace($state['profile'],$profile),$row,$state['revision']);
        }
        $documents=array_diff_key($values,$profileFields);
        if ($documents) {
            $previous=workspace_fleet_documents($row);
            $next=workspace_driver_directory_save_documents($row,$previous,$documents);
            if ($next['revision']!==$previous['revision']) workspace_event('directory.changed',['key'=>$catalog]);
        }
        return ['id'=>$row,'revision'=>$saved['revision']??$state['revision']];
    },stableAccess:true));
}

function workspace_driver_directory_card_data(int $catalog,int $row): array {
    $canEdit=workspace_catalog_matrix_can_edit('fleet-drivers') && workspace_can('catalog',(string)$catalog,'edit');
    $profile=array_fill_keys(['A','B','C','D','E'],'');
    $documents=array_fill_keys(array_keys(workspace_driver_directory_fields()),'');
    if (!$row) return ['canEdit'=>$canEdit,'revision'=>0,'documentRevision'=>0,'values'=>$profile+$documents];
    $entry=wquery("SELECT e.revision,e.active,p.surname,p.given_name,p.patronymic,p.phone,p.additional_phone
        FROM catalog_entries e JOIN fleet_driver_profiles p ON p.entry_id=e.id
        WHERE e.catalog_id=? AND e.id=? AND NOT EXISTS (
            SELECT 1 FROM workspace_meta m WHERE m.`key`=CONCAT('catalog_deleted_client_',e.id))",[$catalog,$row])->fetch();
    if (!$entry) throw new ApiError('not_found','Запись не найдена.',404);
    $document=workspace_driver_directory_documents([$row])[$row];
    return ['canEdit'=>$canEdit && (bool)$entry['active'],'revision'=>(int)$entry['revision'],
        'documentRevision'=>$document['revision'],
        'values'=>workspace_fleet_values('fleet-drivers',$entry)+$document['values'],
        'profile'=>workspace_fleet_values('fleet-drivers',$entry,false)];
}
