<?php
declare(strict_types=1);

require_once __DIR__.'/IntegrationDiadoc.php';

const DIADOC_INVOICE_SUMMARY_HIDDEN_PREFIX='diadoc-invoice-summary-hidden:';
const DIADOC_ARCHIVE_IN_PERIOD='EXISTS (SELECT 1 FROM diadoc_documents d
    WHERE d.box_id=m.box_id AND d.message_id=m.message_id AND d.document_date>=?)';

function diadoc_archive_path(string $box,string $message,string $version): string {
    if (integration_diadoc_id($box)!==$box || integration_diadoc_id($message)!==$message
        || !preg_match('/^[0-9a-f]{64}$/D',$version)) throw new RuntimeException('Invalid Diadoc archive identifier');
    return private_dir().'/diadoc-archive/'.$box.'/'.substr($message,0,2).'/'.$message.'-'.$version.'.zip';
}

function diadoc_archive_originals(array $source,callable $digest): ?array {
    $files=[];
    foreach (($source['Entities']??[]) as $index=>$entity) {
        if (($entity['EntityType']??null)!=='Attachment') continue;
        $type=$entity['DocumentInfo']['DocumentType']??null;
        $parent=integration_diadoc_id($entity['ParentEntityId']??null);
        if ($parent!==null && $type===null
            && ($entity['AttachmentType']??null)!=='Nonformalized') continue;
        $id=integration_diadoc_id($entity['EntityId']??null);
        $sha=$digest($index);
        if ($sha===null && (int)($entity['Content']['Size']??0)===0) continue;
        if ($id===null || $sha===null || isset($files[$id])) return null;
        $files[$id]=[$type,$parent,$sha];
    }
    ksort($files);
    return $files ?: null;
}

function diadoc_archive_previous_originals(string $path): ?array {
    $zip=new ZipArchive();
    if (!is_file($path) || $zip->open($path,ZipArchive::RDONLY)!==true) return null;
    try {
        $manifest=$zip->getFromName('diadoc-message.json');
        if (!is_string($manifest) || !is_array($source=json_decode($manifest,true))) return null;
        $members=[];
        for ($i=0;$i<$zip->numFiles;$i++) {
            if (preg_match('/^(\d{3,})-/',(string)$zip->getNameIndex($i),$name)) $members[(int)$name[1]-1]=$i;
        }
        return diadoc_archive_originals($source,static function(int $index) use ($zip,$members): ?string {
            $bytes=isset($members[$index]) ? $zip->getFromIndex($members[$index]) : false;
            return is_string($bytes) ? hash('sha256',$bytes) : null;
        });
    } finally { $zip->close(); }
}

function diadoc_archive_publish(string $box,string $message,string $version,array $source,array $digests): ?string {
    return workspace_transaction(static function() use ($box,$message,$version,$source,$digests): ?string {
        $previous=wquery('SELECT archive_version FROM diadoc_messages WHERE box_id=? AND message_id=? FOR UPDATE',
            [$box,$message])->fetchColumn();
        if (is_string($previous) && $previous!==$version) {
            $marks='FROM workspace_meta mark JOIN diadoc_documents d ON mark.`key`=CONCAT(?,d.id)
                WHERE d.box_id=? AND d.message_id=? AND JSON_UNQUOTE(mark.value)=?';
            $params=[DIADOC_INVOICE_SUMMARY_HIDDEN_PREFIX,$box,$message,$previous];
            if (wquery('SELECT 1 '.$marks.' LIMIT 1',$params)->fetchColumn()!==false) {
                $originals=diadoc_archive_originals($source,static fn(int $index): ?string=>$digests[$index]??null);
                if ($originals!==null && $originals===diadoc_archive_previous_originals(diadoc_archive_path($box,$message,$previous))) {
                    wquery('UPDATE workspace_meta mark JOIN diadoc_documents d ON mark.`key`=CONCAT(?,d.id)
                        SET mark.value=? WHERE d.box_id=? AND d.message_id=? AND JSON_UNQUOTE(mark.value)=?',
                        [$params[0],wjson($version),...array_slice($params,1)]);
                }
            }
        }
        wquery('UPDATE diadoc_messages SET archive_version=?,pending=0,retry_at=NULL WHERE box_id=? AND message_id=?',
            [$version,$box,$message]);
        return is_string($previous) ? $previous : null;
    });
}

function diadoc_archive_content_version(array $source,array $fileDigests): string {
    return hash('sha256',wjson($source).wjson($fileDigests));
}

function diadoc_archive_store(string $token,string $box,string $message,array $source): void {
    $entities=$source['Entities']??null;
    if (!is_array($entities)) throw new IntegrationServiceError('response','Диадок не вернул состав сообщения.',200);
    $files=$digests=$fileDigests=[];
    foreach ($entities as $index=>$entity) {
        $id=integration_diadoc_id($entity['EntityId']??null);
        $content=$entity['Content']??[];
        if ($id===null || !is_array($content)) continue;
        $encoded=$content['Data']??null;
        $data=is_string($encoded) ? base64_decode($encoded,true) : false;
        if ($data===false && (int)($content['Size']??0)>0) {
            $data=integration_diadoc_request($token,'/V4/GetEntityContent',[
                'boxId'=>$box,'messageId'=>$message,'entityId'=>$id],null,true);
        }
        if ($data===false) continue;
        $filename=(string)($entity['FileName']??$entity['AttachmentFilename']??$entity['DocumentInfo']['FileName']??'');
        $filename=trim((string)preg_replace('~[/\\\\<>:"|?*\x00-\x1f]+~u','_',$filename),'. ');
        if ($filename==='') {
            $ext=match (true) {str_starts_with(ltrim(substr($data,0,20)),'<')=>'xml',
                str_starts_with($data,'%PDF')=>'pdf',($entity['EntityType']??null)==='Signature'=>'sig',default=>'bin'};
            $filename=$id.'.'.$ext;
        }
        $entry=sprintf('%03d-',$index+1).mb_substr($filename,0,155);
        $files[$entry]=$data;
        $fileDigests[$entry]=$digests[$index]=hash('sha256',$data);
        unset($source['Entities'][$index]['Content']['Data']);
    }
    if (!$files) throw new IntegrationServiceError('response','Диадок не вернул файлы сообщения.',200);
    $version=diadoc_archive_content_version($source,$fileDigests);
    $path=diadoc_archive_path($box,$message,$version);
    if (!is_file($path)) {
        $dir=dirname($path);
        if (!is_dir($dir) && !@mkdir($dir,0700,true) && !is_dir($dir)) throw new RuntimeException('Diadoc archive directory');
        $tmp=tempnam($dir,'.diadoc-');
        if ($tmp===false) throw new RuntimeException('Diadoc temporary archive');
        try {
            $zip=new ZipArchive();
            if ($zip->open($tmp,ZipArchive::OVERWRITE)!==true) throw new RuntimeException('Diadoc ZIP open');
            $ok=$zip->addFromString('diadoc-message.json',wjson($source));
            foreach ($files as $name=>$file) $ok=$zip->addFromString($name,$file) && $ok;
            if (!$zip->close() || !$ok || !@chmod($tmp,0600) || !@rename($tmp,$path)) throw new RuntimeException('Diadoc ZIP write');
        } finally {
            if (is_file($tmp)) @unlink($tmp);
        }
    }
    // Persist the hashes already computed on download. A new signature does
    // not require re-opening the original invoice during the next sync.
    require_once __DIR__.'/WorkspaceDiadocPdfIndex.php';
    DiadocPdfIndex::remember($path,$fileDigests);
    $previous=diadoc_archive_publish($box,$message,$version,$source,$digests);
    if ($previous!==null && $previous!==$version) @unlink(diadoc_archive_path($box,$message,$previous));
}

function diadoc_archive_batch(CurlMultiHandle $multi,string $token,array $rows): array {
    $handles=[];
    foreach ($rows as $i=>$row) {
        $params=http_build_query(['boxId'=>$row['box_id'],'messageId'=>$row['message_id'],'injectEntityContent'=>'true']);
        $handle=curl_init(INTEGRATION_DIADOC_API.'/V6/GetMessage?'.$params);
        $rows[$i]['body']='';
        $options=[CURLOPT_HTTPHEADER=>['Authorization: Bearer '.$token,'Accept: application/json'],
            CURLOPT_PROTOCOLS=>CURLPROTO_HTTPS,CURLOPT_FOLLOWLOCATION=>false,CURLOPT_CONNECTTIMEOUT=>8,CURLOPT_TIMEOUT=>45,
            CURLOPT_SSL_VERIFYPEER=>true,CURLOPT_SSL_VERIFYHOST=>2,
            CURLOPT_WRITEFUNCTION=>static function($h,string $data) use (&$rows,$i): int {
                if (strlen($rows[$i]['body'])+strlen($data)>33554432) return 0;
                $rows[$i]['body'].=$data;
                return strlen($data);
            }];
        if (PHP_OS_FAMILY==='Windows' && defined('CURLSSLOPT_NATIVE_CA')) $options[CURLOPT_SSL_OPTIONS]=CURLSSLOPT_NATIVE_CA;
        curl_setopt_array($handle,$options);
        curl_multi_add_handle($multi,$handle);
        $handles[$i]=$handle;
    }
    do {
        $result=curl_multi_exec($multi,$running);
        if ($running && $result===CURLM_OK && curl_multi_select($multi,1)===-1) usleep(10000);
    } while ($running && $result===CURLM_OK);
    $success=$failed=0;
    $statuses=[];
    foreach ($handles as $i=>$handle) {
        $row=$rows[$i];
        curl_multi_remove_handle($multi,$handle);
        $status=curl_getinfo($handle,CURLINFO_RESPONSE_CODE);
        $statuses[$status]=($statuses[$status]??0)+1;
        try {
            if ($status!==200) throw new RuntimeException('Diadoc message request');
            $source=curl_errno($handle)
                ? integration_diadoc_request($token,'/V6/GetMessage',['boxId'=>$row['box_id'],'messageId'=>$row['message_id']])
                : integration_diadoc_json($row['body']);
            diadoc_archive_store($token,$row['box_id'],$row['message_id'],$source);
            ++$success;
        } catch (Throwable $error) {
            ++$failed;
            wquery('UPDATE diadoc_messages SET retry_at=TIMESTAMPADD(MINUTE,5,UTC_TIMESTAMP(6)) WHERE box_id=? AND message_id=?',
                [$row['box_id'],$row['message_id']]);
        }
    }
    foreach ([401=>'credentials',402=>'subscription',403=>'credentials',429=>'rate_limit'] as $status=>$kind) {
        if (($statuses[$status]??0)===count($rows)) {
            throw new IntegrationServiceError($kind,'Диадок остановил загрузку архивов (HTTP '.$status.').',$status);
        }
    }
    return [$success,$failed];
}

function diadoc_archive_queue(string $token,bool $drain,?string $invoiceScope=null): array {
    $archived=$errors=0;
    $remaining=$drain ? PHP_INT_MAX : 64;
    $retryCutoff=wquery('SELECT UTC_TIMESTAMP(6)')->fetchColumn();
    $scope=$invoiceScope??DIADOC_ARCHIVE_IN_PERIOD;
    $parameters=$invoiceScope===null ? [$retryCutoff,diadoc_sync_start()->format('Y-m-d')] : [$retryCutoff];
    $pending=$invoiceScope===null ? 'pending=1' : '(pending=1 OR archive_version IS NULL)';
    $multi=curl_multi_init();
    try {
        do {
            $rows=wquery("SELECT box_id,message_id FROM diadoc_messages m WHERE $pending
                AND (retry_at IS NULL OR retry_at<=?) AND ".$scope.
                ' ORDER BY retry_at,box_id,message_id LIMIT '.($drain ? '8' : '4'),$parameters)->fetchAll();
            if (!$rows) break;
            [$ok,$failed]=diadoc_archive_batch($multi,$token,$rows);
            $archived+=$ok;
            $errors+=$failed;
            $remaining-=count($rows);
            if ($drain && ($archived+$errors)%64===0) fwrite(STDOUT,"Диадок: архивов $archived, ошибок $errors".PHP_EOL);
        } while ($remaining>0);
    } finally {
        curl_multi_close($multi);
    }
    return [$archived,$errors];
}
