<?php
declare(strict_types=1);

require_once __DIR__.'/../app/local-admin/src/bootstrap.php';
require_once __DIR__.'/../app/local-admin/src/Workspace.php';
require_once __DIR__.'/../app/local-admin/src/WorkspaceClientInvoices.php';

if (PHP_SAPI!=='cli') exit(1);
$options=getopt('', ['actor:', 'input:', 'apply', 'base']);
$actorId=filter_var($options['actor']??null,FILTER_VALIDATE_INT,['options'=>['min_range'=>1]]);
$source=$options['input']??null;
if (!$actorId || !is_string($source) || !is_file($source)) {
    fwrite(STDERR,"Usage: php tools/seed_client_invoice_templates.php --actor ID --input PRIVATE_FILE [--base] [--apply]\n");
    exit(2);
}
$db=workspace_db();
try {
    $actor=workspace_user($actorId);
    $_SESSION=['user_id'=>$actorId,'auth_version'=>$actor['auth_version']??null];
    crone_require_admin();
    $configuration=json_decode((string)file_get_contents($source),true,64,JSON_THROW_ON_ERROR);
    if (!is_array($configuration) || !array_is_list($configuration) || !$configuration) {
        throw new InvalidArgumentException('В приватном файле должен быть список клиентов.');
    }
    $apply=array_key_exists('apply',$options);
    $catalogId=(int)(workspace_client_grid_catalog()['id']??0);
    $db->beginTransaction();
    $outcome=[];
    $seedBase=array_key_exists('base',$options) && (int)client_invoice_template(0)['revision']===0;
    $baseCodes=null;
    $baseSource=null;
    foreach ($configuration as $item) {
        $inn=workspace_client_validate_requisites(['D'=>$item['inn']??null])['D'];
        $kpp=client_invoice_text($item['kpp']??null,9,'КПП');
        $expected=$item['codes']??null;
        $base=$item['defaultCodes']??null;
        if ($inn==='' || !preg_match('/^[0-9]{9}$/D',$kpp) || !is_array($expected) || !$expected
            || !is_array($base) || !$base || array_diff($base,$expected)) {
            throw new InvalidArgumentException('Укажите ИНН, КПП и коды услуг с основными позициями.');
        }
        $baseCodes=$baseCodes===null ? $base : array_values(array_intersect($baseCodes,$base));
        $entries=wquery("SELECT e.id FROM catalog_entries e JOIN workspace_meta m ON m.key=CONCAT('client_requisites_',e.id)
            WHERE e.catalog_id=? AND e.active=1 AND JSON_UNQUOTE(JSON_EXTRACT(m.value,'$.D'))=? ORDER BY e.id FOR UPDATE",
            [$catalogId,$inn])->fetchAll(PDO::FETCH_COLUMN);
        if (count($entries)!==1) throw new RuntimeException('ИНН должен соответствовать одной активной карточке ERP.');
        $client=client_invoice_context((int)$entries[0],true);
        $exists=(int)client_invoice_template($client['id'])['revision']>0;
        if ($exists && (!$seedBase || $baseSource!==null)) {
            $outcome[]=['client'=>$client['id'],'status'=>'exists'];
            continue;
        }
        $buyers=array_filter(client_invoice_buyers($inn),static fn(array $buyer): bool=>$buyer['kpp']===$kpp);
        if (count($buyers)!==1) throw new RuntimeException('В 1С нужна одна действующая карточка с указанными ИНН и КПП.');
        $suggestion=client_invoice_suggestion(client_invoice_history(array_key_first($buyers)),$base);
        $suggestion['lines']=array_values(array_filter($suggestion['lines'],
            static fn(array $line): bool=>in_array($line['code'],$expected,true)));
        if (array_diff($expected,array_column($suggestion['lines'],'code'))) {
            throw new RuntimeException('Часть согласованных услуг не найдена в проведённых счетах или номенклатуре.');
        }
        $details=client_invoice_details($client,$suggestion);
        $baseSource??=$details;
        if ($exists) {
            $outcome[]=['client'=>$client['id'],'status'=>'exists'];
            continue;
        }
        if ($apply) client_invoice_store_template($client,0,$details);
        $outcome[]=['client'=>$client['id'],'status'=>$apply ? 'saved' : 'ready','services'=>count($details['lines'])];
    }
    if ($seedBase) {
        if (!$baseCodes || !$baseSource) throw new RuntimeException('Общие услуги для базового шаблона не найдены.');
        $baseSource['lines']=array_values(array_filter($baseSource['lines'],
            static fn(array $line): bool=>in_array($line['code'],$baseCodes,true)));
        $context=client_invoice_context(0,true);
        $details=client_invoice_details($context,$baseSource);
        if ($apply) client_invoice_store_template($context,0,$details);
        $outcome[]=['base'=>true,'status'=>$apply ? 'saved' : 'ready','services'=>count($details['lines'])];
    }
    if ($apply) $db->commit();
    else $db->rollBack();
    echo wjson($outcome).PHP_EOL;
} catch (Throwable $error) {
    if ($db->inTransaction()) $db->rollBack();
    fwrite(STDERR,$error->getMessage().PHP_EOL);
    exit(1);
}
