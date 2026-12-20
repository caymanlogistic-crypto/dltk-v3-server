<?php
declare(strict_types=1);

if (PHP_SAPI!=='cli') exit(1);
require_once __DIR__.'/../app/local-admin/src/bootstrap.php';
require_once __DIR__.'/../app/local-admin/src/Workspace.php';
require_once __DIR__.'/../app/local-admin/src/WorkspaceDiadocInvoiceCatalog.php';
require_once __DIR__.'/../app/local-admin/src/WorkspaceIncomingInvoiceOnecDemo.php';

$mode=$argv[1]??'';
if ($argc!==2 || !in_array($mode,['--probe-demo','--run-demo'],true)) {
    fwrite(STDERR,"Использование: php tools/sync_incoming_invoice_onec.php --probe-demo|--run-demo\n");
    exit(1);
}
try {
    if ($mode==='--run-demo') {
        if (!getenv('DLTK_CONFIG_FILE')) {
            echo "Для выгрузки входящих счетов укажите профиль локальной копии.\n";
            exit(0);
        }
        if ((runtime_config()['INCOMING_INVOICE_ONEC_DEMO_ENABLED']??'0')!=='1') {
            echo "Выгрузка входящих счетов в демо-1С выключена.\n";
            exit(0);
        }
        $path=private_dir().'/incoming-invoice-onec-demo.json';
        if (!is_file($path)) {
            echo "Для выгрузки входящих счетов отсутствует профиль демо-1С.\n";
            exit(0);
        }
        $json=@file_get_contents($path,false,null,0,131073);
        if ($json===false || strlen($json)>131072) throw new IncomingInvoiceOnecReview('onec_mapping');
        $mapping=json_decode($json,true,flags:JSON_THROW_ON_ERROR);
        if (!is_array($mapping) || !isset($mapping['supplierInvoice'],$mapping['receipt'],$mapping['attachments'])) {
            throw new IncomingInvoiceOnecReview('onec_mapping');
        }
        if (!incoming_invoice_onec_storage_ready() || !incoming_invoice_onec_trip_payment_storage_ready()) {
            throw new RuntimeException('incoming_invoice_onec_storage');
        }
        $ready=wquery("SELECT 1 FROM incoming_invoice_onec_exports
            WHERE state IN ('queued','retry','exported') AND next_attempt<=NOW(6) LIMIT 1")->fetchColumn();
        if (!$ready) exit(0);
    }
    $started=hrtime(true);
    $metadata=incoming_invoice_onec_demo_metadata();
    if ($mode==='--probe-demo') {
        $interesting=array_values(array_filter($metadata['rows']??[],static fn(array $item): bool=>
            preg_match('/СчетНаОплатуПоставщика|ПоступлениеТоваровУслуг|СчетФактураПолученный|СписаниеСРасчетногоСчета|ПрисоединенныеФайлы/u',$item['resource'])===1));
        echo wjson(['outcome'=>$metadata['outcome'],'http'=>$metadata['http'],'resources'=>$interesting]).PHP_EOL;
        exit($metadata['outcome']==='ok' ? 0 : 1);
    }
    if ($metadata['outcome']!=='ok') {
        integration_connection_journal_add(0,'Система','Входящие счета · 1С ДЛТК (Демо)',$metadata['outcome'],
            (int)((hrtime(true)-$started)/1000000),['provider'=>'onec-demo','operation'=>'supplier-invoice-sync'],
            [['step'=>'metadata','http'=>$metadata['http'],'outcome'=>$metadata['outcome']]]);
        exit(1);
    }
    $result=incoming_invoice_onec_run(incoming_invoice_onec_demo_transport($mapping,$metadata['rows']));
    $outcome=$result['review'] || $result['retry'] ? 'partial' : 'ok';
    integration_connection_journal_add(0,'Система','Входящие счета · 1С ДЛТК (Демо)',$outcome,
        (int)((hrtime(true)-$started)/1000000),['provider'=>'onec-demo','operation'=>'supplier-invoice-sync'],
        [['step'=>'export-and-payments','outcome'=>$outcome]+$result]);
    echo wjson($result).PHP_EOL;
    exit($outcome==='ok' ? 0 : 1);
} catch (IntegrationServiceError $error) {
    fwrite(STDERR,"Демо-1С недоступна с настройками этого стенда.\n");
    exit(1);
} catch (Throwable $error) {
    fwrite(STDERR,"Выгрузка входящих счетов остановлена. Проверьте конфигурацию, права и миграцию.\n");
    exit(1);
}
