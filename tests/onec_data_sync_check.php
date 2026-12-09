<?php
declare(strict_types=1);

require_once __DIR__.'/../app/local-admin/src/WorkspaceOnecPages.php';

function check_onec(bool $value,string $message): void {
    if (!$value) throw new RuntimeException($message);
}

$metadata=<<<XML
<?xml version="1.0"?>
<edmx:Edmx xmlns:edmx="http://schemas.microsoft.com/ado/2007/06/edmx">
  <edmx:DataServices>
    <Schema Namespace="StandardODATA" xmlns="http://schemas.microsoft.com/ado/2009/11/edm">
      <EntityType Name="Register">
        <Key><PropertyRef Name="Дата"/><PropertyRef Name="БанковскийСчет_Key"/></Key>
      </EntityType>
      <EntityContainer Name="Publication">
        <EntitySet Name="InformationRegister_ЗагруженныеБанковскиеВыписки" EntityType="StandardODATA.Register"/>
      </EntityContainer>
    </Schema>
  </edmx:DataServices>
</edmx:Edmx>
XML;
$result=integration_onec_result(0,true,200,CURLE_OK,$metadata,1,false,'metadata');
check_onec($result['outcome']==='ok' && $result['rows']===[
    ['resource'=>INTEGRATION_ONEC_RESOURCES['statements'][0],'keys'=>['Дата','БанковскийСчет_Key']],
],'Register key from 1C metadata');
check_onec(integration_onec_metadata_keys('<!DOCTYPE fake SYSTEM "file:///test"><fake/>')===null,'Reject external entities');
$count=integration_onec_result(0,true,200,CURLE_OK,"237\n",1,false,'count');
check_onec($count['outcome']==='ok' && $count['sourceCount']===237,'Read source count');
$count=integration_onec_result(0,true,200,CURLE_OK,'not numeric',1,false,'count');
check_onec($count['outcome']==='response','Reject nonnumeric source count');

$start='2026-11-01';
check_onec(onec_data_tab(['tab'=>'products'])==='products' && ONEC_DATA_TABS['products'][1]===['products'],
    'Expose the synchronized nomenclature catalog in 1C data');
check_onec(onec_sync_scope_filters(onec_sync_date_field('products'),$start,null)===[[]],
    'No document date or invoice references constrain the full catalog');
check_onec(onec_sync_scope_filters(onec_sync_date_field('counterparties'),$start,null)===[[]],
    'No date filter for clients');
check_onec(onec_sync_scope_filters(onec_sync_date_field('statements'),$start,null)===[
    ['$filter'=>"Дата ge datetime'2026-11-01T00:00:00'"],
],'Statement register uses its date key and includes the boundary');
check_onec(onec_sync_scope_filters(onec_sync_date_field('incoming'),$start,null)===[
    ['$filter'=>"Date ge datetime'2026-11-01T00:00:00'"],
],'Invoices use the standard document date');
$parentRefs=array_map(static fn(int $id): string=>sprintf('10000000-0000-0000-0000-%012d',$id),range(1,26));
$lineFilters=onec_sync_scope_filters(null,$start,$parentRefs);
check_onec(count($lineFilters)===2 && strlen($lineFilters[0]['$filter'])<2048
    && $lineFilters[1]['$filter']==="Ref_Key eq guid'$parentRefs[25]'",
    'Invoice rows are selected in bounded groups by verified parent keys');
check_onec(onec_sync_scope_filters(null,$start,[])===[],'Skip invoice rows if the period contains no invoices');

function wjson(mixed $value): string {return json_encode($value,JSON_UNESCAPED_UNICODE|JSON_THROW_ON_ERROR);}

$first=['Дата'=>'2023-01-01T00:00:00','БанковскийСчет_Key'=>'bank1','Комментарий'=>'Старый'];
$changed=array_replace($first,['Комментарий'=>'Новый']);
$another=array_replace($first,['БанковскийСчет_Key'=>'bank2']);
$keys=$result['rows'][0]['keys'];
check_onec(onec_sync_record_key($first,$keys)===onec_sync_record_key($changed,$keys),'Changes retain the key');
check_onec(onec_sync_record_key($first,$keys)!==onec_sync_record_key($another,$keys),'Register rows on the same day differ');
try {
    onec_sync_record_key(['Дата'=>$first['Дата']],$keys);
    throw new RuntimeException('An incomplete register key was accepted');
} catch (IntegrationServiceError $error) {
    check_onec($error->kind==='response','Missing register key produces import failure');
}

check_onec(onec_data_field_label('ДатаВходящегоДокумента')==='Дата входящего документа','Human label for a compound 1C name');
check_onec(onec_data_field_label('Контрагент_Key')==='Контрагент (ссылка 1С)','Human label for an OData reference');
check_onec(onec_data_value(['НаименованиеТовара'=>'Тест','Проведён'=>true],'Товары')
    ==='Наименование товара — Тест · Проведён — Да','Show structured values without raw JSON');
check_onec(onec_data_line_values([
    ['LineNumber'=>1,'Количество'=>2],['LineNumber'=>2],['LineNumber'=>3,'Количество'=>4],
],'Количество')==='№1 — 2 · №3 — 4','Associate each value with its invoice line');

$party=$parentRefs[0];
$labelMap=['counterparties'=>[$party=>'Учебный контрагент'],'products'=>[$party=>'Учебная услуга']];
$details=[['Реквизит'=>'НаименованиеРасширен','Значение'=>'Из платёжного документа']];
$payment=['Контрагент'=>strtoupper($party),'Контрагент_Type'=>'StandardODATA.Catalog_Контрагенты',
    'РеквизитыКонтрагента'=>$details];
check_onec(onec_data_party_name($payment,$labelMap)==='Учебный контрагент','Resolve a composite bank counterpart');
check_onec(onec_data_party_name(['Контрагент_Key'=>$party],$labelMap)==='Учебный контрагент','Preserve standard invoice counterpart lookup');
check_onec(onec_data_party_name($payment,[])==='Из платёжного документа','Fallback to the verified bank name');
check_onec(onec_data_party_name(['Контрагент'=>$party,'Контрагент_Type'=>'StandardODATA.Undefined'],$labelMap)==='',
    'Do not resolve a different reference type');
$payment['РеквизитыКонтрагента'][]=['Реквизит'=>'НаименованиеРасширен','Значение'=>'Другое наименование'];
check_onec(onec_data_party_name($payment,[])==='','Do not select between conflicting names');
$line=['Номенклатура'=>$party,'Номенклатура_Type'=>'StandardODATA.Catalog_Номенклатура'];
check_onec(onec_data_related_refs($line)===['products'=>[$party]],'Collect a typed product for synchronization');
check_onec(onec_data_line_values([$line],'Номенклатура',$labelMap)==='Учебная услуга · '.$party,
    'Show the product name and keep the original reference');
check_onec(onec_data_related_refs(['Организация_Key'=>'00000000-0000-0000-0000-000000000000'])===[],
    'Empty 1C references do not become catalog requests');

echo "1C data sync checks passed.\n";
