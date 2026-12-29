<?php
declare(strict_types=1);

function workspace_fleet_trailer_key(string $plate): string {
    // Keep the existing classification of standalone trailer entries.
    $key=workspace_fleet_plate_key($plate);
    return preg_match('/^[ABEKMHOPCTYX]{2}[0-9]{6,7}$/D',$key) ? $key : '';
}

function workspace_fleet_plate_format(string $plate,bool $trailer=false): ?string {
    $value=workspace_fleet_plate_compact($plate);
    $russian='[АВЕКМНОРСТУХABEKMHOPCTYX]';
    $belarusian='[АВЕІКМНОРСТХABEIKMHOPCTX]';
    $patterns=$trailer ? [
        "/^({$russian}{2}[0-9]{4})([0-9]{2,3})$/uD"=>'$1 $2',
        "/^({$belarusian})([0-9]{4})({$belarusian})([0-9])$/uD"=>'$1 $2 $3-$4',
    ] : [
        "/^({$russian})([0-9]{3})({$russian}{2})([0-9]{2,3})$/uD"=>'$1 $2 $3 $4',
    ];
    $patterns += [
        "/^({$belarusian}{2})([0-9]{4})([0-9])$/uD"=>'$1 $2-$3',
        "/^([0-9]{4})({$belarusian}{2})([0-9])$/uD"=>'$1 $2-$3',
    ];
    foreach ($patterns as $pattern=>$format) {
        if (preg_match($pattern,$value)) return preg_replace($pattern,$format,$value);
    }
    $key=workspace_fleet_plate_key($plate);
    $kazakh=$trailer ? '/^([0-9]{2})([A-Z]{3})([0-9]{2})$/D' : '/^([0-9]{3})([A-Z]{2,3})([0-9]{2})$/D';
    return preg_match($kazakh,$key,$parts) ? implode(' ',array_slice($parts,1)) : null;
}

function workspace_fleet_trailer_profile_key(string $plate): string {
    return workspace_fleet_plate_format($plate,true)!==null ? workspace_fleet_plate_key($plate) : '';
}

function workspace_fleet_trailer_values(array $values): array {
    $plate=mb_strtoupper(workspace_unload_text(workspace_fleet_plate_reorder($values['H']??''),28));
    $brand=mb_strtoupper(workspace_unload_text($values['I']??'',160));
    $key=workspace_fleet_trailer_profile_key($plate);
    if (($plate!=='' || $brand!=='') && $key==='') {
        throw new ApiError('invalid_trailer','Проверьте госномер полуприцепа. Например: АА1234 77, А 1234 В-7 или 24 ANM 01.');
    }
    return ['key'=>$key,'plate'=>$plate,'brand'=>$brand];
}

function workspace_fleet_write_trailer(int $vehicle,array $trailer): void {
    if (!$trailer['key']) {
        wquery('DELETE FROM fleet_vehicle_trailers WHERE vehicle_id=?',[$vehicle]);
        return;
    }
    wquery('INSERT INTO fleet_trailer_profiles(plate_key,plate,brand) VALUES(?,?,?)
        ON DUPLICATE KEY UPDATE plate=VALUES(plate),brand=VALUES(brand)',
        [$trailer['key'],$trailer['plate'],$trailer['brand']]);
    wquery('INSERT INTO fleet_vehicle_trailers(vehicle_id,trailer_key) VALUES(?,?)
        ON DUPLICATE KEY UPDATE trailer_key=VALUES(trailer_key)',[$vehicle,$trailer['key']]);
}

function workspace_fleet_trip_vehicle_label(string $tractor,?string $trailer): string {
    $tractor=workspace_fleet_plate_format($tractor)??$tractor;
    return $trailer ? $tractor.' / '.(workspace_fleet_plate_format($trailer,true)??$trailer) : $tractor;
}

function workspace_fleet_trip_vehicle_key(string $value): string {
    [$tractor,$trailer]=array_pad(explode(' / ',$value,2),2,'');
    return workspace_fleet_plate_key($trailer!=='' && !workspace_fleet_trailer_profile_key($trailer) ? $value : $tractor);
}

function workspace_fleet_retired_kind(string $kind): bool {
    return in_array($kind,['fleet-vehicles','transport'],true)
        || (in_array($kind,['drivers-detailed','drivers-legacy'],true)
            && workspace_fleet_catalog('fleet-drivers')>0);
}

function workspace_fleet_edit_groups(): array {
    return [
        'Транспорт'=>['B','A','I','H'],
        'Водитель'=>[...array_keys(workspace_fleet_driver_columns()),'P'],
        'Паспорт'=>['J','N','O'],
        'Водительское удостоверение'=>['K','L','M'],
    ];
}

function workspace_fleet_edit_values(array $body): array {
    $column=$body['column'];
    $values=$body['fleetGroup']??$body['fleetDriver']??null;
    if ($values===null) return [$column=>$body['value']];
    foreach (workspace_fleet_edit_groups() as $columns) {
        if (!in_array($column,$columns,true)) continue;
        if (is_array($values) && isset($values[$column]) && !array_diff(array_keys($values),$columns)
            && !array_filter($values,static fn($value): bool=>!is_string($value))) {
            return $values;
        }
    }
    throw new ApiError('invalid_edit','Проверьте поля группы.');
}

function workspace_fleet_document_labels(): array {
    return ['P'=>'Дата рождения','J'=>'Серия и номер паспорта','N'=>'Кем выдан паспорт','O'=>'Дата выдачи паспорта',
        'K'=>'Серия и номер ВУ','L'=>'Дата выдачи ВУ','M'=>'ВУ действует до'];
}

const WORKSPACE_DRIVER_DIRECTORY_REQUIRED_FIELDS = [
    'A'=>'Фамилия',
    'B'=>'Имя',
    'C'=>'Отчество',
    'G'=>'Серия и номер паспорта',
    'I'=>'Дата выдачи паспорта',
    'J'=>'Код подразделения',
    'H'=>'Кем выдан паспорт',
    'K'=>'Серия и номер ВУ',
    'L'=>'Дата выдачи ВУ',
];

function workspace_driver_directory_fields(): array {
    return [
        'F'=>['Дата рождения','birth_date'],
        'G'=>['Серия и номер паспорта','passport_number'],
        'H'=>['Кем выдан паспорт','passport_issuer'],
        'I'=>['Дата выдачи паспорта','passport_issued'],
        'J'=>['Код подразделения','passportDepartment'],
        'K'=>['Серия и номер ВУ','license_number'],
        'L'=>['Дата выдачи ВУ','license_issued'],
        'M'=>['ВУ действует до','license_expires'],
        'N'=>['ИНН','inn'],
    ];
}

function workspace_driver_directory_requisites(array $ids): array {
    return array_map(static fn(array $document): array=>$document['values'],workspace_driver_directory_documents($ids));
}

/** Load the displayed documents and their shared edit revision in one query. */
function workspace_driver_directory_documents(array $ids): array {
    if (!$ids) return [];
    $slots=implode(',',array_fill(0,count($ids),'?'));
    $source=wquery("SELECT e.id,d.revision,d.birth_date,d.passport_number,d.passport_issuer,d.passport_issued,
        d.license_number,d.license_issued,d.license_expires,m.value AS imported
        FROM catalog_entries e LEFT JOIN fleet_driver_documents d ON d.driver_id=e.id
        LEFT JOIN workspace_meta m ON m.`key`=CONCAT('driver_import_details_',e.id)
        WHERE e.id IN ($slots)",$ids)->fetchAll();
    $documents=[];
    foreach ($source as $driver) {
        $imported=json_decode($driver['imported']??'{}',true)??[];
        $documents[(int)$driver['id']]=['values'=>workspace_driver_directory_document_values($driver,$imported),
            'revision'=>(int)($driver['revision']??0)];
    }
    return $documents;
}

function workspace_driver_directory_document_values(array $documents,array $imported): array {
    $values=[];
    foreach (workspace_driver_directory_fields() as $column=>[, $field]) {
        $value=(string)($documents[$field]??$imported[$field]??'');
        if ($value!=='' && in_array($column,['F','I','L','M'],true)) {
            $value=implode('.',array_reverse(explode('-',$value)));
        }
        if ($field==='passport_number') $value=workspace_fleet_passport_format($value)??$value;
        $values[$column]=$value;
    }
    return $values;
}

function workspace_driver_directory_document_columns(): array {
    return ['F'=>'P','G'=>'J','H'=>'N','I'=>'O','K'=>'K','L'=>'L','M'=>'M'];
}

function workspace_driver_directory_document_hash(int $catalog,int $driver): string {
    return hash('sha256',"driver-directory-documents:$catalog:$driver");
}

function workspace_driver_directory_document_edit(int $catalog,array $body,bool $pasteCheck): array {
    return workspace_transaction(static function() use ($catalog,$body,$pasteCheck): array {
        $driver=$body['row'];
        $column=$body['column'];
        if (!wquery('SELECT id FROM catalog_entries WHERE id=? AND catalog_id=? AND active=TRUE',[$driver,$catalog])->fetchColumn()) {
            throw new ApiError('not_found','Запись не найдена.',404);
        }
        $previous=workspace_fleet_documents($driver);
        $baseHash=workspace_driver_directory_document_hash($catalog,$driver);
        if (!$pasteCheck && (($body['baseHash']??null)!==$baseHash || ($body['revision']??null)!==(int)$previous['revision'])) {
            workspace_directory_conflict();
        }

        $saved=workspace_driver_directory_save_documents($driver,$previous,[$column=>$body['value']],$pasteCheck);
        if ($pasteCheck) return ['accepted'=>true];

        $values=workspace_driver_directory_requisites([$driver])[$driver];
        if ((int)$saved['revision']!==(int)$previous['revision']) workspace_event('directory.changed',['key'=>$catalog]);
        $document=['values'=>$values,'revision'=>(int)$saved['revision'],'baseHash'=>$baseHash,'readOnly'=>''];
        return ['value'=>$values[$column],'original'=>$values[$column],'baseHash'=>$baseHash,'revision'=>$document['revision'],
            'edited'=>false,'fleetDocumentEdit'=>true,'fleetDocuments'=>$document];
    });
}

/** Save the documents and imported requisites together inside the caller's transaction. */
function workspace_driver_directory_save_documents(int $driver,array $previous,array $values,bool $validateOnly=false): array {
    $key='driver_import_details_'.$driver;
    $imported=json_decode(wquery('SELECT value FROM workspace_meta WHERE `key`=?',[$key])->fetchColumn()?:'{}',true)??[];
    $requisites=$imported;
    $documentValues=[];
    $fields=workspace_driver_directory_fields();
    $columns=workspace_driver_directory_document_columns();
    $visiblePrevious=$previous;
    foreach ($values as $column=>$value) {
        [, $field]=$fields[$column];
        if (isset($columns[$column])) {
            $documentValues[$columns[$column]]=$value;
            if (($previous['driver_id']??null)===null) $visiblePrevious[$field]=$imported[$field]??$previous[$field];
            continue;
        }
        $value=$column==='J' ? workspace_fleet_passport_department($value) : workspace_fleet_driver_inn($value);
        if ($value==='') unset($requisites[$field]);
        else $requisites[$field]=$value;
    }
    $next=$previous;
    if ($documentValues) {
        $validated=workspace_fleet_validate_documents($visiblePrevious,$documentValues,inputNames:array_flip($columns));
        foreach (array_keys($documentValues) as $column) {
            $field=workspace_fleet_document_fields()[$column];
            $next[$field]=$validated[$field];
            if ($next[$field]===null || $next[$field]==='') unset($requisites[$field]);
        }
    }
    if ($validateOnly) return $previous;

    $requisitesChanged=$requisites!==$imported;
    if (($previous['driver_id']??null)===null && ($previous!==$next || $requisitesChanged)) {
        // Other imported text is still visible once non-null document columns exist.
        foreach (workspace_fleet_document_text_limits() as $field=>$limit) {
            if ($next[$field]===$previous[$field] && is_string($requisites[$field]??null)
                && mb_strlen($requisites[$field])<=$limit) {
                $next[$field]=$requisites[$field];
            }
        }
    }
    if ($requisitesChanged) {
        wquery('INSERT INTO workspace_meta(`key`,value) VALUES (?,?) ON DUPLICATE KEY UPDATE value=VALUES(value)',
            [$key,wjson((object)$requisites)]);
    }
    return workspace_fleet_store_documents($driver,$previous,$next,$requisitesChanged);
}

function workspace_fleet_passport_department(string $value): string {
    $value=trim($value);
    if ($value==='') return '';
    if (!preg_match('/^([0-9]{3})[ -]?([0-9]{3})$/D',$value,$parts)) {
        throw new ApiError('invalid_documents','Введите код подразделения из шести цифр.',400,['field'=>'J']);
    }
    return $parts[1].'-'.$parts[2];
}

function workspace_fleet_driver_inn(string $value): string {
    $value=trim($value);
    if ($value!=='' && !preg_match('/^[0-9]{12}$/D',$value)) {
        throw new ApiError('invalid_inn','ИНН водителя должен содержать 12 цифр.',400,['field'=>'N']);
    }
    return $value;
}

/** Create a driver and their requisites inside the caller's transaction. */
function workspace_fleet_create_driver_from_trip(int $catalogId,array $values): array {
    $profile=array_fill_keys(['A','B','C','D','E'],true);
    $documents=workspace_driver_directory_document_columns();
    $fields=$profile+workspace_driver_directory_fields();
    if (array_diff_key($values,$fields) || array_filter($values,static fn($value): bool=>!is_string($value))) {
        throw new ApiError('invalid_driver','Проверьте поля водителя.');
    }
    $documentValues=[];
    foreach ($documents as $column=>$documentColumn) {
        $value=trim($values[$column]??'');
        if ($value!=='') $documentValues[$documentColumn]=$value;
    }
    $department=workspace_fleet_passport_department($values['J']??'');
    $inn=workspace_fleet_driver_inn($values['N']??'');
    $previous=workspace_fleet_documents(0);
    $next=workspace_fleet_validate_documents($previous,$documentValues,inputNames:array_flip($documents));
    $saved=workspace_fleet_write_entry('fleet-drivers',$catalogId,array_intersect_key($values,$profile));
    workspace_fleet_store_documents($saved['id'],$previous,$next);
    $requisites=array_filter(['passportDepartment'=>$department,'inn'=>$inn],'strlen');
    if ($requisites) {
        wquery('INSERT INTO workspace_meta(`key`,value) VALUES (?,?)',
            ['driver_import_details_'.$saved['id'],wjson($requisites)]);
    }
    return $saved;
}

function workspace_fleet_document_fields(): array {
    return ['J'=>'passport_number','N'=>'passport_issuer','O'=>'passport_issued','P'=>'birth_date',
        'K'=>'license_number','L'=>'license_issued','M'=>'license_expires'];
}

function workspace_fleet_document_text_limits(): array {
    return ['passport_number'=>50,'passport_issuer'=>400,'license_number'=>80];
}

function workspace_fleet_passport_format_hint(): string {
    return 'Введите 9 или 10 цифр, одну букву и 8 цифр либо две буквы и 7 цифр. Можно вставить TJK и 9 цифр. Сохранится номер без кода страны.';
}

function workspace_fleet_passport_format(string $value,bool $allowCountryCode=false): ?string {
    $key=preg_replace('/[\s-]+/u','',mb_strtoupper(trim($value)));
    if ($key==='') return '';
    if ($allowCountryCode && preg_match('/^TJK([0-9]{9})$/D',$key,$parts)) return $parts[1];
    if (preg_match('/^([0-9]{2})([0-9]{2})([0-9]{6})$/D',$key,$parts)) return "$parts[1] $parts[2] $parts[3]";
    if (preg_match('/^(\p{L}{2})([0-9]{7})$/uD',$key,$parts)) return "$parts[1] $parts[2]";
    return preg_match('/^(?:[0-9]{9}|\p{L}[0-9]{8})$/uD',$key) ? $key : null;
}

function workspace_fleet_document_target(int $vehicle): array {
    $target=wquery('SELECT p.driver_id,d.name,e.active FROM fleet_vehicle_profiles p
        JOIN catalog_entries e ON e.id=p.entry_id JOIN catalog_entries d ON d.id=p.driver_id
        WHERE p.entry_id=? AND e.catalog_id=? AND NOT EXISTS (
            SELECT 1 FROM workspace_meta m WHERE m.key=CONCAT(\'catalog_deleted_client_\',e.id))',
            [$vehicle,workspace_fleet_catalog('fleet-vehicles')])->fetch();
    if (!$target) throw new ApiError('missing_driver','Сначала укажите водителя в строке машины.',404);
    return $target;
}

function workspace_fleet_documents(int|array|null $driver=null): array {
    $fields=workspace_fleet_document_fields();
    $sql='SELECT driver_id,revision,'.implode(',',$fields).' FROM fleet_driver_documents';
    if ($driver===null) return array_column(wquery($sql)->fetchAll(),null,'driver_id');
    if (is_array($driver)) {
        if (!$driver) return [];
        $slots=implode(',',array_fill(0,count($driver),'?'));
        return array_column(wquery("$sql WHERE driver_id IN ($slots)",$driver)->fetchAll(),null,'driver_id');
    }
    return wquery($sql.' WHERE driver_id=?',[$driver])->fetch()
        ?: ['revision'=>0]+array_fill_keys(array_keys(workspace_fleet_document_text_limits()),'')+array_fill_keys($fields,null);
}

function workspace_fleet_document_state(int $vehicle,int $driver,bool $editable,?array $data=null): array {
    $data??=$driver ? workspace_fleet_documents($driver) : [];
    $values=[];
    $textLimits=workspace_fleet_document_text_limits();
    foreach (workspace_fleet_document_fields() as $column=>$field) {
        $value=(string)($data[$field]??'');
        if ($field==='passport_number') $value=workspace_fleet_passport_format($value)??$value;
        $values[$column]=!isset($textLimits[$field]) && $value!=='' ? implode('.',array_reverse(explode('-',$value))) : $value;
    }
    return ['values'=>$values,'revision'=>(int)($data['revision']??0),'baseHash'=>hash('sha256',"fleet-documents:$vehicle:$driver"),
        'readOnly'=>$editable && $driver ? '' : ($driver ? 'Запись доступна только для просмотра.' : 'Сначала укажите водителя.')];
}

function workspace_fleet_document_date(string $value,bool $fullYear=false,array $details=[]): ?string {
    if ($value==='') return null;
    if (preg_match('/^[0-9]{8}$/D',$value)) $value=substr($value,0,2).'.'.substr($value,2,2).'.'.substr($value,4);
    if (preg_match('/^(\d{2})\.(\d{2})\.(\d{2}|\d{4})$/D',$value,$parts)) {
        if ($fullYear && strlen($parts[3])===2) throw new ApiError('invalid_document_date','Укажите год рождения четырьмя цифрами.',400,$details);
        $year=strlen($parts[3])===2 ? '20'.$parts[3] : $parts[3];
        $value=$year.'-'.$parts[2].'-'.$parts[1];
    }
    // The full-year document fields are stored in MySQL DATE columns.
    $minimumYear=WORKSPACE_ENFORCE_DATE_RESTRICTIONS ? 1900 : 1000;
    if (!preg_match('/^(\d{4})-(\d{2})-(\d{2})$/D',$value,$parts)
        || !checkdate((int)$parts[2],(int)$parts[3],(int)$parts[1]) || (int)$parts[1]<$minimumYear) {
        throw new ApiError('invalid_document_date','Проверьте дату. Формат ДД.ММ.ГГГГ.',400,$details);
    }
    return $value;
}

function workspace_fleet_document_cell(array $body,bool $pasteCheck): array {
    $driverCatalog=(string)workspace_fleet_catalog('fleet-drivers');
    workspace_require('catalog',$driverCatalog,'view');
    workspace_require('catalog',$driverCatalog,'edit');
    $vehicle=$body['row'];
    $column=$body['column'];
    $values=workspace_fleet_edit_values($body);
    return workspace_transaction(static function() use ($body,$vehicle,$column,$values,$pasteCheck) {
        $target=workspace_fleet_document_target($vehicle);
        $driver=(int)$target['driver_id'];
        $previous=workspace_fleet_documents($driver);
        $state=workspace_fleet_document_state($vehicle,$driver,(bool)$target['active'],$previous);
        if ($state['readOnly']!=='' || ($body['baseHash']??null)!==$state['baseHash'] || ($body['revision']??null)!==$state['revision']) {
            workspace_directory_conflict();
        }
        $next=workspace_fleet_validate_documents($previous,$values);
        if ($pasteCheck) return ['accepted'=>true];
        $next=workspace_fleet_store_documents($driver,$previous,$next);

        $result=workspace_fleet_document_state($vehicle,$driver,true,$next);
        $shown=$result['values'][$column];
        return ['value'=>$shown,'original'=>$shown,'baseHash'=>$result['baseHash'],'revision'=>$result['revision'],
            'edited'=>false,'fleetDocumentEdit'=>true,'fleetDocuments'=>$result];
    });
}

function workspace_fleet_validate_documents(array $previous,array $values,?string $passportInputName=null,array $inputNames=[]): array {
    $next=$previous;
    $fields=workspace_fleet_document_fields();
    $limits=workspace_fleet_document_text_limits();
    if ($passportInputName!==null) $inputNames['J']=$passportInputName;
    foreach ($values as $column=>$value) {
        $details=isset($inputNames[$column]) ? ['field'=>$inputNames[$column]] : [];
        $field=$fields[$column];
        $value=trim($value);
        $limit=$limits[$field]??null;
        if ($limit===null) {
            $next[$field]=workspace_fleet_document_date($value,$field==='birth_date',$details);
            if (WORKSPACE_ENFORCE_DATE_RESTRICTIONS && in_array($field,['passport_issued','birth_date'],true)
                && $next[$field]!==null && $next[$field]>date('Y-m-d')) {
                throw new ApiError('invalid_document_date','Дата не может быть позже сегодняшнего дня.',400,$details);
            }
        } else {
            if (mb_strlen($value)>$limit || preg_match('/[\x00-\x1F]/u',$value)) {
                throw new ApiError('invalid_documents','Проверьте длину и формат данных документов.',400,$details);
            }
            if ($field==='passport_number') {
                $original=(string)($previous[$field]??'');
                $normalized=workspace_fleet_passport_format($value,allowCountryCode:true);
                if ($value===(workspace_fleet_passport_format($original)??$original)) $value=$original;
                elseif ($normalized!==null) $value=$normalized;
                else throw new ApiError('invalid_documents',workspace_fleet_passport_format_hint(),400,$details);
            }
            $next[$field]=$value;
        }
    }
    if (WORKSPACE_ENFORCE_DATE_RESTRICTIONS && $next['license_issued']!==null && $next['license_expires']!==null
        && $next['license_expires']<$next['license_issued']) {
        $column=isset($values['M']) ? 'M' : 'L';
        $details=isset($inputNames[$column]) ? ['field'=>$inputNames[$column]] : [];
        throw new ApiError('invalid_document_date','Дата окончания ВУ должна быть после даты выдачи.',400,$details);
    }
    return $next;
}

function workspace_fleet_store_documents(int $driver,array $previous,array $next,bool $requisitesChanged=false): array {
    if ($previous===$next && !$requisitesChanged) return $next;
    $next['revision']=(int)$previous['revision']+1;
    $columns=['revision',...array_values(workspace_fleet_document_fields())];
    $placeholders=implode(',',array_fill(0,count($columns)+1,'?'));
    $updates=implode(',',array_map(static fn(string $name): string=>$name.'=VALUES('.$name.')',$columns));
    wquery('INSERT INTO fleet_driver_documents(driver_id,'.implode(',',$columns).")
        VALUES($placeholders) ON DUPLICATE KEY UPDATE $updates",
        [$driver,...array_map(static fn(string $name): mixed=>$next[$name],$columns)]);
    workspace_audit(['category'=>'catalog','label'=>'Документы водителя','action'=>'edit',
        'after'=>['driverId'=>$driver,'revision'=>$next['revision']]]);
    workspace_event('fleet.driver_documents.changed',['driverId'=>$driver]);
    return $next;
}
