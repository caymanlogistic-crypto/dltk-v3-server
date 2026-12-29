<?php
declare(strict_types=1);

require_once __DIR__.'/../app/local-admin/src/bootstrap.php';
require_once __DIR__.'/../app/local-admin/src/Workspace.php';
require_once __DIR__.'/../app/local-admin/src/Vitrine.php';
require_once __DIR__.'/../app/local-admin/src/WorkspaceClientInvoices.php';
require_once __DIR__.'/../app/local-admin/src/WorkspaceTripEtrn.php';
require_once __DIR__.'/../app/local-admin/src/WorkspaceTripBilling.php';

function check_contract(bool $ok,string $why): void {
    if (!$ok) throw new RuntimeException($why);
}

$org='00000000-0000-4000-8000-000000000001';
$party='00000000-0000-4000-8000-000000000002';
$ref='00000000-0000-4000-8000-000000000003';
$row=['Owner_Key'=>$party,'Организация_Key'=>$org,'Ref_Key'=>$ref,'ВидДоговора'=>WORKSPACE_CONTRACT_CUSTOMER,
    'Дата'=>'2026-01-01T00:00:00','СрокДействия'=>'2026-04-01T00:00:00','ВалютаВзаиморасчетов_Key'=>$ref];
$choice=workspace_contract_identity($row);
check_contract($choice===['party'=>$party,'org'=>$org,'kind'=>WORKSPACE_CONTRACT_CUSTOMER,'ref'=>$ref],'1C identity');
check_contract(workspace_contract_identity(['Owner_Key'=>'']+$row)===null,'Unknown owner');
check_contract(onec_sync_date_field('contracts')===null && onec_data_related_refs($row)['currencies']===[$ref],
    'Contract catalog must not depend on invoice dates and must fetch the currency');
$key=workspace_contract_key($party,$org,WORKSPACE_CONTRACT_CUSTOMER);
check_contract($key!==workspace_contract_key($party,$org,WORKSPACE_CONTRACT_CARRIER)
    && $key!==workspace_contract_key($party,$ref,WORKSPACE_CONTRACT_CUSTOMER)
    && $key!==workspace_contract_key($ref,$org,WORKSPACE_CONTRACT_CUSTOMER),'Separate party, organization and role');
foreach (['2025-12-31'=>'Ещё не действует','2026-01-01'=>'Действует','2026-04-01'=>'Действует','2026-04-02'=>'Истёк'] as $date=>$status) {
    check_contract(workspace_contract_status($row,$date)===$status,'Validity on '.$date);
}
check_contract(workspace_contract_status(['ДоговорЗакрыт'=>true]+$row,'2026-01-01')==='Закрыт'
    && workspace_contract_status(['DeletionMark'=>true]+$row,'2026-01-01')==='Помечен на удаление','Inactive records');
$refs=['contractInfo'=>['one'=>['seller'=>'A','currency'=>'RUB','preferred'=>true],
    'two'=>['seller'=>'B','currency'=>'RUB','preferred'=>true],
    'old'=>['seller'=>'A','currency'=>'RUB','preferred'=>false]]];
check_contract(client_invoice_apply_contract(['seller'=>'A','contract'=>'old'],$refs)['contract']==='one','Prefer A');
check_contract(client_invoice_apply_contract(['seller'=>'B','contract'=>'old'],$refs)['contract']==='two','Prefer B');
check_contract(client_invoice_apply_contract([],$refs)['contract']==='','Do not guess seller');
check_contract(client_invoice_apply_contract(['seller'=>'A','currency'=>'CNY'],$refs)['contract']==='','Different currency');
$onlySaved=client_invoice_scope_contracts($refs+['contracts'=>['one'=>'1','two'=>'2']],['contract'=>'one']);
check_contract($onlySaved['contracts']===['one'=>'1'] && array_keys($onlySaved['contractInfo'])===['one']
    && !$onlySaved['contractInfo']['one']['preferred'],'Read only saved contract without directory access');
$draftRefs=$refs;
$draftRefs['contractInfo']['foreignCurrency']=['seller'=>'A','currency'=>'CNY','preferred'=>false];
$draftRefs['contractInfo']['noCurrency']=['seller'=>'A','currency'=>null,'preferred'=>false];
check_contract(array_keys(trip_billing_contract_refs(['seller'=>'A','currency'=>'RUB'],$draftRefs))===['one','old','noCurrency'],
    'An invoice can use another contract for the same seller and compatible currency');
check_contract(trip_billing_contract_refs(['seller'=>'A','currency'=>''],$draftRefs)===[],
    'An invoice without currency does not suggest contracts');
check_contract(array_keys(trip_billing_contract_refs(['seller'=>'A','currency'=>'RUB'],$onlySaved))===['one'],
    'Scoped references do not offer another contract');

foreach ([['seller'=>'B','currency'=>'RUB'],['seller'=>'A','currency'=>'CNY']] as $wrong) {
    try {
        client_invoice_check_contract($wrong+['contract'=>'one'],$refs);
        throw new RuntimeException('Template accepted mismatched seller or currency without explicit choice');
    } catch (ApiError $e) {
        check_contract($e->publicCode==='invalid_invoice','Template contract validation');
    }
}
$values=['forwarder'=>'Да','customerContract'=>'QA','customerInn'=>'7700000023','customerKpp'=>'770001001'];
$form=['fields'=>(object)array_map(static fn(string $v): array=>['value'=>$v],$values),
    'contractChoices'=>[['id'=>'token','label'=>'QA','preferred'=>true,'complete'=>true,'issue'=>null]]];
$selection=['id'=>'token','chosen'=>true];
$ids=['token'=>$choice];
check_contract(workspace_trip_etrn_contract_selection($form,$values,$selection,$ids)===null,'The current shared choice needs no update');
check_contract(workspace_trip_etrn_contract_selection($form,$values,['chosen'=>false]+$selection,$ids)===null,'The unchanged preferred choice needs no update');
foreach ([['customerKpp'=>'770001002'],['consignorKpp'=>'770001002'],['customerInn'=>'7700000001'],
    ['customerContract'=>'Edited'],['forwarder'=>'Нет']] as $change) {
    try {
        workspace_trip_etrn_contract_selection($form,$change+$values,$selection,$ids);
        throw new RuntimeException('Stale ETRN option accepted');
    } catch (ApiError $e) {
        check_contract($e->publicCode==='etrn_field','Field error');
    }
}
echo "Contract checks passed.\n";
