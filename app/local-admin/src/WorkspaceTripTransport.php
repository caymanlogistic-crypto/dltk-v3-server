<?php
declare(strict_types=1);

function workspace_trip_client_vehicle(?string $carrier,array $values): bool {
    return vitrine_catalog_key($carrier??workspace_string($values['S']??''))==='авто клиента';
}

const WORKSPACE_TRIP_TRANSPORT_EXPENSE_REQUIRED = 'Чтобы указать водителя, тягач или прицеп, сначала сохраните сумму в столбце «Расход» по текущему перевозчику.';

function workspace_trip_transport_expense_saved(array $values): bool {
    return trim(workspace_string($values['S']??''))!=='' && workspace_trip_amount_minor($values['Y']??null)>0;
}

function workspace_trip_transport_saved_values(array $table,int $number,bool $lock=false): array {
    if ($number<0) return [];
    $values=wquery('SELECT values_json FROM records WHERE table_id=? AND row_num=? AND archived=FALSE'.
        ($lock ? ' FOR UPDATE' : ''),[$table['id'],$number])->fetchColumn();
    if ($values===false) throw new ApiError('not_found','Рейс не найден.',404);
    return json_decode($values,true,512,JSON_THROW_ON_ERROR);
}

function workspace_trip_transport_require_expense(array $values,bool $sameCarrier=true): void {
    if (!$sameCarrier || !workspace_trip_transport_expense_saved($values)) {
        throw new ApiError('trip_transport_expense_required',WORKSPACE_TRIP_TRANSPORT_EXPENSE_REQUIRED,409);
    }
}

function workspace_trip_transport_saved_carrier(array $link,int $recordId,array $names,string $value): int {
    $reference=wquery("SELECT e.id,e.catalog_id AS catalogId FROM record_references rr JOIN catalog_entries e ON e.id=rr.entry_id
        WHERE rr.record_id=? AND rr.field_key='S'",[$recordId])->fetch() ?: null;
    return vitrine_trip_people_source_id($link,$reference,$names,$value);
}

function workspace_trip_transport_confirm_carrier(array $table,array $effects,array $body): void {
    if (!$effects) return;
    ksort($effects,SORT_NUMERIC);
    $token=$body['carrierExpenseConfirmation']??null;
    unset($body['carrierExpenseConfirmation'],$body['deliveredConfirmation']);
    $claim=['dltk-trip-carrier-expense-v1',workspace_current_user()['id'],csrf_token(),(int)$table['id'],
        hash('sha256',wjson($body)),$effects];
    $challenge=workspace_trip_confirmation_token($claim,$token);
    if ($challenge===null) return;
    throw new ApiError('trip_carrier_expense_confirmation','Подтвердите смену перевозчика.',409,[
        'token'=>$challenge,'count'=>count($effects),'expense'=>in_array(true,array_column($effects,'expense'),true),
        'transport'=>in_array(true,array_column($effects,'transport'),true),
        'allTransport'=>in_array(true,array_column($effects,'allTransport'),true),
        'driver'=>in_array(true,array_column($effects,'driver'),true),
        'removeCarrier'=>count($effects)===1 && (reset($effects)['nextCarrier']===''),
    ]);
}

function workspace_trip_transport_carrier_effect(array $row,array $saved,array $values,bool $clearAssignment): ?array {
    $expense=workspace_string($row['values']['Y']??$saved['Y']??'');
    $vehicle=workspace_string($row['values']['O']??$saved['O']??'');
    $nextVehicle=$clearAssignment ? '' : ($values['O']??$vehicle);
    $clearsExpense=trim($expense)!=='';
    $changesTransport=$vehicle!=='' && workspace_fleet_plate_key($vehicle)!==workspace_fleet_plate_key($nextVehicle);
    $driver=false;
    if ($clearAssignment) {
        $id=$row['recordId'];
        $documents=workspace_fleet_trip_documents_values([$id])[$id]??($saved['R']??'');
        $driver=($row['values']['P']??$saved['P']??'')!=='' || ($row['values']['Q']??$saved['Q']??'')!=='' || $documents!=='' ||
            (bool)wquery("SELECT EXISTS(SELECT 1 FROM record_references WHERE record_id=? AND field_key='P')
                OR EXISTS(SELECT 1 FROM fleet_trip_origins WHERE record_id=? AND field_key='P')",[$id,$id])->fetchColumn();
    }
    if (!$clearsExpense && !$changesTransport && !$driver) return null;
    $revisions=wquery("SELECT field_key,revision FROM cell_versions WHERE record_id=? AND field_key IN ('O','P','Q','S','Y')
        ORDER BY field_key",[$row['recordId']])->fetchAll();
    return ['record'=>(int)$row['recordId'],'carrier'=>$saved['S']??'','nextCarrier'=>$values['S'],
        'amount'=>$expense,'vehicle'=>$vehicle,'nextVehicle'=>$nextVehicle,'revisions'=>$revisions,
        'expense'=>$clearsExpense,'transport'=>$changesTransport,'allTransport'=>$clearAssignment && $changesTransport,'driver'=>$driver];
}

function workspace_trip_transport_clear_assignment(array $table,array $record,array &$values,?array $driverLink,
    array $user,string $request,string $operation): array {
    unset($values['tripVehicleBrands']);
    $id=(int)$record['id'];
    $removed=wquery("DELETE FROM record_references WHERE record_id=? AND field_key IN ('O','P')",[$id])->rowCount();
    $removed+=wquery("DELETE FROM fleet_trip_origins WHERE record_id=? AND field_key='P'",[$id])->rowCount();
    $color=workspace_trip_field_color_change($table,'P',$values,null,true);
    workspace_trip_field_color_audit($color,$table,$record,'P','clear',$request,$operation);
    $patches=[];
    foreach (['O','P',$driverLink['phoneTarget']??'Q'] as $column) {
        $patch=vitrine_update_catalog_value($table,$record,$values,$column,'',workspace_string($values[$column]??''),
            $user,'clear',$request,$operation,false,publish:false,forceRevision:$column==='P' && ($removed || $color['changed']));
        if (!$patch) continue;
        if ($column==='P') $patch+=['referenceId'=>0,'catalogId'=>$driverLink['id']??0]+$color['result'];
        workspace_event('cell.changed',$patch);
        if (workspace_can('field',$column,'view',$table['id'])) $patches[]=$patch;
    }
    return ['patches'=>$patches,
        'documentsChanged'=>$driverLink!==null && workspace_fleet_trip_documents_save($table,$record,0,false,'clear',$request,$operation)];
}

function workspace_trip_transport_has_assignment(int $record,array $values,array $driverLink): bool {
    foreach (['O','P',$driverLink['phoneTarget']??'Q'] as $field) {
        if (trim(workspace_string($values[$field]??''))!=='') return true;
    }
    if (!empty($values['tripVehicleBrands']) || !empty($values['fieldColorStatuses']['P'])) return true;
    $documents=workspace_fleet_trip_documents_values([$record])[$record]??($values['R']??'');
    return $documents!=='' || (bool)wquery("SELECT EXISTS(SELECT 1 FROM record_references WHERE record_id=? AND field_key IN ('O','P'))
        OR EXISTS(SELECT 1 FROM fleet_trip_origins WHERE record_id=? AND field_key='P')",[$record,$record])->fetchColumn();
}

function workspace_trip_transport_cancelled(array $table,array $record,array $values,bool $lockStatus=false): bool {
    if (($values['tripManualGrey']??null)===true) return true;
    if (!workspace_can('field','A','view',$table['id'])) return false;
    $status=wquery("SELECT e.name,e.catalog_id FROM cell_versions v
        JOIN catalog_entries e ON e.id=v.status_id AND e.active=TRUE
        JOIN catalog_bindings b ON b.catalog_id=e.catalog_id AND b.table_id=? AND b.field_key='A'
        JOIN catalogs c ON c.id=b.catalog_id AND c.kind='status'
        WHERE v.record_id=? AND v.field_key='A' AND v.active=TRUE".($lockStatus ? ' FOR UPDATE' : ''),
        [$table['id'],$record['id']])->fetch();
    return $status && workspace_can('catalog',(string)$status['catalog_id'],'view',$table['id'])
        && workspace_trip_cancelled_name($status['name']);
}

function workspace_trip_transport_can_edit(array $table,array $links): bool {
    if (!isset($links['S']) || !workspace_can('table',(string)$table['id'],'edit',$table['id'])) return false;
    foreach (['O','S'] as $field) {
        if (!workspace_can('field',$field,'view',$table['id']) || !workspace_can('field',$field,'edit',$table['id'])) return false;
    }
    return workspace_can('catalog',(string)$links['S']['id'],'view',$table['id']);
}

function workspace_trip_transport_links(array $table): array {
    $links=vitrine_catalog_links($table);
    if (!workspace_trip_transport_can_edit($table,$links)) {
        throw new ApiError('forbidden','Нет доступа к редактированию транспорта рейса.',403);
    }
    return $links;
}

function workspace_trip_transport_can_choose_driver(array $table,array $links): bool {
    return isset($links['P']) && workspace_can('field','P','view',$table['id'])
        && workspace_can('field','P','edit',$table['id'])
        && workspace_can('catalog',(string)$links['P']['id'],'view',$table['id']);
}

function workspace_trip_transport_can_reset_expense(array $table): bool {
    return workspace_can('field','Y','view',$table['id']) && workspace_can('field','Y','edit',$table['id']);
}

function workspace_trip_transport_has_assignment_or_expense(array $record,array $values,array $driverLink): bool {
    $id=(int)$record['id'];
    return trim(workspace_string($values['S']??''))!=='' || trim(workspace_string($values['Y']??''))!=='' ||
        isset($values['fieldColorStatuses']['S']) || isset($values['fieldColorStatuses']['Y']) ||
        isset($values['tripFormulas']['Y']) || isset($values['tripExpenseVatRate']) || isset($values['tripExpenseMarginOverride']) ||
        workspace_trip_transport_has_assignment($id,$values,$driverLink) ||
        (bool)wquery("SELECT 1 FROM record_references WHERE record_id=? AND field_key='S'",[$id])->fetchColumn();
}

function workspace_trip_transport_row(int $number): array {
    $row=vitrine_data([$number])['rows'][0]??null;
    if (!$row || $row['rowIndex']!==$number) throw new ApiError('not_found','Рейс не найден.',404);
    return $row;
}

function workspace_trip_transport_carriers(int $catalog,?int $carrier=null): array {
    $where=$carrier===null ? '' : ' AND e.id=?';
    return wquery("SELECT e.id,e.name,m.value FROM catalog_entries e
        LEFT JOIN workspace_meta m ON m.`key`=CONCAT('carrier_fleet_',e.id)
        WHERE e.catalog_id=? AND e.active=TRUE AND NOT EXISTS (
            SELECT 1 FROM workspace_meta d WHERE d.`key`=CONCAT('catalog_deleted_client_',e.id))
        $where ORDER BY e.name,e.id",$carrier===null ? [$catalog] : [$catalog,$carrier])->fetchAll();
}

function workspace_trip_transport_options(?string $metadata): array {
    $state=json_decode($metadata??'',true)??[];
    $lists=['tractors'=>[],'trailers'=>[]];
    foreach ($lists as $kind=>&$options) {
        foreach ($state[$kind]??[] as $row) {
            $plate=workspace_fleet_plate_format($row['plate'],$kind==='trailers')??$row['plate'];
            $key=workspace_fleet_plate_key($plate);
            if ($key==='') continue;
            $brand=mb_strtoupper($row['brand']);
            $options[$key]=['value'=>$key,'plate'=>$plate,'brand'=>$brand,'label'=>$brand==='' ? $plate : "$plate · $brand",'search'=>$key];
        }
    }
    unset($options);
    return $lists;
}

function workspace_trip_transport_brands(array $table,array $row,?int $selectedCarrier): array {
    $vehicle=$row['values']['O']??'';
    $link=vitrine_catalog_links($table)['S']??null;
    if ($vehicle==='' || !$link || !workspace_can('catalog',(string)$link['id'],'view',$table['id'])) return [];
    if ($selectedCarrier===null && ($saved=workspace_trip_transport_saved_brands($row))) return $saved;
    $carrierId=$selectedCarrier??vitrine_trip_people_source_id($link,$row['references']['S']??null,
        vitrine_trip_people_catalog_names($link['id']),$row['values']['S']??'');
    if (!$carrierId) return [];
    $metadata=workspace_client_catalog_metadata('carrier_fleet_'.$carrierId);
    $fleet=workspace_trip_transport_options(wjson($metadata));
    [$tractor,$trailer]=array_pad(preg_split('~\s*/\s*~u',$vehicle,2),2,'');
    return array_filter([
        'Марка тягача'=>$fleet['tractors'][workspace_fleet_plate_key($tractor)]['brand']??'',
        'Марка полуприцепа'=>$fleet['trailers'][workspace_fleet_plate_key($trailer)]['brand']??'',
    ],'strlen');
}

function workspace_trip_transport_saved_brands(array $row): array {
    $snapshot=$row['tripVehicleBrands']??null;
    return ($snapshot['vehicle']??null)===($row['values']['O']??'') ? $snapshot['brands'] : [];
}

function workspace_trip_transport_store_brands(array $table,int $row,string $vehicle,array $brands): void {
    if ($vehicle!=='' && $brands) {
        $change=wquery("UPDATE records SET values_json=JSON_SET(values_json,'$.tripVehicleBrands',CAST(? AS JSON))
            WHERE table_id=? AND row_num=? AND archived=0",
            [wjson(['vehicle'=>$vehicle,'brands'=>$brands]),$table['id'],$row]);
    } else {
        $change=wquery("UPDATE records SET values_json=JSON_REMOVE(values_json,'$.tripVehicleBrands')
            WHERE table_id=? AND row_num=? AND archived=0 AND JSON_CONTAINS_PATH(values_json,'one','$.tripVehicleBrands')",
            [$table['id'],$row]);
    }
    if ($change->rowCount()) workspace_event('fleet.trip_vehicle_brands.changed',['tableSlug'=>$table['slug'],'row'=>$row]);
}

function workspace_trip_transport_read(int $number): array {
    $table=workspace_table();
    $links=workspace_trip_transport_links($table);
    $row=workspace_trip_transport_row($number);
    $record=$number<0 ? null : wquery('SELECT * FROM records WHERE table_id=? AND row_num=? AND archived=FALSE',
        [$table['id'],$number])->fetch();
    if ($record===false) throw new ApiError('not_found','Рейс не найден.',404);
    $saved=$record ? json_decode($record['values_json'],true,512,JSON_THROW_ON_ERROR) : [];
    $carrierLabel=$row['values']['S']??'';
    $carrierId=vitrine_trip_people_source_id($links['S'],$row['references']['S']??null,
        vitrine_trip_people_catalog_names($links['S']['id']),$carrierLabel);
    $vehicle=$row['values']['O']??'';
    [$tractor,$trailer]=array_pad(preg_split('~\s*/\s*~u',$vehicle,2),2,'');
    $carriers=[];
    $fleets=[];
    foreach (workspace_trip_transport_carriers($links['S']['id']) as $carrier) {
        $id=(int)$carrier['id'];
        $carriers[]=['value'=>(string)$id,'label'=>$carrier['name']];
        $fleet=workspace_trip_transport_options($carrier['value']);
        $fleets[$id]=array_map('array_values',$fleet);
    }
    $driver=[];
    if (workspace_trip_transport_can_choose_driver($table,$links)) {
        $catalog=$links['P']['id'];
        $driverLabel=$row['values']['P']??'';
        $options=vitrine_trip_driver_options($catalog);
        $reference=$row['references']['P']??null;
        $selected=($reference['catalogId']??null)===$catalog ? ($options[$reference['id']]??null)
            : vitrine_find_trip_driver($catalog,$driverLabel);
        $driver=['drivers'=>array_values(array_map(static fn(array $option): array=>[
            'value'=>(string)$option['id'],'label'=>$option['label'],
        ],$options)), 'driverId'=>(string)($selected['id']??''),'driverLabel'=>$driverLabel,
            'driverRevision'=>(int)($row['edits']['P']['revision']??0)];
        $activeTrip=$record && $table['slug']==='vyvoz' && !in_array($_GET['archive']??null,['1','all'],true);
        if ($activeTrip && workspace_trip_transport_cancelled($table,$record,$saved) &&
            workspace_trip_transport_has_assignment((int)$record['id'],$saved,$links['P'])) {
            $driver['clearAssignmentToken']=workspace_table_row_token($record);
        }
        if ($activeTrip &&
            workspace_trip_transport_can_reset_expense($table) &&
            workspace_trip_transport_has_assignment_or_expense($record,$saved,$links['P'])) {
            $driver['clearAssignmentExpenseToken']=workspace_table_row_token($record);
        }
    }
    return ['carriers'=>$carriers,'fleets'=>(object)$fleets,'carrierId'=>isset($fleets[$carrierId]) ? (string)$carrierId : '',
        'carrierLabel'=>$carrierLabel,'tractor'=>workspace_fleet_plate_key($tractor),'trailer'=>workspace_fleet_plate_key($trailer),
        'expenseSaved'=>workspace_trip_transport_expense_saved($saved),
        'vehicle'=>$vehicle,'baseHash'=>$row['baseHash'],
        'fieldStatuses'=>(object)array_intersect_key($row['fieldColorStatuses']??[],['P'=>true,'S'=>true]),
        'vehicleRevision'=>(int)($row['edits']['O']['revision']??0),'carrierRevision'=>(int)($row['edits']['S']['revision']??0)]+$driver;
}

function workspace_trip_transport_add_option(array $body): array {
    $number=$body['row']??null;
    $kind=$body['kind']??null;
    if (!is_int($number) || !in_array($kind,['tractor','trailer','driver'],true)) {
        throw new ApiError('invalid_edit','Выберите рейс и тип записи.');
    }
    $table=workspace_table();
    $links=workspace_trip_transport_links($table);
    $row=workspace_trip_transport_row($number);
    if ($kind==='driver') {
        if (!workspace_trip_transport_can_choose_driver($table,$links)) {
            throw new ApiError('forbidden','Нет доступа к выбору водителя рейса.',403);
        }
        $catalogId=$links['P']['id'];
        $details=$body['driver']??null;
        if (!is_array($details)) throw new ApiError('invalid_edit','Проверьте данные водителя.');
        return workspace_transaction(static function() use ($table,$number,$catalogId,$details): array {
            workspace_trip_transport_require_expense(workspace_trip_transport_saved_values($table,$number,true));
            $saved=workspace_fleet_create_driver_from_trip($catalogId,$details);
            $name=implode(' ',array_filter(array_intersect_key($saved['values'],['A'=>true,'B'=>true,'C'=>true]),'strlen'));
            return ['option'=>['value'=>(string)$saved['id'],'label'=>$name]];
        });
    }

    $carrierId=$body['carrierId']??null;
    $vehicle=$body['vehicle']??null;
    if (!is_int($carrierId) || !is_array($vehicle)) throw new ApiError('invalid_edit','Выберите перевозчика и укажите госномер.');
    $catalogId=$links['S']['id'];
    $type=$kind==='trailer' ? 'trailers' : 'tractors';
    return workspace_transaction(static function() use ($table,$number,$carrierId,$catalogId,$vehicle,$type,$links,$row): array {
        $values=workspace_trip_transport_saved_values($table,$number,true);
        workspace_trip_transport_require_expense($values);
        $carriers=vitrine_trip_people_catalog_names($catalogId);
        $savedCarrier=workspace_trip_transport_saved_carrier($links['S'],$row['recordId'],$carriers,workspace_string($values['S']));
        workspace_trip_transport_require_expense($values,$carrierId===$savedCarrier);
        $entry=workspace_carrier_fleet_entry($catalogId,$carrierId,true);
        if (!$entry['active']) throw new ApiError('forbidden','Перевозчик доступен только для просмотра.',403);
        $state=workspace_client_catalog_metadata('carrier_fleet_'.$carrierId,true);
        $previous=workspace_carrier_fleet_lists($state);
        $lists=$previous;
        $lists[$type]=workspace_carrier_fleet_validate([...$previous[$type],$vehicle],$previous[$type],$type==='trailers');
        workspace_carrier_fleet_store($carrierId,$state,$previous,$lists);
        $fleet=workspace_trip_transport_options(wjson($lists));
        return ['fleet'=>array_map('array_values',$fleet),'option'=>end($fleet[$type])];
    });
}

function workspace_trip_transport_preview(array $body): array {
    $table=workspace_table();
    $links=workspace_trip_transport_links($table);
    $number=$body['row']??null;
    $transport=$body['transport']??null;
    $driverId=$body['driverId']??null;
    if (!is_int($number) || ($transport!==null && !is_array($transport))
        || ($driverId!==null && (!is_int($driverId) || $driverId<0))) {
        throw new ApiError('invalid_edit','Проверьте данные транспорта и водителя рейса.');
    }
    $row=workspace_trip_transport_row($number);
    if ($transport!==null) {
        $row['values']=workspace_trip_transport_selection($transport,$links['S']['id'])+$row['values'];
    }
    if (!workspace_trip_transport_can_choose_driver($table,$links)) {
        if ($driverId!==null) throw new ApiError('forbidden','Нет доступа к выбору водителя рейса.',403);
        $driverId=0;
    }
    if ($driverId!==null) {
        $driver=workspace_trip_transport_driver($driverId,$links['P']['id']??0);
        $row['values']['P']=$driver['value']??'';
        $row['values']['Q']=workspace_can('field','Q','view',$table['id']) ? workspace_fleet_driver_phones($driverId) : '';
    }
    return ['sections'=>vitrine_trip_driver_sections($table,$row,$driverId,$transport['carrierId']??null)];
}

function workspace_trip_transport_driver(mixed $id,int $catalog): ?array {
    if ($id===0) return null;
    $driver=is_int($id) && $id>0 ? (vitrine_trip_driver_options($catalog)[$id]??null) : null;
    if (!$driver) throw new ApiError('invalid_reference','Выберите водителя из справочника.');
    return $driver;
}

function workspace_trip_transport_clear(array $body,bool $withExpense=false): array {
    $number=$body['row']??null;
    $request=$body['requestId']??null;
    $rowToken=$body['rowToken']??null;
    if (!is_int($number) || $number<2 ||
        !is_string($request) || !preg_match('/^[a-zA-Z0-9_.:-]{8,90}$/D',$request) ||
        !is_string($rowToken) || !preg_match('/^[a-f0-9]{64}$/D',$rowToken)) {
        throw new ApiError('invalid_edit','Обновите данные рейса.',400);
    }

    return workspace_transaction(static function() use ($body,$number,$request,$rowToken,$withExpense): array {
        $table=workspace_table();
        if ($table['slug']!=='vyvoz' || in_array($_GET['archive']??null,['1','all'],true)) {
            throw new ApiError('forbidden','Снятие транспорта доступно в активной таблице «Автовывоз».',403);
        }
        $links=workspace_trip_transport_links($table);
        if (!workspace_trip_transport_can_choose_driver($table,$links)) {
            throw new ApiError('forbidden','Нет доступа к редактированию водителя рейса.',403);
        }
        if ($withExpense && !workspace_trip_transport_can_reset_expense($table)) {
            throw new ApiError('forbidden','Нет доступа к редактированию расхода рейса.',403);
        }
        $user=workspace_current_user();
        $cached=wquery('SELECT result FROM request_deduplication WHERE user_id=? AND request_id=?',[$user['id'],$request])->fetchColumn();
        if ($cached!==false) return json_decode($cached,true,512,JSON_THROW_ON_ERROR);

        $record=wquery('SELECT * FROM records WHERE table_id=? AND row_num=? AND archived=FALSE FOR UPDATE',
            [$table['id'],$number])->fetch();
        if (!$record) throw new ApiError('not_found','Рейс не найден.',404);
        $values=json_decode($record['values_json'],true,512,JSON_THROW_ON_ERROR);
        if (!$withExpense && !workspace_trip_transport_cancelled($table,$record,$values,true)) {
            throw new ApiError('trip_not_cancelled','Снять машину и водителя этим способом можно только с отменённого рейса.',409);
        }
        if (!hash_equals(workspace_table_row_token($record),$rowToken)) {
            throw new ApiError('revision_conflict','Данные рейса изменились. Закройте окно и откройте его снова.',409);
        }
        $hasAssignment=$withExpense ? workspace_trip_transport_has_assignment_or_expense($record,$values,$links['P']) :
            workspace_trip_transport_has_assignment((int)$record['id'],$values,$links['P']);
        if (!$hasAssignment) {
            $message=$withExpense ? 'Перевозчик, машина, водитель и расход уже сняты.' : 'На рейсе уже нет машины и водителя.';
            throw new ApiError('trip_transport_no_assignment',$message,409);
        }
        $deliveryBody=$body;
        unset($deliveryBody['transportClearConfirmation']);
        $action=$withExpense ? 'clearTripTransportAndExpense' : 'clearCancelledTripTransport';
        $protectedFields=$withExpense ? ['S'=>true,'Y'=>true] : ['S'=>true];
        workspace_trip_require_delivered_confirmation($table,[$number=>$protectedFields],
            workspace_trip_delivered_request($action,$deliveryBody),records:[$record]);

        $operationType=$withExpense ? 'dltk-trip-clear-transport-and-expense-v1' : 'dltk-trip-clear-cancelled-transport-v1';
        $claim=[$operationType,$user['id'],csrf_token(),$table['id'],$number,$rowToken,$request];
        $challenge=workspace_trip_confirmation_token($claim,$body['transportClearConfirmation']??null);
        if ($challenge!==null) {
            $message=$withExpense ? 'Подтвердите снятие перевозчика и очистку расхода.' : 'Подтвердите снятие машины и водителя.';
            throw new ApiError('trip_transport_clear_confirmation',$message,409,['token'=>$challenge,'withExpense'=>$withExpense]);
        }

        if ($withExpense) {
            $original=vitrine_catalog_original_value($record,'S');
            $revision=(int)wquery("SELECT revision FROM cell_versions WHERE record_id=? AND field_key='S'",[$record['id']])->fetchColumn();
            $saved=vitrine_store([
                'action'=>'save','row'=>$number,'column'=>'S','value'=>'','reset'=>false,'original'=>$original,
                'currentValue'=>workspace_string($values['S']??''),'revision'=>$revision,'editAction'=>'clear','requestId'=>$request.'.s',
            ],fromTripTransport:true,table:$table,rangeDeliveryChecked:true,clearCarrierAssignment:true,resetTripAssignment:true);
            $result=['patches'=>[
                array_diff_key($saved,['dependentCell'=>true,'dependentCells'=>true,'fleetDocumentsChanged'=>true])+
                    ['column'=>'S','row'=>$number,'tableSlug'=>$table['slug'],'original'=>$original,
                        'baseHash'=>hash('sha256',$record['baseline_json'])],
                ...array_filter([$saved['dependentCell']??null]),...($saved['dependentCells']??[]),
            ]];
            if (!empty($saved['fleetDocumentsChanged']) && workspace_fleet_trip_documents_can_view($table['id'])) {
                $result['fleetDocumentValue']='';
            }
            wquery('INSERT INTO request_deduplication VALUES(?,?,?)',[$user['id'],$request,wjson($result)]);
            return $result;
        }

        $before=$values;
        $operation=bin2hex(random_bytes(12));
        $assignment=workspace_trip_transport_clear_assignment($table,$record,$values,$links['P'],$user,$request,$operation);
        if ($values!==$before || $assignment['patches'] || $assignment['documentsChanged']) {
            wquery('UPDATE records SET values_json=?,updated_at=UTC_TIMESTAMP(6) WHERE id=?',[wjson($values),$record['id']]);
            workspace_event('row.changed',['tableSlug'=>$table['slug'],'action'=>$action,
                'row'=>$number,'actorId'=>$user['id'],'requestId'=>$request]);
        }
        $result=['patches'=>$assignment['patches']];
        if ($assignment['documentsChanged'] && workspace_fleet_trip_documents_can_view($table['id'])) {
            $result['fleetDocumentValue']='';
        }
        wquery('INSERT INTO request_deduplication VALUES(?,?,?)',[$user['id'],$request,wjson($result)]);
        return $result;
    },true);
}

function workspace_trip_transport_save(array $body): array {
    $table=workspace_table();
    $links=workspace_trip_transport_links($table);
    $number=$body['row']??null;
    $transportChanged=$body['transportChanged']??true;
    $driverChanged=array_key_exists('driverId',$body);
    $fieldStatuses=$body['fieldStatuses']??[];
    $request=$body['requestId']??null;
    $base=$body['baseHash']??null;
    $draftAnchor=$body['draftAnchor']??null;
    if (!is_array($fieldStatuses) || array_diff_key($fieldStatuses,['P'=>true,'S'=>true]) ||
        array_filter($fieldStatuses,static fn($code): bool=>!is_string($code))) {
        throw new ApiError('invalid_order_status','Проверьте статусы водителя и перевозчика.');
    }
    if (!is_int($number) || !is_bool($transportChanged) || (!$transportChanged && !$driverChanged && !$fieldStatuses)
        || !is_string($base) || !is_string($request) || !preg_match('/^[a-zA-Z0-9_.:-]{8,90}$/D',$request)
        || ($draftAnchor!==null && !is_int($draftAnchor))) {
        throw new ApiError('invalid_edit','Проверьте данные транспорта и водителя рейса.');
    }
    if (($driverChanged || isset($fieldStatuses['P'])) && !workspace_trip_transport_can_choose_driver($table,$links)) {
        throw new ApiError('forbidden','Нет доступа к выбору водителя рейса.',403);
    }
    $revisions=$transportChanged ? ['O'=>$body['vehicleRevision']??null,'S'=>$body['carrierRevision']??null] : [];
    if ($driverChanged || isset($fieldStatuses['P'])) $revisions['P']=$body['driverRevision']??null;
    if (isset($fieldStatuses['S'])) $revisions['S']=$body['carrierRevision']??null;
    foreach ($revisions as $revision) {
        if (!is_int($revision) || $revision<0) throw new ApiError('invalid_edit','Обновите данные рейса.');
    }
    $user=workspace_current_user()['id'];
    $deliveryRequest=workspace_trip_delivered_request('transport',$body);
    $result=workspace_transaction(static function() use ($body,$table,$links,$number,$request,$base,$user,$revisions,$transportChanged,$driverChanged,$deliveryRequest,$fieldStatuses) {
        $cached=wquery('SELECT result FROM request_deduplication WHERE user_id=? AND request_id=?',[$user,$request])->fetchColumn();
        if ($cached!==false) return json_decode($cached,true);
        $row=workspace_trip_transport_row($number);
        $conflict=!hash_equals($row['baseHash'],$base);
        foreach ($revisions as $field=>$revision) {
            $conflict=$conflict || (int)($row['edits'][$field]['revision']??0)!==$revision;
        }
        if ($conflict) {
            throw new ApiError('revision_conflict','Данные рейса изменились. Откройте актуальные значения перед повторным сохранением.',409);
        }
        $values=$transportChanged ? workspace_trip_transport_selection($body,$links['S']['id']) : [];
        if ($driverChanged) {
            $driver=workspace_trip_transport_driver($body['driverId'],$links['P']['id']);
            $values['P']=$driver['value']??'';
        }
        foreach ($fieldStatuses as $field=>$code) {
            if ($code!=='' && ($values[$field]??$row['values'][$field]??'')==='') {
                throw new ApiError('invalid_order_status','Сначала выберите водителя или перевозчика.');
            }
        }

        $result=workspace_trip_transport_write($table,$row,$values,$revisions,$request,$body,$deliveryRequest,fieldStatuses:$fieldStatuses);
        if ($transportChanged && isset($row['tripVehicleBrands'])) {
            workspace_trip_transport_store_brands($table,$result['createdRow']??$number,'',[]);
        }
        wquery('INSERT INTO request_deduplication VALUES(?,?,?)',[$user,$request,wjson($result)]);
        return $result;
    });
    if (!empty($result['fleetDocumentsChanged']) && workspace_fleet_trip_documents_can_view($table['id'])) {
        header('Cache-Control: no-store');
        $result['fleetDocumentValue']=workspace_fleet_trip_documents_for_row($result['createdRow']??$number,false);
    }
    return $result;
}

function workspace_trip_transport_write(array $table,array $row,array $values,array $revisions,string $request,array $body,
    ?array $deliveryRequest,bool $rangeDeliveryChecked=false,bool $copied=false,?Closure $collectCarrierEffect=null,
    array $fieldStatuses=[]): array {
    $savedValues=workspace_trip_transport_saved_values($table,$row['rowIndex'],true);
    $carrierChanged=false;
    if (isset($values['S'])) {
        $link=vitrine_catalog_links($table)['S'];
        $names=vitrine_trip_people_catalog_names($link['id']);
        $previous=workspace_string($savedValues['S']??'');
        $previousId=workspace_trip_transport_saved_carrier($link,(int)($row['recordId']??0),$names,$previous);
        $nextId=(int)($names[vitrine_catalog_key($values['S'])]??0);
        $carrierChanged=$previousId!==$nextId || (!$nextId && $values['S']!==$previous);
    }
    $savedVehicle=workspace_string($savedValues['O']??'');
    if (isset($values['P'])) workspace_trip_transport_require_expense($savedValues,!$carrierChanged);
    if (isset($values['O']) && $values['O']!==$savedVehicle) {
        // A carrier change can only retain or remove vehicles already assigned to the trip.
        $carrierOnly=$carrierChanged && $values['O']===workspace_trip_transport_retained_vehicle($table,$values['S'],$savedVehicle);
        if (!$carrierOnly) workspace_trip_transport_require_expense($savedValues,!$carrierChanged);
    }
    $removeCarrier=$carrierChanged && $values['S']==='';
    if ($removeCarrier) {
        // The carrier write clears the entire assignment under the same operation.
        unset($values['O'],$fieldStatuses['P']);
    }
    $clearAssignment=$carrierChanged && $row['rowIndex']>0 &&
        ($removeCarrier || ($copied && array_keys($values)===['S']));
    if ($clearAssignment && !$rangeDeliveryChecked) {
        workspace_trip_require_delivered_confirmation($table,[$row['rowIndex']=>['S'=>true]],$deliveryRequest);
    }
    if ($clearAssignment) workspace_trip_transport_copy_check($row,$body['transportRevisions']??null,['O','P']);
    if ($carrierChanged && $row['rowIndex']>0 &&
        ($effect=workspace_trip_transport_carrier_effect($row,$savedValues,$values,$clearAssignment))) {
        if ($collectCarrierEffect) $collectCarrierEffect($row['rowIndex'],$effect);
        else workspace_trip_transport_confirm_carrier($table,[$row['rowIndex']=>$effect],$body);
    }
    $write=['action'=>'save','reset'=>false,'baseHash'=>$row['baseHash'],'draftAnchor'=>$body['draftAnchor']??null,
        'draftDaySlot'=>($body['draftDaySlot']??null)===true,'draftTransit'=>($body['draftTransit']??null)===true];
    $result=['patches'=>[],'carrierChanged'=>$carrierChanged];
    foreach ($values+array_intersect_key($row['values'],$fieldStatuses)+array_fill_keys(array_keys($fieldStatuses),'') as $field=>$value) {
        $target=$result['createdRow']??$row['rowIndex'];
        if ($target<0 && $value==='') continue;
        $original=$row['originalValues'][$field]??'';
        $color=isset($fieldStatuses[$field]) ? [
            'fieldColorStatus'=>$fieldStatuses[$field],'fieldColorOnly'=>!array_key_exists($field,$values)
        ] : [];
        $saved=vitrine_store($write+['row'=>$target,'column'=>$field,'revision'=>$revisions[$field],'value'=>$value,
            'original'=>$original,'currentValue'=>$row['values'][$field]??'','requestId'=>$request.'.'.strtolower($field),
            'editAction'=>$value==='' ? 'clear' : ($copied ? 'paste' : 'edit')]+$color,
             fromTripTransport:true,table:$table,deliveryRequest:$deliveryRequest,
             rangeDeliveryChecked:$rangeDeliveryChecked || $clearAssignment,
             clearCarrierAssignment:$clearAssignment);
        $result['patches'][]=array_diff_key($saved,array_flip(['dependentCell','dependentCells']))+
            ['column'=>$field,'row'=>$saved['createdRow']??$target,'tableSlug'=>$table['slug'],'original'=>$original,'baseHash'=>$row['baseHash']];
        if (isset($saved['dependentCell'])) $result['patches'][]=$saved['dependentCell'];
        foreach ($saved['dependentCells']??[] as $patch) $result['patches'][]=$patch;
        if (isset($saved['createdRow'])) $result['createdRow']=$saved['createdRow'];
        if (!empty($saved['fleetDocumentsChanged'])) $result['fleetDocumentsChanged']=true;
    }
    return $result;
}

function workspace_trip_transport_copy_source(mixed $source,string $column): bool {
    return ($column==='O' || $column==='S') && is_array($source) && ($source['column']??null)===$column;
}

function workspace_trip_transport_copy_check(array $row,mixed $revisions,array $fields): void {
    if ($revisions===null) return;
    foreach ($fields as $field) {
        if (!is_array($revisions) || ($revisions[$field]??null)!==(int)($row['edits'][$field]['revision']??0)) {
            throw new ApiError('revision_conflict','Данные транспорта изменились. Скопируйте ячейку заново.',409);
        }
    }
}

function workspace_trip_transport_copy_values(array $table,array $row,array $source): array {
    $links=workspace_trip_transport_links($table);
    $carrierOnly=$source['column']==='S';
    if (!$carrierOnly && !workspace_trip_transport_can_choose_driver($table,$links)) {
        throw new ApiError('forbidden','Нет доступа к выбору водителя рейса.',403);
    }
    if (!$carrierOnly) workspace_trip_transport_copy_check($row,$source['transportRevisions']??null,['P','S']);
    $carrier=$row['values']['S']??'';
    if ($carrier!=='') {
        $carrierId=vitrine_trip_people_source_id($links['S'],$row['references']['S']??null,
            vitrine_trip_people_catalog_names($links['S']['id']),$carrier);
        $active=$carrierId ? (workspace_trip_transport_carriers($links['S']['id'],$carrierId)[0]??null) : null;
        if (!$active) throw new ApiError('invalid_reference','Перевозчик исходного рейса недоступен. Проверьте его карточку.');
        $carrier=$active['name'];
    }
    if ($carrierOnly) return ['S'=>$carrier];
    $driver=$row['values']['P']??'';
    if ($driver!=='') {
        $catalogId=$links['P']['id'];
        $reference=$row['references']['P']??null;
        $option=($reference['catalogId']??null)===$catalogId
            ? (vitrine_trip_driver_options($catalogId)[$reference['id']]??null) : vitrine_find_trip_driver($catalogId,$driver);
        if (!$option) throw new ApiError('invalid_reference','Водитель исходного рейса недоступен. Проверьте его карточку.');
        $driver=$option['value'];
    }
    return ['O'=>$row['values']['O'],'S'=>$carrier,'P'=>$driver];
}

function workspace_trip_transport_retained_vehicle(array $table,string $carrier,string $vehicle): string {
    if ($carrier==='' || $vehicle==='') return '';
    $catalog=vitrine_catalog_links($table)['S']['id'];
    $names=vitrine_trip_people_catalog_names($catalog);
    $id=$names[vitrine_catalog_key($carrier)]??0;
    $fleet=workspace_trip_transport_options($id ? (workspace_trip_transport_carriers($catalog,$id)[0]['value']??null) : null);
    [$tractor,$trailer]=array_map('workspace_fleet_plate_key',array_pad(preg_split('~\s*/\s*~u',$vehicle,2),2,''));
    if (!isset($fleet['tractors'][$tractor])) return '';
    return workspace_trip_transport_vehicle($fleet,$tractor,isset($fleet['trailers'][$trailer]) ? $trailer : '');
}

function workspace_trip_transport_copy_save(array $table,array $row,array $body,array $values,
    ?array $deliveryRequest,bool $rangeDeliveryChecked,array $copiedBrands,?Closure $collectCarrierEffect): array {
    $request=$body['requestId']??bin2hex(random_bytes(16));
    if (!is_string($request) || !preg_match('/^[a-zA-Z0-9_.:-]{8,90}$/D',$request)) {
        throw new ApiError('invalid_request','Некорректный идентификатор сохранения.');
    }
    $user=workspace_current_user()['id'];
    $cached=wquery('SELECT result FROM request_deduplication WHERE user_id=? AND request_id=?',[$user,$request])->fetchColumn();
    if ($cached!==false) return json_decode($cached,true);
    if (!hash_equals($row['baseHash'],$body['baseHash'])) {
        throw new ApiError('revision_conflict','Данные рейса изменились. Обновите таблицу.',409);
    }
    $fields=array_keys($values);
    workspace_trip_transport_copy_check($row,$body['transportRevisions']??null,$fields);
    $revisions=[$body['column']=>$body['revision']];
    foreach ($fields as $field) $revisions[$field]??=(int)($row['edits'][$field]['revision']??0);
    $written=workspace_trip_transport_write($table,$row,$values,$revisions,$request,$body,$deliveryRequest,
        $rangeDeliveryChecked,true,$collectCarrierEffect);
    $target=$written['createdRow']??$row['rowIndex'];
    if (isset($values['O'])) {
        workspace_trip_transport_store_brands($table,$target,$values['O'],$copiedBrands);
    }
    $result=$written['patches'][0]+[
        'dependentCells'=>array_slice($written['patches'],1),'transportCopied'=>true,
        'fleetDocumentsChanged'=>!empty($written['fleetDocumentsChanged']),
    ];
    wquery('INSERT INTO request_deduplication VALUES(?,?,?)',[$user,$request,wjson($result)]);
    return $result;
}

function workspace_trip_transport_selection(array $body,int $catalog): array {
    $carrierId=$body['carrierId']??null;
    $tractor=$body['tractor']??null;
    $trailer=$body['trailer']??null;
    if (!is_int($carrierId) || $carrierId<0 || !is_string($tractor) || !is_string($trailer)
        || ($carrierId===0 && $tractor!=='') || ($tractor==='' && $trailer!=='')) {
        throw new ApiError('invalid_reference','Проверьте перевозчика, тягач и полуприцеп.');
    }
    if (!$carrierId) return ['O'=>'','S'=>''];
    $carrier=workspace_trip_transport_carriers($catalog,$carrierId)[0]??null;
    if (!$carrier) throw new ApiError('invalid_reference','Выберите действующего перевозчика.');
    $fleet=workspace_trip_transport_options($carrier['value']);
    return ['O'=>workspace_trip_transport_vehicle($fleet,$tractor,$trailer),'S'=>$carrier['name']];
}

function workspace_trip_transport_vehicle(array $fleet,string $tractor,string $trailer): string {
    if (($tractor==='' && $trailer!=='')
        || ($tractor!=='' && !isset($fleet['tractors'][$tractor]))
        || ($trailer!=='' && !isset($fleet['trailers'][$trailer]))) {
        throw new ApiError('invalid_reference','Выберите тягач и полуприцеп из транспорта этого перевозчика.');
    }
    return $tractor==='' ? '' : workspace_fleet_trip_vehicle_label($fleet['tractors'][$tractor]['plate'],$fleet['trailers'][$trailer]['plate']??null);
}

function workspace_trip_transport_input(array $table,array $record,array $values,?array $link,string $value): string {
    if (!$link) throw new ApiError('invalid_reference',VITRINE_TRIP_EXPENSE_CARRIER_REQUIRED);
    $catalog=(int)$link['id'];
    workspace_require('catalog',(string)$catalog,'view',$table['id']);
    $reference=wquery("SELECT e.id,e.catalog_id AS catalogId FROM record_references rr JOIN catalog_entries e
        ON e.id=rr.entry_id WHERE rr.record_id=? AND rr.field_key='S'",[$record['id']])->fetch() ?: null;
    $name=workspace_string($values['S']??'');
    $carrierId=vitrine_trip_people_source_id($link,$reference,vitrine_trip_people_catalog_names($catalog),$name);
    if (!$carrierId) throw new ApiError('invalid_reference',VITRINE_TRIP_EXPENSE_CARRIER_REQUIRED);
    $carrier=workspace_trip_transport_carriers($catalog,$carrierId)[0]??null;
    if (!$carrier) throw new ApiError('invalid_reference','Выберите действующего перевозчика.');
    [$tractor,$trailer]=array_pad(preg_split('~\s*/\s*~u',$value,2),2,'');
    $tractor=workspace_fleet_plate_key($tractor);
    $trailer=workspace_fleet_plate_key($trailer);
    if ($tractor==='') throw new ApiError('invalid_reference','Укажите госномер тягача.');
    return workspace_trip_transport_vehicle(workspace_trip_transport_options($carrier['value']),$tractor,$trailer);
}
