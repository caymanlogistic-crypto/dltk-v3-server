<?php
declare(strict_types=1);

require_once __DIR__.'/WorkspaceOnecReceivables.php';
require_once __DIR__.'/WorkspaceTripMargin.php';

const ONEC_RECEIVABLES_CHART='ChartOfAccounts_Хозрасчетный';
const ONEC_RECEIVABLES_REGISTER='AccountingRegister_Хозрасчетный';
const ONEC_RECEIVABLES_IDENTITY=[
    'Account_Key','Организация_Key','Валюта_Key',
    'ExtDimension1','ExtDimension1_Type','ExtDimension2','ExtDimension2_Type','ExtDimension3','ExtDimension3_Type',
];

function onec_receivables_pages(string $resource,string $path,array $query,callable $fetch,array &$check,
    int $limit=200,?string $pageOrder=null): Generator {
    $offset=0;
    $total=null;
    $sorted=$pageOrder===null;
    do {
        $page=$path.'?'.http_build_query($query+[
            '$format'=>'json','$top'=>$limit,'$skip'=>$offset,'$inlinecount'=>'allpages',
        ],'','&',PHP_QUERY_RFC3986);
        $response=$fetch($resource.':page',$page);
        onec_sync_http_check($check,$response);
        $check['pages']++;
        if ($response['outcome']!=='ok') {
            $check['outcome']=$response['http']===404 ? 'not_published' : $response['outcome'];
            throw new IntegrationServiceError($check['outcome'],'Не удалось прочитать остатки из 1С.');
        }
        $rows=$response['rows'];
        $total??=$response['sourceCount'];
        if ($total===null || $response['sourceCount']!==$total || count($rows)>$limit ||
            $offset+count($rows)>$total || (!$rows && $offset!==$total)) {
            $check['outcome']='count_mismatch';
            throw new IntegrationServiceError('count_mismatch','Число записей в отчёте 1С изменилось во время чтения.');
        }
        if (!$sorted && count($rows)<$total) {
            $query['$orderby']=$pageOrder;
            $sorted=true;
            continue;
        }
        $offset+=count($rows);
        $check['rowCount']=$offset;
        $check['sourceCount']=$total;
        yield from $rows;
    } while ($offset<$total);
    $check['outcome']='ok';
}

function onec_receivables_accounts(callable $fetch,array &$check): array {
    $codes=[];
    $parents=[];
    foreach (onec_receivables_pages('receivablesChart',rawurlencode(ONEC_RECEIVABLES_CHART),[
        '$select'=>'Ref_Key,Code,Parent_Key',
        '$filter'=>"Code eq '62' or startswith(Code,'62.')",
        '$orderby'=>'Code,Ref_Key',
    ],$fetch,$check) as $row) {
        $ref=onec_data_guid($row['Ref_Key']??null);
        $code=is_string($row['Code']??null) ? trim($row['Code']) : '';
        $belongsToGroup=$code==='62' || (str_starts_with($code,'62.') && strlen($code)>3);
        if ($ref===null || isset($codes[$ref]) || !$belongsToGroup || mb_strlen($code)>24) {
            $check['outcome']='response';
            throw new IntegrationServiceError('response','В плане счетов 1С получен неизвестный счёт.');
        }
        $codes[$ref]=$code;
        if (($parent=onec_data_guid($row['Parent_Key']??null))!==null) $parents[$parent]=true;
    }
    $accounts=array_diff_key($codes,$parents);
    if (!$accounts) {
        $check['outcome']='response';
        throw new IntegrationServiceError('response','Счёт 62 не найден в плане счетов 1С.');
    }
    return $accounts;
}

function onec_receivables_balance_path(DateTimeImmutable $balanceAt,string $account): string {
    $filter="Account_Key eq guid'$account'";
    $period=$balanceAt->format('Y-m-d\TH:i:s');
    return rawurlencode(ONEC_RECEIVABLES_REGISTER)."/Balance(Period=datetime'$period',AccountCondition='".rawurlencode($filter)."')";
}

function onec_receivables_postings(iterable $source,array $accounts): array {
    $balances=[];
    $seen=[];
    foreach ($source as $row) {
        if (!is_array($row) || array_diff(ONEC_RECEIVABLES_IDENTITY,array_keys($row))) {
            throw new IntegrationServiceError('response','В остатках 1С не хватает аналитических полей.');
        }
        $identity=array_map(static fn(string $field): mixed=>$row[$field]??null,ONEC_RECEIVABLES_IDENTITY);
        $key=hash('sha256',wjson($identity));
        $account=$accounts[onec_data_guid($row['Account_Key'])??'']??null;
        $organization=onec_data_guid($row['Организация_Key']);
        $debit=workspace_trip_amount_minor($row['СуммаBalanceDr']??null);
        if (isset($seen[$key]) || $account===null || $organization===null || $debit===null) {
            throw new IntegrationServiceError('response','В остатках 1С неполная или повторная запись.');
        }
        $seen[$key]=true;
        if ($debit<=0) continue;

        $counterparty=$contract=null;
        for ($slot=1;$slot<=3;$slot++) {
            $type=$row['ExtDimension'.$slot.'_Type']??null;
            if (is_string($type) && str_starts_with($type,'StandardODATA.')) $type=substr($type,strlen('StandardODATA.'));
            $value=onec_data_guid($row['ExtDimension'.$slot]??null);
            if ($type==='Catalog_Контрагенты') $counterparty=$value;
            if ($type==='Catalog_ДоговорыКонтрагентов') $contract=$value;
        }
        $posting=[$organization,$counterparty,$contract,$account];
        $group=hash('sha256',wjson($posting));
        $balances[$group]??=[...$posting,0];
        if ($balances[$group][4]>PHP_INT_MAX-$debit) {
            throw new IntegrationServiceError('response','Сальдо 1С превышает поддерживаемую точность.');
        }
        $balances[$group][4]+=$debit;
    }
    return $balances;
}

function onec_receivables_fetch(DateTimeImmutable $balanceAt,array &$checks,?callable $transport=null,?string $expectedUrl=null): array {
    $provider=onec_sync_provider();
    $keys=integrations_enabled_keys($provider);
    $parameters=integration_onec_parameters($provider,$keys);
    if ($expectedUrl!==null && $parameters['url']!==$expectedUrl) {
        throw new IntegrationServiceError('configuration','Адрес OData изменился во время запуска. Повторите загрузку.');
    }
    $fetch=static function (string $resource,string $path) use ($transport,$keys,$parameters): array {
        $responses=($transport??'integration_onec_http')([$resource=>$parameters['url'].$path],$keys,
            $parameters['proxyPort']??null,$parameters['transport']);
        return $responses[$resource];
    };
    $checks['chart']=onec_sync_check('План счетов');
    $accounts=onec_receivables_accounts($fetch,$checks['chart']);
    $balances=[];
    foreach ($accounts as $account=>$code) {
        $checkKey='balance-'.$code;
        $checks[$checkKey]=onec_sync_check('Остатки по счёту '.$code);
        $source=onec_receivables_pages('receivablesBalance',onec_receivables_balance_path($balanceAt,$account),[
            '$select'=>implode(',',[...ONEC_RECEIVABLES_IDENTITY,'СуммаBalanceDr']),
        ],$fetch,$checks[$checkKey],1000,'Организация_Key,Валюта_Key,ExtDimension1,ExtDimension2,ExtDimension3');
        try {
            $balances+=onec_receivables_postings($source,[$account=>$code]);
        } catch (IntegrationServiceError $error) {
            $checks[$checkKey]['outcome']=$error->kind;
            throw $error;
        }
    }
    return $balances;
}
