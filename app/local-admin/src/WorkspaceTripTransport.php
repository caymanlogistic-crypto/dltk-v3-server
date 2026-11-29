<?php
declare(strict_types=1);

function workspace_trip_transport_can_edit(array $table,array $links): bool {
    if (!isset($links['O'],$links['S']) || !workspace_can('table',(string)$table['id'],'edit',$table['id'])) return false;
    foreach (['O','S'] as $field) {
        if (!workspace_can('field',$field,'view',$table['id']) || !workspace_can('field',$field,'edit',$table['id'])
            || !workspace_can('catalog',(string)$links[$field]['id'],'view',$table['id'])) return false;
    }
    return true;
}

function workspace_trip_transport_links(array $table): array {
    $links=vitrine_catalog_links($table);
    if (!workspace_trip_transport_can_edit($table,$links)) {
        throw new ApiError('forbidden','Нет доступа к редактированию транспорта рейса.',403);
    }
    return $links;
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
            $options[$key]=['value'=>$key,'plate'=>$plate,'label'=>$brand==='' ? $plate : "$plate · $brand",'search'=>$key];
        }
    }
    unset($options);
    return $lists;
}

function workspace_trip_transport_read(int $number): array {
    $table=workspace_table();
    $links=workspace_trip_transport_links($table);
    $row=workspace_trip_transport_row($number);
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
    $container=workspace_can('field','H','view',$table['id']) ? ($row['values']['H']??'') : '';
    return ['carriers'=>$carriers,'fleets'=>(object)$fleets,'carrierId'=>isset($fleets[$carrierId]) ? (string)$carrierId : '',
        'carrierLabel'=>$carrierLabel,'tractor'=>workspace_fleet_plate_key($tractor),'trailer'=>workspace_fleet_plate_key($trailer),
        'vehicle'=>$vehicle,'container'=>$container,'baseHash'=>$row['baseHash'],
        'vehicleRevision'=>(int)($row['edits']['O']['revision']??0),'carrierRevision'=>(int)($row['edits']['S']['revision']??0)];
}

function workspace_trip_transport_save(array $body): array {
    $table=workspace_table();
    $links=workspace_trip_transport_links($table);
    $number=$body['row']??null;
    $carrierId=$body['carrierId']??null;
    $tractor=$body['tractor']??null;
    $trailer=$body['trailer']??null;
    $request=$body['requestId']??null;
    $base=$body['baseHash']??null;
    $vehicleRevision=$body['vehicleRevision']??null;
    $carrierRevision=$body['carrierRevision']??null;
    $draftAnchor=$body['draftAnchor']??null;
    if (!is_int($number) || !is_int($carrierId) || $carrierId<=0 || !is_string($tractor) || $tractor===''
        || !is_string($trailer) || !is_int($vehicleRevision) || $vehicleRevision<0 || !is_int($carrierRevision) || $carrierRevision<0
        || !is_string($base) || !is_string($request) || !preg_match('/^[a-zA-Z0-9_.:-]{8,90}$/D',$request)
        || ($draftAnchor!==null && !is_int($draftAnchor))) {
        throw new ApiError('invalid_edit','Выберите перевозчика и тягач.');
    }
    $user=workspace_current_user()['id'];
    return workspace_transaction(static function() use ($table,$links,$number,$carrierId,$tractor,$trailer,$request,$base,$vehicleRevision,$carrierRevision,$draftAnchor,$user) {
        $cached=wquery('SELECT result FROM request_deduplication WHERE user_id=? AND request_id=?',[$user,$request])->fetchColumn();
        if ($cached!==false) return json_decode($cached,true);
        $row=workspace_trip_transport_row($number);
        if (!hash_equals($row['baseHash'],$base) || (int)($row['edits']['O']['revision']??0)!==$vehicleRevision
            || (int)($row['edits']['S']['revision']??0)!==$carrierRevision) {
            throw new ApiError('revision_conflict','Перевозчик или транспорт рейса уже изменились. Откройте актуальные данные перед повторным сохранением.',409);
        }
        $carrier=workspace_trip_transport_carriers($links['S']['id'],$carrierId)[0]??null;
        if (!$carrier) throw new ApiError('invalid_reference','Выберите действующего перевозчика.');
        $fleet=workspace_trip_transport_options($carrier['value']);
        if (!isset($fleet['tractors'][$tractor]) || ($trailer!=='' && !isset($fleet['trailers'][$trailer]))) {
            throw new ApiError('invalid_reference','Выберите тягач и полуприцеп из транспорта этого перевозчика.');
        }
        $vehicle=workspace_fleet_trip_vehicle_label($fleet['tractors'][$tractor]['plate'],$fleet['trailers'][$trailer]['plate']??null);
        $write=['action'=>'save','reset'=>false,'baseHash'=>$base,'draftAnchor'=>$draftAnchor];
        $originalVehicle=$row['originalValues']['O']??'';
        $result=vitrine_store($write+['row'=>$number,'column'=>'O','revision'=>$vehicleRevision,'value'=>$vehicle,
            'original'=>$originalVehicle,'currentValue'=>$row['values']['O']??'','requestId'=>$request.'.o','transportSelection'=>true]);
        $result+=['original'=>$originalVehicle,'baseHash'=>$base];
        if ($carrier['name']!==($row['values']['S']??'') || $carrierId!==(int)($row['references']['S']['id']??0)) {
            $originalCarrier=$row['originalValues']['S']??'';
            $savedCarrier=vitrine_store($write+['row'=>$result['createdRow']??$number,'column'=>'S','revision'=>$carrierRevision,
                'value'=>$carrier['name'],'original'=>$originalCarrier,'currentValue'=>$row['values']['S']??'','requestId'=>$request.'.s']);
            $result['dependentCells']=array_values(array_filter([
                $savedCarrier+['column'=>'S','row'=>$result['createdRow']??$number,'tableSlug'=>$table['slug'],
                    'original'=>$originalCarrier,'baseHash'=>$base],
                $savedCarrier['dependentCell']??null,
            ]));
            $result['carrierChanged']=$carrier['name']!==($row['values']['S']??'');
        }
        wquery('INSERT INTO request_deduplication VALUES(?,?,?)',[$user,$request,wjson($result)]);
        return $result;
    });
}
