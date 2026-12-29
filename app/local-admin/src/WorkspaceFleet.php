<?php
declare(strict_types=1);

require_once __DIR__.'/WorkspaceFleetPhones.php';

const WORKSPACE_FLEET_KINDS = ['fleet-drivers','fleet-vehicles'];

function workspace_fleet_catalog(string $kind): int {
    return (int)wquery('SELECT id FROM catalogs WHERE kind=? ORDER BY id LIMIT 1',[$kind])->fetchColumn();
}

function workspace_fleet_entries(string $kind,int $catalogId): array {
    $profile=$kind==='fleet-drivers'
        ? 'JOIN fleet_driver_profiles p ON p.entry_id=e.id'
        : 'JOIN fleet_vehicle_profiles p ON p.entry_id=e.id LEFT JOIN fleet_driver_profiles driver ON driver.entry_id=p.driver_id
            LEFT JOIN fleet_vehicle_trailers link ON link.vehicle_id=e.id LEFT JOIN fleet_trailer_profiles trailer ON trailer.plate_key=link.trailer_key';
    $label=$kind==='fleet-drivers'?'':',driver.surname,driver.given_name,driver.patronymic,driver.phone,driver.additional_phone,
        trailer.plate AS trailer_plate,trailer.brand AS trailer_brand';
    return array_column(wquery("SELECT e.id,e.name,e.normalized,e.active,e.revision,p.* $label
        FROM catalog_entries e $profile WHERE e.catalog_id=? AND NOT EXISTS (
        SELECT 1 FROM workspace_meta m WHERE m.key=CONCAT('catalog_deleted_client_',e.id))
        ORDER BY e.name,e.id",[$catalogId])->fetchAll(),null,'id');
}

function workspace_fleet_phone_columns(string $kind): array {
    return $kind==='fleet-drivers' ? ['D','E'] : ['G','Q'];
}

function workspace_fleet_display_values(string $kind,array $values): array {
    foreach (workspace_fleet_phone_columns($kind) as $column) {
        $values[$column]=workspace_phone_display($values[$column]??'');
    }
    if ($kind==='fleet-vehicles') {
        $values['A']=workspace_fleet_plate_format($values['A'])??$values['A'];
        $values['H']=workspace_fleet_plate_format($values['H'],true)??$values['H'];
        $values['B']=mb_strtoupper($values['B']);
        $values['I']=mb_strtoupper($values['I']);
    }
    return $values;
}

function workspace_fleet_values(string $kind,array $entry,bool $display=true): array {
    $values=$kind==='fleet-drivers' ? ['A'=>$entry['surname'],'B'=>$entry['given_name'],'C'=>$entry['patronymic'],'D'=>$entry['phone'],'E'=>$entry['additional_phone']]
        : ['B'=>$entry['brand'],'A'=>$entry['name'],'C'=>$entry['vehicle_type'],
            'I'=>$entry['trailer_brand']??'','H'=>$entry['trailer_plate']??'',
            'D'=>$entry['surname']??'','E'=>$entry['given_name']??'','F'=>$entry['patronymic']??'',
            'G'=>$entry['phone']??'','Q'=>$entry['additional_phone']??''];
    return $display ? workspace_fleet_display_values($kind,$values) : $values;
}

function workspace_fleet_driver_columns(): array {
    return ['D'=>'Фамилия','E'=>'Имя','F'=>'Отчество','G'=>'Телефон','Q'=>'Доп. телефон'];
}

function workspace_fleet_draft_fields(string $kind): array {
    $text=['type'=>'text'];
    $required=['required'=>true]+$text;
    if ($kind==='fleet-drivers') return ['A'=>$required,'B'=>$required,'C'=>$text,'D'=>$text,'E'=>$text];
    return ['A'=>$required,'B'=>$text]+array_fill_keys([...array_keys(workspace_fleet_driver_columns()),'H','I'],$text);
}

function workspace_fleet_plate_compact(string $value): string {
    $value=workspace_fleet_plate_reorder($value);
    return mb_strtoupper(preg_replace('/[\s\p{Pd}]+/u','',$value)??trim($value));
}

function workspace_fleet_plate_reorder(string $value): string {
    if (preg_match('/^\s*([АВЕІКМНОРСТХABEIKMHOPCTX]{2})\s*\p{Pd}\s*([0-9])\s+([0-9]{4})\s*$/iuD',$value,$parts)) {
        return "$parts[1] $parts[3]-$parts[2]";
    }
    return $value;
}

function workspace_fleet_plate_key(string $value): string {
    return strtr(workspace_fleet_plate_compact($value),[
        'А'=>'A','В'=>'B','Е'=>'E','І'=>'I','К'=>'K','М'=>'M','Н'=>'H','О'=>'O','Р'=>'P','С'=>'C','Т'=>'T','У'=>'Y','Х'=>'X',
    ]);
}

function workspace_fleet_values_validated(string $kind,array $values,array $previous=[]): array {
    if ($kind==='fleet-drivers') {
        $surname=workspace_unload_text($values['A']??'',65);
        $given=workspace_unload_text($values['B']??'',45);
        $patronymic=workspace_unload_text($values['C']??'',45);
        $phone=workspace_phone_storage($values['D']??'',$previous['D']??null);
        $additionalPhone=workspace_phone_storage($values['E']??'',$previous['E']??null);
        if ($surname==='' || $given==='') {
            throw new ApiError('invalid_driver','Укажите фамилию и имя водителя.',400,['field'=>$surname==='' ? 'A' : 'B']);
        }
        foreach (['A'=>$surname,'B'=>$given,'C'=>$patronymic] as $field=>$part) {
            if ($part!=='' && !preg_match("/^\p{L}[\p{L}\p{M}'’ -]*$/uD",$part)) {
                throw new ApiError('invalid_driver','В полях ФИО допустимы буквы, пробелы и дефисы.',400,['field'=>$field]);
            }
        }
        $name=implode(' ',array_filter([$surname,$given,$patronymic],'strlen'));
        return ['name'=>$name,'key'=>vitrine_catalog_key($name),'profile'=>[$surname,$given,$patronymic,$phone,$additionalPhone],
            'values'=>['A'=>$surname,'B'=>$given,'C'=>$patronymic,'D'=>$phone,'E'=>$additionalPhone]];
    }
    $plate=mb_strtoupper(workspace_unload_text(workspace_fleet_plate_reorder($values['A']??''),28));
    $key=workspace_fleet_plate_key($plate);
    if (!preg_match('/^(?=[\p{L}\d]{4,14}$)(?=.*\d)(?=.*\p{L})[\p{L}\d]+$/uD',$key)) {
        throw new ApiError('invalid_vehicle','Укажите один госномер с буквами и цифрами.');
    }
    if (workspace_fleet_trailer_key($plate)) throw new ApiError('invalid_vehicle','Госномер полуприцепа укажите в отдельном столбце.');
    $trailer=workspace_fleet_trailer_values($values);
    $brand=mb_strtoupper(workspace_unload_text($values['B']??'',160));
    $type=workspace_unload_text($values['C']??'',100);
    $driverValues=[];
    foreach (array_combine(['A','B','C','D','E'],array_keys(workspace_fleet_driver_columns())) as $target=>$column) {
        $driverValues[$target]=$values[$column]??'';
    }
    $driver=array_filter($driverValues,'strlen') ? workspace_fleet_values_validated('fleet-drivers',$driverValues,['D'=>$previous['G']??null,'E'=>$previous['Q']??null]) : null;
    return ['name'=>$plate,'key'=>$key,'profile'=>[$brand,$type],
        'driver'=>$driver,'trailer'=>$trailer,'values'=>['B'=>$brand,'A'=>$plate,'C'=>$type,'I'=>$trailer['brand'],'H'=>$trailer['plate']]+
            array_combine(array_keys(workspace_fleet_driver_columns()),array_values($driver['values']??$driverValues))];
}

function workspace_fleet_resolve_driver(?array $driver,?int $previous): ?array {
    if (!$driver) return null;
    $catalog=workspace_fleet_catalog('fleet-drivers');
    workspace_require('catalog',(string)$catalog,'view');
    $entry=wquery('SELECT e.id,e.active,e.revision,p.surname,p.given_name,p.patronymic,p.phone,p.additional_phone FROM catalog_entries e
        JOIN fleet_driver_profiles p ON p.entry_id=e.id WHERE e.catalog_id=? AND e.normalized=?
        AND NOT EXISTS (SELECT 1 FROM workspace_meta m WHERE m.key=CONCAT(\'catalog_deleted_client_\',e.id))
        FOR UPDATE',
        [$catalog,$driver['key']])->fetch();
    if (!$entry) return workspace_fleet_write('fleet-drivers',$catalog,$driver['values']);
    if (!$entry['active']) throw new ApiError('inactive_driver','Водитель находится в архиве.');
    $id=(int)$entry['id'];
    $known=workspace_fleet_values('fleet-drivers',$entry,false);
    $next=$known;
    foreach (['D','E'] as $column) {
        $value=$driver['values'][$column];
        if ($id===$previous || $value!=='') $next[$column]=$value;
    }
    return $next===$known ? ['id'=>$id,'values'=>$known]
        : workspace_fleet_write('fleet-drivers',$catalog,$next,$id,(int)$entry['revision']);
}

function workspace_fleet_write(string $kind,int $catalogId,array $values,?int $id=null,?int $revision=null): array {
    if ($catalogId!==workspace_fleet_catalog($kind)) throw new ApiError('not_found','Справочник не найден.',404);
    workspace_require('catalog',(string)$catalogId,'edit');
    return workspace_fleet_write_entry($kind,$catalogId,$values,$id,$revision);
}

function workspace_fleet_write_entry(string $kind,int $catalogId,array $values,?int $id=null,?int $revision=null): array {
    $old=$id ? (workspace_fleet_entries($kind,$catalogId)[$id]??null) : null;
    if ($id && (!$old || !$old['active'] || (int)$old['revision']!==$revision)) workspace_directory_conflict();
    $before=$old ? workspace_fleet_values($kind,$old,false) : null;
    $next=workspace_fleet_values_validated($kind,$values,$before??[]);
    if ($old && $before===$next['values']) return ['id'=>$id,'revision'=>$revision,'values'=>$before];
    try {
        if ($kind==='fleet-vehicles') {
            $driverColumns=workspace_fleet_driver_columns();
            $driverChanged=array_intersect_key($next['values'],$driverColumns)!==array_intersect_key($before??[],$driverColumns);
            $previousDriver=isset($old['driver_id']) ? (int)$old['driver_id'] : null;
            if ($driverChanged && ($previousDriver || $next['driver'])) {
                workspace_require('catalog',(string)workspace_fleet_catalog('fleet-drivers'),'view');
            }
            $driver=$driverChanged ? workspace_fleet_resolve_driver($next['driver'],$previousDriver) : null;
            $next['profile'][]=$driverChanged ? ($driver['id']??null) : $previousDriver;
            if ($driver) {
                $next['values']=array_replace($next['values'],
                    array_combine(array_keys(workspace_fleet_driver_columns()),array_values($driver['values'])));
            }
        }
        $rev=$old ? $revision+1 : 1;
        $sameName=$old && $kind==='fleet-drivers' && array_intersect_key($before,array_flip(['A','B','C']))===
            array_intersect_key($next['values'],array_flip(['A','B','C']));
        if ($kind==='fleet-drivers' && !$sameName) {
            // A deleted driver keeps its own ID and profile. Only its unique name key is released.
            wquery("UPDATE catalog_entries e SET e.normalized=CONCAT('#deleted-driver:',e.id)
                WHERE e.catalog_id=? AND e.normalized=? AND e.active=FALSE
                AND EXISTS (SELECT 1 FROM workspace_meta m WHERE m.key=CONCAT('catalog_deleted_client_',e.id))",
                [$catalogId,$next['key']]);
        }
        if ($old) {
            wquery('UPDATE catalog_entries SET name=?,normalized=?,revision=? WHERE id=?',
                [$sameName?$old['name']:$next['name'],$sameName?$old['normalized']:$next['key'],$rev,$id]);
        } else {
            wquery('INSERT INTO catalog_entries(catalog_id,name,normalized) VALUES(?,?,?)',[$catalogId,$next['name'],$next['key']]);
            $id=(int)workspace_db()->lastInsertId();
        }
        $sql=$kind==='fleet-drivers'
            ? 'INSERT INTO fleet_driver_profiles(entry_id,surname,given_name,patronymic,phone,additional_phone) VALUES(?,?,?,?,?,?)
                ON DUPLICATE KEY UPDATE surname=VALUES(surname),given_name=VALUES(given_name),patronymic=VALUES(patronymic),
                    phone=VALUES(phone),additional_phone=VALUES(additional_phone)'
            : 'INSERT INTO fleet_vehicle_profiles(entry_id,brand,vehicle_type,driver_id) VALUES(?,?,?,?)
                ON DUPLICATE KEY UPDATE brand=VALUES(brand),vehicle_type=VALUES(vehicle_type),driver_id=VALUES(driver_id)';
        wquery($sql,[$id,...$next['profile']]);
        if ($kind==='fleet-vehicles' && ($next['values']['H']!==($before['H']??'') || $next['values']['I']!==($before['I']??''))) {
            workspace_fleet_write_trailer($id,$next['trailer']);
        }
        workspace_audit(['category'=>'catalog','label'=>$kind==='fleet-drivers'?'Водители':'Автотранспорт',
            'before'=>$old?['id'=>$id]+$before:null,'after'=>['id'=>$id]+$next['values'],'action'=>$old?'edit':'create']);
        $event=['catalogId'=>$catalogId,'id'=>$id,'name'=>$next['name'],
            'beforeName'=>$old['name']??null,'active'=>true,'revision'=>$rev];
        if ($kind==='fleet-drivers') {
            $event['kind']=$kind;
            if (($before['D']??'')!==$next['values']['D'] || ($before['E']??'')!==$next['values']['E']) {
                $event['driverPhonesChanged']=true;
            }
        }
        workspace_event('catalog.changed',$event);
        return ['id'=>$id,'revision'=>$rev,'values'=>$next['values']];
    } catch (PDOException $error) {
        if ($error->getCode()==='23000') throw new ApiError('duplicate_catalog','Такая запись уже есть в справочнике.',409);
        throw $error;
    }
}

function workspace_fleet_save(string $kind,int $catalogId,array $values,?int $id=null,?int $revision=null,?array $birth=null): array {
    return workspace_transaction(static function() use ($kind,$catalogId,$values,$id,$revision,$birth) {
        if ($birth!==null) {
            $previousDriver=workspace_fleet_driver_id($id);
            $previousDocuments=workspace_fleet_documents($previousDriver);
            if ($birth['revision']!==(int)$previousDocuments['revision']) workspace_directory_conflict();
            $newBirth=workspace_fleet_validate_documents($previousDocuments,['P'=>$birth['value']])['birth_date'];
        }
        $result=workspace_fleet_write($kind,$catalogId,$values,$id,$revision);
        if ($birth!==null && $newBirth!==$previousDocuments['birth_date']) {
            $driver=workspace_fleet_driver_id($id);
            if (!$driver && $newBirth!==null) throw new ApiError('missing_driver','Сначала укажите фамилию и имя водителя.');
            if ($driver && ($driver===$previousDriver || $newBirth!==null)) {
                $documents=$driver===$previousDriver ? $previousDocuments : workspace_fleet_documents($driver);
                workspace_fleet_store_documents($driver,$documents,array_replace($documents,['birth_date'=>$newBirth]));
            }
        }

        $result['values']=workspace_fleet_display_values($kind,$result['values']);
        return $result;
    });
}

function workspace_fleet_driver_id(int $vehicle): int {
    return (int)wquery('SELECT driver_id FROM fleet_vehicle_profiles WHERE entry_id=?',[$vehicle])->fetchColumn();
}

function workspace_fleet_driver_phones(int $driver): string {
    return workspace_fleet_driver_phone_values($driver ? [$driver] : [])[$driver]??'';
}

function workspace_fleet_driver_phone_values(array $ids): array {
    if (!$ids) return [];
    $values=[];
    $slots=implode(',',array_fill(0,count($ids),'?'));
    foreach (wquery("SELECT entry_id,phone,additional_phone FROM fleet_driver_profiles WHERE entry_id IN ($slots)",$ids) as $profile) {
        $values[(int)$profile['entry_id']]=workspace_fleet_driver_phone_display($profile['phone'],$profile['additional_phone']);
    }
    return $values;
}

function workspace_fleet_driver_phone_display(string $phone,string $additional): string {
    $phones=array_map('workspace_phone_display',workspace_fleet_phone_pair($phone,$additional));
    return implode(', ',array_unique(array_filter($phones,'strlen')));
}

function workspace_fleet_assert_unused(string $kind,array $entry): void {
    $trips=(int)wquery('SELECT COUNT(*) FROM fleet_trip_origins WHERE entry_id=?',[$entry['id']])->fetchColumn();
    if ($trips) throw new ApiError('entry_in_use','Запись используется в рейсах — '.$trips.'.',409);
    if ($kind==='fleet-drivers') {
        $vehicles=(int)wquery('SELECT COUNT(*) FROM fleet_vehicle_profiles p JOIN catalog_entries e ON e.id=p.entry_id
            WHERE p.driver_id=? AND e.active=TRUE',[$entry['id']])->fetchColumn();
        if ($vehicles) throw new ApiError('entry_in_use','Водитель закреплён за машинами — '.$vehicles.'.',409);
    }
}
