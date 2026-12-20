<?php
declare(strict_types=1);

if (PHP_SAPI!=='cli') exit(1);
require_once __DIR__.'/../app/local-admin/src/bootstrap.php';
require_once __DIR__.'/../app/local-admin/src/Workspace.php';
require_once __DIR__.'/../app/local-admin/src/WorkspaceDiadocInvoiceCatalog.php';
require_once __DIR__.'/../app/local-admin/src/WorkspaceIncomingInvoiceOnecDemo.php';

$mode=$argv[1]??'';
$only=null;
$readOnly=$mode==='--reconcile-demo';
if (in_array($mode,['--run-demo','--reconcile-demo'],true) && in_array($argc,[3,4],true)
    && preg_match('/^--document-id=([1-9][0-9]{0,18})$/D',$argv[2],$document)
    && ($argc===3 || preg_match('/^--source=(diadoc|manual)$/D',$argv[3],$source))) {
    $only=['source'=>$source[1]??'diadoc','sourceId'=>$document[1]];
}
if (($argc!==2 && $only===null) || ($readOnly && $only===null) || !in_array($mode,['--probe-demo','--run-demo','--reconcile-demo'],true)) {
    fwrite(STDERR,"Использование: php tools/sync_incoming_invoice_onec.php --probe-demo|--run-demo|--reconcile-demo [--document-id=ID [--source=diadoc|manual]]\n");
    exit(1);
}
try {
    if ($mode==='--run-demo' || $readOnly) {
        if (!getenv('DLTK_CONFIG_FILE')) {
            echo "Для выгрузки входящих счетов укажите профиль локальной копии.\n";
            exit($readOnly ? 1 : 0);
        }
        if ((runtime_config()['INCOMING_INVOICE_ONEC_DEMO_ENABLED']??'0')!=='1') {
            echo "Выгрузка входящих счетов в демо-1С выключена.\n";
            exit($readOnly ? 1 : 0);
        }
        $path=private_dir().'/incoming-invoice-onec-demo.json';
        if (!is_file($path)) {
            echo "Для выгрузки входящих счетов отсутствует профиль демо-1С.\n";
            exit($readOnly ? 1 : 0);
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
        if (!incoming_invoice_onec_due(1,$only)) {
            if ($only===null) exit(0);
            fwrite(STDERR,"У выбранного счёта нет записи, доступной для проверки или выгрузки.\n");
            exit(1);
        }
    }
    $started=hrtime(true);
    $jobOperation=$readOnly ? 'supplier-invoice-reconcile' : 'supplier-invoice-sync';
    $metadata=incoming_invoice_onec_demo_metadata();
    if ($mode==='--probe-demo') {
        $interesting=array_values(array_filter($metadata['rows']??[],static fn(array $item): bool=>
            preg_match('/СчетНаОплатуПоставщика|ПоступлениеТоваровУслуг|СчетФактураПолученный|СписаниеСРасчетногоСчета|ПрисоединенныеФайлы/u',$item['resource'])===1));
        echo wjson(['outcome'=>$metadata['outcome'],'http'=>$metadata['http'],'resources'=>$interesting]).PHP_EOL;
        exit($metadata['outcome']==='ok' ? 0 : 1);
    }
    if ($metadata['outcome']!=='ok') {
        integration_connection_journal_add(0,'Система','Входящие счета · 1С ДЛТК (Демо)',$metadata['outcome'],
            (int)((hrtime(true)-$started)/1000000),['provider'=>'onec-demo','operation'=>$jobOperation],
            [['step'=>'metadata','http'=>$metadata['http'],'outcome'=>$metadata['outcome']]]);
        exit(1);
    }
    $result=incoming_invoice_onec_run(incoming_invoice_onec_demo_transport($mapping,$metadata['rows'],readOnly:$readOnly),only:$only);
    $outcome=$result['review'] || $result['retry'] || ($readOnly && !$result['exported'] && !$result['payments']) ? 'partial' : 'ok';
    integration_connection_journal_add(0,'Система','Входящие счета · 1С ДЛТК (Демо)',$outcome,
        (int)((hrtime(true)-$started)/1000000),['provider'=>'onec-demo','operation'=>$jobOperation],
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
