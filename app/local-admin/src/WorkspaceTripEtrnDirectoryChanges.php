<?php
declare(strict_types=1);

require_once __DIR__.'/WorkspaceTripEtrnDefaults.php';

function workspace_trip_etrn_directory_edits(array $fields,mixed $edits): array {
    if (!is_array($edits) || count($edits)>count($fields)) {
        throw new ApiError('etrn_data','Проверьте поля ЭТрН.',422);
    }
    foreach ($edits as $name=>&$value) {
        if (!isset($fields[$name]) || $fields[$name]['readOnly'] || !is_string($value)
            || mb_strlen($value)>1000 || preg_match('/[\x00-\x1f]/',$value)) {
            throw new ApiError('etrn_data','Проверьте поля ЭТрН.',422);
        }
        $value=trim($value);
        workspace_trip_etrn_validate_draft_field($name,$value);
    }
    unset($value);
    return $edits;
}

function workspace_trip_etrn_directory_plan(array $table,array $record,array $form,array $draft,array $edits): array {
    [$sources,$manualSources]=$draft;
    $fields=(array)$form['fields'];
    [$values]=workspace_trip_etrn_draft_values($fields,$sources,$manualSources,$draft['saved'],$draft['documentInput'],$edits);
    return workspace_trip_etrn_directory_targets($table,$record,$fields,$draft,$values,array_replace($draft['saved'],$edits))
        +workspace_trip_etrn_common_default_plan($fields,$draft,$values,$edits);
}

function workspace_trip_etrn_directory_field_sources(array $table,array $record,array $fields,array $draft,array $values): array {
    $targets=workspace_trip_etrn_directory_targets($table,$record,$fields,$draft,$values,[],eligibilityOnly:true);
    return array_intersect_key($targets,array_filter($fields,static fn(array $field): bool=>!$field['readOnly']));
}

function workspace_trip_etrn_directory_targets(array $table,array $record,array $fields,array $draft,array $values,array $manual,
    bool $eligibilityOnly=false): array {
    [$sources]=$draft;
    $plan=[];
    $transport=workspace_trip_etrn_transport_targets($table,$record,$sources,$values,includeKnown:true);
    if ($transport!==null) {
        $fleet=workspace_carrier_fleet_lists(workspace_client_catalog_metadata('carrier_fleet_'.$transport['carrier']));
        foreach ($transport['fields'] as $name=>$target) {
            $new=$manual[$name]??'';
            if (!$eligibilityOnly && ($new==='' || $new!==($values[$name]??null) || mb_strlen($new)>160)) continue;
            $plate=workspace_fleet_plate_key($target['plate']);
            $matches=array_values(array_filter($fleet[$target['list']],
                static fn(array $item): bool=>workspace_fleet_plate_key($item['plate'])===$plate));
            if (count($matches)>1 || (!$matches && count($fleet[$target['list']])>=1000)) continue;
            $old=trim($matches[0]['brand']??'');
            $new=mb_strtoupper($new);
            if (mb_strtoupper($old)!==mb_strtoupper(trim($sources[$name]??'')) || (!$eligibilityOnly && mb_strtoupper($old)===$new)) continue;
            $plan[$name]=$eligibilityOnly ? 'Транспорт перевозчика' : [
                'label'=>$fields[$name]['label'],'directory'=>'Транспорт перевозчика',
                'record'=>$values['carrier'].' · '.$target['plate'],'before'=>$old,'after'=>$new,
                'transport'=>$transport,'target'=>$target,
            ];
        }
    }
    return $plan+workspace_trip_etrn_directory_party_plan($fields,$draft,$values,$manual,$eligibilityOnly)
        +workspace_trip_etrn_directory_contact_plan($table,$record,$draft,$values,$manual,$eligibilityOnly);
}

function workspace_trip_etrn_directory_party_plan(array $fields,array $draft,array $values,array $manual,bool $eligibilityOnly=false): array {
    [$sources]=$draft;
    $plan=[];
    foreach ($draft['partyCards'] as $role=>$card) {
        if (($values[$role]??'')!==($sources[$role]??'') || ($values[$role.'Inn']??'')!==$card['inn']
            || !workspace_catalog_matrix_can_edit($card['kind']) || !workspace_can('catalog',(string)$card['catalogId'],'edit')) continue;
        $carrier=$role==='carrier';
        $title=$carrier ? 'Перевозчики' : 'Контрагенты ЭДО';
        $base=['directory'=>$title,'record'=>$values[$role],'party'=>$card];
        $kpp=$values[$role.'Kpp']??'';
        $operator=($draft['partyOperators'][$role]??'') ?: strtoupper(substr($card['edo'],0,3));
        $name=$role.'Phone';
        if (isset($fields[$name]) && $kpp===$card['kpp'] && ($carrier || ($fields[$name]['source']??'')!=='Отправленный Т1 ЭЗЗ')
            && ($role!=='consignee' || !isset($draft['addressEntries']['destination']))) {
            $profile=$carrier ? workspace_carrier_entry_details($card['id']) : workspace_client_catalog_metadata('edo_party_'.$card['id']);
            $column=$carrier ? 'phone' : WORKSPACE_EDO_PARTY_PHONE_COLUMN;
            $old=$profile[$column]??'';
            $phone=workspace_trip_etrn_directory_phone_values($name,$old,$sources,$values,$manual,$eligibilityOnly,allowDifferentSource:$carrier);
            if ($phone) $plan[$name]=$eligibilityOnly ? $title : $phone+$base+['label'=>$fields[$name]['label'],
                'profileField'=>$column,'storedBefore'=>$old,'storedAfter'=>$phone['phone']];
        }
        $name=$role.'Kpp';
        $officialKpp='';
        if (strlen($card['inn'])===10 && ($eligibilityOnly || ($kpp!=='' && ($manual[$name]??'')===$kpp && $kpp!==$card['kpp']))) {
            $officialKpp=workspace_trip_etrn_party_lookup('dadata',[$card['inn'],WORKSPACE_ETRN_DADATA_LIMIT],false,static fn(): string=>'');
        }
        if ($officialKpp!=='' && $officialKpp!==$card['kpp'] && ($eligibilityOnly || $officialKpp===$kpp)
            && ($card['edo']==='' || strcasecmp($card['edo'],
                workspace_trip_etrn_lookup_edo($card['inn'],$officialKpp,$operator,false,$unavailable,false,$values[$role]))===0)) {
            $plan[$name]=$eligibilityOnly ? $title : $base+['label'=>$fields[$name]['label'],'before'=>$card['kpp'],'after'=>$kpp,
                'profileField'=>$carrier ? 'kpp' : 'C','storedBefore'=>$card['kpp'],'storedAfter'=>$kpp];
        }
        $name=$role.'Edo';
        $id=$values[$name]??'';
        if ($kpp===$card['kpp'] && ($eligibilityOnly || ($id!=='' && ($manual[$name]??'')===$id && strcasecmp($id,$card['edo'])!==0))) {
            $officialId=workspace_trip_etrn_lookup_edo($card['inn'],$kpp,$operator,false,$unavailable,false,$values[$role]);
            if ($officialId!=='' && strcasecmp($officialId,$card['edo'])!==0 && ($eligibilityOnly || strcasecmp($id,$officialId)===0)) {
                $plan[$name]=$eligibilityOnly ? $title : $base+['label'=>$fields[$name]['label'],'before'=>$card['edo'],'after'=>$id,
                    'profileField'=>$carrier ? 'edoId' : 'F','storedBefore'=>$card['edo'],'storedAfter'=>$id];
            }
        }
    }
    return $plan;
}

function workspace_trip_etrn_directory_contact_plan(array $table,array $record,array $draft,array $values,array $manual,
    bool $eligibilityOnly=false): array {
    [$sources]=$draft;
    $plan=[];
    $point=(int)($draft['addressEntries']['destination']??0);
    $unload=(int)($draft['addressCatalogs']['destination']??0);
    if ($point && workspace_trip_etrn_address_can_edit($table,'destination',$unload)
        && ($values['consignee']??'')===($sources['consignee']??'') && ($values['consigneeInn']??'')===($sources['consigneeInn']??'')) {
        $contact=wquery('SELECT p.address,e.revision,c.id,c.phone,c.original
            FROM unload_points p JOIN catalog_entries e ON e.id=p.entry_id
            LEFT JOIN unload_point_contacts c ON c.entry_id=p.entry_id AND c.is_primary=TRUE
            WHERE p.entry_id=? AND e.catalog_id=? AND e.active=1',[$point,$unload])->fetch();
        if ($contact && ($contact['original']??'')==='') {
            $phone=workspace_trip_etrn_directory_phone_values('consigneePhone',$contact['phone']??'',$sources,$values,$manual,$eligibilityOnly);
            if ($phone) $plan['consigneePhone']=$eligibilityOnly ? 'Точки выгрузки' : $phone+[
                'label'=>'Телефон выгрузки','directory'=>'Точки выгрузки','record'=>$contact['address'],
                'point'=>$point,'catalog'=>$unload,'revision'=>(int)$contact['revision'],'contactId'=>$contact['id'],
            ];
        }
    }

    $catalog=workspace_fleet_catalog('fleet-drivers');
    $driverName=$sources['driver']??'';
    if (!$catalog || !empty($draft['signedEzzDriverChanged']) || $driverName==='' || $driverName!==($values['driver']??'')
        || !workspace_catalog_matrix_can_edit('fleet-drivers')
        || !workspace_can('catalog',(string)$catalog,'edit',$table['id'])) return $plan;
    $driverId=workspace_trip_etrn_driver_reference((int)$record['id']);
    $driver=$driverId ? wquery("SELECT e.revision,p.phone FROM catalog_entries e JOIN fleet_driver_profiles p ON p.entry_id=e.id
        WHERE e.id=? AND e.catalog_id=? AND e.name=? AND e.active=1",[$driverId,$catalog,$driverName])->fetch() : false;
    if (!$driver || workspace_row_deleted('catalog_deleted_client_',$driverId)) return $plan;
    $identity=['directory'=>'Водители','record'=>$driverName,'driver'=>$driverId,'catalog'=>$catalog,'revision'=>(int)$driver['revision']];
    if (array_key_exists('driverPhone',$values)) {
        $phone=workspace_trip_etrn_directory_phone_values('driverPhone',$driver['phone'],$sources,$values,$manual,$eligibilityOnly,allowDifferentSource:true);
        if ($phone) $plan['driverPhone']=$eligibilityOnly ? 'Водители' : $phone+$identity+['label'=>'Телефон водителя'];
    }
    if (!workspace_fleet_trip_documents_can_view($table['id']) || !workspace_can('field','R','edit',$table['id'])) return $plan;
    if ($eligibilityOnly) return $plan+array_fill_keys(['driverInn','driverLicenseSeries','driverLicenseNumber','driverLicenseDate'],'Водители');

    $documents=workspace_driver_directory_requisites([$driverId])[$driverId]??[];
    $oldLicense=workspace_trip_etrn_license_fields($documents['K']??'',$documents['L']??'');
    $series=$values['driverLicenseSeries']??'';
    $number=$values['driverLicenseNumber']??'';
    $license=trim($series.' '.$number);
    $date=$manual['driverLicenseDate']??'';
    $shownDate=$date!=='' && $date===($values['driverLicenseDate']??null) && workspace_trip_move_date_valid($date)
        ? implode('.',array_reverse(explode('-',$date))) : '';
    if ($series!=='' && $number!=='' && (isset($manual['driverLicenseSeries']) || isset($manual['driverLicenseNumber']))
        && [$series,$number]!==[$oldLicense['driverLicenseSeries']??'',$oldLicense['driverLicenseNumber']??'']
        && workspace_trip_etrn_license_fields($license,'')!==[] && ($shownDate!=='' || empty($documents['L']))) {
        $replace=['K'=>$license]+($shownDate!=='' ? ['L'=>$shownDate] : []);
        $plan['driverLicenseNumber']=$identity+['label'=>'Водительское удостоверение','documents'=>$replace,
            'before'=>implode(' · ',array_filter([$documents['K']??'',$documents['L']??''])),
            'after'=>implode(' · ',$replace)];
    }
    if ($shownDate!=='' && $date!==($oldLicense['driverLicenseDate']??'')
        && $series===($oldLicense['driverLicenseSeries']??'') && $number===($oldLicense['driverLicenseNumber']??'') && $number!=='') {
        $plan['driverLicenseDate']=$identity+['label'=>'Дата выдачи ВУ','documents'=>['L'=>$shownDate],
            'before'=>$documents['L']??'','after'=>$shownDate];
    }
    $inn=$manual['driverInn']??'';
    if (preg_match('/^[0-9]{12}$/D',$inn) && $inn===($values['driverInn']??null) && $inn!==($documents['N']??'')) {
        $plan['driverInn']=$identity+['label'=>'ИНН водителя','documents'=>['N'=>$inn],'before'=>$documents['N']??'','after'=>$inn];
    }
    return $plan;
}

function workspace_trip_etrn_directory_phone_values(string $name,string $old,array $sources,array $values,array $manual,
    bool $eligibilityOnly=false,bool $allowDifferentSource=false): ?array {
    $before=workspace_phone_display($old);
    if (!$allowDifferentSource && $before!==($sources[$name]??'')) return null;
    if ($eligibilityOnly) return compact('before');
    $typed=$manual[$name]??'';
    if ($typed==='' || $typed===WORKSPACE_ETRN_PHONE_NOT_SPECIFIED || $typed!==($values[$name]??null)) return null;
    $phone=workspace_phone_storage($typed);
    $after=workspace_phone_display($phone);
    return $phone!=='' && $after!==$before ? compact('before','after','phone') : null;
}

function workspace_trip_etrn_directory_changes(array $table,array $record,array $body,bool $apply=false): array {
    workspace_role_matrix_require('trip.etrn.prepare');
    $process=static function() use($table,$record,$body,$apply): array {
        $id=(int)$record['id'];
        $fresh=$apply ? wquery('SELECT * FROM records WHERE id=? AND table_id=? AND archived=0 FOR UPDATE',
            [$id,$table['id']])->fetch() : $record;
        if (!$fresh) throw new ApiError('not_found','Рейс больше не доступен.',404);
        $form=workspace_trip_etrn_view($table,$fresh,$draft,loadDirectoryFields:false);
        if (!$apply && $form['trial'] && $form['draftLocked'] && ($body['fields']??null)===[]) {
            return ['changes'=>[]];
        }
        if (!$form['editable'] || !workspace_trip_etrn_identity()['demo']) {
            throw new ApiError('forbidden','Обновление справочников перед передачей доступно в учебном контуре.',403);
        }
        $edits=workspace_trip_etrn_directory_edits((array)$form['fields'],$body['fields']??null);
        $plan=workspace_trip_etrn_directory_plan($table,$fresh,$form,$draft,$edits);
        $stamp=hash('sha256',wjson([$id,$form['revision'],$plan]));
        if (!$apply) {
            $changes=[];
            $displayKeys=array_fill_keys(['kind','label','directory','record','before','after'],true);
            foreach ($plan as $field=>$change) $changes[]=['field'=>$field]+array_intersect_key($change,$displayKeys);
            return ['stamp'=>$stamp,'changes'=>$changes];
        }
        if ($stamp!==($body['stamp']??null)) {
            throw new ApiError('etrn_directory_changed','Данные справочников изменились. Откройте список изменений заново.',409);
        }
        $selected=$body['selected']??null;
        if (!is_array($selected) || !array_is_list($selected) || count($selected)>count($plan)) {
            throw new ApiError('etrn_data','Проверьте отмеченные изменения.',422);
        }
        $chosen=[];
        foreach ($selected as $field) {
            if (!is_string($field) || !isset($plan[$field]) || isset($chosen[$field])) {
                throw new ApiError('etrn_data','Проверьте отмеченные изменения.',422);
            }
            $chosen[$field]=$plan[$field];
        }
        workspace_trip_etrn_apply_directory_plan($table,$fresh,$draft,$chosen);
        $updated=workspace_trip_etrn_record($table,$id,true);
        return ['updated'=>array_keys($chosen),'form'=>workspace_trip_etrn_view($table,$updated)];
    };
    return $apply ? workspace_transaction($process) : $process();
}

function workspace_trip_etrn_apply_directory_plan(array $table,array $record,array $draft,array $chosen): void {
    $recordId=(int)$record['id'];
    $transport=null;
    $brands=[];
    $parties=[];
    foreach ($chosen as $name=>$change) {
        if (isset($change['target'])) {
            $target=$change['target'];
            $transport??=$change['transport']+['models'=>[]];
            $transport['models'][$target['list']]=[
                'plate'=>$target['plate'],'brand'=>$change['after'],'expected'=>$change['before'],
            ];
            $brands[]=$name;
        } elseif (isset($change['party'])) {
            $card=$change['party'];
            $id=$card['id'];
            $column=$change['profileField'];
            if (isset($parties[$id][$column]) && $parties[$id][$column]['storedAfter']!==$change['storedAfter']) {
                throw new ApiError('etrn_directory_conflict','Для одного поля карточки выбраны разные значения. Оставьте один вариант.',422);
            }
            $parties[$id][$column]=$change;
        }
    }
    if ($transport!==null) {
        if (!workspace_trip_etrn_store_transport_brands($table,$recordId,$transport)) workspace_directory_conflict();
        $raw=json_decode($record['values_json'],true,flags:JSON_THROW_ON_ERROR);
        $saved=workspace_trip_transport_saved_brands(['values'=>$raw,'tripVehicleBrands'=>$raw['tripVehicleBrands']??null]);
        $changes=[];
        foreach (['tractors'=>'Марка тягача','trailers'=>'Марка полуприцепа'] as $list=>$label) {
            $model=$transport['models'][$list]??null;
            if ($model && isset($saved[$label]) && mb_strtoupper(trim($saved[$label]))===mb_strtoupper($model['expected'])) {
                $changes[$label]=$model['brand'];
            }
        }
        if ($changes) {
            workspace_trip_transport_store_brands($table,(int)$record['row_num'],$transport['assignment'],array_replace($saved,$changes));
        }
        workspace_trip_etrn_restamp_transport_manuals($table,$recordId,$draft['documentInput'],$draft[1][$brands[0]]??null,
            array_values(array_intersect($brands,array_keys($draft['saved']))));
    }
    foreach ($parties as $id=>$changes) {
        $card=reset($changes)['party'];
        $entry=wquery('SELECT name,revision,color FROM catalog_entries WHERE id=? AND catalog_id=? AND active=1 FOR UPDATE',
            [$id,$card['catalogId']])->fetch();
        $carrier=$card['kind']==='carriers';
        $profile=$carrier ? workspace_carrier_entry_details($id) : workspace_client_catalog_metadata('edo_party_'.$id,true);
        if (!$entry || (int)$entry['revision']!==$card['revision'] || ($profile['B']??'')!==$card['inn']
            || ($profile[$carrier ? 'kpp' : 'C']??'')!==$card['kpp']) {
            workspace_directory_conflict();
        }
        foreach ($changes as $column=>$change) {
            if (($profile[$column]??'')!==$change['storedBefore']) workspace_directory_conflict();
            $profile[$column]=$change['storedAfter'];
        }
        workspace_catalog_write(['catalogId'=>$card['catalogId'],'id'=>$id,'revision'=>$card['revision'],
            'name'=>$entry['name'],'color'=>$entry['color'],($carrier ? 'carrierDetails' : 'edoParty')=>$profile],
            confirmedCarrierKpp:$carrier ? $profile['kpp'] : null);
    }
    foreach ($chosen as $change) {
        if (isset($change['point'])) {
            workspace_trip_etrn_apply_unload_phone($change);
        } elseif (isset($change['driver'])) {
            $id=$change['driver'];
            $catalog=$change['catalog'];
            if (isset($change['documents'])) {
                foreach ($change['documents'] as $column=>$value) {
                    $documents=workspace_fleet_documents($id);
                    workspace_driver_directory_document_edit($catalog,[
                        'row'=>$id,'column'=>$column,'value'=>$value,
                        'baseHash'=>workspace_driver_directory_document_hash($catalog,$id),'revision'=>(int)$documents['revision'],
                    ],false);
                }
            } else {
                $driver=workspace_fleet_entries('fleet-drivers',$catalog)[$id]??null;
                if (!$driver || (int)$driver['revision']!==$change['revision']) workspace_directory_conflict();
                $values=workspace_fleet_values('fleet-drivers',$driver,false);
                $values['D']=$change['phone'];
                workspace_fleet_write('fleet-drivers',$catalog,$values,$id,$change['revision']);
            }
        }
    }
    workspace_trip_etrn_store_common_defaults($table,$record,array_filter($chosen,
        static fn(array $change): bool=>($change['kind']??null)==='default'));
}

function workspace_trip_etrn_apply_unload_phone(array $change): void {
    $point=$change['point'];
    $catalog=$change['catalog'];
    $entry=wquery('SELECT revision FROM catalog_entries WHERE id=? AND catalog_id=? AND active=1 FOR UPDATE',[$point,$catalog])->fetch();
    $current=wquery('SELECT id,phone,original FROM unload_point_contacts WHERE entry_id=? AND is_primary=TRUE FOR UPDATE',[$point])->fetch();
    if (!$entry || (int)$entry['revision']!==$change['revision'] || ($current['id']??null)!==$change['contactId']
        || ($current['original']??'')!=='' || workspace_phone_display($current['phone']??'')!==$change['before']) {
        workspace_directory_conflict();
    }
    if ($current) {
        wquery('UPDATE unload_point_contacts SET phone=? WHERE id=?',[$change['phone'],$current['id']]);
    } else {
        wquery("INSERT INTO unload_point_contacts(entry_id,name,phone,original,is_primary) VALUES(?,'',?,'',TRUE)",[$point,$change['phone']]);
    }
    wquery('UPDATE catalog_entries SET revision=revision+1 WHERE id=?',[$point]);
    workspace_audit(['category'=>'catalog','label'=>'Контакты точки выгрузки','action'=>'edit',
        'before'=>['id'=>$point,'phone'=>$change['before']],'after'=>['id'=>$point,'phone'=>$change['after']]]);
    workspace_event('directory.changed',['key'=>$catalog]);
}
