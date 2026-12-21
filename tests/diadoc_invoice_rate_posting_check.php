<?php
declare(strict_types=1);

require_once __DIR__.'/../app/local-admin/src/bootstrap.php';
require_once __DIR__.'/../app/local-admin/src/Workspace.php';
require_once __DIR__.'/../app/local-admin/src/WorkspaceDiadocInvoiceCatalog.php';

function assert_rate_posting(bool $passed,string $message): void {
    if (!$passed) throw new RuntimeException($message);
}

$document=['archive'=>true,'needsRegister'=>false,'sellerInn'=>'1234567890'];
$row=['document_type'=>'Nonformalized','invoice_title'=>'Счёт № QA-31 от 10.12.26','box_id'=>'first'];
$active=['state'=>'found','row'=>199];
$services=[
    ['label'=>'Перевозка','type'=>'part_of_carrier_rate','amountMinor'=>100000,'fields'=>[],'tripResult'=>$active],
    ['label'=>'Выезд за МКАД','type'=>'part_of_carrier_rate','amountMinor'=>3500,'fields'=>[],'tripResult'=>$active],
    ['label'=>'Простой','date'=>'2026-12-08','amountMinor'=>2000,'fields'=>['DL','DM'],'tripResult'=>['state'=>'old_period']],
    ['label'=>'Услуга без начисления','amountMinor'=>0],
];
$reading=[
    'services'=>$services,'serviceInvoiceTotal'=>105500,
    'carrierRates'=>[['amountMinor'=>103500,'fields'=>['Y','CW','CX'],'tripResult'=>$active,'sourceRows'=>[0,1]]],
];
$input=diadoc_rate_input($document,$row,$reading,false);
$loaded=diadoc_carrier_service_item('Перевозка груженого ктк ABCD1234567',3025000,'ABCD1234567',null,'invoice')+['tripResult'=>$active];
$emptyReturn=diadoc_carrier_service_item('Сдача порожнего ABCD1234567',900000,'ABCD1234567',null,'invoice')+['tripResult'=>$active];
$emptyReading=['source'=>'invoice','invoiceDateHint'=>'2026-12-10','services'=>[$loaded,$emptyReturn],'serviceInvoiceTotal'=>3925000];
$returned=diadoc_carrier_empty_return_rates($emptyReading);
$returnInput=diadoc_rate_input($document,$row,$returned,false);
assert_rate_posting(!$returnInput['messages'] && count($returnInput['groups'])===1
    && $returnInput['groups'][0]['key']==='transport' && $returnInput['groups'][0]['trip']===199
    && $returnInput['groups'][0]['incomingMinor']===3925000
    && array_column($returned['services'],'amountMinor')===[3025000,900000]
    && array_column($returned['services'],'type')===['part_of_carrier_rate','part_of_carrier_rate'],
    'A matched returned container is included once in the transport rate while both source positions remain visible');
foreach ([[array_replace($loaded,['date'=>'2026-12-09']),$emptyReturn],
    [array_replace($loaded,['tripResult'=>['state'=>'found','row'=>200]]),$emptyReturn],
    [$loaded,$loaded,$emptyReturn],
    [$loaded,$emptyReturn,diadoc_carrier_service_item('Простой',100000,'ABCD1234567',null,'invoice')+['tripResult'=>$active]]
] as $uncertain) {
    assert_rate_posting(!isset(diadoc_carrier_empty_return_rates(['services'=>$uncertain,
        'serviceInvoiceTotal'=>array_sum(array_column($uncertain,'amountMinor'))]+$emptyReading)['carrierRates']),
        'Different dates, different trips or another independent charge prevent grouping');
}
assert_rate_posting(!isset(diadoc_carrier_empty_return_rates(['serviceInvoiceTotal'=>3900000]+$emptyReading)['carrierRates']),
    'An inconsistent invoice total does not generate a combined transport rate');
$withMkad=diadoc_carrier_service_item('Выезд за МКАД',400000,'ABCD1234567',null,'invoice')+['tripResult'=>$active];
$mixed=diadoc_carrier_rate_proposals(['services'=>[$loaded,$emptyReturn,$withMkad],'serviceInvoiceTotal'=>4325000]+$emptyReading);
$mixed['carrierRates'][0]['tripResult']=$active;
$mixed=diadoc_carrier_empty_return_rates($mixed);
assert_rate_posting(count($mixed['carrierRates'])===1 && $mixed['carrierRates'][0]['label']==='Общая ставка перевозки'
    && $mixed['carrierRates'][0]['amountMinor']===4325000,'The verified distance and empty return may contribute to the same single rate');
$idle=diadoc_carrier_service_item('Простой',91300,'CICU2738350','2026-12-10','invoice')+['tripResult'=>$active];
$overweight=diadoc_carrier_service_item('Перевес',50000,'CICU2738350','2026-12-10','register')+['tripResult'=>$active];
$combined=diadoc_carrier_service_item('Простой + перевес',141300,'CICU2738350','2026-12-10','register')+['tripResult'=>$active];
$split=diadoc_rate_input($document,$row,['services'=>[$idle,$overweight],'serviceInvoiceTotal'=>141300],false)['groups'];
$bundled=diadoc_rate_input($document,$row,['services'=>[$combined],'serviceInvoiceTotal'=>141300],false)['groups'];
$tripCosts=['carrierIdle'=>['amountMinor'=>91300,'carrierId'=>11,'carrierInn'=>'1234567890'],
    'values'=>['Y'=>'35 000','BO'=>'500','DM'=>'200'],
    'legacy'=>['idlePlan'=>441300,'overweightPlanMinor'=>50000,'overweightCarrierId'=>11]];
assert_rate_posting(array_column($split,'supplement')===['idle','overweight']
    && array_column($split,'incomingMinor')===[91300,50000],
    'A verified itemization compares each supplement separately before posting their total');
assert_rate_posting(diadoc_rate_supplement_cost($split[0],$tripCosts)[0]===91300
    && diadoc_rate_supplement_cost($split[1],$tripCosts)[0]===50000
    && diadoc_rate_supplement_cost($split[0],array_replace_recursive($tripCosts,['carrierIdle'=>['amountMinor'=>0]]))[0]===0
    && diadoc_rate_supplement_cost($split[0],array_diff_key($tripCosts,['carrierIdle'=>true]))===[null,'Нет суммы простоя в рейсе']
    && diadoc_rate_supplement_cost($split[1],array_replace_recursive($tripCosts,['carrierIdle'=>['carrierId'=>12]]))[0]===null,
    'Idle uses its separately agreed amount, including explicit zero. Other rates and invoices never supply it');
assert_rate_posting(diadoc_rate_supplement_cost($bundled[0],$tripCosts)===[null,'Нужна разбивка простоя и перевеса'],
    'A combined supplier amount cannot conceal differences between two services');
$invoiceRow=['id'=>1,'approved_at'=>'2026-12-10 10:00:00','approved_revision'=>str_repeat('a',64)];
$invoiceItem=['id'=>1,'sellerInn'=>'1234567890'];
$newLine=$split[0]+['baseMinor'=>91300,'differenceMinor'=>0];
$oldLine=array_diff_key($newLine,['supplement'=>true]);
$savedComparison=['comparison_revision'=>diadoc_invoice_workflow_comparison_revision($invoiceRow,[]),
    'comparison'=>wjson(diadoc_invoice_workflow_snapshot($invoiceItem,['state'=>'matched','lines'=>[$oldLine]],[]))];
assert_rate_posting(diadoc_invoice_workflow_comparison_matches(
    $savedComparison,$invoiceRow,$invoiceItem,['state'=>'matched','lines'=>[$newLine]],[])
    && !diadoc_invoice_workflow_comparison_matches($savedComparison,$invoiceRow,$invoiceItem,
        ['state'=>'different','lines'=>[array_replace($newLine,['baseMinor'=>0,'differenceMinor'=>91300])]],[]),
    'Legacy approvals allow an equivalent single amount but cannot authorize a revised expense');
$registry=[];
foreach ([
    ['CICU1995117','2026-12-09',160,'Ставка за рейс',2970000,['Y','CW','CX'],3016000],
    ['CICU1995117','2026-12-09',160,'Доплаты без денежной разбивки',46000,[],null],
    ['CICU2738350','2026-12-10',206,'Ставка за рейс',2490000,['Y','CW','CX'],3635300],
    ['CICU2738350','2026-12-10',206,'Простой',91300,['DL','DM'],null],
    ['CICU2738350','2026-12-10',206,'Доплаты без денежной разбивки',1054000,[],null],
] as [$container,$date,$trip,$label,$amount,$fields,$printed]) {
    $registry[]=['container'=>$container,'date'=>$date,'label'=>$label,'amountMinor'=>$amount,
        'fields'=>$fields,'source'=>'register','registerTripTotalMinor'=>$printed,'tripResult'=>['state'=>'found','row'=>$trip]];
}
$registryTotals=diadoc_rate_registry_trip_totals(['services'=>$registry]);
$aggregate=['label'=>'Итого за рейс по реестру','fields'=>[],'container'=>'ABCD1234567','date'=>'2026-12-10','source'=>'register',
    'amountMinor'=>14550000,'registerTripTotalMinor'=>14550000,'tripResult'=>$active];
$readTotals=['source'=>'register','registerTotalChecked'=>true,'serviceInvoiceTotal'=>14550000,'services'=>[$aggregate]];
$eligibleTotals=diadoc_rate_registry_trip_totals($readTotals);
assert_rate_posting(count($eligibleTotals)===1 && $eligibleTotals[0]['totalOnly'] && $eligibleTotals[0]['trip']===199
    && $eligibleTotals[0]['incomingMinor']===14550000 && $eligibleTotals[0]['needsBreakdown']
    && diadoc_rate_notification_lines(['lines'=>[],'registryTripTotals'=>[$eligibleTotals[0]+['differenceMinor'=>50000]]])===[],
    'The checked whole trip amount is a comparison-only total');
assert_rate_posting(diadoc_rate_registry_trip_totals(['registerTotalChecked'=>false]+$readTotals)===[]
    && diadoc_rate_registry_trip_totals(['services'=>[$aggregate,$aggregate]]+$readTotals)===[],
    'Unverified totals and duplicate registry charges do not compare');
$detailed=diadoc_carrier_service_item('Ставка за рейс',2650000,'EFGH7654321','2026-12-11','register')
    +['registerTripTotalMinor'=>2650000,'tripResult'=>['state'=>'found','row'=>200]];
$mixedTotals=['services'=>[$aggregate,$detailed],'serviceInvoiceTotal'=>17200000]+$readTotals;
$confirmedRow=$row+['rate_currency'=>true,'document_metadata'=>wjson([['Key'=>'TotalSum','Value'=>'172000']])];
$proven=diadoc_rate_input($document,$confirmedRow,$mixedTotals,false);
assert_rate_posting(!$proven['messages'] && count($proven['registryTripTotals'])===2
    && $proven['registryTripTotals'][0]['totalOnly'],
    'A mixed register can compare its aggregate when the verified ruble invoice agrees with all source lines');
$originalTotal=array_diff_key($mixedTotals,['serviceInvoiceTotal'=>true]);
foreach ([
    [$document,$confirmedRow,$originalTotal,'Итог услуг не подтверждён.'],
    [$document,$confirmedRow,['serviceInvoiceTotal'=>17200001]+$mixedTotals,'Итог услуг не подтверждён.'],
    [$document,$confirmedRow,['missing'=>1]+$mixedTotals,'Итог услуг не подтверждён.'],
    [$document,['rate_currency'=>false]+$confirmedRow,$mixedTotals,'Счёт в другой валюте или валюты в источниках расходятся.'],
    [$document,['rate_currency'=>null]+$confirmedRow,$mixedTotals,'Валюта исходного счёта не подтверждена.'],
    [$document,['revoked'=>true]+$confirmedRow,$mixedTotals,'Счёт аннулирован.'],
    [$document,['rate_duplicate'=>true]+$confirmedRow,$mixedTotals,'Есть разные оригиналы счёта с теми же реквизитами. Проверьте покупателя.'],
    [['archive'=>false]+$document,$confirmedRow,$mixedTotals,'Оригинал счёта ещё не загружен.'],
] as [$item,$candidate,$source,$warning]) {
    $pendingAggregate=diadoc_rate_input($item,$candidate,$source,false);
    assert_rate_posting(count($pendingAggregate['registryTripTotals'])===1 && empty($pendingAggregate['registryTripTotals'][0]['totalOnly'])
        && count($pendingAggregate['groups'])===2 && in_array($warning,$pendingAggregate['messages'],true),
        'An unproven aggregate keeps the original rows and warning without suppressing the ordinary detailed comparison');
}
$baseOnly=['values'=>['Y'=>'145 000'],'carrierIdle'=>['carrierInn'=>'1234567890','carrierId'=>11,'amountMinor'=>null]];
assert_rate_posting(diadoc_rate_aggregate_trip_base($baseOnly,'1234567890')===[14500000,null]
    && diadoc_rate_aggregate_trip_base(array_replace_recursive($baseOnly,['carrierIdle'=>['amountMinor'=>150000],
        'legacy'=>['overweightPlanMinor'=>50000,'overweightCarrierId'=>11]]),'1234567890')===[14700000,null]
    && diadoc_rate_aggregate_trip_base(['actual'=>['DM'=>'100']]+$baseOnly,'1234567890')[0]===null
    && diadoc_rate_aggregate_trip_base($baseOnly,'1234567891')[0]===null,
    'A registry compares the trip expense and verified same-carrier supplements once; unsupported extra expenses stay on review');
$separateIdle=array_replace_recursive($baseOnly,['carrierIdle'=>['amountMinor'=>100000],'actual'=>['DM'=>'1 000']]);
assert_rate_posting(diadoc_rate_aggregate_trip_base($separateIdle,'1234567890')===[14600000,null]
    && diadoc_rate_aggregate_trip_base(array_replace_recursive($separateIdle,['actual'=>['DM'=>'1 500']]),'1234567890')
        ===[null,'Расходы по рейсу требуют сверки'],
    'A nonzero posted supplement is only compatible with an aggregate comparison when separately verified amounts explain it in full');
assert_rate_posting(array_column($registryTotals,'incomingMinor')===[3016000,3635300]
    && array_sum(array_column($registryTotals,'incomingMinor'))===6651300,
    'PDF register finals include the downtime once and sum to the register total');
assert_rate_posting(array_column($registryTotals,'needsBreakdown')===[true,true],'Unallocated charges are not relabelled as transport');
unset($registry[0]['registerTripTotalMinor'],$registry[2]['registerTripTotalMinor']);
assert_rate_posting(diadoc_rate_registry_trip_totals(['services'=>$registry])===$registryTotals,
    'Previously parsed PDF register retains its row totals');
$sameTrip=[$registryTotals[0],array_replace($registryTotals[1],['trip'=>160])];
$repeated=diadoc_rate_compare_registry_totals($sameTrip,[],[],[]);
assert_rate_posting(count(array_filter(array_column($repeated,'issue')))===2
    && array_column($repeated,'baseMinor')===[null,null],
    'Two registry rows assigned to one trip cannot each compare against the same planned amount');
$registry[0]['registerTripTotalMinor']=2970000;
assert_rate_posting(count(diadoc_rate_registry_trip_totals(['services'=>$registry]))===1,'Inconsistent row total is not reported');
$plainRegister=[
    'source'=>'register','state'=>'ready','missing'=>0,'undated'=>[],
    'pairs'=>[['container'=>'CICU2738350','date'=>'2026-12-10']],
    'services'=>[array_diff_key($registry[2],['registerTripTotalMinor'=>true]),$registry[3]],
];
assert_rate_posting(diadoc_invoice_trip_complete_register_positions($plainRegister)
    && diadoc_rate_registry_trip_totals($plainRegister)===[],
    'A complete dated register without a printed trip total still qualifies for verifying the whole invoice');
$registerTransportRows=[
    ['container'=>'CICU2738350','date'=>'2026-12-10','label'=>'Ставка за рейс','source'=>'register',
        'fields'=>['Y','CW','CX'],'amountMinor'=>1200,'registerTripTotalMinor'=>1200,'tripResult'=>['state'=>'found','row'=>8]],
    ['container'=>'TSRU4010158','date'=>'2026-12-11','label'=>'Ставка за рейс','source'=>'register',
        'fields'=>['Y','CW','CX'],'amountMinor'=>1800,'registerTripTotalMinor'=>1800,'tripResult'=>['state'=>'found','row'=>9]],
];
$positionProof=['source'=>'register','state'=>'partial','pairs'=>[],'missing'=>0,
    'undated'=>array_column($registerTransportRows,'container'),'registerTotalChecked'=>true,
    'serviceInvoiceTotal'=>3000,'services'=>$registerTransportRows];
$transferInput=['confirmedAmounts'=>true,'groups'=>[['key'=>'transport']]];
assert_rate_posting(!diadoc_invoice_trip_complete_register_positions($positionProof)
    && diadoc_rate_registry_transport_rows_verified($positionProof)
    && diadoc_invoice_catalog_original_verified($positionProof,$transferInput,false)
    && !diadoc_invoice_catalog_original_verified($positionProof,['confirmedAmounts'=>false],false)
    && !diadoc_invoice_catalog_original_verified($positionProof,$transferInput,true),
    'Dated, matched registry rows with exact totals cover all lines even when the generic parser found no dated pairs');
foreach ([
    ['registerTotalChecked'=>false],['serviceInvoiceTotal'=>2999],['missing'=>1],
    ['undated'=>['CICU2738350','ABCU4010158']],
    ['services'=>[$registerTransportRows[0],array_replace($registerTransportRows[1],['registerTripTotalMinor'=>1700])]],
    ['services'=>[$registerTransportRows[0],array_replace($registerTransportRows[1],['dateConflict'=>true])]],
    ['services'=>[$registerTransportRows[0],array_replace($registerTransportRows[1],['tripResult'=>['state'=>'found','row'=>8]])]],
    ['services'=>[$registerTransportRows[0],array_replace($registerTransportRows[1],['tripResult'=>['state'=>'ambiguous']])]],
] as $changed) {
    $changedReading=array_replace($positionProof,$changed);
    assert_rate_posting(!diadoc_rate_registry_transport_rows_verified($changedReading)
        && !diadoc_invoice_catalog_original_verified($changedReading,$transferInput,false),
        'Partial, inconsistent, repeated or ambiguous positions cannot verify a register');
}
foreach ([
    array_replace($plainRegister,['missing'=>1]),
    array_replace($plainRegister,['undated'=>['CICU2738350']]),
    array_replace($plainRegister,['services'=>[$registry[3]]]),
    array_replace($plainRegister,['services'=>[$plainRegister['services'][0],$plainRegister['services'][0]]]),
    array_replace($plainRegister,['services'=>[$plainRegister['services'][0],$registry[4]]]),
    array_replace($plainRegister,['pairs'=>[$plainRegister['pairs'][0],$plainRegister['pairs'][0]]]),
    array_replace($plainRegister,['services'=>[array_replace($plainRegister['services'][0],['dateConflict'=>true]),$registry[3]]]),
    array_replace($plainRegister,['services'=>[array_replace($plainRegister['services'][0],['dateTo'=>'2026-12-11']),$registry[3]]]),
] as $incompleteRegister) {
    assert_rate_posting(!diadoc_invoice_trip_complete_register_positions($incompleteRegister),
        'An incomplete, duplicated, unallocated or inconsistently dated register does not qualify for the added total check');
}
$inconsistentTripTotal=array_replace($plainRegister,['services'=>[
    $plainRegister['services'][0]+['registerTripTotalMinor'=>2581301],$registry[3],
]]);
assert_rate_posting(diadoc_rate_registry_trip_totals($inconsistentTripTotal)===[]
    && !diadoc_invoice_trip_complete_register_positions($inconsistentTripTotal),
    'An inconsistent printed trip total cannot fall back to the check for registers with no printed trip totals');
foreach ([['date'=>'2026-02-31'],['container'=>'CICU273835']] as $corruption) {
    $invalidRegister=array_replace($plainRegister,[
        'pairs'=>[array_replace($plainRegister['pairs'][0],$corruption)],
        'services'=>array_map(static fn(array $line): array=>array_replace($line,$corruption),$plainRegister['services']),
    ]);
    assert_rate_posting(!diadoc_invoice_trip_complete_register_positions($invalidRegister),
        'A matching malformed pair and service position cannot qualify for the added total check');
}
$plainRegister['registerTotalChecked']=true;
$plainRegister['serviceInvoiceTotal']=2581300;
assert_rate_posting(diadoc_rate_input($document,$row,$plainRegister,false)['messages']===[],
    'The independently confirmed invoice total agrees with the plain register positions');
$plainRegister['serviceInvoiceTotal']++;
assert_rate_posting(diadoc_rate_input($document,$row,$plainRegister,false)['messages']===['Итог услуг не подтверждён.'],
    'A one-kopeck disagreement between the original invoice and a plain register blocks matching');
$oldRate=['container'=>'ABCD1234567','date'=>'2026-12-08','label'=>'Ставка за рейс','source'=>'register',
    'fields'=>['Y','CW','CX'],'amountMinor'=>4400000,'registerTripTotalMinor'=>4400000,'tripResult'=>['state'=>'old_period']];
$newRate=['container'=>'EFGH2345678','date'=>'2026-12-09','label'=>'Ставка за рейс','source'=>'register',
    'fields'=>['Y','CW','CX'],'amountMinor'=>3700000,'registerTripTotalMinor'=>3700000,'tripResult'=>['state'=>'found','row'=>174]];
$mixedRegister=['source'=>'register','state'=>'ready','missing'=>0,'undated'=>[],
    'pairs'=>array_map(static fn(array $line):array=>array_intersect_key($line,['container'=>true,'date'=>true]),[$oldRate,$newRate]),
    'services'=>[$oldRate,$newRate],'registerTotalChecked'=>true,'serviceInvoiceTotal'=>8100000];
$mixedInput=diadoc_rate_input($document,$row,$mixedRegister,false,true);
[$pastLine,$activeLine]=$mixedInput['groups'];
$comparison=['state'=>'matched','hasDifference'=>false,'total'=>8100000,'lines'=>[$pastLine,$activeLine+['baseMinor'=>3700000]],
    'periodTotals'=>['currentMinor'=>3700000,'historicalMinor'=>4400000]];
assert_rate_posting(diadoc_invoice_catalog_original_verified($mixedRegister,$mixedInput,false)
    && diadoc_invoice_transferable_comparison($comparison)
    && diadoc_incoming_invoice_review_actions($comparison,'review',true,true,false)===[['approve','escalate'],null],
    'A complete mixed-period register supports the regular approval path for the verified modern trip');
$snapshot=diadoc_invoice_workflow_snapshot(['id'=>88,'sellerInn'=>'1234567890'],$comparison,[174=>['record'=>['id'=>991,'values_json'=>wjson(['H'=>'EFGH2345678'])]]]);
$posting=diadoc_incoming_invoice_posting_periods($snapshot);
assert_rate_posting($snapshot['total']===8100000 && count($snapshot['lines'])===2 && $snapshot['lines'][0]['recordId']===null
    && array_column($posting['current'],'recordId')===[991] && array_column($posting['current'],'incomingMinor')===[3700000]
    && array_column($posting['historical'],'incomingMinor')===[4400000]
    && $posting===diadoc_incoming_invoice_posting_periods(json_decode(wjson($snapshot),true)),
    'The snapshot retains the 81000 total while repeated foreground/background selection only writes 37000 to the current trip');
$snapshotItem=['id'=>88,'sellerInn'=>'1234567890'];
$snapshotRate=[174=>['record'=>['id'=>991,'row_num'=>174,'updated_at'=>'2026-12-10 13:00:00',
    'archived'=>false,'values_json'=>wjson(['H'=>'EFGH2345678'])]]];
$preceding=diadoc_invoice_workflow_snapshot($snapshotItem,$comparison,$snapshotRate);
unset($preceding['periodTotals'],$preceding['lines'][0]['date'],$preceding['lines'][0]['dateTo'],$preceding['lines'][0]['container']);
$acceptedMixed=['state'=>'accepted','comparison'=>wjson($preceding),
    'comparison_revision'=>diadoc_invoice_workflow_comparison_revision($invoiceRow,$snapshotRate)];
assert_rate_posting(diadoc_invoice_workflow_can_post($acceptedMixed,$invoiceRow,$snapshotItem,$comparison,$snapshotRate),
    'Legacy accepted decisions remain valid when only historical snapshot display fields and totals were added');
$changedRate=$snapshotRate;
$changedRate[174]['record']['updated_at']='2026-12-10 14:00:00';
foreach ([
    [array_replace($comparison,['lines'=>[array_replace($pastLine,['date'=>'2026-12-10']),$comparison['lines'][1]]]),$snapshotRate],
    [array_replace($comparison,['lines'=>[array_replace($pastLine,['incomingMinor'=>4400001]),$comparison['lines'][1]]]),$snapshotRate],
    [array_replace($comparison,['lines'=>[$pastLine,array_replace($comparison['lines'][1],['baseMinor'=>3695000,'differenceMinor'=>5000])]]),$snapshotRate],
    [$comparison,$changedRate],
] as [$revisedComparison,$revisedRate]) assert_rate_posting(!diadoc_invoice_workflow_can_post(
    $acceptedMixed,$invoiceRow,$snapshotItem,$revisedComparison,$revisedRate),
    'A changed period, amount or pinned trip revision still invalidates the historical compatibility path');

foreach ([
    array_replace($comparison,['lines'=>[$pastLine]]),
    array_replace($comparison,['lines'=>[$pastLine,array_replace($activeLine,['trip'=>null,'issue'=>'Рейс не найден'])]]),
    array_replace($comparison,['lines'=>[array_replace($pastLine,['date'=>'2026-12-09']),$comparison['lines'][1]]]),
    array_replace($comparison,['total'=>8099999]),
] as $unconfirmedMixed) assert_rate_posting(!diadoc_invoice_transferable_comparison($unconfirmedMixed),
    'An old-only, missing current trip, misclassified date or changed mixed total cannot pass the workflow gate');
$undatedPast=array_diff_key($oldRate,['date'=>true]);
$currentCandidate=['id'=>174,'row'=>174,'date'=>'2026-12-10','archived'=>false];
$currentService=array_replace($newRate,['date'=>'2026-12-10']);
$undatedReading=diadoc_invoice_trip_evidence(array_replace($mixedRegister,['pairs'=>[],'invoiceDateHint'=>'2026-11-25',
    'services'=>[$undatedPast,$currentService]]),false,[$undatedPast['container']=>[$currentCandidate],
        $currentService['container']=>[$currentCandidate]]);
assert_rate_posting(array_column(array_column($undatedReading['services'],'tripResult'),'state')===['date_missing','found'],
    'A 25.11 invoice date cannot exclude an undated position that might belong to the 10.12 trip');
foreach ([$undatedReading,array_replace($undatedReading,['services'=>[$undatedPast,$undatedReading['services'][1]]])] as $legacyUndated) {
    $groups=diadoc_rate_input($document,$row,$legacyUndated,false,true)['groups'];
    assert_rate_posting(!$groups[0]['old'] && $groups[0]['issue']==='Нет даты рейса'
        && count(diadoc_rate_invoice_periods($groups)['current'])===2,
        'A stale precomputed old_period without a service date does not bypass either gate');
}

try {
    diadoc_incoming_invoice_posting_periods(array_replace($snapshot,['lines'=>[array_replace($pastLine,['recordId'=>123]),$snapshot['lines'][1]]]));
    throw new RuntimeException('An historical row with a write target passed');
} catch (ApiError $error) {
    assert_rate_posting($error->publicCode==='invoice_rate_approval','A forged historical write target is rejected');
}
$untypedNew=array_replace($activeLine,['key'=>null,'issue'=>'Не определено поле ЛК для услуги']);
[, $reason]=diadoc_incoming_invoice_review_actions(array_replace($comparison,['state'=>'review','lines'=>[$pastLine,$untypedNew],
    'registryTripTotals'=>[['trip'=>174,'totalOnly'=>true]]]),'review',false,true,true);
assert_rate_posting(str_contains($reason,'Старый период') && str_contains($reason,'разбивку услуг'),
    'The previous period and unallocated modern totals are both visible without granting approval');

$standardDistance=['container'=>'IJKL3456789','date'=>'2026-12-10','source'=>'register','amountMinor'=>4200000,
    'fields'=>[],'type'=>'part_of_carrier_rate','label'=>'Ставка за рейс','tripResult'=>['state'=>'found','row'=>180]];
$distance=array_replace($standardDistance,['label'=>'Пробег за МКАД','amountMinor'=>490000]);
$distanceReading=['source'=>'register','state'=>'empty','missing'=>0,'pairs'=>[],'undated'=>[],
    'services'=>[$standardDistance,$distance,array_replace($newRate,['tripResult'=>['state'=>'found','row'=>174]])],
    'carrierRates'=>[['sourceRows'=>[0,1],'baseMinor'=>4200000,'extraMinor'=>490000,'amountMinor'=>4690000,
        'fields'=>['Y','CW','CX'],'container'=>'IJKL3456789','date'=>'2026-12-10','tripResult'=>['state'=>'found','row'=>180]]],
    'serviceInvoiceTotal'=>8390000];
$distanceInput=diadoc_rate_input($document,$row,$distanceReading,false,true);
assert_rate_posting(diadoc_invoice_catalog_original_verified($distanceReading,$distanceInput,false),
    'The explicit tariff and mileage, unique trip anchors, and confirmed invoice sum settle the entire register');
foreach ([
    array_replace($distanceReading,['services'=>[$standardDistance,array_replace($distance,['label'=>'Неизвестная доплата']),$newRate]]),
    array_replace($distanceReading,['services'=>[$standardDistance,array_replace($distance,['date'=>'2026-12-11']),$newRate]]),
    array_replace($distanceReading,['serviceInvoiceTotal'=>8389999]),
] as $unconfirmedDistance) {
    assert_rate_posting(!diadoc_invoice_catalog_original_verified($unconfirmedDistance,
        diadoc_rate_input($document,$row,$unconfirmedDistance,false,true),false),
        'An untyped surcharge, incorrect date or unconfirmed full amount cannot substitute for registry proof');
}

assert_rate_posting(diadoc_rate_trip_status(['state'=>'old_period'])==='Старый период · до 09.12.2026'
    && diadoc_rate_trip_status(['state'=>'not_found'])==='Рейс не найден в новой базе'
    && diadoc_rate_trip_status(['state'=>'found','row'=>160],true)==='Даты расходятся',
    'Each unmatched trip retains its own reason');
assert_rate_posting(diadoc_rate_fully_matched(['state'=>'matched','lines'=>[['differenceMinor'=>0,'issue'=>null]]]),
    'Only all matched invoice amounts get the green marker');
assert_rate_posting(!diadoc_rate_fully_matched(['state'=>'matched','lines'=>[
    ['differenceMinor'=>0,'issue'=>null],['differenceMinor'=>null,'issue'=>'Рейс до 09.12.2026.'],
]]),'Older positions keep the invoice from showing full correspondence');
$onlyTotalDiffers=['state'=>'matched','lines'=>[['trip'=>199,'differenceMinor'=>0,'issue'=>null]],
    'registryTripTotals'=>[['trip'=>199,'differenceMinor'=>-91300,'issue'=>null]]];
assert_rate_posting(!diadoc_rate_fully_matched($onlyTotalDiffers)
    && diadoc_rate_notification_lines($onlyTotalDiffers)[0]['differenceMinor']===-91300,
    'A differing trip total prevents full match and is included in MAX even when individual services match');
assert_rate_posting(!$input['messages'] && $input['reference']['date']==='2026-12-10','Short invoice date and verified total');
assert_rate_posting(count($input['groups'])===2,'Zero amounts and already combined components do not produce charges');
assert_rate_posting($input['groups'][0]['incomingMinor']===103500 && $input['groups'][0]['trip']===199,'Base rate includes distance once');
assert_rate_posting($input['groups'][1]['old'] && $input['groups'][1]['trip']===null,'Older charge stays visible outside new trips');
$foreignTripRate=array_replace($reading['carrierRates'][0],['tripResult'=>['state'=>'carrier_mismatch','row'=>199]]);
$foreignTrip=diadoc_rate_input($document,$row,array_replace($reading,['carrierRates'=>[$foreignTripRate]]),false)['groups'][0];
assert_rate_posting(!empty($foreignTrip['compareOnly']) && $foreignTrip['trip']===199
    && $foreignTrip['issue']==='ИНН перевозчика не совпадает','Another carrier is visible for comparison with a blocking issue');
$foreignTotal=array_replace($registryTotals[0],['trip'=>199,'issue'=>$foreignTrip['issue']]);
$foreignTotals=diadoc_rate_compare_registry_totals([$foreignTotal,$foreignTotal],
    [array_replace($foreignTrip,['baseMinor'=>110000]),['trip'=>199,'key'=>'idle','baseMinor'=>0]],[],[]);
assert_rate_posting(array_column($foreignTotals,'baseMinor')===[null,null]
    && array_column($foreignTotals,'issue')===[$foreignTrip['issue'],$foreignTrip['issue']],
    'Duplicate registry totals keep the carrier conflict and never compare the same planned cost twice');
$foreignTripRate['tripResult']['row']=null;
$hiddenTrip=diadoc_rate_input($document,$row,array_replace($reading,['carrierRates'=>[$foreignTripRate]]),false)['groups'][0];
assert_rate_posting(empty($hiddenTrip['compareOnly']) && $hiddenTrip['trip']===null && $hiddenTrip['issue']===$foreignTrip['issue'],
    'Users without trip access get the reason without access to the other rate');
$duplicate=diadoc_rate_input($document,array_replace($row,['box_id'=>'second']),$reading,false);
assert_rate_posting($duplicate['identity']===$input['identity'],'Second copy across mailboxes has the same financial identity');
$rubles=['document_metadata'=>'[{"Key":"Currency","Value":643}]'];
$foreign=['document_metadata'=>'[{"Key":"CurrencyCode","Value":840}]'];
assert_rate_posting(diadoc_rate_currency_metadata($rubles)===true && diadoc_rate_currency_metadata($foreign)===false,
    'Read numeric currency codes from the standard metadata list.');
assert_rate_posting(diadoc_rate_currency_metadata($rubles+['proforma_metadata'=>'{"Currency":"USD"}'])===false,
    'A conflicting explicit currency must block posting.');
assert_rate_posting(diadoc_rate_currency_text("Валюта документа: USD\nИтого: 38 200,00")===false
    && diadoc_rate_currency_text("Итого к оплате: 38 200,00руб.")===true
    && diadoc_rate_currency_text("Валюта: 643\nИтого: 100")===true
    && diadoc_rate_currency_text("Итого 1 800\nСумма 1800 ₽")===true
    && diadoc_rate_currency_text("Всего наименований 1, на сумму 35 000 руб.")===true
    && diadoc_rate_currency_text("Тридцать восемь тысяч двести рублей 00 копеек")===true
    && diadoc_rate_currency_text("Итого: 100")===null,
    'Read the declared or printed currency without mistaking a three-digit total for a currency code.');
assert_rate_posting((bool)diadoc_rate_input($document,$row+$foreign,$reading,false)['messages']
    && (bool)diadoc_rate_input($document,$row+['rate_currency'=>null],$reading,false)['messages']
    && (bool)diadoc_rate_input($document,$row+['rate_currency'=>true,'rate_duplicate'=>true],$reading,false)['messages']
    && !diadoc_rate_input($document,$row+['rate_currency'=>true],$reading,false)['messages'],
    'Unknown currency, foreign currency and conflicting originals require review in the posting card.');
$incompleteAmount=$reading;
$incompleteAmount['services'][]=['label'=>'Сумма требует проверки','amountMinor'=>null,'fields'=>['DL','DM'],'tripResult'=>$active];
assert_rate_posting(diadoc_rate_input($document,$row+$rubles,$reading,false,true)['confirmedAmounts']
    && !diadoc_rate_input($document,$row+$rubles,$incompleteAmount,false,true)['confirmedAmounts']
    && !diadoc_rate_input($document,$row+$foreign,$reading,false,true)['confirmedAmounts']
    && !isset($input['confirmedAmounts']),
    'Analytics requires confirmed amounts for all service rows, without changing the posting revision input.');
$reading['carrierRates'][0]['sourceRows']=[0,0];
assert_rate_posting((bool)diadoc_rate_input($document,$row,$reading,false)['messages'],'Duplicated or missing rate parts block posting');
$formal=['document_type'=>'ProformaInvoice','document_number'=>'QA-31','provider_document_date'=>'10.12.2026',
    'document_date'=>'2026-12-11']+$row;
assert_rate_posting(diadoc_rate_reference($formal)['date']==='2026-12-10','The accounting date comes from the actual invoice');
assert_rate_posting(diadoc_rate_reference(array_replace($formal,['provider_document_date'=>'09.12.2026']))===null,
    'Disagreeing document dates block posting');
$existing=['transport'=>['number'=>'ignored','amount'=>9999],'DO'=>['number'=>'QA-1','amount'=>128100],
    'DN'=>['number'=>'QA-2','amount'=>200000]];
assert_rate_posting(diadoc_rate_terminal_written($existing)===['QA-1 / QA-2',328100],
    'Unrelated transport expenses are excluded from terminal fact');
assert_rate_posting(!diadoc_rate_provider_pair_occupied('QA-1 / QA-2','3281.00',$existing,true)
    && diadoc_rate_provider_pair_occupied('QA-1 / QA-2','3281.01',$existing,true)
    && diadoc_rate_provider_pair_occupied('Other carrier invoice','100.00',[],false)
    && !diadoc_rate_provider_pair_occupied('','',[],false),
    'Only the terminal aggregate already explained by active claims can be extended');

$locked=['id'=>777,'updated_at'=>'2026-12-20 09:00:00.000000','archived'=>0,'values_json'=>'{"H":"TEST0000001","Y":"100"}'];
$tokens=[851=>['id'=>777,'token'=>workspace_table_row_token($locked)]];
assert_rate_posting(diadoc_incoming_invoice_locked_trips_current($tokens,[777=>$locked])
    && !diadoc_incoming_invoice_locked_trips_current($tokens,[])
    && !diadoc_incoming_invoice_locked_trips_current($tokens,[777=>array_replace($locked,['values_json'=>'{"Y":"101"}'])]),
    'Actual locked rows must still match the approved trip keys even when a normal SELECT sees the old snapshot');

foreach (['carriers','terminals'] as $bucket) {
    $archive=str_repeat('a',64);
    $revision=str_repeat('b',64);
    $comparison=str_repeat('c',64);
    $approvalAt='2026-12-20 09:00:00.000000';
    $row=['id'=>700,'approved_bucket'=>$bucket,'archive_version'=>$archive,'approved_at'=>$approvalAt,'approved_revision'=>$revision];
    $workflow=['id'=>800,'comparison_revision'=>$comparison];
    $closing=[['kind'=>'upd','identity'=>str_repeat('d',64)]];
    $package=['closings'=>$closing];
    assert_rate_posting(diadoc_incoming_invoice_automatic_receipt_evidence($row,$workflow,$package,true)===[
        'version'=>1,'method'=>'automatic','trigger'=>'late_closing','serviceActor'=>'diadoc-incoming-invoice-refresh',
        'source'=>'diadoc','documentId'=>700,'workflowId'=>800,'bucket'=>$bucket,'invoiceArchiveVersion'=>$archive,
        'approvalAt'=>$approvalAt,'approvalRevision'=>$revision,'comparisonRevision'=>$comparison,'closings'=>$closing],
        'The late-closing receipt identifies the exact current invoice, approval, comparison and original for both categories');
    assert_rate_posting(diadoc_incoming_invoice_automatic_receipt_evidence($row,$workflow,$package,false)['trigger']==='package_completed',
        'Completing a package without a known closing wait is not evidence that the closing arrived late');
}
echo "Diadoc posting reference, financial identity, rate components, period and terminal amounts passed.\n";
