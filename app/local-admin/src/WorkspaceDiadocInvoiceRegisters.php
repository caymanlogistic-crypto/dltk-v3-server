<?php
declare(strict_types=1);

const DIADOC_INVOICE_REFERENCE='(?<number>[\p{L}\d][\p{L}\d./-]{0,79})\h+от\h+'
    .'(?<day>\d{1,2})(?:\.(?<numeric_month>\d{1,2})\.|\h+(?<written_month>[а-яё]+)\h+)(?<year>\d{4})(?!\d)';

function diadoc_invoice_reference_date(array $fields): ?string {
    $months=['января'=>1,'февраля'=>2,'марта'=>3,'апреля'=>4,'мая'=>5,'июня'=>6,
        'июля'=>7,'августа'=>8,'сентября'=>9,'октября'=>10,'ноября'=>11,'декабря'=>12];
    $month=$fields['numeric_month']!=='' ? (int)$fields['numeric_month'] : ($months[mb_strtolower($fields['written_month'])]??0);
    $day=(int)$fields['day'];
    $year=(int)$fields['year'];
    return checkdate($month,$day,$year) ? sprintf('%04d-%02d-%02d',$year,$month,$day) : null;
}

function diadoc_invoice_register_reference(string $text): ?array {
    if (preg_match_all('~^\h*реестр\h+к\h+сч[её]ту\h+№\h*'.DIADOC_INVOICE_REFERENCE.'~imu',$text,$references,PREG_SET_ORDER)!==1) return null;
    $date=diadoc_invoice_reference_date($references[0]);
    return $date===null ? null : ['number'=>mb_strtoupper($references[0]['number']),'date'=>$date];
}

function diadoc_invoice_document_reference(array $row): ?array {
    $formal=in_array($row['document_type'],['ProformaInvoice','XmlProformaInvoice'],true);
    $number=trim($row['document_number']??'');
    $structured=$formal && preg_match('~^[\p{L}\d][\p{L}\d./-]{0,79}$~uD',$number)
        ? ['number'=>mb_strtoupper($number),'date'=>$row['document_date']] : null;
    if (preg_match('~^\h*сч[её]т\h*(?:на\h+оплату\h*)?№\h*'.DIADOC_INVOICE_REFERENCE.'~iu',$row['invoice_title']??'',$heading)) {
        $date=diadoc_invoice_reference_date($heading);
        if ($date===null) return null;
        $printed=['number'=>mb_strtoupper($heading['number']),'date'=>$date];
        return $structured===null || $structured===$printed ? $printed : null;
    }
    return $structured;
}

function diadoc_invoice_register_total(string $text): ?int {
    if (preg_match_all('~^\h*итого\h*:?\h*([\d\h]+[,.]\d{2})\h*(?:руб\.?|р\.?)?\h*\r?$~imu',$text,$totals)!==1) return null;
    return workspace_carrier_register_minor($totals[1][0]);
}

function diadoc_invoice_metadata_total(array $payload): ?int {
    $metadata=$payload['Metadata']??[];
    foreach (is_array($metadata) ? $metadata : [] as $item) {
        if (is_array($item) && ($item['Key']??null)==='TotalSum') return workspace_carrier_register_minor($item['Value']??null);
    }
    return workspace_carrier_register_minor($payload['ProformaInvoiceMetadata']['Total']??null);
}

function diadoc_invoice_register_sellers(ZipArchive $zip,array $row,array $payload,array $reference): array {
    $sellers=$reference['seller']===null ? [] : [$reference['seller']];
    $linked=[];
    $documents=$payload['InitialDocumentIds']??[];
    foreach (is_array($documents) ? $documents : [] as $document) {
        if (!is_array($document)) continue;
        $id=integration_diadoc_id($document['EntityId']??null);
        if ($id!==null && integration_diadoc_id($document['MessageId']??null)===$row['message_id']) $linked[$id]=true;
    }
    if (!$linked) return $sellers;
    $manifest=$zip->getFromName('diadoc-message.json',2_000_000);
    if (!is_string($manifest)) return $sellers;
    $entities=json_decode($manifest,true)['Entities']??[];
    $date=(new DateTimeImmutable($reference['date']))->format('d.m.Y');
    foreach ($entities as $entity) {
        $id=integration_diadoc_id($entity['EntityId']??null);
        $info=$entity['DocumentInfo']??[];
        if (!isset($linked[$id]) || ($entity['AttachmentType']??null)!=='UniversalTransferDocument'
            || mb_strtoupper(trim((string)($info['DocumentNumber']??'')))!==$reference['number']
            || ($info['DocumentDate']??null)!==$date) continue;
        array_push($sellers,...diadoc_original_invoice_metadata_sellers($info));
    }
    return array_values(array_unique(array_filter($sellers,'diadoc_original_invoice_inn_checksum')));
}

function diadoc_invoice_register_store(array $row,?array $register): void {
    $partner=integration_diadoc_id($row['partner']??null);
    if ($register===null || $partner===null) {
        wquery('DELETE FROM diadoc_invoice_registers WHERE document_id=?',[(int)$row['id']]);
        return;
    }
    wquery('INSERT INTO diadoc_invoice_registers (document_id,archive_version,box_id,partner_box_id,invoice_number,invoice_date,
        seller_inn,total_minor,archive_member) VALUES (?,?,?,?,?,?,?,?,?) AS incoming ON DUPLICATE KEY UPDATE
        archive_version=incoming.archive_version,box_id=incoming.box_id,partner_box_id=incoming.partner_box_id,
        invoice_number=incoming.invoice_number,invoice_date=incoming.invoice_date,seller_inn=incoming.seller_inn,
        total_minor=incoming.total_minor,archive_member=incoming.archive_member',
        [(int)$row['id'],$row['archive_version'],$row['box_id'],$partner,$register['number'],$register['date'],
            $register['seller'],$register['total'],$register['index']]);
}

function diadoc_invoice_package_document_ids(array $documents,string $message): ?array {
    $entities=[];
    foreach ($documents as $document) {
        if (!is_array($document) || integration_diadoc_id($document['MessageId']??null)!==$message) return null;
        $id=integration_diadoc_id($document['EntityId']??null);
        if ($id===null || isset($entities[$id])) return null;
        $entities[$id]=true;
    }
    return array_keys($entities);
}

function diadoc_invoice_package_upd_register(array $invoice,array $manifest,string $inn,?int $total): array {
    if (integration_diadoc_id($manifest['MessageId']??null)!==$invoice['message_id']) return [false,null];
    $byId=[];
    foreach ($manifest['Entities']??[] as $entity) {
        $id=integration_diadoc_id($entity['EntityId']??null);
        if ($id===null || isset($byId[$id])) return [true,null];
        $byId[$id]=$entity;
    }
    $bill=$byId[$invoice['entity_id']]??[];
    $links=$bill['DocumentInfo']['InitialDocumentIds']??[];
    if (!is_array($links)) return [true,null];
    $initial=diadoc_invoice_package_document_ids($links,$invoice['message_id']);
    if (!$initial) return [false,null];
    if (count($initial)!==1) return [true,null];
    $upd=$byId[$initial[0]]??[];
    if (($upd['AttachmentType']??null)!=='UniversalTransferDocument') return [false,null];
    $subordinates=$upd['DocumentInfo']['SubordinateDocumentIds']??[];
    if (!is_array($subordinates)) return [true,null];
    $source=diadoc_invoice_package_document_ids($subordinates,$invoice['message_id']);
    if ($source===null || count($source)!==2 || !in_array($invoice['entity_id'],$source,true)) return [true,null];
    $id=($source[0]===$invoice['entity_id'] ? $source[1] : $source[0]);
    $register=$byId[$id]??[];
    $registerLinks=$register['DocumentInfo']['InitialDocumentIds']??[];
    if (($register['EntityType']??null)!=='Attachment' || ($register['AttachmentType']??null)!=='Nonformalized'
        || !empty($register['ParentEntityId']) || !is_array($registerLinks)
        || diadoc_invoice_package_document_ids($registerLinks,$invoice['message_id'])!==$initial) return [true,null];
    $name=trim($register['FileName']??'');
    $title=trim($register['DocumentInfo']['Title']??'');
    if (!preg_match('~^реестр(?:[^\p{L}\d]|$)~iu',$name) && !preg_match('~^реестр(?:[^\p{L}\d]|$)~iu',$title)) return [true,null];
    $explicit=diadoc_invoice_register_reference($title);
    if ($explicit!==null && $explicit!==diadoc_invoice_document_reference($invoice)) return [true,null];
    $sellers=diadoc_original_invoice_metadata_sellers($upd['DocumentInfo']);
    $updTotal=diadoc_invoice_metadata_total($upd['DocumentInfo']);
    if (($sellers && $sellers!==[$inn]) || ($total!==null && $updTotal!==null && $total!==$updTotal)) return [true,null];
    return [true,$id];
}

function diadoc_invoice_package_register(array $invoice,string $inn,?int $total): array {
    $initial=json_decode($invoice['initial_documents']??'[]',true);
    if (!$initial || !($zip=diadoc_invoice_connection_open_archive($invoice))) return [false,null];
    try {
        $data=$zip->getFromName('diadoc-message.json',2_000_000);
        $manifest=is_string($data) ? json_decode($data,true) : null;
        if (!is_array($manifest)) return [false,null];
        [$found,$id]=diadoc_invoice_package_upd_register($invoice,$manifest,$inn,$total);
        if ($id===null) return [$found,null];
        $register=['entity_id'=>$id]+$invoice;
        foreach (diadoc_invoice_connection_members($register,$zip) as $index=>$member) {
            if ($member[2] && diadoc_invoice_presentation_kind($zip,$index,$member)!==null) {
                return [true,['archive_member'=>$index]+$register];
            }
        }
        return [true,null];
    } finally { $zip->close(); }
}

function diadoc_invoice_related_register(array $invoice,?string $inn): ?array {
    $reference=diadoc_invoice_document_reference($invoice);
    $partner=integration_diadoc_id($invoice['partner']??null);
    if ($partner===null || $inn===null || $invoice['seller_conflict']) return null;
    $total=diadoc_invoice_metadata_total([
        'Metadata'=>json_decode($invoice['document_metadata']??'[]',true)??[],
        'ProformaInvoiceMetadata'=>json_decode($invoice['proforma_metadata']??'{}',true)??[],
    ]);
    [$structured,$register]=diadoc_invoice_package_register($invoice,$inn,$total);
    if ($structured || $reference===null) return $register;
    $rows=wquery("SELECT d.id,d.box_id,d.message_id,d.entity_id,r.archive_version,r.archive_member
        FROM diadoc_invoice_registers r JOIN diadoc_documents d ON d.id=r.document_id AND d.box_id=r.box_id
        JOIN diadoc_messages m ON m.box_id=d.box_id AND m.message_id=d.message_id AND m.archive_version=r.archive_version
        WHERE r.box_id=? AND r.partner_box_id=? AND r.invoice_number=? AND r.invoice_date=?
          AND d.id<>? AND d.document_direction='Inbound' AND d.document_type='Nonformalized'
          AND COALESCE(d.payload->>'$.IsDeleted','false') NOT IN ('true','1')
          AND COALESCE(d.payload->>'$.IsTest','false') NOT IN ('true','1')
          AND (r.seller_inn IS NULL OR r.seller_inn=?) AND (? IS NULL OR r.total_minor IS NULL OR r.total_minor=?)
        ORDER BY d.id LIMIT 2",[$invoice['box_id'],$partner,$reference['number'],$reference['date'],$invoice['id'],$inn,$total,$total])->fetchAll();
    if (count($rows)!==1 || !($zip=diadoc_invoice_connection_open_archive($rows[0]))) return null;
    try {
        $index=(int)$rows[0]['archive_member'];
        $member=diadoc_invoice_connection_members($rows[0],$zip)[$index]??null;
        return $member!==null && diadoc_invoice_presentation_kind($zip,$index,$member)!==null ? $rows[0] : null;
    } finally { $zip->close(); }
}

function diadoc_invoice_pair_temp(array $row,?int $index): array {
    $source=diadoc_invoice_connection_open_archive($row);
    if (!$source) throw new ApiError('not_found','Архив оригинала недоступен.',404);
    try {
        $members=diadoc_invoice_connection_members($row,$source);
        if ($index===null) {
            $roots=array_keys(array_filter($members,static fn(array $member): bool=>$member[2]));
            if (count($roots)===1) $index=$roots[0];
        }
        $member=$members[$index]??null;
        if (!$member || !$member[2]) throw new ApiError('not_found','Оригинал документа не найден.',404);
        $stream=$source->getStreamIndex($index);
        if (!is_resource($stream)) throw new ApiError('not_found','Оригинал документа не найден.',404);
        $temp=null;
        try {
            $temp=tempnam(private_dir(),'diadoc-pair-member-');
            $file=$temp!==false ? fopen($temp,'wb') : false;
            if (!is_resource($file)) throw new RuntimeException('Cannot write the invoice package');
            try {
                if (stream_copy_to_stream($stream,$file)!==$member[0]) throw new RuntimeException('Incomplete Diadoc original');
            } finally { fclose($file); }
        } catch (Throwable $failure) {
            if (is_string($temp)) @unlink($temp);
            throw $failure;
        } finally { fclose($stream); }
        $name=basename(str_replace('\\','/',$member[1]));
        $name=preg_replace('~[[:cntrl:]:?<>|*"]~u','_',$name)??'';
        return [$temp,trim($name,'. ')==='' ? 'document' : $name];
    } finally { $source->close(); }
}

function diadoc_invoice_pair_download(array $invoice,array $register): never {
    $path=tempnam(private_dir(),'diadoc-pair-');
    if ($path===false) throw new RuntimeException('Cannot create the invoice package');
    $files=[];
    try {
        $files[]=diadoc_invoice_pair_temp($invoice,null);
        $files[]=diadoc_invoice_pair_temp($register,(int)$register['archive_member']);
        $zip=new ZipArchive();
        if ($zip->open($path,ZipArchive::CREATE|ZipArchive::OVERWRITE)!==true) throw new RuntimeException('Cannot open the invoice package');
        try {
            foreach ($files as $index=>[$file,$name]) {
                $entry=sprintf('%02d-%s',$index+1,$name);
                if (!$zip->addFile($file,$entry) || !$zip->setCompressionName($entry,ZipArchive::CM_STORE)) {
                    throw new RuntimeException('Cannot add the invoice original to the package');
                }
            }
        } finally {
            if (!$zip->close()) throw new RuntimeException('Cannot finalize the invoice package');
        }
        $stream=fopen($path,'rb');
        if (!is_resource($stream)) throw new RuntimeException('Cannot read the invoice package');
        $size=fstat($stream);
        if (!$size || !$size['size']) {
            fclose($stream);
            throw new RuntimeException('Cannot read the invoice package size');
        }
        diadoc_invoice_connection_attachment($stream,'Счёт-и-реестр-'.(int)$invoice['id'].'.zip',(int)$size['size'],'application/zip');
    } finally {
        foreach ($files as [$file]) @unlink($file);
        @unlink($path);
    }
    exit;
}
