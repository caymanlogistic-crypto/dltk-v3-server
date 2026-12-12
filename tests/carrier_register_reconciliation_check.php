<?php
declare(strict_types=1);

require_once __DIR__.'/../app/local-admin/src/bootstrap.php';
require_once __DIR__.'/../app/local-admin/src/Workspace.php';
require_once __DIR__.'/../app/local-admin/src/WorkspaceCarrierRegisters.php';

$snapshot=[
    'columns'=>[['field'=>'number']],
    'trips'=>[['id'=>1,'date'=>'2026-12-01','rate'=>1_500_000,'idle'=>30_000,'overweight'=>15_000,
        'values'=>['H'=>'MSCU1234567']]],
];
$input=['invoice'=>'00042-А','invoiceDate'=>'2026-12-10','total'=>'15450.00','registerNumber'=>'РП-000004',
    'lines'=>[['ordinal'=>'1','container'=>'МSСU 1234567','date'=>'2026-12-15','rate'=>'15000','idle'=>'450']]];

function assert_carrier_register(bool $condition,string $message): void {
    if (!$condition) throw new RuntimeException($message);
}

$compare=static fn(array $source): array=>workspace_carrier_register_comparison($snapshot,$source,'РП-000004');
$result=$compare($input);
assert_carrier_register($result['matched'] && $result['lines'][0]['expectedIdle']===45_000,'F +14 and summed surcharges must match');
assert_carrier_register($result['invoice']==='00042-А','Leading zeroes in invoice numbers must survive');

$outside=$input;
$outside['lines'][0]['date']='2026-12-16';
$result=$compare($outside);
assert_carrier_register(!$result['matched'] && $result['lines'][0]['state']==='missing','F +15 may not match');

$wrongTotal=array_replace($input,['total'=>'15450.01']);
assert_carrier_register(!$compare($wrongTotal)['matched'],'A difference of one kopeck must prevent posting');

$duplicate=$input;
$duplicate['lines'][]=$duplicate['lines'][0];
$result=$compare($duplicate);
assert_carrier_register(!$result['matched'] && array_column($result['lines'],'state')===['duplicate','duplicate'],
    'Duplicate report lines must both be highlighted');

$differentRegister=array_replace($input,['registerNumber'=>'РП-000009']);
assert_carrier_register($compare($differentRegister)['numberConflict'],'A different register number must be shown as a conflict');

$ambiguous=$snapshot;
$ambiguous['trips'][]=array_replace($ambiguous['trips'][0],['id'=>2]);
$input['registerNumber']='';
$result=workspace_carrier_register_comparison($ambiguous,$input,'РП-000004');
assert_carrier_register(!$result['matched'] && $result['lines'][0]['state']==='ambiguous','An ambiguous container must not match');

$preview=workspace_carrier_invoice_register_preview($snapshot,1_545_000);
assert_carrier_register($preview['rowsTotal']===1_545_000 && $preview['lines'][0]['rate']===1_500_000
    && !isset($preview['matched']),'A matching header should yield a proposal from the sent statement only');
$preview=workspace_carrier_invoice_register_preview($snapshot,1_545_001);
assert_carrier_register($preview['rowsTotal']===null && $preview['lines'][0]['rate']===null
    && $preview['lines'][0]['expectedRate']===1_500_000,'A conflicting total should show the expected row without inventing invoice amounts');

$input['lines'][0]['rate']='';
$result=$compare($input);
assert_carrier_register(!$result['complete'] && $result['lines'][0]['recordId']===1 && $result['lines'][0]['state']==='invalid',
    'Known trip identifiers keep their proposal when invoice amounts need input');

echo "Carrier register comparison passed.\n";
