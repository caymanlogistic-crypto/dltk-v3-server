<?php
declare(strict_types=1);
require_once __DIR__.'/IntegrationDiadoc.php';
require_once __DIR__.'/WorkspaceEzzDiadocErrors.php';

const WORKSPACE_EZZ_DIADOC_TYPE='LogisticsOrderRequest';
const WORKSPACE_EZZ_DIADOC_VERSION='zakzvper_05_01_01';

function workspace_ezz_diadoc_live_draft_enabled(): bool {
    return !workspace_ezz_fixture_enabled() && (runtime_config()['EZZ_DIADOC_DRAFT_ENABLED']??null)==='1';
}

function workspace_ezz_diadoc_enabled(): bool {
    $runtime=runtime_config();
    return workspace_ezz_diadoc_live_draft_enabled() || (!workspace_ezz_fixture_enabled() && ($runtime['EZZ_DIADOC_TRIAL_ENABLED']??null)==='1'
        && workspace_ezz_archive_guid($runtime['EZZ_DIADOC_TRIAL_BOX_ID']??null)!==null
        && trim((string)($runtime['EZZ_DIADOC_TRIAL_RECIPIENTS']??''))!=='');
}

function workspace_ezz_transport_enabled(): bool {
    return workspace_ezz_fixture_enabled() || workspace_ezz_diadoc_enabled();
}

function workspace_ezz_provider_url(array $document): ?string {
    if (workspace_ezz_fixture_enabled()) return app_url_path('/api/workspace/ezz-fixture?recordId='.$document['record_id']);
    if (workspace_ezz_diadoc_live_draft_enabled() && $document['state']==='draft') return 'https://diadoc.kontur.ru/';
    return workspace_ezz_diadoc_enabled() ? 'https://logist.kontur.ru/' : null;
}

function workspace_ezz_diadoc_check_boxes(string $sender,string $carrier): void {
    $runtime=runtime_config();
    $from=workspace_ezz_archive_guid($sender);
    $to=workspace_ezz_archive_guid($carrier);
    if (workspace_ezz_diadoc_live_draft_enabled()) {
        $own=workspace_ezz_archive_guid(workspace_ezz_sender()['boxId']??null);
        if ($own===null || $from!==$own || $to===null || $from===$to) {
            throw new ApiError('ezz_box','Выберите собственный ящик отправителя и ящик перевозчика.',422);
        }
        return;
    }
    $allowed=array_map('workspace_ezz_archive_guid',array_map('trim',explode(',',(string)($runtime['EZZ_DIADOC_TRIAL_RECIPIENTS']??''))));
    if (!workspace_ezz_diadoc_enabled() || $from===null || $to===null || $from===$to
        || $from!==workspace_ezz_archive_guid($runtime['EZZ_DIADOC_TRIAL_BOX_ID']??null)
        || !in_array($to,$allowed,true)) {
        throw new ApiError('ezz_trial_box','Выберите согласованные испытательные ящики отправителя и перевозчика.',422);
    }
}

function workspace_ezz_diadoc_check_organizations(string $access,array $data): array {
    $live=workspace_ezz_diadoc_live_draft_enabled();
    if ($live) {
        $own=workspace_ezz_sender();
        if (($own['inn']??null)!==$data['shipperInn']) {
            throw new IntegrationServiceError('configuration','Отправитель должен совпадать с собственной организацией ЛК.');
        }
        $employee=integration_diadoc_request($access,'/GetMyEmployee',['boxId'=>$data['shipperBox']]);
        $rights=array_column($employee['Permissions']['Actions']??[],'IsAllowed','Name');
        if (empty($rights['CreateDocuments']) || empty($rights['DeleteRestoreDocuments'])) {
            throw new IntegrationServiceError('configuration','Для создания и отката черновика требуется доступ к созданию и удалению документов.');
        }
    }
    $organizations=[];
    foreach (['shipper','carrier'] as $side) {
        $organization=integration_diadoc_request($access,'/GetOrganization',['boxId'=>$data[$side.'Box']]);
        if (($organization['IsTest']??false)!==(!$live) || ($organization['Inn']??'')!==$data[$side.'Inn']) {
            throw new IntegrationServiceError('configuration',$live
                ? 'ИНН или тип ящика не совпадает с организацией в Диадоке.'
                : 'Ящик не подтверждён как испытательный ящик указанной организации.');
        }
        $organizations[$side]=$organization;
    }
    return $organizations;
}

function workspace_ezz_diadoc_require_new_number(string $access,array $data,?string $ownMessage=null): void {
    $result=integration_diadoc_request($access,'/V3/GetDocuments',[
        'boxId'=>$data['shipperBox'],'filterCategory'=>WORKSPACE_EZZ_DIADOC_TYPE.'.Outbound',
        'documentNumber'=>$data['number']]);
    if (!is_array($result['Documents']??null)) {
        throw new IntegrationServiceError('response','Диадок не подтвердил результат поиска заявки по номеру.');
    }
    foreach ($result['Documents']??[] as $document) {
        if (mb_strtolower(trim((string)($document['DocumentNumber']??'')))===mb_strtolower($data['number'])
            && ($ownMessage===null || ($document['MessageId']??null)!==$ownMessage)
            && empty($document['IsDeleted']) && empty($document['IsTest'])) {
            throw new IntegrationServiceError('configuration','В Диадоке уже есть исходящая ЭЗЗ с таким номером.');
        }
    }
}

function workspace_ezz_xml_element(DOMElement $parent,string $tag,array $attributes=[]): DOMElement {
    $child=$parent->appendChild($parent->ownerDocument->createElement($tag));
    foreach ($attributes as $name=>$value) if ($value!=='') $child->setAttribute($name,$value);
    return $child;
}

function workspace_ezz_diadoc_signer_certificate(string $access,array $data,bool $requireToken=false): string {
    $result=integration_diadoc_request($access,'/GetMyCertificates',['boxId'=>$data['shipperBox']]);
    $now=((int)time()+62135596800)*10000000;
    $certificates=array_values(array_filter($result['Certificates']??[],static fn(array $certificate): bool=>
        ($certificate['SubjectType']??'')==='LegalEntity' && ($certificate['Inn']??'')===$data['shipperInn']
        && (int)($certificate['ValidFrom']??0)<=$now && (int)($certificate['ValidTo']??0)>$now
        && preg_match('/^[A-Fa-f0-9]{40}$/D',(string)($certificate['Thumbprint']??''))));
    if ($requireToken) {
        $certificates=array_values(array_filter($certificates,static fn(array $certificate): bool=>
            in_array('TokenUsage',$certificate['Usages']??[],true)
            && (!isset($certificate['PrivateKeyValidTo']) || (int)$certificate['PrivateKeyValidTo']>$now)));
    }
    $defaults=array_values(array_filter($certificates,static fn(array $cert): bool=>!empty($cert['IsDefault'])));
    $chosen=count($defaults)===1 ? $defaults[0] : (count($certificates)===1 ? $certificates[0] : null);
    if (!$chosen) throw new IntegrationServiceError('configuration',$requireToken
        ? 'Для отправки нужен однозначный действующий сертификат КЭП организации на носителе.'
        : 'Не найден однозначный действующий сертификат организации-отправителя в Диадоке.');
    return strtoupper($chosen['Thumbprint']);
}

// The private runtime pins the representative and the power of attorney together.
function workspace_ezz_diadoc_mchd_config(array $runtime,string $issuerInn): ?array {
    if (($runtime['EZZ_DIADOC_MCHD_REQUIRED']??'0')!=='1') return null;
    $number=workspace_ezz_archive_guid($runtime['EZZ_DIADOC_MCHD_ID']??null);
    $inn=trim((string)($runtime['EZZ_DIADOC_MCHD_REPRESENTATIVE_INN']??''));
    $thumbprint=strtoupper(trim((string)($runtime['EZZ_DIADOC_MCHD_CERT_THUMBPRINT']??'')));
    $position=trim((string)($runtime['EZZ_DIADOC_MCHD_POSITION']??''));
    if ($number===null || !preg_match('/^[0-9]{10}$/D',$issuerInn) || !preg_match('/^[0-9]{12}$/D',$inn)
        || !preg_match('/^[A-F0-9]{40}$/D',$thumbprint) || $position==='' || mb_strlen($position)>255) {
        throw new IntegrationServiceError('configuration','Не настроены подтверждённые реквизиты МЧД и сертификата представителя.');
    }
    return ['thumbprint'=>$thumbprint,'fullId'=>['RegistrationNumber'=>$number,'IssuerInn'=>$issuerInn,'RepresentativeInn'=>$inn],
        'position'=>$position];
}

function workspace_ezz_diadoc_mchd_certificate(array $certificates,array $profile,int $now): string {
    $matching=array_values(array_filter($certificates,static fn(array $certificate): bool=>
        strtoupper((string)($certificate['Thumbprint']??''))===$profile['thumbprint']
        && ($certificate['SubjectType']??'')==='PhysicalPerson'
        && ($certificate['Inn']??'')===$profile['fullId']['RepresentativeInn']
        && (int)($certificate['ValidFrom']??0)<=$now && (int)($certificate['ValidTo']??0)>$now
        && in_array('TokenUsage',$certificate['Usages']??[],true)
        && (!isset($certificate['PrivateKeyValidTo']) || (int)$certificate['PrivateKeyValidTo']>$now)));
    if (count($matching)!==1) {
        throw new IntegrationServiceError('configuration','Не найден действующий сертификат представителя по МЧД на носителе.');
    }
    return $profile['thumbprint'];
}

function workspace_ezz_diadoc_mchd_valid(array $response): bool {
    $status=$response['PrevalidateStatus']??[];
    return ($status['Severity']??null)==='Success' && ($status['StatusNamedId']??null)==='IsValid'
        && ($status['Errors']??[])===[];
}

function workspace_ezz_diadoc_signing_profile(string $access,array $data): array {
    $profile=workspace_ezz_diadoc_mchd_config(runtime_config(),$data['shipperInn']);
    if ($profile===null) return ['thumbprint'=>workspace_ezz_diadoc_signer_certificate($access,$data,true),'fullId'=>null];
    $result=integration_diadoc_request($access,'/GetMyCertificates',['boxId'=>$data['shipperBox']]);
    workspace_ezz_diadoc_mchd_certificate($result['Certificates']??[],$profile,(time()+62135596800)*10000000);
    $status=integration_diadoc_request($access,'/V2/PrevalidatePowerOfAttorney',['boxId'=>$data['shipperBox']], [
        'FullId'=>$profile['fullId'],'ConfidantCertificate'=>['Thumbprint'=>$profile['thumbprint']],
    ]);
    if (!workspace_ezz_diadoc_mchd_valid($status)) {
        throw new IntegrationServiceError('configuration','Диадок не подтвердил действительность МЧД и её соответствие сертификату представителя.');
    }
    return $profile;
}

function workspace_ezz_diadoc_signers(DOMDocument $doc,array $data,?string $thumbprint=null,?array $fullId=null,?string $position=null): DOMElement {
    $signers=$doc->createElement('Signers');
    $signers->setAttribute('BoxId',$data['shipperBox']);
    $signer=workspace_ezz_xml_element($signers,'Signer',['SignerPowersConfirmationMethod'=>$fullId===null ? '1' : '3','SignatureType'=>'1']);
    if ($thumbprint!==null) workspace_ezz_xml_element($signer,'Certificate',['CertificateThumbprint'=>$thumbprint]);
    if ($fullId===null) {
        workspace_ezz_xml_element($signer,'Position',['PositionSource'=>$thumbprint===null ? 'Employee' : 'Certificate']);
    } else {
        $positionNode=workspace_ezz_xml_element($signer,'Position',['PositionSource'=>'Manual']);
        $positionNode->textContent=$position??'';
        $poa=workspace_ezz_xml_element($signer,'PowerOfAttorney');
        $electronic=workspace_ezz_xml_element($poa,'Electronic');
        $storage=workspace_ezz_xml_element($electronic,'Storage',['UseDefault'=>'false']);
        workspace_ezz_xml_element($storage,'FullId',$fullId);
    }
    return $signers;
}

function workspace_ezz_diadoc_mchd_title_matches(string $xml,array $profile): bool {
    $doc=new DOMDocument();
    if (!@$doc->loadXML($xml,LIBXML_NONET) || $doc->doctype!==null) return false;
    $nodes=$doc->getElementsByTagName('ПодпИнфГО');
    if ($nodes->length!==1) return false;
    $signer=$nodes->item(0);
    $poa=$signer->getElementsByTagName('СвДоверЭл');
    $fio=$signer->getElementsByTagName('ФИО');
    return $signer->getAttribute('ТипПодпис')==='1' && $signer->getAttribute('СпосПодтПолном')==='3'
        && $signer->getAttribute('Должн')===$profile['position'] && $poa->length===1 && $fio->length===1
        && trim($fio->item(0)->getAttribute('Фамилия'))!=='' && trim($fio->item(0)->getAttribute('Имя'))!==''
        && workspace_ezz_archive_guid($poa->item(0)->getAttribute('НомДовер'))===$profile['fullId']['RegistrationNumber']
        && trim($poa->item(0)->getAttribute('ДатаДовер'))!=='' && trim($poa->item(0)->getAttribute('ИдСистХран'))!=='';
}

function workspace_ezz_diadoc_party_identity(array $data,array $organization,bool $shipper=false): array {
    $party=$shipper ? 'грузоотправителя' : 'перевозчика';
    $expectedInn=$data[$shipper ? 'shipperInn' : 'carrierInn'];
    $expectedParticipant=$data[$shipper ? 'senderParticipant' : 'recipientParticipant']??'';
    $inn=$organization['Inn']??null;
    $name=$organization['FullName']??null;
    $participant=$organization['FnsParticipantId']??null;
    $type=$organization['OrganizationType']??'';
    $foreign=!empty($organization['IsForeign']);
    $orgType=$foreign ? '4' : match($type) {
        'Individual'=>'1',
        'Juridical'=>'2',
        'PhysicalPerson'=>'3',
        default=>'',
    };
    if (!is_string($inn) || $inn!==$expectedInn || !is_string($name) || trim($name)==='' || mb_strlen($name)>1000
        || !is_string($participant) || !preg_match('/^[A-Za-z0-9@.\-]{4,46}$/D',$participant)
        || ($expectedParticipant!=='' && strcasecmp($expectedParticipant,$participant)!==0)
        || $orgType==='') {
        throw new IntegrationServiceError('configuration','Не удалось подтвердить реквизиты '.$party.' по его ящику Диадока.');
    }
    $identity=['OrgType'=>$orgType,'OrgName'=>$name,'FnsParticipantId'=>$participant];
    if ($foreign) {
        $foreignId=$organization['ForeignInformation']['ForeignTaxpayerCode']??'';
        if (is_string($foreignId) && trim($foreignId)!=='' && mb_strlen($foreignId)<=255) {
            return $identity+['LegalEntityId'=>$foreignId];
        }
        if (mb_strlen($name)>255) {
            throw new IntegrationServiceError('configuration','Не удалось подтвердить идентификатор иностранного '.$party.'.');
        }
        return $identity+['OrganizationOrPersonInfo'=>$name];
    }
    $legal=$type==='Juridical';
    $kpp=$legal ? ($organization['Kpp']??'') : '';
    if (!preg_match($legal ? '/^[0-9]{10}$/D' : '/^[0-9]{12}$/D',$inn)
        || !is_string($kpp) || ($kpp!=='' && !preg_match('/^[0-9]{9}$/D',$kpp))) {
        throw new IntegrationServiceError('configuration','ИНН или КПП '.$party.' в Диадоке не соответствует типу контрагента.');
    }
    $ogrn=$organization['Ogrn']??'';
    return $identity+['Inn'=>$inn,'Kpp'=>$kpp,
        'Ogrn'=>is_string($ogrn) && preg_match($legal ? '/^[0-9]{13}$/D' : '/^[0-9]{15}$/D',$ogrn) ? $ogrn : ''];
}

function workspace_ezz_diadoc_shipper_address_text(array $organization): ?string {
    $sourceAddress=$organization['Address']??[];
    $garRegion=$sourceAddress['GarAddress']['RegionCode']??null;
    // The box can offer its native GAR address independently of its Russian address fields.
    if (is_string($garRegion) && preg_match('/^[0-9]{2}$/D',$garRegion)
        && workspace_ezz_archive_guid($sourceAddress['AddressCode']??null)!==null) return null;
    $address=$sourceAddress['RussianAddress']??null;
    if (!is_array($address)) return null;

    // GetOrganization calls the last field OtherInformation, UserDataXml calls it OtherInfo.
    $limits=['ZipCode'=>6,'Region'=>2,'Territory'=>255,'District'=>255,'City'=>255,'Locality'=>255,
        'Street'=>255,'Building'=>20,'Block'=>20,'Apartment'=>20,'OtherInformation'=>1000];
    $parts=[];
    $unrepresentable=false;
    foreach ($limits as $field=>$limit) {
        $value=$address[$field]??'';
        if (!is_string($value)) {
            throw new IntegrationServiceError('configuration','Диадок вернул некорректный юридический адрес грузоотправителя.');
        }
        if (preg_match('/[\x00-\x08\x0B\x0C\x0E-\x1F\x7F\x{FFFE}\x{FFFF}]/u',$value)) {
            throw new IntegrationServiceError('configuration','Диадок вернул некорректный юридический адрес грузоотправителя.');
        }
        // The reference path sends the original values kept by Diadoc.
        $unrepresentable=$unrepresentable || mb_strlen($value)>$limit;
        $text=workspace_ezz_source_text($value);
        if ($text!=='') $parts[$field]=$text;
    }
    if (!$parts) return null;
    if (!$unrepresentable && preg_match('/^[0-9]{6}$/D',$address['ZipCode']??'')
        && preg_match('/^[0-9]{2}$/D',$address['Region']??'')) return null;

    if (isset($parts['Region']) && preg_match('/^[0-9]{2}$/D',$parts['Region'])) {
        $parts['Region']='регион '.$parts['Region'];
    }
    $fullAddress=implode(', ',$parts);
    if (mb_strlen($fullAddress)>1000) {
        throw new IntegrationServiceError('configuration','Полный юридический адрес грузоотправителя превышает 1000 символов.');
    }
    return $fullAddress;
}

function workspace_ezz_diadoc_xml(array $data,array $carrierOrganization,?string $thumbprint=null,array $shipperOrganization=[]): string {
    $carrierIdentity=workspace_ezz_diadoc_party_identity($data,$carrierOrganization);
    $shipperAddress=workspace_ezz_diadoc_shipper_address_text($shipperOrganization);
    $shipperIdentity=$shipperAddress===null ? null : workspace_ezz_diadoc_party_identity($data,$shipperOrganization,true);
    $doc=new DOMDocument('1.0','utf-8');
    $title=$doc->appendChild($doc->createElement('LogisticsOrderRequestSenderTitle'));
    $date=static fn(string $value): string=>implode('.',array_reverse(explode('-',$value)));
    $moscow=static fn(string $value): string=>
        (new DateTimeImmutable($value,new DateTimeZone('Europe/Moscow')))->format('d.m.Y\TH:i:sP');
    foreach (['Number'=>$data['number'],'Date'=>$date($data['date']),'Function'=>'Application',
        'DocumentCreator'=>$data['creator'],'SenderFnsParticipantId'=>$shipperIdentity['FnsParticipantId']??$data['senderParticipant'],
        'RecipientFnsParticipantId'=>$carrierIdentity['FnsParticipantId']] as $name=>$value) {
        if ($value!=='') $title->setAttribute($name,$value);
    }
    if ($data['contractNumber']!=='') {
        $contract=workspace_ezz_xml_element($title,'TransportContract',
            ['DocumentName'=>$data['contractName']??'','DocumentNumber'=>$data['contractNumber'],'DocumentDate'=>$date($data['contractDate'])]);
        $parties=workspace_ezz_xml_element($contract,'PartiesRequisites');
        foreach (['shipper','carrier'] as $side) {
            workspace_ezz_xml_element($parties,'PartiesRequisite',['Inn'=>$data[$side.'Inn'],'OrgName'=>$data[$side.'Name']]);
        }
    }
    $order=workspace_ezz_xml_element($title,'OrderRequest',['SanitaryRequirements'=>$data['sanitary'],
        'FoodRequirements'=>$data['food'],'OtherRequirements'=>$data['other'],'TransportationDeadlines'=>$data['deadlines']]);
    $shipper=workspace_ezz_xml_element($order,'Shipper');
    $shipperDetails=$shipperIdentity===null
        ? workspace_ezz_xml_element($shipper,'OrganizationReference',['BoxId'=>$data['shipperBox']])
        : workspace_ezz_xml_element($shipper,'OrganizationDetails',$shipperIdentity);
    $shipperPhone=workspace_ezz_xml_element(workspace_ezz_xml_element($shipperDetails,'Phones'),'Phone');
    $shipperPhone->appendChild($doc->createTextNode($data['shipperPhone']));
    if ($shipperAddress!==null) {
        $address=workspace_ezz_xml_element($shipperDetails,'Address');
        workspace_ezz_xml_element($address,'ForeignAddress',['Country'=>'643','Address'=>$shipperAddress]);
    }
    $carrier=workspace_ezz_xml_element($order,'Carrier');
    $carrierDetails=workspace_ezz_xml_element($carrier,'OrganizationDetails',$carrierIdentity);
    $carrierPhone=workspace_ezz_xml_element(workspace_ezz_xml_element($carrierDetails,'Phones'),'Phone');
    $carrierPhone->appendChild($doc->createTextNode($data['carrierPhone']));
    $address=static function(DOMElement $point,string $value): void {
        $wrapper=workspace_ezz_xml_element($point,'Address');
        workspace_ezz_xml_element(workspace_ezz_xml_element($wrapper,'Address'),'ForeignAddress',['Country'=>'643','Address'=>$value]);
    };
    $supply=workspace_ezz_xml_element($order,'SupplyPoint',['DateTime'=>$moscow($data['supplyTime']),'SupplyDateTimeZone'=>'Specified']);
    $address($supply,$data['supplyAddress']);
    $points=workspace_ezz_xml_element($order,'AddressPoints');
    foreach ($data['points'] as $index=>$point) {
        $attributes=['PointOrder'=>(string)($index+1),'OperationAtPoint'=>$index===0 ? 'Loading' : 'Unloading'];
        if (!empty($point['time'])) $attributes+=['OperationDate'=>$moscow($point['time']),'OperationDateTimeZone'=>'Specified'];
        $node=workspace_ezz_xml_element($points,'AddressPoint',$attributes);
        $address($node,$point['address']);
        if ($index===0 && !empty($point['owner'])) {
            workspace_ezz_xml_element($node,'OwnerOrganization',['Name'=>$point['owner'],'Inn'=>$point['ownerInn']]);
        }
    }
    $cargo=workspace_ezz_xml_element(workspace_ezz_xml_element($order,'Cargoes'),'Cargo',[
        'Name'=>$data['cargoName'],'Condition'=>$data['cargoCondition'],'ContainerType'=>$data['cargoPackaging'],
        'PlaceCount'=>$data['cargoPlaces'],'WeighingMethod'=>$data['weighing'],'Volume'=>$data['cargoVolume'],
        'DistributionAlongPlatform'=>$data['distribution'],'Divisibility'=>$data['divisibility'],
    ]);
    workspace_ezz_xml_element($cargo,'PlacesWeight',['Gross'=>$data['cargoGross'],'Net'=>$data['cargoNet']]);
    workspace_ezz_xml_element($cargo,'PlacesDimensions',
        ['Height'=>$data['cargoHeight'],'Length'=>$data['cargoLength'],'Width'=>$data['cargoWidth']]);
    workspace_ezz_xml_element($order,'VehicleRequirements',
        ['Type'=>$data['vehicleType'],'WeightCapacity'=>$data['vehicleWeight'],'VolumeCapacity'=>$data['vehicleVolume']]);
    $title->appendChild(workspace_ezz_diadoc_signers($doc,$data,$thumbprint));
    return $doc->saveXML();
}

function workspace_ezz_diadoc_attachment(array $message): array {
    $entities=array_values(array_filter($message['Entities']??[],static fn(array $entity): bool=>
        ($entity['EntityType']??'')==='Attachment' && str_starts_with((string)($entity['FileName']??''),'ON_ZAKZVGO_')
        && empty($entity['ParentEntityId'])));
    if (count($entities)!==1 || empty($entities[0]['EntityId']) || empty($message['MessageId'])) {
        throw new IntegrationServiceError('response','В сообщении Контур.Диадока не найден единственный титул заявки.');
    }
    return $entities[0];
}

function workspace_ezz_diadoc_save(array $table,int $id,string $operation,int $expected,array $wanted): void {
    $lock='ezz-post-'.$operation;
    $numberLock=null;
    if (!(bool)wquery('SELECT GET_LOCK(?,0)',[$lock])->fetchColumn()) {
        throw new ApiError('ezz_pending','Контур завершает предыдущее сохранение.',409);
    }
    try {
        if (workspace_ezz_diadoc_live_draft_enabled()) {
            $data=$wanted['data'];
            $numberLock='ezz-number-'.substr(hash('sha256',workspace_ezz_archive_guid($data['shipperBox']).'|'.mb_strtolower($data['number'])),0,48);
            if (!(bool)wquery('SELECT GET_LOCK(?,0)',[$numberLock])->fetchColumn()) {
                $numberLock=null;
                throw new ApiError('ezz_pending','Заявка с таким номером уже обрабатывается. Повторите проверку.',409);
            }
        }
        workspace_ezz_diadoc_send_pending($table,$id,$operation,$expected,$wanted);
    } finally {
        if ($numberLock!==null) wquery('SELECT RELEASE_LOCK(?)',[$numberLock]);
        wquery('SELECT RELEASE_LOCK(?)',[$lock]);
    }
}

function workspace_ezz_diadoc_discard_pending(int $id,int $expected,array $wanted,string $reviewKind,?array $beforeDispatchTable=null): void {
    workspace_transaction(static function() use ($id,$expected,$wanted,$reviewKind,$beforeDispatchTable): void {
        if ($beforeDispatchTable!==null) {
            workspace_ezz_require_manageable(workspace_ezz_trips($beforeDispatchTable,[$id],true,true)[$id]??null);
        }
        $document=workspace_ezz_document($id,true);
        if ($document && (int)$document['revision']===$expected
            && workspace_ezz_same_version(workspace_ezz_version($document['pending_json']),$wanted)) {
            wquery('UPDATE trip_ezz_documents SET pending_json=NULL WHERE record_id=?',[$id]);
            wquery('UPDATE trip_ezz_carrier_replies SET pending_trip_snapshot=NULL,post_attempted=FALSE,
                post_content=NULL,review_draft_json=?,review_kind=? WHERE record_id=?',
                [workspace_ezz_version_json($wanted),$reviewKind,$id]);
        }
    });
}

function workspace_ezz_diadoc_send_pending(array $table,int $id,string $operation,int $expected,array $wanted): void {
    $data=$wanted['data'];
    workspace_ezz_diadoc_check_boxes($data['shipperBox'],$data['carrierBox']);
    $document=workspace_ezz_document($id);
    if (!$document || (int)$document['revision']!==$expected
        || !workspace_ezz_same_version(workspace_ezz_version($document['pending_json']),$wanted)) return;
    $pending=wquery('SELECT post_attempted,post_content FROM trip_ezz_carrier_replies WHERE record_id=?',[$id])->fetch();
    $wasAttempted=!empty($pending['post_attempted']);
    try {
        $access=integration_diadoc_access(true);
        if ($wasAttempted) {
            $xml=base64_decode((string)($pending['post_content']??''),true);
            if (!$xml) throw new IntegrationServiceError('response','Восстановите черновик у администратора ЭДО.');
        } else {
            $organizations=workspace_ezz_diadoc_check_organizations($access,$data);
            $trip=workspace_ezz_require_manageable(workspace_ezz_trips($table,[$id],true)[$id]??null);
            $previousNumber=$document['state']==='draft' ? workspace_ezz_document_version($document)['data']['number'] : null;
            if (workspace_ezz_diadoc_live_draft_enabled() && $previousNumber!==$data['number']) {
                if (workspace_ezz_duplicate($trip,$data['number'],['boxId'=>$data['shipperBox']])==='number') {
                    throw new IntegrationServiceError('configuration','В ЛК уже есть ЭЗЗ с таким номером.');
                }
                workspace_ezz_diadoc_require_new_number($access,$data,$document['message_id']);
            }
            $query=http_build_query(['boxId'=>$data['shipperBox'],'documentTypeNamedId'=>WORKSPACE_EZZ_DIADOC_TYPE,
                'documentFunction'=>'default','documentVersion'=>WORKSPACE_EZZ_DIADOC_VERSION,'titleIndex'=>0],'','&',PHP_QUERY_RFC3986);
            $thumbprint=workspace_ezz_diadoc_live_draft_enabled() ? workspace_ezz_diadoc_signer_certificate($access,$data) : null;
            $xml=integration_diadoc_http(INTEGRATION_DIADOC_API.'/GenerateTitleXml?'.$query,
                ['Authorization: Bearer '.$access,'Content-Type: application/xml; charset=utf-8','Accept: application/xml'],
                workspace_ezz_diadoc_xml($data,$organizations['carrier'],$thumbprint,$organizations['shipper']),2_000_000);
        }
    } catch (IntegrationServiceError $error) {
        if (!$wasAttempted) workspace_ezz_diadoc_discard_pending($id,$expected,$wanted,'rejected',$table);
        throw new ApiError('ezz_diadoc','Не удалось сформировать ЭЗЗ. '.workspace_ezz_diadoc_error_message($error),502);
    }
    $start=workspace_transaction(static function() use ($table,$id,$expected,$wanted,$xml): bool {
        workspace_current_role_codes(true);
        workspace_role_matrix_state(true);
        workspace_ezz_require($table);
        workspace_ezz_require_manageable(workspace_ezz_trips($table,[$id],true,true)[$id]??null);
        $document=workspace_ezz_document($id,true);
        if (!$document || (int)$document['revision']!==$expected
            || !workspace_ezz_same_version(workspace_ezz_version($document['pending_json']),$wanted)) return false;
        wquery('UPDATE trip_ezz_carrier_replies SET post_attempted=TRUE,post_content=? WHERE record_id=?',[base64_encode($xml),$id]);
        return true;
    });
    if (!$start) return;
    try {
        $body=workspace_ezz_diadoc_post_body($data,$xml,$document['state']==='draft' ? $document['message_id'] : null);
        $result=integration_diadoc_request($access,'/V3/PostMessage',
            ['operationId'=>'ezz-'.$operation.'-'.$expected],$body);
        $attachment=workspace_ezz_diadoc_attachment($result);
        if (($result['MessageType']??'')!=='Draft' && ($result['IsDraft']??false)!==true) {
            throw new IntegrationServiceError('response','Контур.Диадок не подтвердил создание черновика.');
        }
    } catch (IntegrationServiceError $error) {
        if ($error->httpStatus===409) {
            workspace_ezz_diadoc_discard_pending($id,$expected,$wanted,'conflict');
            throw new ApiError('ezz_external_version','Контур уже преобразовал или заменил черновик. Ваш ввод сохранён для сверки.',409);
        }
        if (in_array($error->httpStatus,[400,422],true) || (!$wasAttempted && in_array($error->httpStatus,[401,403],true))) {
            workspace_ezz_diadoc_discard_pending($id,$expected,$wanted,'rejected');
            throw new ApiError('ezz_diadoc','Диадок не сохранил черновик. '.workspace_ezz_diadoc_error_message($error),422);
        }
        throw new ApiError('ezz_pending','Контур ещё сохраняет черновик или ответ потерян. Откройте заявку для проверки.',409);
    }
    workspace_transaction(static function() use ($id,$operation,$expected,$wanted,$result,$attachment): bool {
        $document=workspace_ezz_document($id,true);
        if (!$document || (int)$document['revision']!==$expected || $document['operation_id']!==$operation) return false;
        workspace_ezz_record_observation($document,['revision'=>$expected+1,'state'=>'draft',
            'payload_json'=>workspace_ezz_version_json($wanted),'box_id'=>$wanted['data']['shipperBox'],
            'message_id'=>$result['MessageId'],'entity_id'=>$attachment['EntityId'],'title_id'=>$attachment['EntityId'],
            'external_uuid'=>null,'reason'=>'']);
        wquery('UPDATE trip_ezz_carrier_replies SET original_title_file=?,original_draft_id=?,
            post_attempted=FALSE,post_content=NULL WHERE record_id=?',
            [preg_replace('/\.xml$/i','',$attachment['FileName']),$result['MessageId'],$id]);
        return true;
    });
}

function workspace_ezz_diadoc_post_body(array $data,string $xml,?string $previousMessage): array {
    $body=['FromBoxId'=>$data['shipperBox'],'ToBoxId'=>$data['carrierBox'],'IsDraft'=>true,'StrictDraftValidation'=>true,
        'DocumentAttachments'=>[[
            'SignedContent'=>['Content'=>base64_encode($xml)],'TypeNamedId'=>WORKSPACE_EZZ_DIADOC_TYPE,
            'Function'=>'default','Version'=>WORKSPACE_EZZ_DIADOC_VERSION,
        ]]];
    if ($previousMessage!==null) $body['FromDraftId']=$previousMessage;
    return $body;
}

/** Only recycle the exact unsigned draft created by this LK revision. */
function workspace_ezz_diadoc_draft_recycled(array $message,array $document): bool {
    if (($message['MessageId']??null)!==$document['message_id']
        || ($message['MessageType']??'')!=='Draft'
        || !empty($message['DraftIsTransformedToMessageIdList'])
        || integration_diadoc_id($message['FromBoxId']??null)!==integration_diadoc_id($document['box_id'])) {
        throw new ApiError('ezz_external_version','Черновик изменён или отправлен в Диадоке. Откат недоступен.',409);
    }
    if (!empty($message['DraftIsRecycled'])) return true;
    $attachment=workspace_ezz_diadoc_attachment($message);
    $roots=array_filter($message['Entities']??[],static fn(array $entity): bool=>
        ($entity['EntityType']??'')==='Attachment' && empty($entity['ParentEntityId']));
    $signatures=array_filter($message['Entities']??[],static fn(array $entity): bool=>($entity['EntityType']??'')==='Signature');
    if (($attachment['EntityId']??null)!==$document['entity_id'] || count($roots)!==1 || $signatures) {
        throw new ApiError('ezz_external_version','Состав или подписи черновика изменились. Откат недоступен.',409);
    }
    return false;
}

function workspace_ezz_diadoc_recycle_draft(array $document): void {
    $box=$document['box_id'];
    $draft=$document['message_id'];
    $data=workspace_ezz_document_version($document)['data'];
    workspace_ezz_diadoc_check_boxes($box,$data['carrierBox']);
    try {
        $access=integration_diadoc_access(true);
        $read=static fn()=>integration_diadoc_request($access,'/V6/GetMessage',['boxId'=>$box,'messageId'=>$draft]);
        if (workspace_ezz_diadoc_draft_recycled($read(),$document)) return;
        $query=http_build_query(['boxId'=>$box,'draftId'=>$draft],'','&',PHP_QUERY_RFC3986);
        try {
            integration_diadoc_http(INTEGRATION_DIADOC_API.'/RecycleDraft?'.$query,
                ['Authorization: Bearer '.$access,'Accept: application/json'],'');
        } catch (IntegrationServiceError $error) {
            if (!workspace_ezz_diadoc_draft_recycled($read(),$document)) throw $error;
            return;
        }
        if (!workspace_ezz_diadoc_draft_recycled($read(),$document)) {
            throw new ApiError('ezz_pending','Удаление черновика ещё не подтверждено Диадоком. Повторите откат.',409);
        }
    } catch (IntegrationServiceError $error) {
        throw new ApiError('ezz_diadoc','Диадок не подтвердил удаление черновика. '.workspace_ezz_diadoc_error_message($error),502);
    }
}

function workspace_ezz_diadoc_message(string $access,string $box,string $start): array {
    $visited=[];
    $current=$start;
    while (count($visited)<20 && !isset($visited[$current])) {
        $visited[$current]=true;
        $message=integration_diadoc_request($access,'/V6/GetMessage',['boxId'=>$box,'messageId'=>$current]);
        if (($message['MessageId']??null)!==$current || !empty($message['IsDeleted'])) break;
        $next=$message['DraftIsTransformedToMessageIdList']??[];
        if (!$next && empty($message['DraftIsRecycled'])) return $message;
        if (count($next)!==1 || !is_string($next[0]) || $next[0]==='') break;
        $current=$next[0];
    }
    throw new IntegrationServiceError('response','У черновика несколько версий. Сверьте заявку в Контуре.');
}

function workspace_ezz_diadoc_reply_entity(array $message,string $t1,string $box): ?array {
    $signed=[];
    $signer=integration_diadoc_id($box);
    if ($signer===null) return null;
    foreach ($message['Entities']??[] as $entity) {
        if (($entity['EntityType']??'')==='Signature' && integration_diadoc_id($entity['SignerBoxId']??null)===$signer) {
            $signed[$entity['ParentEntityId']??''][]=$entity;
        }
    }
    $replies=array_values(array_filter($message['Entities']??[],static fn(array $entity): bool=>
        ($entity['EntityType']??'')==='Attachment' && ($entity['ParentEntityId']??'')===$t1
        && isset($signed[$entity['EntityId']??''])
        && (str_starts_with((string)($entity['FileName']??''),'ON_ZAKZVPER_') ||
            ($entity['AttachmentType']??'')==='XmlSignatureRejection')));
    if (count($replies)>1) throw new IntegrationServiceError('response','В Контуре получено несколько ответов. Сверьте заявку.');
    if (!$replies) return null;
    $title=$replies[0];
    $signatures=array_filter($signed[$title['EntityId']],static fn(array $entity): bool=>
        empty($entity['IsApprovementSignature']) && !empty($entity['EntityId']));
    $title['carrierSignatureIds']=array_values(array_unique(array_column($signatures,'EntityId')));
    return $title;
}

function workspace_ezz_diadoc_signing_time(string $access,string $box,string $message,array $title,
    ?callable $request=null): ?string {
    if (count($title['carrierSignatureIds'])!==1) return null;
    $request??='integration_diadoc_request';
    try {
        $info=$request($access,'/GetSignatureInfo',[
            'boxId'=>$box,'messageId'=>$message,'entityId'=>$title['carrierSignatureIds'][0]]);
    } catch (IntegrationServiceError) {
        return null;
    }
    $ticks=filter_var($info['SigningTime']['Ticks']??null,FILTER_VALIDATE_INT,[
        'options'=>['min_range'=>621355968000000000,'max_range'=>3155378975999999999]]);
    return $ticks===false ? null : gmdate('Y-m-d H:i:s',intdiv($ticks-621355968000000000,10000000));
}

function workspace_ezz_diadoc_epd_status(array $document): array {
    foreach ($document['LastOuterDocflows']??[] as $flow) {
        $outer=$flow['OuterDocflow']??[];
        if (($outer['DocflowNamedId']??'')==='KlMt') return $outer['Status']??[];
    }
    return [];
}

function workspace_ezz_diadoc_observe(array $table,int $id,bool $recoverPending=true,?string $expectedOperation=null): void {
    $document=workspace_ezz_document($id);
    if (!$document || ($expectedOperation!==null && $document['operation_id']!==$expectedOperation)) return;
    if ($document['pending_json']!==null) {
        if (!$recoverPending) return;
        $pending=workspace_ezz_version($document['pending_json']);
        if ($pending && (bool)wquery('SELECT post_attempted FROM trip_ezz_carrier_replies WHERE record_id=?',[$id])->fetchColumn()) {
            workspace_ezz_diadoc_save($table,$id,$document['operation_id'],(int)$document['revision'],$pending);
        }
        return;
    }
    $accepted=$document['state']==='accepted';
    $backfill=$accepted ? workspace_ezz_reply_pending_details($id,$document['title_id']) : [];
    if (!$backfill && !in_array($document['state'],['draft','sent'],true)) return;
    $saved=workspace_ezz_document_version($document);
    $box=$document['box_id'];
    $carrier=$saved['data']['carrierBox'];
    workspace_ezz_diadoc_check_boxes($box,$carrier);
    try {
        $access=integration_diadoc_access(true);
        $message=workspace_ezz_diadoc_message($access,$box,$document['message_id']);
        $attachment=workspace_ezz_diadoc_attachment($message);
        $draft=($message['MessageType']??'')==='Draft';
        if (!$draft && (($message['MessageType']??'')!=='Letter'
            || integration_diadoc_id($message['ToBoxId']??null)!==integration_diadoc_id($carrier)
            || integration_diadoc_id($message['FromBoxId']??null)!==integration_diadoc_id($box))) {
            throw new IntegrationServiceError('response','Стороны отправленной ЭЗЗ расходятся с черновиком.');
        }
        if ($draft) {
            if ($message['MessageId']!==$document['message_id']) {
                throw new IntegrationServiceError('response','Черновик изменён в Контуре. Откройте актуальную версию там.');
            }
            return;
        }
        if ($document['state']==='draft') {
            $attachment=workspace_ezz_sent_message($message,$document);
        } elseif ($attachment['EntityId']!==$document['entity_id']) {
            throw new IntegrationServiceError('response','В отправленном документе изменился титул ЭЗЗ.');
        }
        $sentSignature=array_filter($message['Entities']??[],static fn(array $entity): bool=>
            ($entity['EntityType']??'')==='Signature' && ($entity['ParentEntityId']??'')===$attachment['EntityId']
            && integration_diadoc_id($entity['SignerBoxId']??null)===integration_diadoc_id($box));
        if (!$sentSignature) return;
        $response=workspace_ezz_diadoc_reply_entity($message,$attachment['EntityId'],$carrier);
        if ($accepted && ($response===null || $response['EntityId']!==$document['title_id']
            || $message['MessageId']!==$document['message_id'])) return;
        $reply=null;
        $epd=[];
        if ($response!==null && (!$accepted || !empty($backfill['transport']))) {
            $xml=integration_diadoc_request($access,'/V4/GetEntityContent',[
                'boxId'=>$box,'messageId'=>$message['MessageId'],'entityId'=>$response['EntityId']],binary:true);
            $reply=($response['AttachmentType']??'')==='XmlSignatureRejection'
                ? ['state'=>'rejected','reason'=>workspace_ezz_rejection_reason($xml)]
                : workspace_ezz_reply_parse($xml,preg_replace('/\.xml$/i','',$attachment['FileName']));
            if ($reply['state']==='accepted') {
                $epd=workspace_ezz_diadoc_epd_status(integration_diadoc_request($access,'/V3/GetDocument',[
                    'boxId'=>$box,'messageId'=>$message['MessageId'],'entityId'=>$attachment['EntityId']]));
                if (($epd['NamedId']??'')!=='4000211050' || ($epd['Type']??'')!=='Success') $reply=null;
            }
        }
        $signedAt=($reply['state']??null)==='accepted' || !empty($backfill['signingTime'])
            ? workspace_ezz_diadoc_signing_time($access,$box,$message['MessageId'],$response) : null;
    } catch (IntegrationServiceError $error) {
        throw new ApiError('ezz_diadoc','Не удалось получить статус ЭЗЗ. '.workspace_ezz_diadoc_error_message($error),502);
    }
    workspace_transaction(static function() use ($table,$id,$document,$message,$attachment,$response,$reply,$epd,$accepted,$signedAt): void {
        workspace_current_role_codes(true);
        workspace_role_matrix_state(true);
        workspace_ezz_require($table);
        $trip=workspace_ezz_trips($table,[$id],true,true)[$id]??null;
        $current=workspace_ezz_document($id,true);
        if (empty($trip['mayManage']) || !$current || $current['revision']!==$document['revision'] || $current['pending_json']!==null) return;
        if ($accepted) {
            if ($current['state']!=='accepted' || $current['title_id']!==$document['title_id']) return;
            if (($reply['state']??null)==='accepted') {
                wquery("UPDATE trip_ezz_carrier_replies SET transport_details=? WHERE record_id=? AND title_id=?
                    AND (".WORKSPACE_EZZ_REPLY_MISSING_DETAILS_SQL.")",
                    [wjson(workspace_ezz_reply_details($reply)),$id,$current['title_id']]);
            }
            if ($signedAt!==null) workspace_ezz_reply_store_signature_time($id,$current['title_id'],$signedAt);
            return;
        }
        $provider=$current;
        $provider['message_id']=$message['MessageId'];
        $provider['entity_id']=$provider['title_id']=$attachment['EntityId'];
        if ($current['state']==='draft') {
            // A send reservation may have appeared while the provider message was being read.
            try {
                workspace_ezz_sent_message($message,$current);
            } catch (IntegrationServiceError $error) {
                throw new ApiError('ezz_diadoc','Не удалось получить статус ЭЗЗ. '.workspace_ezz_diadoc_error_message($error),502);
            }
            $provider['revision']++;
            $provider['state']='sent';
            workspace_ezz_record_observation($current,$provider);
            $current=$provider;
        }
        if ($reply!==null) {
            $provider['revision']++;
            $provider['state']=$reply['state'];
            $provider['reason']=$reply['reason'];
            $provider['title_id']=$response['EntityId'];
            foreach ($epd['Details']??[] as $detail) {
                if (($detail['Code']??'')==='mt-id') {
                    $provider['external_uuid']=workspace_ezz_archive_guid($detail['Text']??null);
                }
            }
            if ($reply['state']==='accepted') {
                workspace_ezz_reply_apply($table,$trip,$current,$provider['title_id'],$reply,
                    preg_replace('/\.xml$/i','',$attachment['FileName']),$message['CreatedFromDraftId']??null);
                if ($signedAt!==null) workspace_ezz_reply_store_signature_time($id,$provider['title_id'],$signedAt);
            }
            workspace_ezz_record_observation($current,$provider);
        }
    },true);
}

/** Observations from the grid never retry a document-creation or sending request. */
function workspace_ezz_observe_live_status(array $table,int $id): void {
    if (workspace_ezz_fixture_enabled()) {
        workspace_ezz_observe($table,$id);
        return;
    }
    if (!workspace_ezz_diadoc_enabled()) return;
    $document=workspace_ezz_document($id);
    if (!$document || $document['pending_json']!==null) return;
    $backfill=$document['state']==='accepted' && workspace_ezz_reply_pending_details($id,$document['title_id']);
    if (!$backfill && !in_array($document['state'],['draft','sent'],true)) return;
    $lock='ezz-observe-'.$document['operation_id'];
    if (!(bool)wquery('SELECT GET_LOCK(?,0)',[$lock])->fetchColumn()) return;
    try {
        $claimed=wquery("UPDATE trip_ezz_documents SET status_checked_at=UTC_TIMESTAMP(6)
            WHERE record_id=? AND operation_id=? AND state=? AND pending_json IS NULL
            AND (status_checked_at IS NULL OR status_checked_at < UTC_TIMESTAMP(6) - INTERVAL 30 SECOND)",
            [$id,$document['operation_id'],$document['state']])->rowCount();
        if ($claimed) workspace_ezz_diadoc_observe($table,$id,false,$document['operation_id']);
    } finally {
        wquery('SELECT RELEASE_LOCK(?)',[$lock]);
    }
}

function workspace_ezz_rejection_reason(string $xml): string {
    $root=workspace_ezz_reply_xml($xml);
    $details=$root->xpath('//@ПричОтказ | //@ТекстУвед');
    $reason=$details ? mb_substr(trim((string)$details[0]),0,1000) : '';
    return $reason ?: 'Отказ в подписании. Подробнее в документе Контур.Логистики.';
}
