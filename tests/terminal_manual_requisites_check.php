<?php
declare(strict_types=1);
require __DIR__.'/../app/local-admin/src/bootstrap.php';
require __DIR__.'/../app/local-admin/src/Workspace.php';
require_once __DIR__.'/../app/local-admin/src/WorkspaceCatalogDirectory.php';
require_once __DIR__.'/../app/local-admin/src/WorkspaceEzzLoadingOwner.php';
require_once __DIR__.'/../app/local-admin/src/WorkspaceDiadocInvoiceCatalog.php';

function check_requisite(mixed $actual,mixed $expected): void {
    if ($actual!==$expected) throw new RuntimeException(var_export([$actual,$expected],true));
}

check_requisite(workspace_terminal_requisite_input('F'," 0123456789\r\n001234567890\n0123456789"),"0123456789\n001234567890");
check_requisite(workspace_terminal_requisite_input('G',"\n001234567"),"\n001234567");
check_requisite(workspace_terminal_requisite_input('H'," АО «Пример» "),'АО «Пример»');
foreach (['F','G','H'] as $column) check_requisite(workspace_terminal_requisite_input($column,'  '),'');
foreach ([['F','123456789'],['F','0123456789x'],['G','0123456789'],['G','1.23'],['H',"a\tb"],['H',str_repeat('я',20001)]] as [$column,$text]) {
    try { workspace_terminal_requisite_input($column,$text); }
    catch (ApiError $error) { continue; }
    throw new RuntimeException('Invalid value accepted for '.$column);
}
$source=[['values'=>['Терминал','Улица','0123456789']]];
$details=['entries'=>[1=>$source,2=>$source],'officialRequisites'=>['0123456789'=>['kpp'=>'001234567','name'=>'Прежнее']]];
$before=workspace_terminal_requisite_values($details,1);
$details['manualRequisites'][1]=['F'=>'012345678901','G'=>'','H'=>'Новое'];
check_requisite(workspace_terminal_requisite_values($details,1),['E'=>'Улица','F'=>'012345678901','G'=>'','H'=>'Новое']);
check_requisite(workspace_terminal_requisite_values($details,2),$before);
check_requisite(workspace_terminal_loading_identity($details,1),['address'=>'Улица','ownerInn'=>'012345678901','owner'=>'Новое']);
check_requisite(workspace_terminal_loading_identity($details,2),['address'=>'Улица','ownerInn'=>'0123456789']);
$details['manualRequisites'][1]['H']='';
check_requisite(workspace_terminal_loading_identity($details,1)['owner'],'');
foreach (['',"0123456789\n001234567890"] as $inn) {
    $details['manualRequisites'][1]['F']=$inn;
    check_requisite(workspace_terminal_loading_identity($details,1)['ownerInn'],'');
    check_requisite(workspace_terminal_requisite_values($details,1)['F'],$inn);
}
$history=['inn_0123456789'=>[
    ['first'=>1,'through'=>7,'locations'=>[1=>'Прежний терминал']],
    ['first'=>8,'through'=>12,'locations'=>[]],
]];
$directories=[[[],[]],['0123456789'=>[2=>'Текущий терминал']],[],$history];
$boxes=[];
foreach ([7=>'Прежний терминал',8=>'Вне справочника',12=>'Вне справочника',13=>'Текущий терминал'] as $id=>$name) {
    $invoice=['id'=>$id,'seller_inn'=>'0123456789','seller_conflict'=>false,'sender_name'=>'Вне справочника','partner'=>null];
    check_requisite(diadoc_invoice_catalog_party($invoice,$directories,$boxes)[2],$name);
}
// Optional read-only check on an isolated fixture. Both invoices are from a box
// confirmed after the edit. Only the second arrived while its INN was assigned.
// Repeat after removing the INN to exercise the newly created box history.
if (($argv[1]??null)==='--late-box') {
    require_once __DIR__.'/../app/local-admin/src/WorkspaceTerminalReceived.php';
    [,,$catalog,$before,$during]=$argv;
    $directory=terminal_received_directory((int)$catalog);
    foreach ([false,true] as $connection) {
        $query=terminal_received_query($directory,$connection).' AND d.id IN (?,?) ORDER BY d.id';
        $ids=wquery($query,[...array_keys($directory),(int)$before,(int)$during])->fetchAll(PDO::FETCH_COLUMN);
        check_requisite(array_map('intval',$ids),[(int)$during]);
    }
    echo "Late box confirmation OK\n";
}
echo "Terminal requisites OK\n";
