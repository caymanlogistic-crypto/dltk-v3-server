<?php
declare(strict_types=1);
require_once __DIR__.'/WorkspaceTripEtrnParties.php';

const WORKSPACE_EZZ_VERIFIED_CARRIER_BOXES='ezz_verified_carrier_boxes_v1';

function workspace_ezz_dadata_full_name(array $companies): string {
    $names=[];
    foreach ($companies as $company) {
        $name=trim((string)($company['fullName']??''));
        if ($name==='' || mb_strlen($name)>1000 || preg_match('/[\x00-\x1F\x7F]/u',$name)) continue;
        $names[mb_strtolower($name,'UTF-8')]=$name;
    }
    return count($names)===1 ? reset($names) : '';
}

function workspace_ezz_dadata_exact_name(array $companies,string $inn): string {
    if (count($companies)!==1) return '';
    $company=reset($companies);
    return ($company['inn']??null)===$inn && ($company['status']??null)==='ACTIVE'
        ? workspace_ezz_dadata_full_name($companies) : '';
}

function workspace_ezz_dadata_carrier_name(string $inn,bool $refresh,bool $verifiedIdentity=false): string {
    if (!preg_match('/^(?:\d{10}|\d{12})$/D',$inn)) return '';
    $lookup=static function (bool $refresh) use ($inn,$verifiedIdentity): string {
        return workspace_trip_etrn_party_lookup('dadata',[$verifiedIdentity ? 'ezz-official-carrier-name-v1' : 'full-legal-name',$inn],
            $refresh,static function (array $keys) use ($inn,$verifiedIdentity): string {
                $companies=integration_dadata_find_company($keys['apiKey'],$inn,transport:
                    static fn(string $service,string $url,array $data,array $headers): array=>
                        integration_http_json($service,$url,$data+(strlen($inn)===10 ? ['branch_type'=>'MAIN'] : []),
                            $headers,timeout:1),completeWithin:2);
                return $verifiedIdentity ? workspace_ezz_dadata_exact_name($companies,$inn)
                    : workspace_ezz_dadata_full_name($companies);
            });
    };
    if (!$refresh || !$verifiedIdentity) return $lookup($refresh);
    $cached=$lookup(false);
    if ($cached!=='') return $cached;
    $path=private_dir().'/ezz-carrier-name-'.hash('sha256',$inn).'.lock';
    $lock=@fopen($path,'c');
    if ($lock===false) return '';
    try {
        if (!@chmod($path,0600) || !flock($lock,LOCK_EX|LOCK_NB)) return $lookup(false);
        return $lookup(true);
    } finally {
        fclose($lock);
    }
}

function workspace_ezz_new_trip_carrier_candidate(array $table,array $trip,bool $lock=false): ?array {
    if (!$trip['mayManage'] || workspace_ezz_restriction_code($trip)!=='') return null;
    $recordId=(int)$trip['id'];
    $id=(int)$trip['carrier_id'];
    if (workspace_ezz_archived_trips([$recordId]) || workspace_ezz_document($recordId,$lock)!==null) return null;
    return workspace_trip_carrier_name_candidate($table,$id,$lock);
}

function workspace_trip_carrier_name_candidate(array $table,int $id,bool $lock=false): ?array {
    $catalog=(int)(vitrine_catalog_links($table)['S']['id']??0);
    if (!$catalog || !workspace_can('field','S','view',$table['id'])
        || !workspace_can('catalog',(string)$catalog,'view',$table['id'])) return null;
    $active=wquery("SELECT e.id FROM catalog_entries e JOIN catalogs c ON c.id=e.catalog_id
        WHERE e.id=? AND e.catalog_id=? AND e.active=TRUE AND c.kind='carriers' AND NOT EXISTS (
            SELECT 1 FROM workspace_meta m WHERE m.`key`=CONCAT('catalog_deleted_client_',e.id))"
        .($lock?' FOR UPDATE OF e':''),[$id,$catalog])->fetchColumn();
    if (!$active) return null;
    $details=workspace_carrier_details(workspace_client_catalog_metadata('carrier_details_'.$id,$lock));
    $inn=$details['B'];
    if (!preg_match('/^(?:\d{10}|\d{12})$/D',$inn)) return null;
    $fleet=workspace_client_catalog_metadata('carrier_fleet_'.$id,$lock);
    return compact('id','catalog','inn','fleet','details')+['name'=>workspace_carrier_official_name($details,$fleet)];
}

function workspace_ezz_resolve_carrier_name(array $table,array $trip,mixed $id,mixed $inn,?callable $lookup=null): void {
    $candidate=workspace_ezz_new_trip_carrier_candidate($table,$trip);
    if ($candidate===null || $candidate['id']!==$id || $candidate['inn']!==$inn) {
        throw new ApiError('ezz_changed','Перевозчик изменился. Откройте актуальные данные рейса.',409);
    }
    if ($candidate['name']!=='') return;
    $lookup??=static fn(string $inn): string=>workspace_ezz_dadata_carrier_name($inn,true,verifiedIdentity:true);
    $name=$lookup($candidate['inn']);
    if ($name==='' || !workspace_carrier_fleet_can_edit($candidate['catalog'])) return;
    workspace_transaction(static function () use ($table,$trip,$candidate,$name): void {
        workspace_current_role_codes(true);
        workspace_role_matrix_state(true);
        workspace_ezz_require($table);
        workspace_role_matrix_require('trip.ezz');
        $recordId=(int)$trip['id'];
        $freshTrip=workspace_ezz_trips($table,[$recordId],true,true)[$recordId]??null;
        $fresh=$freshTrip===null ? null : workspace_ezz_new_trip_carrier_candidate($table,$freshTrip,true);
        if ($fresh===null || $fresh['id']!==$candidate['id'] || $fresh['catalog']!==$candidate['catalog']
            || $fresh['inn']!==$candidate['inn'] || $fresh['name']!==''
            || !workspace_carrier_fleet_can_edit($fresh['catalog'])) return;
        workspace_trip_remember_carrier_name($fresh,$name);
    },stableAccess:true);
}

function workspace_trip_remember_carrier_name(array $candidate,string $name): void {
    $id=$candidate['id'];
    $fleet=$candidate['fleet'];
    $previous=$fleet['legalName']??'';
    $fleet['legalName']=$name;
    $fleet['legalNameDadata']=['inn'=>$candidate['inn'],'value'=>$name];
    $fleet['revision']=(int)($fleet['revision']??0)+1;
    wquery('INSERT INTO workspace_meta VALUES (?,?) ON DUPLICATE KEY UPDATE value=VALUES(value)',
        ['carrier_fleet_'.$id,wjson($fleet)]);
    workspace_audit(['category'=>'catalog','action'=>'edit','column'=>'G','label'=>'Официальное наименование перевозчика',
        'before'=>['carrierId'=>$id,'legalName'=>$previous],
        'after'=>['carrierId'=>$id,'legalName'=>$name,'inn'=>$candidate['inn'],'source'=>'DaData']]);
}

function workspace_ezz_configured_carrier_box(mixed $configured,mixed $entry,array $details): string {
    if (is_string($configured) && $configured!=='') return $configured;
    if (!is_array($entry) || ($entry['inn']??null)!==$details['B'] || ($entry['kpp']??null)!==$details['kpp']
        || ($entry['edoId']??null)!==strtolower($details['edoId'])) return '';
    return workspace_ezz_archive_guid($entry['boxId']??null)??'';
}

function workspace_ezz_carrier_box_lookup_available(array $data,array $details): bool {
    $edoId=$details['edoId']??'';
    return $data['carrierBox']==='' && $data['carrierInn']!==''
        && $edoId!=='' && strlen($edoId)<=46 && $data['recipientParticipant']===$edoId
        && workspace_ezz_archive_guid($data['shipperBox'])!==null;
}

function workspace_ezz_carrier_box_candidate(array $table,array $trip,bool $lock=false): ?array {
    $carrier=workspace_ezz_new_trip_carrier_candidate($table,$trip,$lock);
    if ($carrier===null) return null;
    $snapshot=workspace_ezz_source_snapshot($table,$trip);
    $data=$snapshot['data'];
    if (!workspace_ezz_carrier_box_lookup_available($data,$carrier['details'])) return null;
    return ['carrier'=>$carrier['id'],'inn'=>$carrier['inn'],'kpp'=>$carrier['details']['kpp'],
        'edoId'=>$carrier['details']['edoId'],'sender'=>$data['shipperBox']];
}

function workspace_ezz_find_carrier_box(array $candidate,callable $request): string {
    try {
        $organization=$request('/GetOrganization',['fnsParticipantId'=>$candidate['edoId']]);
    } catch (IntegrationServiceError $error) {
        if ($error->httpStatus===404) return '';
        throw $error;
    }
    if (!is_string($organization['FnsParticipantId']??null)
        || strcasecmp($organization['FnsParticipantId'],$candidate['edoId'])!==0
        || ($organization['Inn']??null)!==$candidate['inn']
        || ($candidate['kpp']!=='' && ($organization['Kpp']??null)!==$candidate['kpp'])
        || !empty($organization['IsTest']) || ($organization['JoinedDiadocTreaty']??true)===false
        || !empty($organization['DisconnectionFromOperatorDate']) || !empty($organization['LiquidationDate'])) return '';
    $boxes=$organization['Boxes']??null;
    if (!is_array($boxes) || count($boxes)!==1 || !is_array(reset($boxes))) return '';
    $box=workspace_ezz_archive_guid(reset($boxes)['BoxId']??null);
    $sender=workspace_ezz_archive_guid($candidate['sender']);
    if ($box===null || $sender===null || $box===$sender) return '';
    if (($organization['Sociability']??null)==='CounteragentsOnly') {
        $partner=$request('/V3/GetCounteragent',['myBoxId'=>integration_diadoc_id($sender),
            'counteragentBoxId'=>integration_diadoc_id($box)]);
        if (($partner['CurrentStatus']??$partner['Status']??null)!=='IsMyCounteragent') return '';
    }
    return $box;
}

function workspace_ezz_lookup_carrier_box(array $candidate): string {
    return workspace_trip_etrn_party_lookup(INTEGRATION_DIADOC_PROVIDER,['ezz-box-v1',...$candidate],true,
        static function() use ($candidate): string {
            $find=static fn(string $access): string=>workspace_ezz_find_carrier_box($candidate,
                static fn(string $method,array $params): array=>integration_diadoc_request($access,$method,$params));
            try {
                return $find(integration_diadoc_access(true));
            } catch (IntegrationServiceError $error) {
                if ($error->httpStatus!==401) throw $error;
                return $find(integration_diadoc_access(true,refresh:true));
            }
        });
}

function workspace_ezz_resolve_carrier_box(array $table,array $trip,mixed $id,mixed $edoId,?callable $lookup=null): void {
    $candidate=workspace_ezz_carrier_box_candidate($table,$trip);
    if ($candidate===null || $candidate['carrier']!==$id || $candidate['edoId']!==$edoId) return;
    $lookup??='workspace_ezz_lookup_carrier_box';
    $box=workspace_ezz_archive_guid($lookup($candidate));
    if ($box===null) return;
    workspace_transaction(static function () use ($table,$trip,$candidate,$box): void {
        workspace_current_role_codes(true);
        workspace_role_matrix_state(true);
        workspace_ezz_require($table);
        $recordId=(int)$trip['id'];
        $freshTrip=workspace_ezz_trips($table,[$recordId],true,true)[$recordId]??null;
        if ($freshTrip===null || workspace_ezz_carrier_box_candidate($table,$freshTrip,true)!==$candidate) return;
        $key=WORKSPACE_EZZ_VERIFIED_CARRIER_BOXES;
        $raw=wquery('SELECT value FROM workspace_meta WHERE `key`=? FOR UPDATE',[$key])->fetchColumn();
        $boxes=$raw===false ? [] : json_decode($raw,true,32,JSON_THROW_ON_ERROR);
        $id=$candidate['carrier'];
        $previous=$boxes[$id]??null;
        $boxes[$id]=['boxId'=>$box,'inn'=>$candidate['inn'],'kpp'=>$candidate['kpp'],'edoId'=>strtolower($candidate['edoId'])];
        wquery('INSERT INTO workspace_meta VALUES (?,?) ON DUPLICATE KEY UPDATE value=VALUES(value)',[$key,wjson((object)$boxes)]);
        workspace_audit(['tableId'=>(int)$table['id'],'recordId'=>$recordId,'row'=>(int)$freshTrip['row_num'],
            'category'=>'catalog','column'=>'S','label'=>'Ящик перевозчика ЭЗЗ',
            'before'=>['carrierId'=>$id,'box'=>$previous],
            'after'=>['carrierId'=>$id,'box'=>$boxes[$id],'source'=>'exact_edo_id']]);
    },stableAccess:true);
}

require_once __DIR__.'/WorkspaceFleetPhones.php';

function workspace_ezz_has_onec_phone_identity(string $inn,string $kpp): bool {
    return preg_match('/^(?:[0-9]{10}|[0-9]{12})$/D',$inn)===1 && (strlen($inn)!==10 || $kpp!=='');
}

function workspace_ezz_onec_phone(string $resource,string $inn,string $kpp): string {
    if (!workspace_ezz_has_onec_phone_identity($inn,$kpp)) return '';
    $parties=workspace_contract_parties($resource,$inn,$kpp);
    if (count($parties)!==1) return '';
    $phones=[];
    foreach (reset($parties)['КонтактнаяИнформация']??[] as $contact) {
        if (($contact['Тип']??null)!=='Телефон') continue;
        $phone=workspace_fleet_phone_number((string)(($contact['НомерТелефона']??'')?:($contact['Представление']??'')));
        if ($phone!==null) $phones[$phone]=true;
    }
    return count($phones)===1 ? array_key_first($phones) : '';
}

function workspace_ezz_sender(): array {
    $settings=workspace_client_catalog_metadata('ezz_sender');
    $inn=(string)($settings['inn']??'');
    $box=workspace_ezz_archive_guid($settings['boxId']??null);
    $matches=[];
    foreach (wquery('SELECT box_id,payload FROM kontur_logistics_organizations')->fetchAll() as $row) {
        $org=json_decode($row['payload'],true,32,JSON_THROW_ON_ERROR);
        $orgBox=workspace_ezz_archive_guid($org['diadocBoxId']??null);
        if ($orgBox===null || $orgBox!==workspace_ezz_archive_guid($row['box_id'])
            || !is_string($org['inn']??null) || !preg_match('/^(?:[0-9]{10}|[0-9]{12})$/D',$org['inn'])
            || ($inn!=='' && $inn!==$org['inn']) || ($box!==null && $box!==$orgBox)) continue;
        $matches[$orgBox]=$org;
    }
    if (count($matches)!==1) return $settings;
    $org=reset($matches);
    $fallback=['legalName'=>trim((string)($org['fullName']??'')),'inn'=>$org['inn'],
        'kpp'=>trim((string)($org['kpp']??'')),
        'boxId'=>array_key_first($matches)];
    if (empty($settings['phone'])) {
        $fallback['phone']=workspace_ezz_onec_phone('organizations',$org['inn'],(string)($org['kpp']??''));
    }
    return array_filter($settings,static fn(mixed $value): bool=>is_string($value) && trim($value)!=='')+$fallback;
}

function workspace_ezz_mirror_title(array $row,string $senderInn,string $senderBox): ?array {
    $payload=json_decode($row['payload'],true,32,JSON_THROW_ON_ERROR);
    $message=workspace_ezz_archive_guid($payload['MessageId']??null);
    if (!empty($payload['IsDeleted']) || !empty($payload['IsTest']) || !empty($payload['IsDraft'])
        || !empty($payload['IsEncryptedContent']) || ($payload['SenderSignatureStatus']??null)!=='SenderSignatureCheckedAndValid'
        || $message===null || $message!==workspace_ezz_archive_guid($row['message_id'])) return null;
    $content=$payload['Content']['Data']??null;
    if (!is_string($content) || $content==='' || strlen($content)>700_000 || ($raw=base64_decode($content,true))===false
        || stripos($raw,'<!DOCTYPE')!==false || str_contains($raw,"\0")) return null;
    $doc=new DOMDocument();
    if (!$doc->loadXML($raw,LIBXML_NONET | LIBXML_NOERROR | LIBXML_NOWARNING) || $doc->doctype!==null) return null;
    $xml=simplexml_import_dom($doc);
    if ($xml===false || $xml->getName()!=='Файл' || (string)$xml->{'Документ'}['КНД']!=='1110361') return null;
    $order=$xml->{'Документ'}->{'СодИнфГО'};
    $parties=[];
    foreach (['СвГО','СвПрв'] as $side) {
        if (!isset($order->{$side}->{'ИдСв'})) return null;
        $identities=$order->{$side}->{'ИдСв'}->children();
        if (count($identities)!==1) return null;
        foreach ($identities as $identity) {
            $parties[$side]=(string)($identity['ИННЮЛ']??$identity['ИННФЛ']??$identity['ИНН']??'');
        }
    }
    if ($parties['СвГО']!==$senderInn) return null;
    $fileId=(string)$xml['ИдФайл'];
    if (strcasecmp($fileId.'.xml',(string)($payload['FileName']??''))!==0
        || !preg_match('/^ON_ZAKZVGO_(2[A-Z0-9]{2}-?[A-Z0-9][A-Z0-9@.\-]{0,155})_(2[A-Z0-9]{2}-?[A-Z0-9][A-Z0-9@.\-]{0,155})_/iD',
            $fileId,$identifiers)) return null;
    $senders=$recipients=[];
    foreach ($payload['Participants']??[] as $item) {
        $party=$item['Participant']??[];
        if (($party['Type']??'')==='Sender' && ($party['IsCurrentBox']??false)===true) {
            $senders[]=workspace_ezz_archive_guid($party['BoxId']??null);
        }
        if (($party['Type']??'')==='Recipient') $recipients[]=workspace_ezz_archive_guid($party['BoxId']??null);
    }
    if ($senders!==[$senderBox] || count($recipients)!==1 || $recipients[0]===null
        || $recipients[0]!==workspace_ezz_archive_guid($payload['CounteragentBoxId']??null)) return null;
    return ['carrierInn'=>$parties['СвПрв'],'carrierBox'=>$recipients[0],
        'recipientParticipant'=>$identifiers[1],'senderParticipant'=>$identifiers[2],'message'=>$message];
}

const WORKSPACE_EZZ_MIRROR_RECIPIENT="LOWER(SUBSTRING_INDEX(SUBSTRING_INDEX(payload->>'$.FileName','_',3),'_',-1))";
const WORKSPACE_EZZ_MIRROR_SCOPE="box_id=? AND document_type='LogisticsOrderRequest'
    AND document_direction='Outbound' AND payload->>'$.SenderSignatureStatus'='SenderSignatureCheckedAndValid'
    AND COALESCE(payload->>'$.RevocationStatus','RevocationStatusNone')='RevocationStatusNone'
    AND JSON_CONTAINS_PATH(payload,'one','$.Content.Data')";

function workspace_ezz_mirror_indexes(): array {
    static $indexes=null;
    return $indexes??=wquery("SELECT DISTINCT INDEX_NAME FROM information_schema.STATISTICS WHERE TABLE_SCHEMA=DATABASE()
        AND TABLE_NAME='diadoc_documents' AND INDEX_NAME IN ('diadoc_ezz_box_type','diadoc_ezz_recipient')")->fetchAll(PDO::FETCH_COLUMN);
}

function workspace_ezz_mirror_titles(string $senderBox,string $participant): array {
    $indexes=workspace_ezz_mirror_indexes();
    $byRecipient=$participant!=='' && in_array('diadoc_ezz_recipient',$indexes,true);
    $index=$byRecipient ? ' FORCE INDEX (diadoc_ezz_recipient)'
        : (in_array('diadoc_ezz_box_type',$indexes,true) ? ' FORCE INDEX (diadoc_ezz_box_type)' : '');
    $query='SELECT message_id,payload FROM diadoc_documents'.$index.' WHERE '.WORKSPACE_EZZ_MIRROR_SCOPE;
    $parameters=[str_replace('-','',$senderBox)];
    if ($participant!=='') {
        $query.=' AND '.($byRecipient ? 'ezz_recipient' : WORKSPACE_EZZ_MIRROR_RECIPIENT).'=?';
        $parameters[]=strtolower($participant);
    }
    return wquery($query.' ORDER BY document_date DESC,id DESC LIMIT 25',$parameters)->fetchAll();
}

function workspace_ezz_mirror_titles_for_grid(string $senderBox,array $participants,bool $needsSender): array {
    $titles=[''=>$needsSender ? workspace_ezz_mirror_titles($senderBox,'') : []];
    if (!$participants) return $titles;
    $indexes=workspace_ezz_mirror_indexes();
    $indexed=in_array('diadoc_ezz_recipient',$indexes,true);
    $recipient=$indexed ? 'ezz_recipient' : WORKSPACE_EZZ_MIRROR_RECIPIENT;
    $scope=WORKSPACE_EZZ_MIRROR_SCOPE;
    $index=$indexed ? ' FORCE INDEX (diadoc_ezz_recipient)'
        : (in_array('diadoc_ezz_box_type',$indexes,true) ? ' FORCE INDEX (diadoc_ezz_box_type)' : '');
    $marks=implode(',',array_fill(0,count($participants),'?'));
    $rows=wquery("WITH ranked AS (
        SELECT id,$recipient AS recipient,
            ROW_NUMBER() OVER (PARTITION BY $recipient ORDER BY document_date DESC,id DESC) AS position
        FROM diadoc_documents$index WHERE $scope AND $recipient IN ($marks)
    ) SELECT ranked.recipient,d.message_id,d.payload
        FROM ranked JOIN diadoc_documents d ON d.id=ranked.id
        WHERE ranked.position<=25 ORDER BY ranked.recipient,ranked.position",
        [str_replace('-','',$senderBox),...$participants]);
    foreach ($rows as $row) $titles[$row['recipient']][]=$row;
    return $titles;
}

function workspace_ezz_mirror_parties(array $data,?array $gridTitles=null): array {
    $senderBox=workspace_ezz_archive_guid($data['shipperBox']);
    if ($senderBox===null || $data['shipperInn']==='' || ($data['senderParticipant']!==''
        && ($data['carrierBox']!=='' || $data['recipientParticipant']===''))) return [];
    $recipientId=$data['recipientParticipant'];
    $senders=$boxes=[];
    $rows=$gridTitles===null ? workspace_ezz_mirror_titles($senderBox,$recipientId) : ($gridTitles[strtolower($recipientId)]??[]);
    foreach ($rows as $row) {
        $title=workspace_ezz_mirror_title($row,$data['shipperInn'],$senderBox);
        if ($title===null) continue;
        $senders[strtoupper($title['senderParticipant'])]=$title['senderParticipant'];
        if ($recipientId!=='' && $data['carrierInn']===$title['carrierInn']
            && strcasecmp($recipientId,$title['recipientParticipant'])===0) $boxes[$title['carrierBox']][$title['message']]=true;
    }
    if ($senders===[] && $recipientId!=='' && $data['senderParticipant']==='') {
        foreach ($gridTitles['']??workspace_ezz_mirror_titles($senderBox,'') as $row) {
            $title=workspace_ezz_mirror_title($row,$data['shipperInn'],$senderBox);
            if ($title!==null) $senders[strtoupper($title['senderParticipant'])]=$title['senderParticipant'];
        }
    }
    $found=[];
    if (count($boxes)===1) {
        $key=count(reset($boxes))>=2 ? 'carrierBox' : 'unconfirmedCarrierBox';
        $found[$key]=array_key_first($boxes);
    }
    if (count($boxes)>1) $found['carrierBox']=null;
    if (count($senders)===1) $found['senderParticipant']=reset($senders);
    return $found;
}
