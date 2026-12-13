<?php
declare(strict_types=1);

require_once __DIR__.'/Integrations.php';
require_once __DIR__.'/WorkspaceTerminalReceived.php';
require_once __DIR__.'/WorkspaceTerminalInvoiceImport.php';

function terminal_received_index_catalog(): int {
    return (int)wquery("SELECT c.id FROM catalog_bindings b JOIN catalogs c ON c.id=b.catalog_id
        JOIN table_definitions t ON t.id=b.table_id WHERE t.slug='vyvoz' AND b.field_key='E' AND c.kind='terminals-main'
        ORDER BY c.id LIMIT 1")->fetchColumn();
}

function terminal_received_refresh_partners(array $directory): int {
    if (!$directory) return 0;
    $token=integration_diadoc_access(true);
    $boxes=[];
    foreach (array_keys($directory) as $inn) {
        $inn=(string)$inn;
        if (!terminal_invoice_import_inn($inn)) continue;
        $response=integration_diadoc_request($token,'/GetOrganizationsByInnKpp',['inn'=>$inn]);
        foreach ($response['Organizations']??[] as $organization) {
            if (($organization['Inn']??null)!==$inn) continue;
            foreach ($organization['Boxes']??[] as $box) {
                $id=integration_diadoc_id($box['BoxId']??$box['BoxIdGuid']??null);
                if ($id!==null) $boxes[$id][$inn]=true;
            }
        }
    }
    workspace_transaction(static function() use ($boxes): void {
        wquery('DELETE FROM terminal_received_partners');
        foreach ($boxes as $box=>$inns) {
            foreach (array_keys($inns) as $inn) {
                wquery('INSERT INTO terminal_received_partners (partner_box_id,inn) VALUES (?,?)',[$box,(string)$inn]);
            }
        }
        wquery('INSERT INTO workspace_meta (`key`,value) VALUES (?,?) AS incoming ON DUPLICATE KEY UPDATE value=incoming.value',
            ['terminal_received_partners_refreshed',wjson(gmdate('Y-m-d'))]);
    });
    return count($boxes);
}

function terminal_received_document_text(array $file): string {
    $bytes=terminal_invoice_read_archive($file);
    if ($file['mime']!=='application/vnd.openxmlformats-officedocument.spreadsheetml.sheet') {
        return terminal_invoice_import_text($bytes,$file['mime']);
    }
    if (strlen($bytes)>WORKSPACE_CARRIER_REGISTER_FILE_LIMIT) return '';
    $path=tempnam(private_dir(),'terminal-received-');
    if ($path===false) throw new RuntimeException('Cannot stage terminal document');
    try {
        if (file_put_contents($path,$bytes)!==strlen($bytes)) throw new RuntimeException('Cannot stage terminal document');
        $rows=directory_xlsx_read(['name'=>$file['name'],'size'=>strlen($bytes),'tmp_name'=>$path,'error'=>UPLOAD_ERR_OK],range(1,64));
        return implode("\n",array_map(static fn(array $row): string=>implode(' ',$row),$rows));
    } finally { unlink($path); }
}

function terminal_received_index(array $directory,int $limit,bool $invoiceConnection=false): int {
    if (!$directory) return 0;
    if ($limit<1 || $limit>500) throw new InvalidArgumentException('Invalid index batch limit');
    $rows=wquery(terminal_received_query($directory,$invoiceConnection)." AND m.archive_version IS NOT NULL
        AND (e.document_id IS NULL OR e.retry_at<=UTC_TIMESTAMP())
        ORDER BY d.document_date DESC,d.id DESC LIMIT $limit",array_keys($directory))->fetchAll();
    $processed=0;
    $started=hrtime(true);
    foreach ($rows as $record) {
        $evidence=json_decode($record['evidence']??'{}',true,32,JSON_THROW_ON_ERROR);
        $retry=false;
        try {
            $files=terminal_invoice_originals($record['box_id'],$record['message_id'],$record['archive_version'],$record['entity_id']);
        } catch (RuntimeException) {
            $files=[];
            $retry=true;
        }
        foreach (array_slice($files,0,10) as $file) {
            try {
                $text=terminal_received_document_text($file);
            } catch (RuntimeException) {
                $retry=true;
                continue;
            }
            if ($text==='' && $file['mime']==='application/pdf') $retry=true;
            foreach (terminal_received_evidence(mb_substr($text,0,500000)) as $container=>$dates) {
                $evidence[$container]=array_values(array_unique([...($evidence[$container]??[]),...$dates]));
            }
        }
        if (count($evidence)>500) $evidence=array_slice($evidence,0,500,true);
        $json=$retry && !$evidence ? null : wjson((object)$evidence);
        $retryAt=$retry ? gmdate('Y-m-d H:i:s',time()+21600) : null;
        wquery('INSERT INTO terminal_received_evidence (document_id,archive_version,evidence,retry_at)
            SELECT d.id,m.archive_version,?,? FROM diadoc_documents d JOIN diadoc_messages m USING (box_id,message_id)
            WHERE d.id=? AND m.archive_version=?
            ON DUPLICATE KEY UPDATE archive_version=?,evidence=?,retry_at=?',
            [$json,$retryAt,(int)$record['id'],$record['archive_version'],$record['archive_version'],$json,$retryAt]);
        $processed++;
        if (hrtime(true)-$started>30_000_000_000) break;
    }
    return $processed;
}

function terminal_received_tick(int $limit=12,bool $refresh=false,bool $offline=false,bool $invoiceConnection=false): array {
    $lock='dltk.terminals.incoming.'.substr(hash('sha256',runtime_config()['DB_NAME']),0,30);
    if ((int)wquery('SELECT GET_LOCK(?,0)',[$lock])->fetchColumn()!==1) return ['status'=>'busy'];
    try {
        $directory=terminal_received_directory(terminal_received_index_catalog());
        $times=array_column(wquery("SELECT `key`,JSON_UNQUOTE(value) AS stamp FROM workspace_meta WHERE `key`
            IN ('terminal_received_partners_refreshed','terminal_received_partners_attempt')")->fetchAll(),'stamp','key');
        $boxes=null;
        $partnerError=null;
        $stale=($times['terminal_received_partners_refreshed']??null)!==gmdate('Y-m-d');
        $retry=(int)($times['terminal_received_partners_attempt']??0)<time()-3600;
        if (!$offline && ($refresh || ($stale && $retry))) {
            wquery('INSERT INTO workspace_meta (`key`,value) VALUES (?,?) AS incoming ON DUPLICATE KEY UPDATE value=incoming.value',
                ['terminal_received_partners_attempt',wjson(time())]);
            try { $boxes=terminal_received_refresh_partners($directory); }
            catch (IntegrationServiceError $error) { $partnerError=$error->kind; }
        }
        return ['status'=>$partnerError===null ? 'ok' : 'partial','partners'=>$boxes,
            'indexed'=>terminal_received_index($directory,$limit,$invoiceConnection),'partnerError'=>$partnerError];
    } finally {
        wquery('SELECT RELEASE_LOCK(?)',[$lock]);
    }
}
