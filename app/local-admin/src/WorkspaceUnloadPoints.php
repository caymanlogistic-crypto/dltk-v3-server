<?php
declare(strict_types=1);

function workspace_unload_catalog_id(): int {
    return (int)wquery("SELECT c.id FROM catalogs c JOIN catalog_bindings b ON c.id=b.catalog_id
        JOIN table_definitions t ON t.id=b.table_id
        WHERE t.slug='vyvoz' AND b.field_key='K' AND c.kind='unload-points' ORDER BY c.id LIMIT 1")->fetchColumn();
}

function workspace_unload_review_ids(int $catalogId): array {
    return array_fill_keys(workspace_client_catalog_metadata('unload_points_review_'.$catalogId),true);
}

function workspace_unload_points(int $catalogId,?int $clientId=null): array {
    $filter=$clientId===null ? '' : ' AND p.client_id=?';
    $args=$clientId===null ? [$catalogId] : [$catalogId,$clientId];
    $rows = wquery("SELECT e.id,e.name,e.active,e.revision,e.color,p.client_id,
        COALESCE(client.name,p.client_label) AS client,client.active AS client_active,p.address,p.schedule,p.instruction,
        contact.id AS primary_contact_id,contact.name AS contact_name,contact.phone,contact.phone_extension,contact.email,contact.original,
        (SELECT COUNT(*) FROM unload_point_contacts c WHERE c.entry_id=e.id) AS contact_count
        FROM catalog_entries e JOIN unload_points p ON p.entry_id=e.id
        LEFT JOIN catalog_entries client ON client.id=p.client_id
        LEFT JOIN unload_point_contacts contact ON contact.entry_id=e.id AND contact.is_primary=TRUE
        WHERE e.catalog_id=? AND NOT EXISTS (SELECT 1 FROM workspace_meta WHERE `key`=CONCAT('catalog_deleted_client_',e.id))".
        $filter." ORDER BY COALESCE(client.name,p.client_label),p.address,e.id",$args)->fetchAll();
    $review=workspace_unload_review_ids($catalogId);
    foreach ($rows as &$row) $row['review_required']=isset($review[$row['id']]);
    unset($row);
    return array_column($rows,null,'id');
}

// Search reads stored trips, including previously chosen inactive points. Eligibility
// for new selections, directory ordering and colors are irrelevant to the K/L text.
function workspace_trip_search_unload_points(int $catalogId,bool $includeContacts): array {
    $fields=$join='';
    if ($includeContacts) {
        $fields=",contact.name AS contact_name,contact.phone,contact.phone_extension,contact.email,contact.original,
            (SELECT COUNT(*) FROM unload_point_contacts c WHERE c.entry_id=e.id) AS contact_count";
        $join="LEFT JOIN unload_point_contacts contact ON contact.entry_id=e.id AND contact.is_primary=TRUE";
    }
    $rows=wquery("SELECT e.id,p.address$fields
        FROM catalog_entries e JOIN unload_points p ON p.entry_id=e.id
        $join
        WHERE e.catalog_id=? AND NOT EXISTS (SELECT 1 FROM workspace_meta WHERE `key`=CONCAT('catalog_deleted_client_',e.id))",[$catalogId])->fetchAll();
    return array_column($rows,null,'id');
}

function workspace_trip_unload_point_id(mixed $raw): ?int {
    if (!is_int($raw) && !is_string($raw)) return null;
    $id=(int)$raw;
    return $id>0 && (string)$id===(string)$raw ? $id : null;
}

// A row can refer to an older point even after its client or available choices change.
function workspace_trip_unload_point_ids(array $records,array $refs): array {
    $ids=[];
    foreach ($records as $record) {
        $id=$refs[(int)$record['id']]['K']['id']??null;
        if ($id) $ids[$id]=true;
        $values=json_decode($record['values_json'],true);
        $selections=$values['tripUnloadPoints']??[];
        if (!is_array($selections)) continue;
        foreach ($selections as $selection) {
            $id=workspace_trip_unload_point_id($selection['pointId']??null);
            if ($id!==null) $ids[$id]=true;
        }
    }
    return array_keys($ids);
}

// Without a B binding an edit or a legacy label can still identify a client in the row loop.
function workspace_trip_unload_client_ids(array $records,array $refs): ?array {
    $clients=[];
    foreach ($records as $record) {
        $id=$refs[(int)$record['id']]['B']['id']??null;
        if (!$id) return null;
        $clients[$id]=true;
    }
    return array_keys($clients);
}

// Rows may retain an older address after a client change. Read those points and
// the list for K together, so a concurrent rename cannot split the two views.
// null means all clients, [] means that only selected points are needed.
function workspace_trip_unload_batch(int $catalogId,array $pointIds,?array $clientIds,bool $contacts): array {
    $filters=[];$args=[$catalogId];
    if ($pointIds) {
        $selected='p.entry_id IN ('.implode(',',array_fill(0,count($pointIds),'?')).')';
        $filters[]=$selected;
        array_push($args,...$pointIds);
    }
    if ($clientIds===null) $filters[]='e.active=TRUE';
    elseif ($clientIds) {
        $slots=implode(',',array_fill(0,count($clientIds),'?'));
        $filters[]="(e.active=TRUE AND p.client_id IN ($slots))";
        array_push($args,...$clientIds);
    }
    if (!$filters) return [[],[]];
    $fields=$join='';
    if ($contacts && $pointIds) {
        $fields=",contact.name AS contact_name,contact.phone,contact.phone_extension,contact.email,contact.original,
            IF($selected,(SELECT COUNT(*) FROM unload_point_contacts c WHERE c.entry_id=e.id),0) AS contact_count";
        $join="LEFT JOIN unload_point_contacts contact ON contact.entry_id=e.id AND contact.is_primary=TRUE AND $selected";
        $args=[...$pointIds,...$pointIds,...$args];
    }
    $filter=implode(' OR ',$filters);
    $rows=wquery("SELECT e.id,e.active,e.color,p.client_id,COALESCE(client.name,p.client_label) AS client,p.address $fields
        FROM unload_points p JOIN catalog_entries e ON e.id=p.entry_id
        LEFT JOIN catalog_entries client ON client.id=p.client_id
        $join
        WHERE e.catalog_id=? AND ($filter) AND NOT EXISTS
        (SELECT 1 FROM workspace_meta WHERE `key`=CONCAT('catalog_deleted_client_',e.id))
        ORDER BY COALESCE(client.name,p.client_label),p.address,e.id",$args)->fetchAll();
    $selectedIds=array_fill_keys($pointIds,true);
    $points=[];
    foreach ($rows as $row) if (isset($selectedIds[$row['id']])) $points[$row['id']]=$row;
    if ($clientIds===[] || !$rows) return [$points,[]];
    if ($clientIds!==null) {
        $allowedClients=array_fill_keys($clientIds,true);
        $rows=array_filter($rows,static fn(array $row): bool=>isset($row['client_id'],$allowedClients[$row['client_id']]));
        if (!$rows) return [$points,[]];
    }
    $review=workspace_unload_review_ids($catalogId);
    foreach ($rows as &$row) $row['review_required']=isset($review[$row['id']]);
    unset($row);
    return [$points,workspace_unload_options_by_client($rows,$catalogId)];
}

function workspace_unload_options_by_client(array $points,int $catalogId): array {
    $options=[];
    foreach (workspace_directory_order_entries($points,$catalogId) as $point) {
        if (!$point['active'] || $point['review_required'] || $point['client']==='') continue;
        $client=workspace_unload_client_key($point['client_id']===null?null:(int)$point['client_id'],$point['client']);
        $options[$client][]=$point['address'];
    }
    return $options;
}

function workspace_unload_row_options(array $options,?int $clientId,string $client): array {
    return $options[workspace_unload_client_key($clientId,$client)]??[];
}

function workspace_unload_primary(array $point): string {
    $original=workspace_unload_contact_original($point);
    return $original!=='' ? $original : implode(' · ',array_filter([$point['contact_name']??'',workspace_unload_phone_label($point),$point['email']??''],'strlen'));
}

function workspace_unload_phone_label(array $contact): string {
    $phone=workspace_phone_display((string)$contact['phone']);
    $extension=$contact['phone_extension']??'';
    return $phone!=='' && $extension!=='' ? $phone.' доб. '.$extension : $phone;
}

function workspace_unload_full_phone_pattern(): string {
    $separator='[\p{Zs}\p{Pd}\t().]*';
    return '~(?<![+\p{L}\d])(?:\+?375'.$separator.'[1-4]\d(?:'.$separator.'\d){7}|'.
        '(?:(?:\+?7|8)'.$separator.')?[3489]\d{2}(?:'.$separator.'\d){7}|\+[1-9]\d{6,14})(?![\p{L}\d])~u';
}

function workspace_unload_original_phone(array $contact): ?array {
    $original=(string)$contact['original'];
    $phone=workspace_phone_display((string)$contact['phone']);
    if ($original==='' || $phone==='') return null;
    preg_match_all(workspace_unload_full_phone_pattern(),$original,$matches,PREG_OFFSET_CAPTURE);
    $phones=array_values(array_filter($matches[0],static fn(array $match): bool=>workspace_phone_display($match[0])===$phone));
    if (count($phones)!==1) return null;
    [$number,$offset]=$phones[0];
    $end=$offset+strlen($number);
    $marker='(?:доб(?:авочный)?\.?|ext(?:ension)?\.?|#)\h*[:№-]?\h*';
    preg_match('/^\h*[,;]?\h*(?:\(\h*'.$marker.'(?<wrapped>[0-9]+)\h*\)|'.$marker.'(?<plain>[0-9]+))/iu',
        substr($original,$end),$suffix,PREG_UNMATCHED_AS_NULL);
    return ['end'=>$end,'suffixLength'=>strlen($suffix[0]??''),'extension'=>$suffix['wrapped']??$suffix['plain']??''];
}

function workspace_unload_contact_original(array $contact): string {
    $original=(string)$contact['original'];
    $extension=$contact['phone_extension']??null;
    if ($original==='' || $extension===null) return $original;
    $part=workspace_unload_original_phone($contact);
    if (!$part) return $extension==='' ? $original : $original.' · '.workspace_unload_phone_label($contact);
    $suffix=$extension==='' ? '' : ' доб. '.$extension;
    return substr_replace($original,$suffix,$part['end'],$part['suffixLength']);
}

function workspace_unload_contact_extension_value(array $contact): string {
    if (($contact['phone_extension']??null)!==null) return $contact['phone_extension'];
    $legacy=workspace_unload_original_phone($contact)['extension']??'';
    return strlen($legacy)<=12 ? $legacy : '';
}

function workspace_unload_phone_extension_input(mixed $value): string {
    if (!is_string($value) || !preg_match('/^[0-9]{0,12}$/D',trim($value))) {
        throw new ApiError('phone_extension_format','Введите до 12 цифр в поле «Добавочный».');
    }
    return trim($value);
}

function workspace_unload_additional_phones(array $points): array {
    $pointIds=array_keys(array_filter($points,static fn(array $point): bool=>(int)$point['contact_count']>1));
    $phones=[];
    foreach (array_chunk($pointIds,1000) as $ids) {
        $placeholders=implode(',',array_fill(0,count($ids),'?'));
        $contacts=wquery("SELECT entry_id,phone,phone_extension,original FROM unload_point_contacts
            WHERE entry_id IN ($placeholders) AND is_primary=FALSE AND (phone<>'' OR original<>'') ORDER BY entry_id,id",$ids);
        foreach ($contacts as $contact) {
            $original=workspace_unload_contact_original($contact);
            $numbers=$original==='' ? null : workspace_fleet_phone_list($original);
            $values=$numbers ?: [workspace_unload_contact_line($original) ?: workspace_unload_phone_label($contact)];
            foreach ($values as $value) {
                if ($value!=='') $phones[(int)$contact['entry_id']][]=$value;
            }
        }
    }
    return $phones;
}

function workspace_unload_trip_contact(array $point,array $additionalPhones): string {
    $original=workspace_unload_contact_original($point);
    if ($original!=='') {
        // Directory imports can refresh the original text without changing the structured phone.
        $numbers=workspace_fleet_phone_list($original);
        if (!$additionalPhones && count($numbers??[])<2) return $original;
        $primary=$numbers ?: [workspace_unload_contact_line($original)];
        return implode(', ',array_unique(array_filter([...$primary,...$additionalPhones],'strlen')));
    }
    if (!$additionalPhones) return workspace_unload_primary($point);
    $phones=array_unique(array_filter([workspace_unload_phone_label($point),...$additionalPhones],'strlen'));
    return implode(' · ',array_filter([$point['contact_name'],implode(', ',$phones),$point['email']]));
}

function workspace_unload_contact_preview(string $value): array {
    if ($value==='') return ['label'=>'','count'=>''];
    // Match complete phones inside contact labels without treating route numbers or short extensions as phones.
    $contactText=preg_replace('/[^\s,;·]+@[^\s,;·]+/u',' ',$value);
    preg_match_all(workspace_unload_full_phone_pattern(),$contactText??$value,$phones);
    if (!$phones[0]) return ['label'=>workspace_unload_contact_line($value),'count'=>''];
    $extra=count($phones[0])-1;
    return ['label'=>workspace_phone_display($phones[0][0]),'count'=>$extra ? '+'.$extra.' конт.' : ''];
}

function workspace_trip_unload_input(mixed $input): array {
    if (!is_array($input) || !array_is_list($input) || count($input)>50) {
        throw new ApiError('invalid_unload_points','Проверьте список точек выгрузки. Можно добавить до 50 адресов.');
    }
    foreach ($input as $point) {
        if (!is_array($point) || !is_string($point['address']??null) || trim($point['address'])==='' ||
            mb_strlen($point['address'])>6000 || !is_bool($point['redirected']??null)) {
            throw new ApiError('invalid_unload_points','Выберите адрес для каждой точки выгрузки.');
        }
    }
    return $input;
}

function workspace_trip_unload_view(array $selections,array $points,array $additionalPhones,bool $includeContacts=true): array {
    $details=[];$contactLines=[];$addressLines=[];
    $redirected=false;$hasContact=false;
    foreach ($selections as $selection) {
        $point=$points[workspace_trip_unload_point_id($selection['pointId']??null)??0]??null;
        if (!$point) continue;
        $mark=$selection['redirected'];
        $address=$point['address'];
        $details[]=['address'=>$address,'redirected'=>$mark];
        $addressLines[]=($mark ? 'ПЕРАДР ' : '').$address;
        $contact=$includeContacts ? workspace_unload_trip_contact($point,$additionalPhones[$point['id']]??[]) : '';
        $contactLines[]=$contact;
        $hasContact=$hasContact || $contact!=='';
        $redirected=$redirected || $mark;
    }
    $count=count($details);
    $label=$addressLines[0]??'';
    $address=$label;
    $contact=$contactLines[0]??'';
    if ($count>1) {
        $ending=$count%100>=11 && $count%100<=14 ? 'адресов' : match($count%10) {
            1=>'адрес',2,3,4=>'адреса',default=>'адресов',
        };
        $label=$count.' '.$ending;
        $numbered=static fn(array $lines): string=>implode("\n",array_map(
            static fn(int $i,string $text): string=>($i+1).'. '.($text==='' ? '—' : $text),array_keys($lines),$lines));
        $address=$numbered($addressLines);
        $contact=$hasContact ? $numbered(array_map('workspace_unload_contact_line',$contactLines)) : '';
    }
    $firstPoint=$points[workspace_trip_unload_point_id($selections[0]['pointId']??null)??0]??null;
    return ['details'=>$details,'label'=>$label,'value'=>$address,'contact'=>$contact,'redirected'=>$redirected,
        'pointId'=>$firstPoint ? (int)$firstPoint['id'] : null,'color'=>$redirected ? null : ($firstPoint['color']??null)];
}

function workspace_unload_contact_line(string $value): string {
    return implode(' · ',array_filter(array_map('trim',preg_split('/\R/u',$value)),'strlen'));
}

function workspace_unload_contact_summary(string $primary,int $count): string {
    if ($count===0) return '—';
    return $count===1 ? $primary : $primary.' · +'.($count-1);
}

function workspace_unload_client_key(?int $clientId,string $name): string {
    return $clientId ? 'id:'.$clientId : 'name:'.vitrine_catalog_key($name);
}

function workspace_unload_address_key(?int $clientId,string $name,string $address): string {
    return hash('sha256',workspace_unload_client_key($clientId,$name)."\n".vitrine_catalog_key($address));
}

function workspace_unload_client_entries(): array {
    $catalog=(int)(workspace_client_grid_catalog()['id']??0);
    return $catalog ? wquery('SELECT id,name FROM catalog_entries WHERE catalog_id=? AND active=TRUE ORDER BY name',[$catalog])->fetchAll() : [];
}

function workspace_unload_point_values(array $point): array {
    $palette=array_column(workspace_palette(),'name','fill');
    return ['A'=>$point['client'],'B'=>$point['address'],'D'=>$palette[$point['color']??'']??''];
}

function workspace_unload_draft_fields(array $choices): array {
    return ['A'=>['type'=>'choice','required'=>true,'choices'=>$choices],
        'B'=>['type'=>'text','singleLine'=>false,'required'=>true,'maxLength'=>6000],
        'D'=>['type'=>'choice','choices'=>workspace_directory_palette_options()]];
}

function workspace_unload_text(mixed $value,int $limit,bool $multiline=false): string {
    if (!is_string($value)) throw new ApiError('invalid_unload_field','Проверьте данные точки выгрузки.');
    $text=trim($value);
    if (mb_strlen($text)>$limit || preg_match($multiline?'/[\x00-\x08\x0B\x0C\x0E-\x1F]/u':'/[\x00-\x1F]/u',$text)) {
        throw new ApiError('invalid_unload_field','Проверьте длину и формат данных точки выгрузки.');
    }
    return $text;
}

function workspace_unload_validate_point(array $values,?array $old=null): array {
    $address=workspace_unload_text($values['B']??'',6000,true);
    if ($address==='') throw new ApiError('invalid_unload_address','Укажите адрес выгрузки.');
    $color=$old['color']??null;
    if (array_key_exists('D',$values)) {
        $label=workspace_unload_text($values['D'],80);
        $color=$label==='' ? null : workspace_directory_color($label);
    }
    if ($old) {
        if (array_key_exists('A',$values) && $values['A']!==$old['client']) {
            throw new ApiError('fixed_unload_client','У сохранённой точки нельзя изменить клиента.',409);
        }
        return ['client'=>$old['client'],'client_id'=>$old['client_id'],'address'=>$address,'color'=>$color];
    }
    $name=workspace_unload_text($values['A']??'',160);
    foreach (workspace_unload_client_entries() as $client) {
        if ($name===$client['name']) return ['client'=>$name,'client_id'=>(int)$client['id'],'address'=>$address,'color'=>$color];
    }
    throw new ApiError('invalid_unload_client','Выберите клиента из справочника.');
}

function workspace_unload_save_point(int $catalogId,array $values,?int $entryId=null,?int $revision=null,?int $clientId=null,
    ?string $primaryContact=null,?callable $addressLookup=null): array {
    $addressCheck=null;
    if ($entryId===null) {
        require_once __DIR__.'/WorkspaceDirectoryAddressNormalization.php';
        workspace_require('catalog',(string)$catalogId,'edit');
        $address=workspace_unload_text($values['B']??'',6000,true);
        if ($address==='') throw new ApiError('invalid_unload_address','Укажите адрес выгрузки.');
        try {
            $addressCheck=workspace_directory_address_dadata_check($address,$addressLookup);
        } catch (ApiError $error) {
            if ($error->publicCode!=='address_verification_unavailable') throw $error;
        }
    }
    return workspace_transaction(static function() use($catalogId,$values,$entryId,$revision,$clientId,$primaryContact,$addressCheck): array {
        $result=workspace_unload_write_point($catalogId,$values,$entryId,$revision,$clientId,$primaryContact);
        if ($addressCheck!==null) {
            workspace_directory_address_store_entry($result['id'],$addressCheck);
            $result['values']['E']=workspace_directory_edo_address($result['values']['B'],$addressCheck)['address']??'';
        }
        return $result;
    });
}

function workspace_unload_write_point(int $catalogId,array $values,?int $entryId=null,?int $revision=null,?int $clientId=null,?string $primaryContact=null): array {
    workspace_require('catalog',(string)$catalogId,'edit');
    try {
        if ($entryId) wquery('SELECT id FROM catalog_entries WHERE catalog_id=? AND id=? FOR UPDATE',[$catalogId,$entryId]);
        $old=$entryId ? (workspace_unload_points($catalogId,$clientId)[$entryId]??null) : null;
        if ($entryId && (!$old || !$old['active'])) throw new ApiError('not_found','Точка выгрузки не найдена.',404);
        if ($old && (int)$old['revision']!==$revision) workspace_directory_conflict();
        if (!$old && $clientId!==null) {
            $clientCatalog=(int)(workspace_client_grid_catalog()['id']??0);
            $clientRow=wquery('SELECT name FROM catalog_entries WHERE catalog_id=? AND id=? AND active=TRUE FOR SHARE',
                [$clientCatalog,$clientId])->fetch();
            if (!$clientRow) throw new ApiError('invalid_unload_client','Выберите действующего клиента.');
            $point=workspace_unload_validate_point($values,['client'=>$clientRow['name'],'client_id'=>$clientId]);
        } else {
            $point=workspace_unload_validate_point($values,$old);
        }
        $client=$point['client_id']===null ? null : (int)$point['client_id'];
        if ($client!==null && !$old && $clientId===null) {
            $active=wquery('SELECT active FROM catalog_entries WHERE id=? FOR SHARE',[$client])->fetchColumn();
            if (!$active) throw new ApiError('invalid_unload_client','Выберите действующего клиента.');
        }
        $key=workspace_unload_address_key($client,$point['client'],$point['address']);
        $revision=$old ? (int)$old['revision']+1 : 1;
        if ($old) {
            wquery('UPDATE catalog_entries SET normalized=?,revision=?,color=? WHERE id=?',[$key,$revision,$point['color'],$entryId]);
            if ($point['address']!==$old['address']) {
                wquery('UPDATE unload_points SET address=? WHERE entry_id=?',[$point['address'],$entryId]);
            }
        } else {
            wquery('INSERT INTO catalog_entries(catalog_id,name,normalized,color) VALUES(?,?,?,?)',[$catalogId,$point['client'],$key,$point['color']]);
            $entryId=(int)workspace_db()->lastInsertId();
            wquery("INSERT INTO unload_points(entry_id,client_id,client_label,address,schedule,instruction) VALUES(?,?,?,?,'','')",
                [$entryId,$client,$point['client'],$point['address']]);
        }
        $before=$old ? workspace_unload_point_values($old) : null;
        $after=['id'=>$entryId]+$point;
        $oldContact=$old ? workspace_unload_contact_line(workspace_unload_primary($old)) : '';
        if ($primaryContact!==null && $primaryContact!==$oldContact) {
            if (!empty($old['primary_contact_id'])) {
                wquery("UPDATE unload_point_contacts SET name='',phone='',phone_extension=NULL,email='',original=? WHERE id=?",
                    [$primaryContact,$old['primary_contact_id']]);
            } else {
                wquery("INSERT INTO unload_point_contacts(entry_id,original,is_primary) VALUES(?,?,TRUE)",
                    [$entryId,$primaryContact]);
            }
            if ($old) $before+=['primaryContact'=>$oldContact];
            $after['primaryContact']=$primaryContact;
        }
        workspace_audit(['category'=>'catalog','label'=>'Точки выгрузки','before'=>$before,
            'after'=>$after,'action'=>$old?'edit':'create']);
        if ($point['color']!==($old['color']??null)) {
            workspace_event('catalog.changed',['catalogId'=>$catalogId,'id'=>$entryId,'kind'=>'unload-points',
                'name'=>$point['client'],'color'=>$point['color'],'revision'=>$revision]);
        } else {
            workspace_event('directory.changed',['key'=>$catalogId]);
        }
        return ['id'=>$entryId,'revision'=>$revision,'values'=>workspace_unload_point_values($point)];
    } catch (Throwable $error) {
        if ($error instanceof PDOException && $error->getCode()==='23000') {
            throw new ApiError('duplicate_catalog','Точка с таким адресом уже есть в справочнике.',409);
        }
        throw $error;
    }
}

function workspace_assert_unload_point_unused(int $id,string $name): void {
    $count=(int)wquery("SELECT COUNT(*) FROM (
        SELECT record_id FROM unload_point_origins WHERE entry_id=?
        UNION SELECT record_id FROM record_references WHERE entry_id=?
        UNION SELECT id FROM records WHERE JSON_CONTAINS(values_json,JSON_OBJECT('pointId',CAST(? AS UNSIGNED)),'$.tripUnloadPoints')
    ) linked",[$id,$id,$id])->fetchColumn();
    if ($count) throw new ApiError('entry_in_use','Запись «'.$name.'» используется. Связанных строк — '.$count.'. Удалить её нельзя.',409);
}

function workspace_unload_contacts(int $catalogId,int $entryId,?array $body=null): array {
    workspace_require('catalog',(string)$catalogId,$body===null?'view':'edit');
    if ($body!==null) workspace_begin();
    try {
        $entry=wquery("SELECT e.id,p.address,e.revision,e.active FROM catalog_entries e JOIN unload_points p ON p.entry_id=e.id
            WHERE e.catalog_id=? AND e.id=?".($body===null?'':' FOR UPDATE'),[$catalogId,$entryId])->fetch();
        if (!$entry || ($body!==null && !$entry['active'])) throw new ApiError('not_found','Точка выгрузки не найдена.',404);
        $read=static fn(): array=>wquery('SELECT id,name,phone,phone_extension,email,original,is_primary FROM unload_point_contacts WHERE entry_id=? ORDER BY is_primary DESC,id',[$entryId])->fetchAll();
        $old=$read();
        if ($body===null) {
            foreach ($old as &$contact) {
                $contact['phone_extension']=workspace_unload_contact_extension_value($contact);
                $contact['phone']=workspace_phone_display($contact['phone']);
            }
            unset($contact);
            return ['point'=>$entry['address'],'revision'=>(int)$entry['revision'],'active'=>(bool)$entry['active'],'contacts'=>$old];
        }
        if (($body['revision']??null)!==(int)$entry['revision']) workspace_directory_conflict();
        $contacts=$body['contacts']??null;
        if (!is_array($contacts) || !array_is_list($contacts) || count($contacts)>150) throw new ApiError('invalid_contacts','Проверьте список контактов.');
        $existing=array_column($old,null,'id');
        $normalized=[];
        $primary=0;
        foreach ($contacts as $row) {
            if (!is_array($row) || !is_bool($row['primary']??null)) throw new ApiError('invalid_contacts','Проверьте данные контакта.');
            $name=workspace_unload_text($row['name']??'',160);
            $before=$existing[$row['id']??0]??null;
            $phone=workspace_phone_storage($row['phone']??'',$before['phone']??null);
            $email=workspace_unload_text($row['email']??'',254);
            if ($email!=='' && !filter_var($email,FILTER_VALIDATE_EMAIL)) throw new ApiError('invalid_email','Проверьте адрес e-mail.');
            $original=$before && [$name,$phone,$email]===[$before['name'],$before['phone'],$before['email']] ? $before['original'] : '';
            $extension=$before['phone_extension']??null;
            if (array_key_exists('phone_extension',$row)) {
                $input=workspace_unload_phone_extension_input($row['phone_extension']);
                $legacy=$before ? workspace_unload_contact_extension_value($before) : '';
                if ($extension!==null || $input!==($original==='' ? '' : $legacy)) $extension=$input;
            }
            if ($extension!==null && $extension!=='' && $phone==='') {
                throw new ApiError('phone_extension_without_phone','Сначала укажите номер телефона для добавочного.');
            }
            if ($name==='' && $phone==='' && $email==='' && $original==='') continue;
            $normalized[]=[$name,$phone,$extension,$email,$original,(int)$row['primary']];
            $primary+=(int)$row['primary'];
        }
        if ($normalized && $primary!==1) throw new ApiError('invalid_primary','Укажите один основной контакт.');
        wquery('DELETE FROM unload_point_contacts WHERE entry_id=?',[$entryId]);
        foreach ($normalized as $row) {
            wquery('INSERT INTO unload_point_contacts(entry_id,name,phone,phone_extension,email,original,is_primary) VALUES(?,?,?,?,?,?,?)',[$entryId,...$row]);
        }
        wquery('UPDATE catalog_entries SET revision=revision+1 WHERE id=?',[$entryId]);
        workspace_audit(['category'=>'catalog','label'=>'Контакты точки выгрузки','before'=>['id'=>$entryId,'contacts'=>$old],
            'after'=>['id'=>$entryId,'contacts'=>$normalized],'action'=>'edit']);
        workspace_event('directory.changed',['key'=>$catalogId]);
        $saved=$read();
        $primary=$saved ? workspace_unload_primary(['contact_name'=>$saved[0]['name']]+$saved[0]) : '';
        workspace_commit();
        return ['revision'=>(int)$entry['revision']+1,'summary'=>workspace_unload_contact_summary($primary,count($saved))];
    } catch (Throwable $error) {
        if ($body!==null && workspace_db()->inTransaction()) workspace_db()->rollBack();
        throw $error;
    }
}
