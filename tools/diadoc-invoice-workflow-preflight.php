<?php
declare(strict_types=1);

if (PHP_SAPI!=='cli') return;
require_once __DIR__.'/../app/local-admin/src/bootstrap.php';
require_once __DIR__.'/../app/local-admin/src/Integrations.php';
require_once __DIR__.'/../app/local-admin/src/WorkspaceDiadocInvoiceWorkflowTransport.php';

function diadoc_invoice_workflow_preflight_reader(string $token,?callable $transport=null): callable {
    $transport??=integration_diadoc_request(...);
    return static function(string $path,array $parameters,?array $body) use ($token,$transport): array {
        $allowed=$body===null ? in_array($path,['/GetDocumentActions','/GetDocumentHistory'],true)
            : $path==='/V5/GetDocflows';
        if (!$allowed) throw new LogicException('Недопустимый метод проверки Диадока.');
        return $transport($token,$path,$parameters,$body);
    };
}

function diadoc_invoice_workflow_preflight_documents(array $packet): array {
    $documents=$packet['documents']??null;
    if (!is_array($documents) || !array_is_list($documents) || !$documents) return [];
    $seen=[];
    foreach ($documents as $document) {
        if (!is_array($document) || !is_string($document['document_type']??null) || $document['document_type']==='') return [];
        try {
            $key=implode('/',diadoc_invoice_workflow_remote_document($document));
        } catch (InvalidArgumentException) {
            return [];
        }
        if (isset($seen[$key])) return [];
        $seen[$key]=true;
    }
    return $documents;
}

function diadoc_invoice_workflow_preflight(array $documents,array $config,callable $reader): array {
    $messages=array_unique(array_map(static function(array $document): string {
        $identity=diadoc_invoice_workflow_remote_document($document);
        return $identity['boxId'].'/'.$identity['messageId'];
    },$documents));
    if (count($messages)>1) return ['ready'=>false,'documents'=>[],'status'=>'manual_cross_message'];

    // Inspection is permitted before the outgoing workflow is enabled. The reader always enforces the allowlist.
    $config['DIADOC_INVOICE_WORKFLOW_ENABLED']='1';
    $results=[];
    foreach ($documents as $index=>$document) {
        $snapshot=diadoc_invoice_workflow_remote_inspect($document,$config,$reader,readDocumentFallback:false);
        $ready=!$snapshot['accountingSigned'] && !$snapshot['rejected'] && !$snapshot['revoked'] && !$snapshot['revocationRequested']
            && !($snapshot['receiptOnly'] && $snapshot['receiptConfirmed'])
            && ($snapshot['requestedForTarget'] || $snapshot['canRequestAccounting']);
        $status=match (true) {
            $snapshot['revoked']=>'revoked',
            $snapshot['rejected']=>'rejected',
            $snapshot['revocationRequested']=>'revocation_pending',
            $snapshot['accountingSigned']=>'accounting_signed',
            $snapshot['receiptOnly'] && $snapshot['receiptConfirmed']=>'receipt_without_accounting_signature',
            $snapshot['requestedForTarget']=>'request_exists',
            $ready=>'can_request_accounting',
            $snapshot['receiptModeUnconfirmed']=>'receipt_mode_unconfirmed',
            $snapshot['receiptOnly'] && ($snapshot['receiptActionAvailable']
                || ($snapshot['evidence']['receiptStatus']??null)==='HaveToCreateReceipt')=>'receipt_requires_manual_handoff',
            default=>'request_unavailable',
        };
        $results[]=['item'=>$index+1,'receiptOnly'=>$snapshot['receiptOnly'],'ready'=>$ready,'status'=>$status];
    }
    $result=['ready'=>(bool)$results && !in_array(false,array_column($results,'ready'),true),'documents'=>$results];
    $statuses=array_column($results,'status');
    if (in_array('request_exists',$statuses,true) && in_array('can_request_accounting',$statuses,true)) {
        $result['ready']=false;
        $result['status']='manual_partial_handoff';
    }
    return $result;
}

function diadoc_invoice_workflow_preflight_main(array $argv): int {
    $file=count($argv)===2 ? realpath($argv[1]) : false;
    $raw=$file!==false && is_file($file) ? @file_get_contents($file,false,null,0,65537) : false;
    $packet=is_string($raw) && strlen($raw)<=65536 ? json_decode($raw,true,32) : null;
    $documents=is_array($packet) ? diadoc_invoice_workflow_preflight_documents($packet) : [];
    if (!$documents) {
        fwrite(STDERR,"Укажите локальный JSON пакета с непустым массивом documents и исходными идентификаторами Диадока.\n");
        return 1;
    }
    try {
        $config=runtime_config();
        if (!diadoc_invoice_workflow_remote_target($config)) {
            fwrite(STDERR,"Настройте одного получателя поручения в Диадоке: сотрудника или подразделение бухгалтерии.\n");
            return 1;
        }
        $token=integration_diadoc_cached_access(integrations_read()[INTEGRATION_DIADOC_PROVIDER]);
        if ($token===null) {
            fwrite(STDERR,"Действующий токен Диадока отсутствует в кэше. Выполните штатную проверку подключения и повторите.\n");
            return 1;
        }
        $result=diadoc_invoice_workflow_preflight($documents,$config,diadoc_invoice_workflow_preflight_reader($token));
        fwrite(STDOUT,json_encode($result,JSON_THROW_ON_ERROR|JSON_UNESCAPED_UNICODE).PHP_EOL);
        return $result['ready'] ? 0 : 2;
    } catch (IntegrationServiceError $error) {
        fwrite(STDERR,'Не удалось завершить чтение Диадока'.($error->httpStatus ? ' (HTTP '.$error->httpStatus.')' : '').". Проверьте доступ и настройки.\n");
        return 1;
    } catch (Throwable) {
        fwrite(STDERR,"Не удалось прочитать конфигурацию или выполнить проверку Диадока.\n");
        return 1;
    }
}

if (realpath($argv[0]??'')===__FILE__) exit(diadoc_invoice_workflow_preflight_main($argv));
