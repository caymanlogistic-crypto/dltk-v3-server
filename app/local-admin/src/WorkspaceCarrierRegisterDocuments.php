<?php
declare(strict_types=1);

require_once __DIR__.'/DirectoryXlsx.php';
require_once __DIR__.'/WorkspaceTicketFiles.php';
require_once __DIR__.'/DiadocArchive.php';

const WORKSPACE_CARRIER_REGISTER_FILE_LIMIT=8_000_000;

function workspace_carrier_register_read_xlsx(string $path,string $name,int $length,array $register): array {
    $snapshot=json_decode($register['snapshot'],true,512,JSON_THROW_ON_ERROR);
    $codes=[];
    foreach ($snapshot['columns'] as $field) {
        $codes[mb_strtolower(trim($field['label']))]=$field['field'];
    }
    $codes+=['#'=>'number','№'=>'number','№ п/п'=>'number','дата'=>'F','дата рейса'=>'F','дата выгрузки'=>'F',
        'номер ктк'=>'H','контейнер'=>'H','номер контейнера'=>'H','ставка'=>'Y','расход'=>'Y',
        'простой'=>'idle-overweight','простой + перевес'=>'idle-overweight'];
    $rows=directory_xlsx_read(['name'=>$name,'size'=>$length,'tmp_name'=>$path,'error'=>UPLOAD_ERR_OK],range(1,64),64,'Реестр');
    $selected=null;
    $label='';
    $lines=[];
    foreach ($rows as $cells) {
        if ($selected===null) {
            $candidate=[];
            foreach ($cells as $column=>$value) {
                $code=$codes[mb_strtolower(trim($value))]??null;
                if ($code!==null && !isset($candidate[$code])) $candidate[$code]=$column;
                if (preg_match('/РП-\d+/ui',$value,$number)) $label=mb_strtoupper($number[0]);
            }
            if (isset($candidate['F'],$candidate['H'],$candidate['Y'])) $selected=$candidate;
            continue;
        }
        $container=trim($cells[$selected['H']]??'');
        $date=workspace_carrier_register_date($cells[$selected['F']]??null);
        if ($container==='' && !$date) continue;
        $lines[]=['ordinal'=>$cells[$selected['number']??0]??'','container'=>$container,
            'date'=>$date??'','rate'=>$cells[$selected['Y']]??'',
            'idle'=>trim($cells[$selected['idle-overweight']??0]??'')];
        if (count($lines)>500) break;
    }
    return ['lines'=>$lines,'registerNumber'=>$label,'method'=>'excel'];
}

function workspace_carrier_register_tool(string $name,array $args,?int $deadline=null): string {
    if ($deadline!==null && hrtime(true)>=$deadline) return '';
    $configured=runtime_config()['CARRIER_REGISTER_'.strtoupper($name)]??null;
    $binary=is_string($configured) && $configured!=='' ? $configured
        : (PHP_OS_FAMILY==='Windows' ? $name.'.exe' : '/usr/bin/'.$name);
    if (str_starts_with($binary,'/') && !is_executable($binary)) return '';
    $process=@proc_open([$binary,...$args],[0=>['pipe','r'],1=>['pipe','w'],2=>['file',PHP_OS_FAMILY==='Windows' ? 'NUL' : '/dev/null','a']],$pipes);
    if (!is_resource($process)) return '';
    fclose($pipes[0]);
    $toolDeadline=hrtime(true)+8_000_000_000;
    if ($deadline!==null) $toolDeadline=min($toolDeadline,$deadline);
    $output='';
    if (PHP_OS_FAMILY!=='Windows') stream_set_blocking($pipes[1],false);
    else stream_set_timeout($pipes[1],2);
    do {
        $status=proc_get_status($process);
        $output.=(string)fread($pipes[1],65536);
        if (!$status['running'] && feof($pipes[1])) break;
        if (strlen($output)>500_000 || hrtime(true)>=$toolDeadline) {
            proc_terminate($process,9);
            $output='';
            break;
        }
        usleep(20_000);
    } while (true);
    fclose($pipes[1]);
    proc_close($process);
    return $output;
}

function workspace_carrier_register_pdf_ocr(string $path,int $pages,?int $deadline=null): ?string {
    if ($deadline!==null && hrtime(true)>=$deadline) return null;
    $prefix=tempnam(private_dir(),'carrier-scan-');
    if ($prefix===false) return null;
    $text='';
    try {
        workspace_carrier_register_tool('pdftoppm',['-f','1','-l',(string)$pages,'-scale-to','2000','-png',$path,$prefix],$deadline);
        foreach (glob($prefix.'-*.png') ?: [] as $image) {
            if ($deadline!==null && hrtime(true)>=$deadline) break;
            $text.="\n".workspace_carrier_register_tool('tesseract',[$image,'stdout','-l','rus+eng','--psm','6'],$deadline);
        }
        return $text;
    } finally {
        foreach (glob($prefix.'-*.png') ?: [] as $image) @unlink($image);
        @unlink($prefix);
    }
}

function workspace_carrier_register_document_text(string $path,string $mime): array {
    if ($mime==='application/pdf') {
        $text=workspace_carrier_register_tool('pdftotext',['-layout','-l','10','-enc','UTF-8',$path,'-']);
        if (preg_match('/[\p{L}\d]{4}/u',$text)) return ['text'=>$text,'method'=>'text'];
        $text=workspace_carrier_register_pdf_ocr($path,3);
        return ['text'=>$text??'','method'=>$text===null ? 'manual' : 'ocr'];
    }
    if (str_starts_with($mime,'image/')) {
        return ['text'=>workspace_carrier_register_tool('tesseract',[$path,'stdout','-l','rus+eng','--psm','6']),'method'=>'ocr'];
    }
    return ['text'=>'','method'=>'manual'];
}

function workspace_carrier_register_text_date(string $value): ?string {
    $months=['января'=>1,'февраля'=>2,'марта'=>3,'апреля'=>4,'мая'=>5,'июня'=>6,
        'июля'=>7,'августа'=>8,'сентября'=>9,'октября'=>10,'ноября'=>11,'декабря'=>12];
    if (preg_match('/^(\d{1,2})\h+([а-яё]+)\h+(\d{4})$/uiD',$value,$date)) {
        $month=$months[mb_strtolower($date[2])]??null;
        if ($month===null) return null;
        $value=sprintf('%02d.%02d.%04d',(int)$date[1],$month,(int)$date[3]);
    }
    return workspace_carrier_register_date($value);
}

function workspace_carrier_register_text_service(string $text,?string $total): ?array {
    $header='/^\h*№\h+(?:Товары|Наименование)\h+[^\r\n]*Цена\h+[^\r\n]*Сумма\h*$/miu';
    $headers=preg_match_all($header,$text,$tables,PREG_OFFSET_CAPTURE);
    if (!$headers) return null;
    if ($headers!==1 || $total===null) return [];

    [$heading,$start]=$tables[0][0];
    $priceEnd=mb_strripos($heading,'Цена')+mb_strlen('Цена');
    $sumStart=mb_strripos($heading,'Сумма');
    $table=substr($text,$start+strlen($heading));
    if (preg_match_all('/^\h*Итого\h*:\h*([^\r\n]+)$/miu',$table,$summaries,PREG_SET_ORDER|PREG_OFFSET_CAPTURE)!==1
        || preg_match_all('/^\h*(?:Всего|Итого)\h+к\h+оплате\h*:\h*([^\r\n]+)$/miu',$table,$payable)!==1) return [];
    $summary=$summaries[0];
    $amount=workspace_carrier_register_minor($total);
    if (!$amount || workspace_carrier_register_minor(trim($summary[1][0]))!==$amount
        || workspace_carrier_register_minor(trim($payable[1][0]))!==$amount) return [];

    $body=substr($table,0,$summary[0][1]);
    $count=preg_match_all('/^\h*(\d+)(?:[.)])?\h+(?=\S)[^\r\n]+/mu',$body,$services,PREG_SET_ORDER);
    if (!$count || $count>500) return [];
    $datePattern='/(?<!\d)\d{1,2}\.\d{1,2}\.\d{4}(?!\d)/u';
    $containerPattern='/(?<![\p{L}\d])([A-ZА-ЯЁ]{4})\h*(\d{7})(?![\p{L}\d])/ui';
    if (preg_match_all($datePattern,$body)!==$count || preg_match_all($containerPattern,$body)!==$count) return [];

    $lines=[];
    $sum=0;
    foreach ($services as [$service,$number]) {
        $tripText=$count===1 ? $body : $service;
        if (preg_match_all($datePattern,$tripText,$dates)!==1 || preg_match_all($containerPattern,$tripText,$containers)!==1
            || ($date=workspace_carrier_register_date($dates[0][0]))===null) return [];
        $cells=preg_split('/\h{2,}/u',rtrim($service),-1,PREG_SPLIT_OFFSET_CAPTURE) ?: [];
        $amounts=array_values(array_filter($cells,static fn(array $cell): bool=>
            preg_match('/[.,]\d{2}$/D',$cell[0]) && workspace_carrier_register_minor($cell[0])!==null));
        if (!$amounts || count($amounts)>2) return [];
        [$rate,$offset]=$amounts[count($amounts)-1];
        $minor=workspace_carrier_register_minor($rate);
        if (!$minor || (count($amounts)===2 && workspace_carrier_register_minor($amounts[0][0])!==$minor)) return [];
        if (count($amounts)===1) {
            $column=mb_strlen(substr($service,0,$offset));
            if ($column<$priceEnd || $column+mb_strlen($rate)<=$sumStart || str_contains($heading.$service,"\t")
                || !preg_match($datePattern,$service) || !preg_match($containerPattern,$service)) return [];
        }
        $sum+=$minor;
        $lines[]=['ordinal'=>$number,'container'=>$containers[1][0].$containers[2][0],
            'date'=>$date,'rate'=>$rate,'idle'=>''];
    }
    return $sum===$amount ? $lines : [];
}

function workspace_carrier_register_text_fields(array $input): array {
    $text=mb_convert_encoding($input['text'],'UTF-8','UTF-8');
    $text=preg_replace('/\R/u',"\n",$text)??$text;
    $result=['method'=>$input['method'],'lines'=>[]];
    if (preg_match('/РП-\d+/ui',$text,$number)) $result['registerNumber']=mb_strtoupper($number[0]);
    if (preg_match('/сч[её]т(?:[- ]фактура)?\s*(?:на\s+оплату\s*)?(?:№|N)\s*([^\s,;]+)\s+от\s+(\d{1,2}(?:\.\d{1,2}\.|\h+[а-яё]+\h+)\d{4})/ui',
        $text,$invoice)) {
        $result['invoice']=$invoice[1];
        $result['invoiceDate']=workspace_carrier_register_text_date($invoice[2]);
    }
    if (preg_match('/(?:всего\s+к\s+оплате|итого\s+к\s+оплате)\s*:?\s*([\d\h]+[.,]\d{2})/ui',$text,$total)) {
        $result['total']=trim($total[1]);
    }
    $service=workspace_carrier_register_text_service($text,$result['total']??null);
    if ($service!==null) {
        $result['lines']=$service;
        $result['text']=mb_substr(trim($text),0,10000);
        return $result;
    }
    foreach (preg_split('/\R/u',$text) ?: [] as $line) {
        if (!preg_match('/\b([A-ZА-Я]{4})\s*([0-9]{7})\b/ui',$line,$container)
            || !preg_match('/\b(\d{1,2}\.\d{1,2}\.\d{4})\b/u',$line,$date)) continue;
        $amounts=preg_split('/(?:[ \t]{2,}|\|)/u',trim($line)) ?: [];
        $amounts=array_values(array_filter($amounts,static fn(string $part): bool=>str_contains($part,',')
            && workspace_carrier_register_minor(trim($part))!==null));
        if (!$amounts) continue;
        $result['lines'][]=['ordinal'=>'','container'=>$container[1].$container[2],
            'date'=>workspace_carrier_register_date($date[1])??'','rate'=>$amounts[0],'idle'=>$amounts[1]??''];
        if (count($result['lines'])>=500) break;
    }
    if ($text!=='') $result['text']=mb_substr(trim($text),0,10000);
    return $result;
}

function workspace_carrier_register_xml_fields(string $data): ?array {
    $doc=new DOMDocument();
    if (!@$doc->loadXML($data,LIBXML_NONET) || $doc->doctype) return null;
    $xp=new DOMXPath($doc);
    $invoice=$xp->query('//*[local-name()="СвСчФакт"]')->item(0);
    $total=$xp->query('//*[local-name()="ВсегоОпл"]')->item(0);
    $result=['method'=>'xml','lines'=>[]];
    if ($invoice instanceof DOMElement) {
        $result['invoice']=$invoice->getAttribute('НомерСчФ');
        $result['invoiceDate']=workspace_carrier_register_date($invoice->getAttribute('ДатаСчФ'));
    }
    if ($total instanceof DOMElement) $result['total']=$total->getAttribute('СтТовУчНалВсего');
    foreach (['СвПрод'=>'sellerInn','СвПокуп'=>'buyerInn'] as $element=>$field) {
        $attributes=$xp->query('//*[local-name()="'.$element.'"]//@ИННЮЛ | //*[local-name()="'.$element.'"]//@ИННФЛ');
        if ($attributes->length===1) $result[$field]=$attributes->item(0)->nodeValue;
    }
    return $result;
}

function workspace_carrier_register_file(string $filename,string $data,string $path,array $register,?string $source=null,string $signature='unknown'): ?array {
    if ($data==='' || strlen($data)>WORKSPACE_CARRIER_REGISTER_FILE_LIMIT) return null;
    $filename=mb_substr(basename(str_replace(chr(92),'/',$filename)),0,180);
    $extension=strtolower(pathinfo($filename,PATHINFO_EXTENSION));
    $extract=null;
    if ($extension==='xml') {
        $extract=workspace_carrier_register_xml_fields($data);
        $mime=$extract===null ? null : 'application/xml';
    } elseif (in_array($extension,['sig','sgn'],true)) {
        $mime='application/octet-stream';
    } else {
        $allowed=['xlsx','pdf','jpg','jpeg','png','webp'];
        $mime=in_array($extension,$allowed,true) ? workspace_ticket_file_type($extension,$data,$path) : null;
        if ($mime!==null && $extension==='xlsx') {
            $mime='application/vnd.openxmlformats-officedocument.spreadsheetml.sheet';
            try {
                $extract=workspace_carrier_register_read_xlsx($path,$filename,strlen($data),$register);
            } catch (ApiError $error) {
                if ($error->httpStatus>=500) throw $error;
                $extract=['method'=>'manual','lines'=>[],'notice'=>$error->publicMessage];
            }
        } elseif ($mime!==null) {
            $extract=workspace_carrier_register_text_fields(workspace_carrier_register_document_text($path,$mime));
        }
    }
    if ($mime===null) return null;
    return ['filename'=>$filename,'data'=>$data,'mime'=>$mime,'hash'=>hash('sha256',$data),
        'source'=>$source,'signature'=>$signature,'extracted'=>$extract];
}

function workspace_carrier_register_save_files(array $table,array $body,array $files,bool $allowAcceptedOriginal=false): array {
    if (!$files) throw new ApiError('documents','Выберите ZIP с документами, PDF, Excel, XML или изображение до 8 МБ.');
    return workspace_transaction(static function() use ($table,$body,$files,$allowAcceptedOriginal): array {
        $register=$allowAcceptedOriginal ? workspace_carrier_register_read((int)$body['id'],true) : workspace_carrier_register_current($body);
        if ($allowAcceptedOriginal && $register['status']!=='posted') {
            throw new ApiError('revision_conflict','Статус счёта изменился. Откройте его заново.',409);
        }
        if (workspace_carrier_invoices_view()) workspace_carrier_invoice_require_review($table,$register);
        $id=(int)$register['id'];
        $count=0;
        foreach ($files as $file) {
            $existing=wquery('SELECT id,source_key,signature FROM carrier_trip_register_files WHERE register_id=? AND fingerprint=?',
                [$id,$file['hash']])->fetch();
            if ($existing) {
                if ($file['source']!==null && ($existing['source_key']===null ||
                    ($existing['signature']==='unknown' && $file['signature']!=='unknown'))) {
                    wquery('UPDATE carrier_trip_register_files SET source_key=?,signature=? WHERE id=?',
                        [$file['source'],$file['signature'],$existing['id']]);
                    $count++;
                }
                continue;
            }
            wquery('INSERT INTO carrier_trip_register_files(register_id,fingerprint,filename,mime,content,source_key,signature,extracted)
                VALUES(?,?,?,?,?,?,?,?)',[$id,$file['hash'],$file['filename'],$file['mime'],$file['data'],$file['source'],
                    $file['signature'],$file['extracted']===null ? null : wjson($file['extracted'])]);
            $count++;
        }
        if ($count) {
            wquery("UPDATE carrier_trip_registers SET status=CASE WHEN status='posted' OR review IS NOT NULL THEN status ELSE 'received' END,
                received_at=COALESCE(received_at,UTC_TIMESTAMP(6)),
                revision=revision+1 WHERE id=?",[$id]);
            workspace_carrier_register_audit($table,$id,'Документы получены',['files'=>$count]);
        }
        return workspace_carrier_register_details($table,$id);
    },true);
}

function workspace_carrier_register_uploaded_files(array $upload,array $register): array {
    $path=$upload['tmp_name']??null;
    if (($upload['error']??null)!==UPLOAD_ERR_OK || !is_string($path) || !is_uploaded_file($path)
        || !is_string($upload['name']??null)) throw new ApiError('documents','Выберите файл до 8 МБ и повторите загрузку.');
    $data=file_get_contents($path,false,null,0,WORKSPACE_CARRIER_REGISTER_FILE_LIMIT+1);
    if (strtolower(pathinfo($upload['name'],PATHINFO_EXTENSION))==='zip' && is_string($data)
        && strlen($data)<=WORKSPACE_CARRIER_REGISTER_FILE_LIMIT) {
        return workspace_carrier_register_zip_upload($path,$register);
    }
    $file=is_string($data) ? workspace_carrier_register_file($upload['name'],$data,$path,$register) : null;
    return $file ? [$file] : [];
}

function workspace_carrier_register_upload(array $table,array $body,array $upload): array {
    if (workspace_carrier_invoices_view() && ($body['action']??null)==='upload-intake') {
        workspace_role_matrix_require('trip.carrier-invoice-review');
        return workspace_carrier_invoice_create_intake($table,
            workspace_carrier_register_uploaded_files($upload,['snapshot'=>wjson(['columns'=>[],'trips'=>[]])]));
    }
    $register=workspace_carrier_register_read((int)($body['id']??0));
    if (workspace_carrier_invoices_view()) workspace_carrier_invoice_require_review($table,$register);
    return workspace_carrier_register_save_files($table,$body,workspace_carrier_register_uploaded_files($upload,$register));
}

function workspace_carrier_register_zip_file(string $name,string $bytes,array $register,?string $source=null,string $signature='unknown'): ?array {
    $temp=tempnam(private_dir(),'carrier-document-');
    if ($temp===false) throw new ApiError('archive','Не удалось открыть файлы комплекта.',503);
    try {
        if (file_put_contents($temp,$bytes)!==strlen($bytes)) throw new ApiError('archive','Не удалось открыть файлы комплекта.',503);
        return workspace_carrier_register_file($name,$bytes,$temp,$register,$source,$signature);
    } finally {
        @unlink($temp);
    }
}

function workspace_carrier_register_zip_upload(string $path,array $register): array {
    $zip=new ZipArchive();
    if ($zip->open($path,ZipArchive::RDONLY)!==true) throw new ApiError('archive','Не удалось открыть ZIP.');
    $files=[];
    $total=0;
    try {
        for ($index=0;$index<$zip->numFiles;$index++) {
            $entry=$zip->statIndex($index);
            if (!$entry || !in_array(strtolower(pathinfo($entry['name'],PATHINFO_EXTENSION)),
                ['xlsx','pdf','xml','jpg','jpeg','png','webp','sig','sgn'],true)) continue;
            $total+=$entry['size'];
            if ($entry['size']>WORKSPACE_CARRIER_REGISTER_FILE_LIMIT || $total>24_000_000 || count($files)>=20) {
                throw new ApiError('archive','Загрузите до 20 документов общим размером до 24 МБ после распаковки.',413);
            }
            $bytes=$zip->getFromIndex($index);
            if (is_string($bytes) && $bytes!=='') {
                $file=workspace_carrier_register_zip_file($entry['name'],$bytes,$register);
                if ($file) $files[]=$file;
            }
        }
    } finally {
        $zip->close();
    }
    return $files;
}

function workspace_carrier_register_download(int $id,int $file): never {
    workspace_carrier_register_read($id);
    $document=wquery('SELECT filename,mime,content FROM carrier_trip_register_files WHERE register_id=? AND id=?',[$id,$file])->fetch();
    if (!$document) throw new ApiError('not_found','Файл не найден.',404);
    header('Content-Type: '.$document['mime']);
    header("Content-Disposition: attachment; filename=\"document\"; filename*=UTF-8''".rawurlencode($document['filename']));
    echo $document['content'];
    exit;
}

function workspace_carrier_register_partner_boxes(int $carrierId): array {
    $details=workspace_carrier_entry_details($carrierId);
    $inn=preg_replace('/\s+/','',$details['B']);
    $edo=$details['edoId'];
    if ($edo==='' && !preg_match('/^(?:\d{10}|\d{12})$/D',$inn)) {
        throw new ApiError('carrier_edo','Заполните ИНН или идентификатор ЭДО в карточке перевозчика.');
    }
    try {
        $token=integration_diadoc_access(true);
        $organizations=$edo!=='' ? [integration_diadoc_request($token,'/GetOrganization',['fnsParticipantId'=>$edo])]
            : (integration_diadoc_request($token,'/GetOrganizationsByInnKpp',['inn'=>$inn])['Organizations']??[]);
    } catch (IntegrationServiceError $error) {
        throw new ApiError('carrier_edo','Диадок не вернул ящик перевозчика. Проверьте подключение и реквизиты.',503);
    }
    $boxes=[];
    foreach ($organizations as $organization) foreach ($organization['Boxes']??[] as $box) {
        $value=integration_diadoc_id($box['BoxId']??$box['BoxIdGuid']??null);
        if ($value!==null) $boxes[$value]=true;
    }
    return array_keys($boxes);
}

function workspace_carrier_register_diadoc_options(int $id): array {
    $register=workspace_carrier_register_read($id);
    if (workspace_carrier_invoices_view()) workspace_carrier_invoice_require_review(workspace_table('vyvoz'),$register);
    $boxes=workspace_carrier_register_partner_boxes((int)$register['carrier_id']);
    if (!$boxes) return [];
    $start=(new DateTimeImmutable($register['date_from']))->modify('-14 days')->format('Y-m-d');
    $placeholders=implode(',',array_fill(0,count($boxes),'?'));
    require_once __DIR__.'/WorkspaceDiadocInvoiceRecognition.php';
    $eligible=diadoc_invoice_exclusion_source_sql("(SELECT REGEXP_REPLACE(value->>'$.B','[[:space:]]+','')
        FROM workspace_meta WHERE `key`='carrier_details_".(int)$register['carrier_id']."')");
    return wquery("SELECT d.id,d.document_date,d.document_number,d.type_label,m.pending,
        (m.archive_version IS NOT NULL) AS available FROM diadoc_documents d JOIN diadoc_messages m USING (box_id,message_id)
        WHERE d.document_direction='Inbound' AND d.document_date>=? AND $eligible
            AND LOWER(REPLACE(SUBSTRING_INDEX(d.payload->>'$.CounteragentBoxId','@',1),'-','')) IN ($placeholders)
        ORDER BY d.document_date DESC,d.id DESC LIMIT 100",[$start,...$boxes])->fetchAll();
}

function workspace_carrier_register_attach_diadoc(array $table,array $body): array {
    $register=workspace_carrier_register_read((int)($body['id']??0));
    $document=(int)($body['document']??0);
    $choices=array_column(workspace_carrier_register_diadoc_options((int)$register['id']),null,'id');
    if (empty($choices[$document]['available'])) throw new ApiError('not_found','Архив выбранного документа ещё недоступен.',404);
    $record=wquery('SELECT d.box_id,d.message_id,m.archive_version FROM diadoc_documents d
        JOIN diadoc_messages m USING (box_id,message_id) WHERE d.id=?',[$document])->fetch();
    if (!$record || !$record['archive_version']) throw new ApiError('archive','Диадок обновляет архив. Повторите попытку.',409);
    $path=diadoc_archive_path($record['box_id'],$record['message_id'],$record['archive_version']);
    $files=workspace_carrier_register_read_diadoc_archive($path,$record['box_id'],$record['message_id'],$register);
    return workspace_carrier_register_save_files($table,$body,$files);
}

function workspace_carrier_register_diadoc_members(ZipArchive $zip,int $fileLimit=WORKSPACE_CARRIER_REGISTER_FILE_LIMIT): array {
    $manifest=$zip->getFromName('diadoc-message.json',2_000_000);
    $entities=$manifest ? (json_decode($manifest,true)['Entities']??[]) : [];
    $parents=[];
    $known=[];
    foreach ($entities as $entity) {
        $child=integration_diadoc_id($entity['EntityId']??null);
        $parent=integration_diadoc_id($entity['ParentEntityId']??null);
        if ($child!==null) {
            $known[$child]=true;
            if ($parent!==null) $parents[$child]=$parent;
        }
    }
    $signed=[];
    $members=[];
    for ($index=0;$index<$zip->numFiles;$index++) {
        $entry=$zip->statIndex($index);
        if (!$entry || $entry['size']<=0 || $entry['size']>$fileLimit
            || !preg_match('/^(\d{3})-(.+)$/D',$entry['name'],$filename)) continue;
        $entity=$entities[(int)$filename[1]-1]??[];
        $entityId=integration_diadoc_id($entity['EntityId']??null);
        if (!$entityId) continue;
        $members[$index]=[$entry['size'],$filename[2],$entityId];
        $parent=$parents[$entityId]??null;
        if (($entity['EntityType']??null)==='Signature' && $parent!==null && isset($known[$parent])) {
            $prefix=$zip->getFromIndex($index,1);
            if (is_string($prefix) && $prefix!=='') $signed[$parent]=true;
        }
    }
    return [$members,$parents,$signed];
}

function workspace_carrier_register_read_diadoc_archive(string $path,string $box,string $message,array $register,?string $rootEntity=null): array {
    $zip=new ZipArchive();
    if ($zip->open($path,ZipArchive::RDONLY)!==true) throw new ApiError('archive','Диадок обновляет архив. Повторите попытку.',409);
    $files=[];
    try {
        [$members,$parents,$signed]=workspace_carrier_register_diadoc_members($zip);
        $total=0;
        foreach ($members as $index=>[$size,$filename,$entityId]) {
            if ($rootEntity!==null) {
                $ancestor=$entityId;
                $seen=[];
                while ($ancestor!==$rootEntity && isset($parents[$ancestor]) && !isset($seen[$ancestor])) {
                    $seen[$ancestor]=true;
                    $ancestor=$parents[$ancestor];
                }
                if ($ancestor!==$rootEntity) continue;
            }
            $total+=$size;
            if ($total>24_000_000) throw new ApiError('archive','Пакет больше 24 МБ. Загрузите нужные документы отдельно.',413);
            $bytes=$zip->getFromIndex($index);
            if (!is_string($bytes) || $bytes==='') continue;
            $file=workspace_carrier_register_zip_file($filename,$bytes,$register,
                $box.'/'.$message.'/'.$entityId,isset($signed[$entityId]) ? 'edo-present' : 'unknown');
            if ($file) $files[]=$file;
        }
    } finally {
        $zip->close();
    }
    return $files;
}
