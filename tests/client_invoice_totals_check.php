<?php
declare(strict_types=1);

require_once __DIR__.'/../app/local-admin/src/bootstrap.php';
require_once __DIR__.'/../app/local-admin/src/VitrineClipboard.php';
require_once __DIR__.'/../app/local-admin/src/WorkspaceTripBilling.php';
require_once __DIR__.'/../app/local-admin/src/WorkspaceTerminalInvoices.php';

$chargeDays=['terminalItems'=>['clientStorageDays'=>['BC'=>'4','BE'=>'0']]];
$quantity=trip_billing_calculated_quantity('BF_SVH',$chargeDays,[]);
$storagePrice=trip_billing_price_for_quantity(2865000,22,$quantity);
$storageLine=trip_billing_source_gross_line(['included'=>true,'quantity'=>$quantity,'price'=>$storagePrice,'vat'=>'22'],2865000,$quantity);
if ($quantity!=='4' || $storageLine['sourceGross']!==2865000
    || workspace_trip_amount_minor(client_invoice_totals([$storageLine])['gross'])!==2865000
    || trip_billing_calculated_quantity('BO',[],['BM'=>'2,5'])!=='2.5'
    || trip_billing_calculated_quantity('BF_TERMINAL',$chargeDays,[])!==null) {
    throw new RuntimeException('Calculated billing quantities must preserve the exact source amount.');
}

$groups=trip_billing_validate_groups([['id'=>'inspection','label'=>'Досмотр','services'=>['BJ','BG']]]);
$parentKey='319:BJ';
$manualProduct='12345678-0000-4000-8000-000000000001';
$manualKey='319:'.trip_billing_manual_service($manualProduct);
$base=['included'=>true,'quantity'=>'1','vat'=>'22'];
$amounts=[$parentKey=>['record'=>319,'row'=>319,'service'=>'BJ','group'=>'inspection','original'=>7544000,
    'basis'=>'inspection-fixture','line'=>$base+['price'=>trip_billing_price_for_quantity(7544000,22,null)]],
    '319:BG'=>['record'=>319,'row'=>319,'service'=>'BG','group'=>'inspection','original'=>740000,
        'basis'=>'crane-fixture','line'=>$base+['price'=>trip_billing_price_for_quantity(740000,22,null)]]];
$manual=trip_billing_composition_manual_input([['record'=>319,'templateKey'=>$manualProduct,'gross'=>'59440','sourceKey'=>$parentKey]]);
$manualOption=[$manualProduct=>['preset'=>$base]];
$sources=trip_billing_composition_sources($amounts,$manual,$manualOption,[319=>['row'=>319]],[],['billingGroups'=>$groups]);
$inspectionTotals=client_invoice_totals(array_column($sources,'line'));
if (array_column($sources,'original')!==[1600000,740000,5944000]
    || workspace_trip_amount_minor($inspectionTotals['gross'])!==8284000
    || array_column(trip_billing_unique_claim_sources($sources),'service')!==['BJ','BG',substr($manualKey,4)]
    || trip_billing_group_for_service('BJ',$groups)!=='inspection') {
    throw new RuntimeException('A manual line split must preserve the source amount and deduplicate claims.');
}

$manualInput=['record'=>319,'templateKey'=>$manualProduct,'gross'=>'6000','sourceKey'=>null];
$manualTemplate=[$manualProduct=>['preset'=>$base+['product'=>$manualProduct,'text'=>'Учебная услуга']]];
$manualRequest=['selectedKeys'=>[],'manualRows'=>[$manualInput]];
$oldFingerprint=trip_billing_request_composition($manualRequest,[319]);
foreach (['1'=>'same','01,000'=>'same','3'=>'different'] as $value=>$expected) {
    $manualRequest['manualRows'][0]['quantity']=(string)$value;
    if ((trip_billing_request_composition($manualRequest,[319])===$oldFingerprint)!==($expected==='same')) {
        throw new RuntimeException('Request retries must distinguish manual quantities and accept legacy unit rows.');
    }
}
foreach (['','0','0,000','-3','1.1234','1e2','3 ч','1000000',null,[],true,2] as $invalidQuantity) {
    try {
        trip_billing_composition_manual_input([$manualInput+['quantity'=>$invalidQuantity]]);
        throw new RuntimeException('Invalid manual quantity accepted.');
    } catch (ApiError $e) {
        if ($e->publicCode!=='invalid_billing') throw $e;
    }
}
foreach ([['3','3','6000',163934],['2,5','2.5','6000,01',196722],['0.125','0.125','12,20',8000]] as [$raw,$normalized,$gross,$price]) {
    foreach ([null,$parentKey] as $parent) {
        $input=trip_billing_composition_manual_input([array_replace($manualInput,[
            'quantity'=>$raw,'gross'=>$gross,'sourceKey'=>$parent])]);
        $parts=trip_billing_composition_sources($parent ? $amounts : [],$input,$manualTemplate,[319=>['row'=>319]],[],[]);
        $source=$parts[$manualKey];
        $line=$source['line'];
        unset($line['sourceGross']);
        $restored=trip_billing_source_gross_lines([$line],[$source])[0];
        $total=client_invoice_totals(array_column($parts,'line'));
        if ($restored['quantity']!==$normalized || workspace_trip_amount_minor($restored['price'])!==$price
            || $restored['sourceGross']!==workspace_trip_amount_minor($gross)
            || workspace_trip_amount_minor($total['gross'])!==($parent ? 8284000 : workspace_trip_amount_minor($gross))) {
            throw new RuntimeException('Manual quantity changed the gross amount, unit price or allocation.');
        }
        if ($normalized==='3') {
            $payload=trip_billing_demo_onec_payload('fixture-record','2026-01-01T10:00:00',[
                'lines'=>[$restored],'seller'=>'seller','buyer'=>'buyer','contract'=>'contract','currency'=>'currency']);
            $item=$payload['Товары'][0];
            if ($item['Количество']!==3.0 || $item['Цена']!==1639.34 || $item['Сумма']!==4918.03
                || $item['СуммаНДС']!==1081.97 || (float)$payload['СуммаДокумента']!==6000.0) {
                throw new RuntimeException('Manual billing must send quantity, unit price and exact net and VAT to 1C.');
            }
        }
    }
}

$manualTextOption=[$manualProduct=>['preset'=>$base+['text'=>'ПРР {сдача}, водитель {водитель}']]];
foreach ([
    [[], 'Для текста ручной услуги нужен доступ к M «Сдача», P «ФИО»'],
    [['M'=>true], 'Для текста ручной услуги нужен доступ к P «ФИО». Для текста ручной услуги заполните M «Сдача»'],
    [['M'=>true,'P'=>true], 'Для текста ручной услуги заполните M «Сдача», P «ФИО»'],
] as [$visible,$message]) {
    try {
        trip_billing_composition_sources($amounts,$manual,$manualTextOption,
            [319=>['row'=>319,'newTextFieldsVisible'=>$visible]],[],['billingGroups'=>$groups]);
        throw new RuntimeException('Missing fields in the manual line must block the invoice.');
    } catch (ApiError $error) {
        if ($error->httpStatus!==409 || $error->publicMessage!==$message) throw $error;
    }
}

[$ledger,$ledgerAliases]=terminal_invoice_client_bill_amounts(['tripSources'=>array_values($sources),
    'lines'=>array_column($sources,'line')]);
if ($ledger!==['319:BJ'=>7544000,'319:BG'=>740000] || $ledgerAliases!==[$manualKey=>true]) {
    throw new RuntimeException('Settlement must combine fragments by source and ignore the repeat-prevention claim.');
}

$composition=trip_billing_composition_view($amounts,$amounts,[],$manual,$groups,[319=>['id'=>319,'row'=>319]]);
$storedLines=array_column($sources,'line');
$storedLines[0]['text']='Досмотр · точное название';
$storedLines[1]=array_replace($storedLines[1],['text'=>'Крановые работы · точное название','price'=>'6 500']);
unset($storedLines[1]['sourceGross']);
$lineSources=[];
foreach ($sources as $key=>$source) $lineSources[]=$source+['key'=>$key];
$editor=trip_billing_refresh_composition_lines($composition,$lineSources,$storedLines);
if ($editor['rows'][0]['line']['text']!=='Досмотр · точное название'
    || $editor['rows'][0]['line']['price']!==$amounts[$parentKey]['line']['price']
    || $editor['rows'][1]['line']!==$storedLines[1]) {
    throw new RuntimeException('The composer must show saved edits without reducing the split base twice.');
}

foreach ([
    [[$manualKey=>array_replace($manual[$manualKey],['gross'=>'75 440'])],[],[319=>['row'=>319]]],
    [$manual,[319=>[substr($manualKey,4)=>['draft_id'=>1]]],[319=>['row'=>319]]],
    [[$manualKey=>array_replace($manual[$manualKey],['sourceKey'=>null])],[],
        [319=>['row'=>319,'legacyGroups'=>['terminal'=>'legacy fixture']]]],
] as [$invalid,$claims,$rows]) {
    try {
        trip_billing_composition_sources($amounts,$invalid,$manualOption,$rows,$claims,[]);
        throw new RuntimeException('An invalid or previously issued manual line was unexpectedly accepted.');
    } catch (ApiError $error) {
        if ($error->getMessage()==='') throw $error;
    }
}

$acts = [
    ['15.12.2026', true],
    [' 29.02.2028 ', true],
    ['29.02.2026', false],
    ['31.04.2026', false],
    ['01.01.1999', false],
    ['15.12.26', false],
    ['2026-12-15', false],
    ['15122026', false],
    ['Да', false],
    ['', false],
];
foreach ($acts as [$value, $expected]) {
    if (trip_billing_has_act_date($value)!==$expected) {
        throw new RuntimeException('Unexpected billing eligibility for the stored AQ value: '.$value);
    }
}

if (client_invoice_service_unit(null)!=='усл.' || client_invoice_service_unit(' ')!=='усл.'
    || client_invoice_service_unit('шт')!=='шт' || client_invoice_service_unit('ч','БП-00004671')!=='ч'
    || client_invoice_service_unit('','БП-00004671')!=='' || client_invoice_service_unit(null,'БП-00004812')!=='') {
    throw new RuntimeException('An empty service unit uses the default and an explicit unit is preserved.');
}

$first=['price'=>'1 250,50','quantity'=>'2','vat'=>'22'];
$second=['price'=>'500','quantity'=>'1','vat'=>'22'];
$fraction=['price'=>'0,15','quantity'=>'0.1','vat'=>'none'];
$cases=[
    [[$first,$second],['net'=>'3 001','vat'=>'660,22','gross'=>'3 661,22']],
    [[$fraction],['net'=>'0,02','vat'=>'0','gross'=>'0,02']],
    [[['price'=>'0','quantity'=>'1','vat'=>'0']],['net'=>'0','vat'=>'0','gross'=>'0']],
    [[$first,['price'=>'','quantity'=>'1','vat'=>'22']],null],
    [[$first,['price'=>'10','quantity'=>'1','vat'=>'']],null],
    [[],null],
];
foreach ($cases as [$lines,$expected]) {
    if (client_invoice_totals($lines)!==$expected) throw new RuntimeException('Unexpected client invoice totals.');
}
$roundedPrice=['product'=>'fixture-product','text'=>'Перевозка','price'=>'36,89','quantity'=>'1','vat'=>'22'];
$roundingDetails=[
    'lines'=>[$roundedPrice],'tripSources'=>[['original'=>4500]],
    'seller'=>'fixture-seller','buyer'=>'fixture-buyer','contract'=>'fixture-contract','currency'=>'fixture-currency',
];
$record=['details'=>json_encode($roundingDetails,JSON_THROW_ON_ERROR),'onec_status'=>'ready'];
$resolved=trip_billing_details($record);
if (client_invoice_totals($resolved['lines'])!==['net'=>'36,89','vat'=>'8,11','gross'=>'45']
    || client_invoice_totals(trip_billing_details(array_replace($record,['onec_status'=>'saved']))['lines'])['gross']!=='45,01') {
    throw new RuntimeException('Pending preparation preserves the source total and leaves previously submitted results intact.');
}
$payload=trip_billing_demo_onec_payload('fixture-record','2026-01-01T10:00:00',$resolved);
if ($payload['СуммаВключаетНДС']!==false || (float)$payload['СуммаДокумента']!==45.0
    || $payload['Товары'][0]['Сумма']!==36.89 || $payload['Товары'][0]['СуммаНДС']!==8.11) {
    throw new RuntimeException('The 1C request must preserve the gross amount while submitting the net price and VAT separately.');
}
$sameQuantity=trip_billing_source_gross_line(array_replace($roundedPrice,['quantity'=>'01.000']),4500);
if (client_invoice_totals([$sameQuantity])['gross']!=='45') {
    throw new RuntimeException('An equivalent quantity must preserve the gross amount.');
}
$quantities=['2'=>9000,'0.5'=>2250,'1.333'=>5999];
foreach (array_keys(WORKSPACE_EXPENSE_VAT_OPTIONS) as $rate) {
    foreach ([1,5,50,451,4500,27125,4500000] as $grossRate) {
        foreach ($quantities as $quantity=>$expectedGrossAt45) {
            $gross=intdiv($grossRate*client_invoice_quantity_thousandths((string)$quantity)+500,1000);
            $net=workspace_trip_gross_to_net_minor($gross,(int)$rate);
            $source=[...$roundedPrice,'quantity'=>(string)$quantity,'vat'=>(string)$rate,
                'price'=>workspace_trip_amount_label(workspace_trip_gross_to_net_minor($grossRate,(int)$rate))];
            $total=client_invoice_totals([trip_billing_source_gross_line($source,$grossRate)]);
            if ($total!==['net'=>workspace_trip_amount_label($net),'vat'=>workspace_trip_amount_label($gross-$net),
                'gross'=>workspace_trip_amount_label($gross)] || ($grossRate===4500 && $gross!==$expectedGrossAt45)) {
                throw new RuntimeException('Any quantity must preserve the matching gross unit rate without adding a cent.');
            }
        }
    }
}
$double=trip_billing_source_gross_line(array_replace($roundedPrice,['quantity'=>'2']),4500);
$payload=trip_billing_demo_onec_payload('fixture-record','2026-01-01T10:00:00',array_replace($resolved,['lines'=>[$double]]));
if ((float)$payload['СуммаДокумента']!==90.0 || $payload['Товары'][0]['Цена']!==36.89
    || $payload['Товары'][0]['Сумма']!==73.77 || $payload['Товары'][0]['СуммаНДС']!==16.23) {
    throw new RuntimeException('The 1C request must keep the original unit rate when quantity changes.');
}
$manual=trip_billing_source_gross_line(array_replace($roundedPrice,['price'=>'37']),4500);
if (isset($manual['sourceGross']) || client_invoice_totals([$manual])!==['net'=>'37','vat'=>'8,14','gross'=>'45,14']) {
    throw new RuntimeException('Changing the price must recalculate the total.');
}

$unconfirmedLine=array_replace($roundedPrice,['quantity'=>'2']);
$readyRecord=['onec_status'=>'ready','details'=>json_encode(['lines'=>[$unconfirmedLine],
    'tripSources'=>[['original'=>4500]]],JSON_THROW_ON_ERROR)];
$readyTotals=client_invoice_totals(trip_billing_details($readyRecord)['lines']);
trip_billing_verify_confirmed_totals($readyRecord,$readyTotals);
foreach ([null,client_invoice_totals([$unconfirmedLine]),array_replace($readyTotals,['vat'=>'16,24']),false] as $staleTotals) {
    try {
        trip_billing_verify_confirmed_totals($readyRecord,$staleTotals);
        throw new RuntimeException('Issuing must stop before creating an invoice with different gross or VAT.');
    } catch (ApiError $error) {
        if ($error->httpStatus!==409 || $error->publicCode!=='billing_totals_changed') throw $error;
    }
}
$manualRecord=array_replace($readyRecord,['details'=>json_encode(['lines'=>[$manual],
    'tripSources'=>[['original'=>4500]]],JSON_THROW_ON_ERROR)]);
trip_billing_verify_confirmed_totals($manualRecord,null);
$savedInvoice=[
    'tripSources'=>[['record'=>31],['record'=>64],['record'=>31]],
    'lines'=>[$resolved['lines'][0],$manual,$double],
];
if (trip_billing_gross_by_record($savedInvoice)!==[31=>13500,64=>4514]) {
    throw new RuntimeException('Each billed trip must show its own saved amounts in a multi-trip invoice.');
}
$marked=client_invoice_text_markup('<контейнер> {контейнер} (примечание) {неизвестно} {дата рейса}');
if ($marked!=='&lt;контейнер&gt; <strong class="vitrine-invoice-token">{контейнер}</strong> (примечание) {неизвестно} <strong class="vitrine-invoice-token">{дата рейса}</strong>') {
    throw new RuntimeException('Template display must escape literal text and mark only supported substitutions.');
}
$text='Организация автодоставки контейнера {контейнер} по маршруту {маршрут}';
$literal="{дата  рейса} {дата\nрейса}";
if (client_invoice_text_markup($literal)!==$literal || trip_billing_print_text($literal,[])!==['text'=>$literal,'missing'=>[]]) {
    throw new RuntimeException('Template display and billing must agree on exact placeholder spelling.');
}
$trip=['H'=>'RBGU4278585','E'=>'Электроугли','K'=>"Набережные Челны\nКазань"];
if (trip_billing_print_text($text,$trip)!==[
    'text'=>'Организация автодоставки контейнера RBGU4278585 по маршруту Электроугли - Набережные Челны / Казань',
    'missing'=>[],
]) throw new RuntimeException('Unexpected trip wording for an invoice.');
if (trip_billing_print_text($text,['H'=>'RBGU4278585','E'=>'Электроугли','K'=>'—'])['missing']!==['K'=>'K «Адрес выгрузки»']) {
    throw new RuntimeException('A missing route endpoint must block preparation of the invoice.');
}
if (trip_billing_print_text('Терминальная обработка контейнера {контейнер}',$trip)!==
    ['text'=>'Терминальная обработка контейнера RBGU4278585','missing'=>[]]
    || trip_billing_print_text('Текст вручную',[])!==['text'=>'Текст вручную','missing'=>[]]) {
    throw new RuntimeException('Unreferenced trip fields must remain optional.');
}
$transportText=$text.', {дата рейса}, {госномер}';
if (trip_billing_print_text($transportText,$trip+['F'=>'24.11.26','O'=>'У 498 ОЕ 48 / АА1234 77'])!==[
    'text'=>'Организация автодоставки контейнера RBGU4278585 по маршруту Электроугли - Набережные Челны / Казань, 24.11.2026, У498ОЕ48',
    'missing'=>[],
] || trip_billing_print_text($transportText,$trip+['F'=>'—','O'=>'АА1234 77'])['missing']!==['F'=>'F «Дата рейса»','O'=>'O «АМ»']) {
    throw new RuntimeException('An invoice must use the trip date and the tractor plate from their standard fields.');
}
$newText='{маршрут} - {сдача}, водитель {водитель}';
$driverTrip=$trip+['M'=>'Учебный сток','P'=>'Иванов Иван Иванович'];
if (trip_billing_print_text($newText,$driverTrip)!==[
    'text'=>'Электроугли - Набережные Челны / Казань - Учебный сток, водитель Иванов И.И.','missing'=>[],
] || trip_billing_print_text($newText,$trip)['missing']!==['M'=>'M «Сдача»','P'=>'P «ФИО»']
    || trip_billing_print_text($text,$driverTrip)!==trip_billing_print_text($text,$trip)
    || client_invoice_text_markup('{сдача} {водитель}')!==
        '<strong class="vitrine-invoice-token">{сдача}</strong> <strong class="vitrine-invoice-token">{водитель}</strong>') {
    throw new RuntimeException('Dropoff and driver placeholders must share the standard template and missing-field behavior.');
}
foreach ([
    'Иванов Иван Иванович'=>'Иванов И.И.',
    '  Иванов  Иван  '=>'Иванов И.',
    'Иванов И.И.'=>'Иванов И.И.',
    'Иванов И. И.'=>'Иванов И.И.',
    'Салтыков-Щедрин Михаил Евграфович'=>'Салтыков-Щедрин М.Е.',
    "О'Брайен Джон"=>"О'Брайен Д.",
    'Алиев Али Мамед оглы'=>'Алиев А.М.',
    'де ла Крус Иван'=>'',
    'Иванов'=>'',
    '—'=>'',
    ''=>'',
] as $name=>$expectedName) {
    if (trip_billing_driver_short_name($name)!==$expectedName) {
        throw new RuntimeException('Driver name in an invoice has an unexpected format.');
    }
}
$structured=['surname'=>'де ла Крус','given_name'=>'Хуан Карлос','patronymic'=>''];
if (trip_billing_print_text('{водитель}',['P'=>'де ла Крус Хуан Карлос','driverNameParts'=>$structured])!==
    ['text'=>'де ла Крус Х.','missing'=>[]]) {
    throw new RuntimeException('A linked driver must use the complete structured surname.');
}
$claim=['draft_id'=>73];
$storage=['BC'=>120000,'BE'=>430000];

$stages=WORKSPACE_TRIP_STORAGE_PERIODS;
$calculation=['segments'=>[
    ['stage'=>$stages['BC'],'days'=>1,'rate'=>120000,'amount'=>120000],
    ['stage'=>$stages['BE'],'days'=>2,'rate'=>200000,'amount'=>400000],
]];
$overrides=['client:BE'=>[['days'=>2,'rate'=>215000]]];
[$parts,$days]=workspace_trip_storage_adjusted_parts($calculation,$overrides,'client');
if ($parts!==$storage || $days!==['BC'=>'1','BE'=>'2']
    || workspace_trip_storage_adjusted_total($calculation,$overrides,'client')!==[550000,$days]) {
    throw new RuntimeException('Client storage projection has the same total after edits and exposes both periods.');
}
$scope=['BF_SVH'=>'svh','BF_TERMINAL'=>'terminal'];
[$parts,$coverage]=trip_billing_storage_sources(['BF'=>550000,'BK'=>100000],$storage,$scope,['BF'=>$claim]);
if ($parts!==['BK'=>100000,'BF_SVH'=>120000,'BF_TERMINAL'=>430000]
    || $coverage!==['BF'=>$claim,'BF_SVH'=>$claim,'BF_TERMINAL'=>$claim]) {
    throw new RuntimeException('An old combined storage claim must cover both new billing sources.');
}
[$parts,$coverage]=trip_billing_storage_sources(['BF'=>550000],$storage,['BF'=>'old'],['BF_SVH'=>$claim]);
if ($parts!==['BF_SVH'=>120000,'BF_TERMINAL'=>430000] || $coverage!==['BF_SVH'=>$claim]) {
    throw new RuntimeException('Do not recombine storage after a period has been billed.');
}
[$parts]=trip_billing_storage_sources(['BF'=>550000],$storage,['BF'=>'old'],[]);
if ($parts!==['BF'=>550000]) throw new RuntimeException('The old combined source must remain available.');
[$storageParts]=workspace_trip_storage_adjusted_parts($calculation,[
    'client:BC'=>[['days'=>3,'rate'=>50000],['days'=>1,'rate'=>90000]],
    'client:BE'=>[['days'=>0,'rate'=>45000]],
],'client');
if ($storageParts!==['BC'=>240000,'BE'=>0]) {
    throw new RuntimeException('A saved zero-day period must not acquire a storage charge.');
}
$mappings=['default'=>['X'=>'transport','BO'=>'delay','BS'=>'reroute','BT'=>'reroute'],'38'=>['BK'=>'handling']];
$clientFields=['delay'=>[],'reroute'=>['BT'],'seal'=>['DN']];
if (trip_billing_client_scope($mappings,38,$clientFields)!==['BK'=>'handling','X'=>'transport','BT'=>'reroute','DN'=>'seal']
    || trip_billing_client_scope($mappings,39,[])!==$mappings['default']) {
    throw new RuntimeException('An individual source override must only affect that client and keep unrelated charges.');
}
$baseLines=[
    ['product'=>'transport','text'=>'Текст из базового','vat'=>'22','included'=>true],
    ['product'=>'crane','text'=>'Кран из базового','vat'=>'22','included'=>false],
];
$individualLines=[
    ['product'=>'transport','text'=>'Текст клиента','vat'=>'20','included'=>false],
    ['product'=>'seal','text'=>'Пломба для клиента','vat'=>'22','included'=>true],
];
if (client_invoice_inherited_lines($individualLines,$baseLines)!==[...$individualLines,$baseLines[1]]
    || client_invoice_inherited_lines([],$baseLines)!==$baseLines
    || client_invoice_inherited_lines($individualLines,[])!==$individualLines) {
    throw new RuntimeException('Invoice services use the whole individual line or fall back to the base line by product.');
}
if (client_invoice_ordered_lines([...$individualLines,$baseLines[1]],['gone','crane','transport'])
    !==[$baseLines[1],...$individualLines]) {
    throw new RuntimeException('Individual ordering must include inherited lines and keep unmatched lines.');
}

$variants=[
    array_replace($baseLines[0],['text'=>'Первая услуга перевозки']),
    array_replace($baseLines[0],['text'=>'Вторая услуга перевозки']),
];
$changedCrane=array_replace($baseLines[1],['vat'=>'20']);
$changedLast=array_replace($variants[1],['text'=>'Уточнённая вторая услуга перевозки']);
$stored=[$variants[0],$baseLines[1],$variants[1]];
if (client_invoice_replace_billing_service_line($stored,$stored,$changedCrane)!==[$variants[0],$changedCrane,$variants[1]]
    || client_invoice_replace_billing_service_line($stored,$stored,$changedLast)!==[$variants[0],$baseLines[1],$changedLast]
    || client_invoice_replace_billing_service_line([$baseLines[1]],$stored,$changedLast)!==[$baseLines[1],$variants[0],$changedLast]) {
    throw new RuntimeException('Editing a billing service must preserve duplicate rows and use the last effective variant.');
}
echo "Client invoice totals, template markup, and sources checks passed.\n";
