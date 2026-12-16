<?php
declare(strict_types=1);

require_once __DIR__.'/../app/local-admin/src/bootstrap.php';
require_once __DIR__.'/../app/local-admin/src/Workspace.php';
require_once __DIR__.'/../app/local-admin/src/WorkspaceOnecReceivablesSource.php';

function receivables_check(bool $passed,string $message): void {
    if (!$passed) throw new RuntimeException($message);
}

$posted=integration_onec_result(0,true,200,CURLE_OK,'{"odata.count":"0","value":[]}',1,false,'page');
$incomplete=integration_onec_result(0,true,200,CURLE_OK,'{"value":[]}',1,false,'page');
receivables_check($posted['outcome']==='ok' && $posted['sourceCount']===0,'Recognize an empty verified balance.');
receivables_check($incomplete['outcome']==='response','Reject a page without the source count.');

$requests=[];
$fetch=static function (string $resource,string $url) use (&$requests): array {
    parse_str((string)parse_url($url,PHP_URL_QUERY),$query);
    $requests[]=[$query['$skip'],$query['$orderby']??null];
    $rows=isset($query['$orderby']) ? array_slice([1,2,3],(int)$query['$skip'],2) : [3,2];
    return ['proxy'=>null,'tls'=>true,'http'=>200,'durationMs'=>1,'outcome'=>'ok','sourceCount'=>3,'rows'=>$rows];
};
$check=onec_sync_check('Остатки');
$rows=iterator_to_array(onec_receivables_pages('sample','Balance',[],$fetch,$check,2,'Organisation,Document'),false);
receivables_check($rows===[1,2,3] && $requests===[['0',null],['0','Organisation,Document'],['2','Organisation,Document']],
    'Restart a truncated unordered scan and read every ordered page.');

$account='00000000-0000-0000-0000-000000000001';
$party='00000000-0000-0000-0000-000000000002';
$contract='00000000-0000-0000-0000-000000000003';
$organization='00000000-0000-0000-0000-000000000004';
$parent='00000000-0000-0000-0000-000000000005';
$letterAccount='00000000-0000-0000-0000-000000000006';
$letterParent='00000000-0000-0000-0000-000000000007';
$nestedAccount='00000000-0000-0000-0000-000000000008';
$chart=static fn(): array=>[
    'proxy'=>null,'tls'=>true,'http'=>200,'durationMs'=>1,'outcome'=>'ok','sourceCount'=>5,
    'rows'=>[
        ['Ref_Key'=>$parent,'Code'=>'62','Parent_Key'=>null],
        ['Ref_Key'=>$account,'Code'=>'62.01','Parent_Key'=>$parent],
        ['Ref_Key'=>$letterAccount,'Code'=>'62.Р ','Parent_Key'=>$parent],
        ['Ref_Key'=>$letterParent,'Code'=>'62.ОТ','Parent_Key'=>$parent],
        ['Ref_Key'=>$nestedAccount,'Code'=>'62.ОТ.1','Parent_Key'=>$letterParent],
    ],
];
$chartCheck=onec_sync_check('План счетов');
receivables_check(onec_receivables_accounts($chart,$chartCheck)===[$account=>'62.01',$letterAccount=>'62.Р',$nestedAccount=>'62.ОТ.1'],
    'Include leaf accounts with letters in codes and exclude their parent account.');
$posting=['Account_Key'=>$account,'Организация_Key'=>$organization,
    'ExtDimension1'=>$contract,'ExtDimension1_Type'=>'StandardODATA.Catalog_ДоговорыКонтрагентов',
    'ExtDimension2'=>$party,'ExtDimension2_Type'=>'StandardODATA.Catalog_Контрагенты'];
$items=[
    $posting+['ExtDimension3'=>'document1','СуммаBalanceDr'=>'120.01','СуммаBalanceCr'=>'14.50'],
    $posting+['ExtDimension3'=>'document2','СуммаBalanceDr'=>'0.02'],
    $posting+['ExtDimension3'=>'document3','СуммаBalanceDr'=>'0','СуммаBalanceCr'=>'50'],
];
$items=array_map(static fn(array $item): array=>$item+array_fill_keys(ONEC_RECEIVABLES_IDENTITY,null),$items);
$net=onec_receivables_postings($items,[$account=>'62.01']);
receivables_check(array_values($net)===[[$organization,$party,$contract,'62.01',12003]],
    'Group debit balances by typed dimensions without offsetting credit balances or losing cents.');
try {
    onec_receivables_postings([$items[0],$items[0]],[$account=>'62.01']);
    throw new RuntimeException('A repeated row must not double the balance.');
} catch (IntegrationServiceError $error) {
    receivables_check($error->kind==='response','Report a repeated source row as an invalid response.');
}
$partial=$items[0];
unset($partial['ExtDimension1_Type']);
try {
    onec_receivables_postings([$partial],[$account=>'62.01']);
    throw new RuntimeException('An incomplete response must not replace good balances.');
} catch (IntegrationServiceError $error) {
    receivables_check($error->kind==='response','Reject a row with a missing subtype field.');
}
echo "1C receivables response, paging and balance checks passed.\n";
