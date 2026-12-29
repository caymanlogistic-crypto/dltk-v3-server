<?php
declare(strict_types=1);

function workspace_client_directory_card_endpoint(?callable $transport=null): never {
    $method=$_SERVER['REQUEST_METHOD'];
    if (!in_array($method,['GET','POST'],true)) throw new ApiError('method','Метод не поддерживается.',405);
    $row=filter_var($_GET['row']??0,FILTER_VALIDATE_INT,['options'=>['min_range'=>0]]);
    if ($row===false) throw new ApiError('invalid_edit','Выберите клиента.');
    header('Cache-Control: no-store');
    if ($method==='GET') {
        $catalog=workspace_client_grid_model()['catalogId'];
        json_response(workspace_client_directory_card_data($catalog,$row));
    }
    $body=wbody();
    if (($body['action']??null)==='dadata') {
        $catalog=workspace_client_grid_model()['catalogId'];
        $state=workspace_client_directory_card_data($catalog,$row);
        if (!$state['canEdit']) throw new ApiError('forbidden','Запись доступна только для просмотра.',403);
        json_response(['values'=>workspace_client_directory_dadata($body['inn']??null,$transport)]);
    }
    if (!is_int($body['revision']??null) || !is_array($body['values']??null)) {
        throw new ApiError('invalid_edit','Проверьте данные карточки.');
    }
    json_response(workspace_transaction(static function() use ($row,$body): array {
        workspace_current_role_codes(true);
        workspace_role_matrix_state(true);
        $catalog=workspace_client_grid_model()['catalogId'];
        $state=workspace_client_directory_card_data($catalog,$row,true);
        if (!$state['canEdit']) throw new ApiError('forbidden','Запись доступна только для просмотра.',403);
        if ($state['revision']!==$body['revision']) workspace_directory_conflict();

        $values=$body['values'];
        if (array_diff_key($values,$state['values']) || array_filter($values,static fn($value): bool=>!is_string($value))) {
            throw new ApiError('invalid_edit','Проверьте поля клиента.');
        }
        if (!preg_match('/\\S/u',$values['A']??$state['values']['A'])) {
            throw new ApiError('invalid_catalog_name','Заполните поле «Клиент».',400,['field'=>'A']);
        }
        if (!$row) return workspace_catalog_row_action('clients',['action'=>'add','values'=>$values]);

        $payload=['id'=>$row,'catalogId'=>$catalog,'revision'=>$state['revision'],
            'name'=>$values['A']??$state['values']['A'],'active'=>true,
            'clientRequisites'=>array_intersect_key($values,WORKSPACE_CLIENT_REQUISITE_LABELS)];
        if (array_key_exists('B',$values)) $payload['manager']=$values['B'];
        return workspace_catalog_write($payload);
    },stableAccess:true));
}

function workspace_client_directory_dadata(mixed $inn,?callable $transport=null): array {
    $inn=is_string($inn) ? trim($inn) : '';
    if (!preg_match('/^(?:[0-9]{10}|[0-9]{12})$/D',$inn)) {
        throw new ApiError('invalid_inn','ИНН должен содержать 10 или 12 цифр.',400,['field'=>'D']);
    }
    require_once __DIR__.'/WorkspaceEdoPartyCard.php';
    try {
        $key=integrations_enabled_keys('dadata')['apiKey'];
        $query=['query'=>$inn,'count'=>25]+(strlen($inn)===10 ? ['branch_type'=>'MAIN'] : []);
        $suggestions=integration_dadata_suggestions($key,'findById/party',$query,$transport);
        $choices=workspace_edo_party_dadata_options($suggestions,$inn,'',carrier:true);
    } catch (IntegrationServiceError $error) {
        throw new ApiError('client_lookup_unavailable','DaData недоступна. Повторите попытку или введите реквизиты вручную.',503);
    } catch (ApiError $error) {
        if ($error->publicCode!=='edo_lookup') throw $error;
        throw new ApiError('client_lookup_no_match','DaData не нашла однозначных реквизитов. Проверьте ИНН или введите названия вручную.',422,['field'=>'D']);
    }
    $names=$mainNames=[];
    foreach ($choices as $choice) {
        $values=$choice['values'];
        $full=$values['G']??'';
        if ($full==='' || mb_strlen($full)>160 || preg_match('/[\\x00-\\x1F\\x7F]/u',$full)) continue;
        $pair=['A'=>$values['A'],'E'=>$full];
        $key=wjson($pair);
        $names[$key]=$pair;
        if ($choice['main']) $mainNames[$key]=$pair;
    }
    $eligible=$mainNames ?: $names;
    if (count($eligible)!==1) {
        throw new ApiError('client_lookup_no_match','Не удалось однозначно определить название по ИНН. Проверьте ИНН или введите реквизиты вручную.',422,['field'=>'D']);
    }
    return reset($eligible);
}

function workspace_client_directory_card_data(int $catalog,int $row,bool $lock=false): array {
    $canEdit=workspace_catalog_matrix_can_edit('clients') && workspace_can('catalog',(string)$catalog,'edit');
    $values=array_fill_keys(['A',...array_keys(WORKSPACE_CLIENT_REQUISITE_LABELS)],'');
    if (workspace_client_card_has_manager_text()) $values['B']='';
    if (!$row) {
        if (!$canEdit) throw new ApiError('forbidden','Справочник доступен только для просмотра.',403);
        return ['canEdit'=>true,'revision'=>0,'values'=>$values];
    }
    $entry=wquery("SELECT e.name,e.active,e.revision FROM catalog_entries e
        WHERE e.catalog_id=? AND e.id=? AND NOT EXISTS (
            SELECT 1 FROM workspace_meta m WHERE m.`key`=CONCAT('catalog_deleted_client_',e.id))".
        ($lock ? ' FOR UPDATE' : ''),[$catalog,$row])->fetch();
    if (!$entry) throw new ApiError('not_found','Клиент не найден в справочнике.',404);
    $values['A']=$entry['name'];
    $requisites=workspace_client_requisites($catalog,[$row])[$row]??[];
    $values=array_replace($values,array_intersect_key($requisites,WORKSPACE_CLIENT_REQUISITE_LABELS));
    if (array_key_exists('B',$values)) $values['B']=workspace_client_manager_values($catalog,[$row])[$row]??'';
    return ['canEdit'=>$canEdit && (bool)$entry['active'],'revision'=>(int)$entry['revision'],'values'=>$values];
}
