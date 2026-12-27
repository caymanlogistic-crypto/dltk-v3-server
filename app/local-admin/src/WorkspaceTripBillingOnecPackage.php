<?php
declare(strict_types=1);

const TRIP_BILLING_PACKAGE_ENTITIES=[
    'invoice'=>'Document_СчетНаОплатуПокупателю',
    'sale'=>'Document_РеализацияТоваровУслуг',
    'upd'=>'Document_СчетФактураВыданный',
];

function trip_billing_package_error(string $message): ApiError {
    return new ApiError('billing_package',$message,409);
}

function trip_billing_package_ref(string $operation,string $kind): string {
    if ($kind==='invoice') return $operation;
    $hex=hash('sha256','dltk-trip-billing:'.$kind.':'.$operation);
    return substr($hex,0,8).'-'.substr($hex,8,4).'-5'.substr($hex,13,3).'-a'.substr($hex,17,3).'-'.substr($hex,20,12);
}

function trip_billing_package_od_url(string $base,string $kind,?string $ref=null,string $suffix=''): string {
    $url=$base.rawurlencode(TRIP_BILLING_PACKAGE_ENTITIES[$kind]);
    if ($ref!==null) {
        if (onec_data_guid($ref)!==$ref) throw new LogicException('Invalid 1C reference');
        $url.="(guid'$ref')";
    }
    return $url.$suffix.(str_contains($suffix,'?') ? '&' : '?').'$format=json';
}

function trip_billing_package_accounting(array $details,string $publication): array {
    $path=private_dir().'/trip-client-billing-onec-accounting.json';
    $profiles=is_readable($path) ? json_decode((string)file_get_contents($path),true,12) : null;
    $profile=$profiles[$publication][$details['seller']][$details['contract']]??null;
    if (!is_array($profile) || ($profile['buyer']??null)!==$details['buyer']
        || ($profile['currency']??null)!==$details['currency']) {
        throw trip_billing_package_error('Для договора требуется проверенный профиль учёта 1С.');
    }
    return $profile;
}

function trip_billing_package_refs(array $values,array $names): array {
    $refs=[];
    foreach ($names as $key) {
        $ref=onec_data_guid($values[$key]??null);
        if ($ref===null || $ref==='00000000-0000-0000-0000-000000000000') {
            throw trip_billing_package_error('В профиле учёта 1С не заполнены счета учёта или аналитика услуги.');
        }
        $refs[$key]=$ref;
    }
    return $refs;
}

function trip_billing_package_sale(array $invoice,string $ref,array $profile): array {
    $common=array_intersect_key($invoice,array_fill_keys(['Date','Организация_Key','Контрагент_Key','ДоговорКонтрагента_Key',
        'ВалютаДокумента_Key','СуммаВключаетНДС','КурсВзаиморасчетов','КратностьВзаиморасчетов','СуммаДокумента'],true));
    $header=trip_billing_package_refs($profile['header']??[],['СчетУчетаРасчетовСКонтрагентом_Key',
        'СчетУчетаРасчетовПоАвансам_Key','БанковскийСчетОрганизации_Key']);
    $lines=[];
    foreach ($invoice['Товары'] as $line) {
        $item=$line['Номенклатура'];
        $accounting=trip_billing_package_refs($profile['items'][$item]??[],['СчетДоходов_Key','СчетРасходов_Key',
            'СчетУчетаНДСПоРеализации_Key','Субконто']);
        unset($line['Номенклатура'],$line['Номенклатура_Type']);
        $lines[]=$line+$accounting+['Номенклатура_Key'=>$item,
            'СчетНаОплатуПокупателю_Key'=>$invoice['Ref_Key'],'Субконто_Type'=>'StandardODATA.Catalog_НоменклатурныеГруппы'];
    }
    return $common+$header+['Ref_Key'=>$ref,'Комментарий'=>$invoice['Комментарий'],'Posted'=>false,
        'ВидОперации'=>'ПродажаКомиссия','СпособЗачетаАвансов'=>'НеЗачитывать','ЭтоУниверсальныйДокумент'=>false,
        'СчетНаОплатуПокупателю_Key'=>$invoice['Ref_Key'],'Услуги'=>$lines];
}

function trip_billing_package_upd(array $sale,string $ref,string $number,array $totals): array {
    $base=['ДокументОснование'=>$sale['Ref_Key'],
        'ДокументОснование_Type'=>'StandardODATA.'.TRIP_BILLING_PACKAGE_ENTITIES['sale']];
    return array_intersect_key($sale,array_fill_keys(['Date','Организация_Key','Контрагент_Key','ДоговорКонтрагента_Key',
        'ВалютаДокумента_Key','СуммаДокумента'],true))+$base+[
        'Ref_Key'=>$ref,'ВидСчетаФактуры'=>'НаРеализацию','КодВидаОперации'=>'01','Выставлен'=>true,
        'ДатаВыставления'=>$sale['Date'],'КодСпособаВыставления'=>1,
        'СчетФактураБезНДС'=>!array_filter($sale['Услуги'],static fn(array $line): bool=>$line['СтавкаНДС']!=='БезНДС'),
        'СуммаНДСДокумента'=>workspace_trip_amount_minor($totals['vat'])/100,
        'ДокументыОснования'=>[['LineNumber'=>'1']+$base],
        'ДокументыОбОтгрузке'=>[['LineNumber'=>'1','НаименованиеДокумента'=>'Акт',
            'НомерДокумента'=>$number,'ДатаДокумента'=>$sale['Date'],'НомераСтрок'=>'']]];
}

function trip_billing_package_display_number(string $number): string {
    return preg_match('/^00БП-0*([1-9][0-9]*)$/uD',$number,$match) ? $match[1] : $number;
}

function trip_billing_package_copy(array $response,array $payload): array {
    $data=$response['data']??[];
    $version=trip_billing_onec_write_version($response);
    $rawNumber=$data['Number']??null;
    // OData can return the UPD number with one padding space on the right.
    // Keep the raw value in the document hash used for rollback.
    $number=isset($payload['ДокументыОбОтгрузке']) && is_string($rawNumber) && str_ends_with($rawNumber,' ')
        ? substr($rawNumber,0,-1) : $rawNumber;
    $immutable=array_diff_key($payload,['Posted'=>true,'ЭтоУниверсальныйДокумент'=>true]);
    $shipmentNumber=$immutable['ДокументыОбОтгрузке'][0]['НомерДокумента']??null;
    if (is_string($shipmentNumber)) {
        // 1C may store the printed number of the linked realization in this field.
        $printed=trip_billing_package_display_number($shipmentNumber);
        if (($data['ДокументыОбОтгрузке'][0]['НомерДокумента']??null)===$printed) {
            $immutable['ДокументыОбОтгрузке'][0]['НомерДокумента']=$printed;
        }
    }
    if ($response['http']!==200 || $version===null || ($data['DataVersion']??null)!==$version
        || ($data['DeletionMark']??null)!==false || !is_bool($data['Posted']??null)
        || !is_string($number) || !preg_match('/^[0-9A-Za-zА-Яа-яЁё._-]{1,60}$/Du',$number)
        || !trip_billing_onec_snapshot_matches($data,$immutable)) {
        throw trip_billing_package_error('1С не подтвердила состояние документа комплекта.');
    }
    return ['version'=>$version,'hash'=>trip_billing_onec_document_hash($data,$payload),'number'=>$number,
        'posted'=>$data['Posted'],'universal'=>$data['ЭтоУниверсальныйДокумент']??null];
}

function trip_billing_package_create(array &$doc,string $url,string $collection,callable $request,callable $save): array {
    if (isset($doc['proof'])) {
        if (empty($doc['owned'])) throw trip_billing_package_error('Для документа найден исходный ключ. Требуется подтвердить результат его создания.');
        return $doc['proof'];
    }
    $read=$request('GET',$url);
    $payload=$doc['payload'];
    if ($read['http']===404 && empty($doc['createAttempt'])) {
        $doc['createAttempt']=true;
        $save();
        $answer=$request('POST',$collection,$payload);
        if (in_array($answer['http'],[400,401,403,405,415,422],true)) {
            $doc['createAttempt']=false;
            $save();
            throw trip_billing_package_error('1С отклонила документ комплекта. Проверьте подключение и реквизиты.');
        }
        if ($answer['http']===201 && ($answer['data']['Ref_Key']??null)===$payload['Ref_Key']
            && trip_billing_onec_write_version($answer)!==null) {
            $doc['created']=trip_billing_package_copy(array_replace($answer,['http'=>200]),$payload);
            $save();
        }
        $read=$request('GET',$url);
    }
    $proof=trip_billing_package_copy($read,$payload);
    if (empty($doc['createAttempt']) || $proof['posted']
        || (isset($payload['ЭтоУниверсальныйДокумент']) && $proof['universal']!==$payload['ЭтоУниверсальныйДокумент'])
        || (isset($doc['created']) && $proof!==$doc['created'])) {
        throw trip_billing_package_error('Документ 1С отличается от исходной заявки. Проверьте комплект.');
    }
    // Keep the reconciliation, but never finish a package that lacks proof of ownership for rollback.
    $doc['owned']=isset($doc['created']);
    $doc['proof']=$proof;
    $save();
    if (!$doc['owned']) throw trip_billing_package_error('Для документа найден исходный ключ. Требуется подтвердить результат его создания.');
    return $proof;
}

function trip_billing_package_current(array $doc,string $url,callable $request): array {
    $read=$request('GET',$url);
    if (trip_billing_package_copy($read,$doc['payload'])!==($doc['proof']??null)) {
        throw trip_billing_package_error('Документ комплекта изменился в 1С. Сверьте его перед продолжением.');
    }
    return $read['data'];
}

function trip_billing_package_transition(array &$doc,string $url,string $method,array $change,callable $request,callable $save): void {
    $field=array_key_first($change);
    $before=$doc['proof'];
    $base=explode('?', $url,2)[0];
    $action=$change[$field] ? '/Post?PostingModeOperational=false&$format=json' : '/Unpost?$format=json';
    if (!isset($doc['transition'])) {
        $data=trip_billing_package_current($doc,$url,$request);
        if ($data[$field]===$change[$field]) return;
        $doc['transition']=['method'=>$method,'change'=>$change,'expected'=>trip_billing_onec_document_hash(
            array_replace($data,$change),$doc['payload'])];
        $save();
    }
    $pending=$doc['transition'];
    if ($pending['method']!==$method || $pending['change']!==$change) {
        throw trip_billing_package_error('Сначала подтвердите результат предыдущего изменения в 1С.');
    }
    if (!isset($pending['receipt'])) {
        // A repeat may mutate only the original version. Unexpected new versions require reconciliation.
        trip_billing_package_current($doc,$url,$request);
        $answer=$request($method,$method==='POST' ? $base.$action : $url,$method==='POST' ? null : $change,$before['version']);
        if (!in_array($answer['http'],[200,204],true)) {
            throw trip_billing_package_error('1С не подтвердила изменение документа комплекта.');
        }
        $doc['transition']['receipt']=['version'=>trip_billing_onec_write_version($answer)];
        $save();
        $pending=$doc['transition'];
    }
    $after=trip_billing_package_copy($request('GET',$url),$doc['payload']);
    $receipt=$pending['receipt']['version'];
    if ($receipt===null || $after['version']===$before['version'] || $after['version']!==$receipt
        || $after['hash']!==$pending['expected']) {
        throw trip_billing_package_error('1С вернула неподтверждённое состояние после изменения документа.');
    }
    $doc['proof']=$after;
    unset($doc['transition']);
    $save();
}

function trip_billing_package_linked_upd(string $base,string $sale,callable $request): array {
    $query=http_build_query(['$filter'=>"ДокументОснование eq '$sale'",'$select'=>'Ref_Key,ДокументОснование,ДокументОснование_Type',
        '$top'=>2],'','&',PHP_QUERY_RFC3986);
    $refs=[];
    foreach ([TRIP_BILLING_PACKAGE_ENTITIES['upd'],TRIP_BILLING_PACKAGE_ENTITIES['upd'].'_ДокументыОснования'] as $collection) {
        $read=$request('GET',$base.rawurlencode($collection).'?$format=json&'.$query);
        $rows=$read['data']['value']??null;
        if ($read['http']!==200 || !is_array($rows) || !array_is_list($rows) || count($rows)>1
            || !empty($read['data']['odata.nextLink']) || !empty($read['data']['@odata.nextLink'])) {
            throw trip_billing_package_error('1С не подтвердила связи реализации и УПД.');
        }
        foreach ($rows as $item) {
            $ref=onec_data_guid($item['Ref_Key']??null);
            if ($ref===null || ($item['ДокументОснование']??null)!==$sale
                || ($item['ДокументОснование_Type']??null)!=='StandardODATA.'.TRIP_BILLING_PACKAGE_ENTITIES['sale']) {
                throw trip_billing_package_error('1С вернула неподтверждённую связь реализации и УПД.');
            }
            $refs[$ref]=$ref;
        }
    }
    return array_values($refs);
}

function trip_billing_package_issue_onec(array &$docs,string $base,string $updRef,array $totals,callable $request,callable $save): string {
    $url=static fn(string $kind): string=>trip_billing_package_od_url($base,$kind,$docs[$kind]['payload']['Ref_Key']);
    trip_billing_package_create($docs['invoice'],$url('invoice'),trip_billing_package_od_url($base,'invoice'),$request,$save);
    trip_billing_package_current($docs['invoice'],$url('invoice'),$request);
    trip_billing_package_check_links($docs,$base,'invoice',$request);
    trip_billing_package_create($docs['sale'],$url('sale'),trip_billing_package_od_url($base,'sale'),$request,$save);
    $number=$docs['invoice']['proof']['number'];
    if ($docs['sale']['proof']['number']!==$number) {
        throw trip_billing_package_error('Номера счёта и реализации в 1С различаются. Проверьте комплект в 1С.');
    }
    if (!$docs['sale']['proof']['posted']) {
        trip_billing_package_transition($docs['sale'],$url('sale'),'POST',['Posted'=>true],$request,$save);
    }
    if ($docs['sale']['proof']['universal']!==true) {
        trip_billing_package_transition($docs['sale'],$url('sale'),'PATCH',['ЭтоУниверсальныйДокумент'=>true],$request,$save);
    }
    trip_billing_package_current($docs['sale'],$url('sale'),$request);
    $sale=$docs['sale']['payload'];
    $linked=trip_billing_package_linked_upd($base,$sale['Ref_Key'],$request);
    if ($linked!==[] && ($linked!==[$updRef] || empty($docs['upd']['createAttempt']))) {
        throw trip_billing_package_error('К реализации в 1С уже привязан другой УПД.');
    }
    if (!isset($docs['upd'])) {
        $docs['upd']=['payload'=>trip_billing_package_upd($sale,$updRef,$number,$totals)];
        $save();
    }
    $updUrl=trip_billing_package_od_url($base,'upd',$updRef);
    $proof=trip_billing_package_create($docs['upd'],$updUrl,trip_billing_package_od_url($base,'upd'),$request,$save);
    if ($proof['number']!==$number) {
        throw trip_billing_package_error('Номер УПД в 1С отличается от номера счёта. Проверьте комплект в 1С.');
    }
    if (!$docs['upd']['proof']['posted']) {
        trip_billing_package_transition($docs['upd'],$updUrl,'POST',['Posted'=>true],$request,$save);
    }
    trip_billing_package_current($docs['invoice'],$url('invoice'),$request);
    trip_billing_package_current($docs['sale'],$url('sale'),$request);
    trip_billing_package_current($docs['upd'],$updUrl,$request);
    if (trip_billing_package_check_links($docs,$base,'invoice',$request)!==[$sale['Ref_Key']]) {
        throw trip_billing_package_error('1С не подтвердила единственную реализацию для исходного счёта.');
    }
    if (trip_billing_package_linked_upd($base,$sale['Ref_Key'],$request)!==[$updRef]) {
        throw trip_billing_package_error('1С не подтвердила единственный УПД для реализации.');
    }
    return $number;
}

function trip_billing_package_assert_absent(string $base,string $kind,string $ref,callable $request): void {
    $find=trip_billing_package_od_url($base,$kind).'&$select=Ref_Key&$top=1&$filter='.rawurlencode("Ref_Key eq guid'$ref'");
    $filter=$request('GET',$find);
    if ($filter['http']!==200 || ($filter['data']['value']??null)!==[]
        || !empty($filter['data']['odata.nextLink']) || !empty($filter['data']['@odata.nextLink'])) {
        throw trip_billing_package_error('1С не подтвердила физическое удаление документа.');
    }
}

function trip_billing_package_delete(array &$doc,string $base,string $kind,callable $request,callable $save,callable $checkLinks): void {
    if (!empty($doc['deleted']) || empty($doc['createAttempt'])) return;
    $ref=$doc['payload']['Ref_Key'];
    $url=trip_billing_package_od_url($base,$kind,$ref);
    if (!empty($doc['deleteAttempt']) && $request('GET',$url)['http']===404) {
        trip_billing_package_assert_absent($base,$kind,$ref,$request);
        $doc['deleted']=true;
        $save();
        return;
    }
    trip_billing_package_current($doc,$url,$request);
    $checkLinks($kind);
    $doc['deleteAttempt']=true;
    $save();
    $result=$request('DELETE',$url,null,$doc['proof']['version']);
    if ($result['http']!==204 || $request('GET',$url)['http']!==404) {
        throw trip_billing_package_error('1С не подтвердила физическое удаление документа.');
    }
    trip_billing_package_assert_absent($base,$kind,$ref,$request);
    $doc['deleted']=true;
    $save();
}

function trip_billing_package_check_rollback_onec(array $docs,string $base,callable $request): void {
    foreach ($docs as $kind=>$doc) {
        if (!empty($doc['deleted']) || empty($doc['createAttempt'])) continue;
        if (empty($doc['owned']) || empty($doc['proof'])) {
            throw trip_billing_package_error('Для удаления требуется подтверждение исходного документа 1С.');
        }
        $url=trip_billing_package_od_url($base,$kind,$doc['payload']['Ref_Key']);
        if (!empty($doc['deleteAttempt']) && $request('GET',$url)['http']===404) {
            trip_billing_package_assert_absent($base,$kind,$doc['payload']['Ref_Key'],$request);
            continue;
        }
        if (empty($doc['transition']['receipt'])) trip_billing_package_current($doc,$url,$request);
        trip_billing_package_check_links($docs,$base,$kind,$request);
    }
}

function trip_billing_package_check_links(array $docs,string $base,string $kind,callable $request): array {
    if ($kind==='sale') {
        $linked=trip_billing_package_linked_upd($base,$docs['sale']['payload']['Ref_Key'],$request);
        $own=empty($docs['upd']['deleted']) && !empty($docs['upd']['createAttempt']) ? $docs['upd']['payload']['Ref_Key'] : null;
        if ($linked!==[] && $linked!==[$own]) {
            throw trip_billing_package_error('К реализации привязан другой УПД. Откат не выполнен.');
        }
        return $linked;
    }
    if ($kind==='invoice') {
        $ref=$docs['invoice']['payload']['Ref_Key'];
        $query=http_build_query(['$filter'=>"СчетНаОплатуПокупателю_Key eq guid'$ref'",'$select'=>'Ref_Key','$top'=>2],
            '','&',PHP_QUERY_RFC3986);
        $answer=$request('GET',trip_billing_package_od_url($base,'sale').'&'.$query);
        $ownSale=empty($docs['sale']['deleted']) && !empty($docs['sale']['createAttempt']) ? $docs['sale']['payload']['Ref_Key'] : null;
        $found=$answer['data']['value']??null;
        if ($answer['http']!==200 || !is_array($found) || !array_is_list($found) || count($found)>1
            || !empty($answer['data']['odata.nextLink']) || !empty($answer['data']['@odata.nextLink'])
            || ($found!==[] && array_column($found,'Ref_Key')!==[$ownSale])) {
            throw trip_billing_package_error('К счёту привязана другая реализация. Проверьте комплект.');
        }
        return array_column($found,'Ref_Key');
    }
    return [];
}

function trip_billing_package_rollback_onec(array &$docs,string $base,callable $request,callable $save): void {
    if (!empty($docs['sale']['proof']['universal']) && empty($docs['sale']['deleted']) && empty($docs['sale']['deleteAttempt'])) {
        trip_billing_package_check_links($docs,$base,'sale',$request);
        trip_billing_package_transition($docs['sale'],trip_billing_package_od_url($base,'sale',$docs['sale']['payload']['Ref_Key']),
            'PATCH',['ЭтоУниверсальныйДокумент'=>false],$request,$save);
    }
    foreach (['upd','sale','invoice'] as $kind) {
        if (empty($docs[$kind]['createAttempt']) || !empty($docs[$kind]['deleted'])) continue;
        $doc=&$docs[$kind];
        if (empty($doc['deleteAttempt']) && $doc['proof']['posted']) {
            trip_billing_package_check_links($docs,$base,$kind,$request);
            trip_billing_package_transition($doc,trip_billing_package_od_url($base,$kind,$doc['payload']['Ref_Key']),
                'POST',['Posted'=>false],$request,$save);
        }
        trip_billing_package_delete($doc,$base,$kind,$request,$save,
            static fn(string $current)=>trip_billing_package_check_links($docs,$base,$current,$request));
    }
}
