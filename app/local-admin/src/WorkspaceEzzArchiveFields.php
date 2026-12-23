<?php
declare(strict_types=1);

/** Filed values of the sender title (FNS format, form 1110361). */
function workspace_ezz_archive_title_fields(SimpleXMLElement $root,array $message): array {
    $document=$root->Документ;
    $order=$document->СодИнфГО;
    $contract=$document->ДогОргПрвз;
    $cargo=count($order->ОпГруз??[])===1 ? $order->ОпГруз : null;
    $vehicle=$order->ПарТСПрвз;
    $supply=$order->ПунктПод;
    $date=static function(string $value): string {
        $parsed=DateTimeImmutable::createFromFormat('!d.m.Y',$value);
        return $parsed && $parsed->format('d.m.Y')===$value ? $parsed->format('Y-m-d') : '';
    };
    $time=static function(string $value,string $offsetKnown): string {
        if ($offsetKnown!=='1') return '';
        $parsed=DateTimeImmutable::createFromFormat('!d.m.Y\TH:i:sP',$value);
        return $parsed && $parsed->format('d.m.Y\TH:i:sP')===$value
            ? $parsed->setTimezone(new DateTimeZone('Europe/Moscow'))->format('Y-m-d\TH:i') : '';
    };
    $fields=[
        'creator'=>(string)$document['НаимЭкСубСост'],'number'=>(string)$order['НомЗак'],'date'=>$date((string)$order['ДатаЗак']),
        'contractName'=>(string)$contract['НаимДок'],'contractNumber'=>(string)$contract['НомерДок'],
        'contractDate'=>$date((string)$contract['ДатаДок']),
        'supplyAddress'=>workspace_ezz_archive_title_address($supply->АдрПунктПод->Адрес??null),
        'supplyTime'=>$time((string)$supply['ДатВрПод'],(string)$supply['НалКоорТочВрПод']),
        'deadlines'=>(string)$order['ПредСрПрвз'],
        'cargoCondition'=>(string)($cargo['СостГруз']??''),'cargoPackaging'=>(string)($cargo['ВидТар']??''),
        'cargoPlaces'=>(string)($cargo['КолГрМест']??''),'cargoGross'=>(string)($cargo?->МасГруз['МасБрутЗнач']??''),
        'cargoNet'=>(string)($cargo?->МасГруз['МасНетЗнач']??''),'cargoVolume'=>(string)($cargo['Объем']??''),
        'cargoLength'=>(string)($cargo?->РазмерГрМест['ДлЗнач']??''),'cargoWidth'=>(string)($cargo?->РазмерГрМест['ШирЗнач']??''),
        'cargoHeight'=>(string)($cargo?->РазмерГрМест['ВысЗнач']??''),'weighing'=>(string)($cargo['МетОпрМасс']??''),
        'distribution'=>['0'=>'Possible','1'=>'NotPossible'][(string)($cargo['РаспрГр']??'')]??'',
        'divisibility'=>['0'=>'Indivisible','1'=>'Divisible'][(string)($cargo['ДелГр']??'')]??'',
        'vehicleType'=>(string)$vehicle['Тип'],'vehicleWeight'=>(string)$vehicle['Грузопод'],'vehicleVolume'=>(string)$vehicle['Вместим'],
        'sanitary'=>(string)$order['УкНормПрвз'],'food'=>(string)$order['ПрвзПищПрод'],'other'=>(string)$order['ИныеУслв'],
    ];
    $cargoNames=[];
    foreach ($order->ОпГруз??[] as $item) $cargoNames[]=(string)$item['НаимГруз'];
    $fields['cargoName']=implode(' · ',array_filter($cargoNames));

    foreach (['shipper'=>[$order->СвГО,'FromBoxId'],'carrier'=>[$order->СвПрв,'ToBoxId']] as $side=>[$party,$box]) {
        $identity=count($party->ИдСв??[])===1 ? $party->ИдСв->children() : null;
        $identity=count($identity??[])===1 ? $identity[0] : null;
        $name=(string)($identity['НаимОрг']??$identity['Наим']??'');
        if ($name==='') {
            $person=$identity?->ФИО;
            $name=trim(implode(' ',[(string)($person['Фамилия']??''),(string)($person['Имя']??''),(string)($person['Отчество']??'')]));
        }
        $fields[$side.'Name']=$name;
        $fields[$side.'Inn']=(string)($identity['ИННЮЛ']??$identity['ИННФЛ']??$identity['ИНН']??'');
        $fields[$side.'Box']=workspace_ezz_archive_guid($message[$box]??null)??'';
        $phones=[];
        foreach ($party->Конт->Тлф??[] as $phone) $phones[]=(string)$phone;
        $fields[$side.'Phone']=implode(', ',array_filter($phones));
    }
    if (preg_match('/^ON_ZAKZVGO_(2[A-Z0-9][A-Z0-9@.\-]{2,45})_(2[A-Z0-9][A-Z0-9@.\-]{2,45})_/iD',
        (string)$root['ИдФайл'],$identifiers)) {
        $fields['recipientParticipant']=$identifiers[1];
        $fields['senderParticipant']=$identifiers[2];
    }

    // The existing form shows one loading point followed by its unloading points.
    $loading=null;
    $unloading=[];
    foreach ($order->АдрПункт??[] as $point) {
        $values=['address'=>workspace_ezz_archive_title_address($point->АдресПункт->Адрес??null),
            'time'=>$time((string)$point['ДатВрОпер'],(string)$point['НалКоорТочВрОпер'])];
        if ((string)$point['Опер']==='Погрузка') {
            $loading??=$values+['owner'=>(string)($point->ОргВладИнфр['НаимВладИнфр']??''),
                'ownerInn'=>(string)($point->ОргВладИнфр['ИННВладИнфр']??'')];
        } elseif ((string)$point['Опер']==='Выгрузка') {
            $unloading[]=['position'=>(int)$point['ПорНомПункт'],'values'=>$values];
        }
    }
    usort($unloading,static fn(array $a,array $b): int=>$a['position']<=>$b['position']);
    $fields['points']=$loading || $unloading ? [$loading??[],...array_column($unloading,'values')] : [];
    return array_filter($fields,static fn(string|array $value): bool=>$value!=='');
}

function workspace_ezz_archive_title_address(?SimpleXMLElement $address): string {
    if ($address===null) return '';
    $text=(string)($address->АдрИнф['АдрТекст']??'');
    if ($text!=='') return $text;
    $parts=[];
    foreach (['Индекс','КодРегион','Район','Город','НаселПункт','Улица','Дом','Корпус','Кварт','ИныеСвед'] as $name) {
        $parts[]=(string)($address->АдрРФ[$name]??'');
    }
    if (isset($address->АдрФИАС)) {
        $parts[]=(string)$address->АдрФИАС['Индекс'];
        $parts[]=(string)$address->АдрФИАС->Регион;
        foreach ($address->АдрФИАС->children() as $part) {
            $parts[]=trim((string)($part['Тип']??$part['Вид']??'').' '.(string)($part['Наим']??$part['Номер']??''));
        }
    }
    return implode(', ',array_filter($parts));
}

function workspace_ezz_archive_visible_fields(array $table,array $fields): array {
    $can=static fn(string $field): bool=>workspace_can('field',$field,'view',$table['id']);
    $links=vitrine_catalog_links($table);
    $catalog=static fn(string $field): bool=>$can($field) && isset($links[$field]['id'])
        && workspace_can('catalog',(string)$links[$field]['id'],'view',$table['id']);
    $canLoad=$catalog('E');
    $canUnload=$catalog('K');
    $canTime=$can('C') || $can('G');
    $canCarrier=$catalog('S');
    $allowed=[
        'carrierName'=>$canCarrier,'carrierInn'=>$canCarrier,'carrierBox'=>$canCarrier,
        'carrierPhone'=>$canCarrier,'recipientParticipant'=>$canCarrier,
        'contractName'=>$canCarrier,'contractNumber'=>$canCarrier,'contractDate'=>$canCarrier,
        'supplyAddress'=>$canLoad,'supplyTime'=>$canLoad && $canTime,'deadlines'=>$canTime,
        'cargoName'=>$can('AK'),'cargoCondition'=>$can('AK'),'cargoPlaces'=>$can('AJ'),
        'cargoGross'=>$can('AI'),'cargoNet'=>$can('AI'),'weighing'=>$can('AI'),
        'cargoPackaging'=>$can('I'),'cargoVolume'=>$can('I'),'cargoLength'=>$can('I'),'cargoWidth'=>$can('I'),'cargoHeight'=>$can('I'),
        'distribution'=>$can('AK'),'divisibility'=>$can('AK'),
    ];
    foreach ($fields['points']??[] as $index=>$point) {
        if (($index===0 && !$canLoad && !$canUnload) || ($index>0 && !$canUnload)) {
            unset($fields['points'][$index]);
            continue;
        }
        $fields['points'][$index]=$index===0 && !$canLoad ? [] : $point;
        if (!$canTime) unset($fields['points'][$index]['time']);
    }
    return array_diff_key($fields,array_filter($allowed,static fn(bool $visible): bool=>!$visible));
}
