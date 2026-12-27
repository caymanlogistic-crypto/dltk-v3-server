<?php
declare(strict_types=1);

require_once __DIR__.'/WorkspaceDiadocInvoiceSupport.php';
require_once __DIR__.'/WorkspaceDiadocCarrierWorkbookServices.php';

// A decision only applies to the exact set of active originals the employee saw.
const DIADOC_REGISTER_DECISION_PREFIX='diadoc-register-choice:';

function diadoc_register_active_sql(string $alias): string {
    return "COALESCE($alias.payload->>'$.RevocationStatus','') IN ('','RevocationStatusNone')
        AND COALESCE($alias.payload->>'$.IsDeleted','false') NOT IN ('true','1')
        AND COALESCE($alias.payload->>'$.IsTest','false') NOT IN ('true','1')";
}

function diadoc_register_current_package(array $invoice,bool $lock=false): array {
    $rows=wquery("SELECT d.id,d.entity_id,d.fingerprint,d.document_type,m.archive_version,m.pending,
            d.payload->>'$.RevocationStatus' AS status,d.payload->>'$.IsDeleted' AS deleted,
            d.payload->>'$.IsTest' AS test,d.payload->>'$.ParentEntityId' AS parent,
            d.payload->>'$.FileName' AS filename,d.payload->>'$.Title' AS title,
            (".diadoc_register_active_sql('d').") AS active
        FROM diadoc_documents d JOIN diadoc_messages m USING (box_id,message_id)
        WHERE d.box_id=? AND d.message_id=? AND d.document_direction='Inbound'
        ".($lock?' FOR UPDATE':''),[$invoice['box_id'],$invoice['message_id']])->fetchAll();
    return array_column($rows,null,'entity_id');
}

function diadoc_register_package_safe(array $row,array $entities): bool {
    $bill=$entities[$row['entity_id']]??null;
    if (!$bill || !$bill['active'] || $bill['pending'] || $bill['archive_version']!==$row['archive_version']
        || !empty($row['revoked']) || !empty($row['review_revoked']) || !empty($row['archive_pending'])) return false;
    foreach ($entities as $entity) {
        if (!$entity['active']
            && in_array($entity['document_type'],['UniversalTransferDocument','XmlAcceptanceCertificate','AcceptanceCertificate',
                'ProformaInvoice','XmlProformaInvoice'],true)) return false;
    }
    return true;
}

function diadoc_register_candidate_revision(array $row,array $files,?string $inn): string {
    $versions=[];
    $fields=array_flip(['id','box_id','message_id','entity_id','archive_version','archive_member','fingerprint',
        'parent_fingerprint','verified_total','register_scope']);
    foreach ($files as $file) $versions[]=array_intersect_key($file,$fields);
    return hash('sha256',wjson([(int)$row['id'],$row['archive_version'],$inn,$versions]));
}

function diadoc_register_choice(array $row): ?array {
    $stored=wquery('SELECT value FROM workspace_meta WHERE `key`=?',
        [DIADOC_REGISTER_DECISION_PREFIX.$row['id']])->fetchColumn();
    return is_string($stored) ? json_decode($stored,true) : null;
}

function diadoc_register_link_result(array $row,array $files,?string $inn): array {
    if (!$files) return [null,false];
    if (count($files)===1) return [reset($files),false];
    $choice=diadoc_register_choice($row);
    if ($choice && hash_equals(diadoc_register_candidate_revision($row,$files,$inn),$choice['revision']??'')) {
        foreach ($files as $file) {
            if ((int)$file['id']!==$choice['file']) continue;
            $file['employee_choice']=true;
            // Only alternatives explicitly presented in the same envelope compete
            // for this register slot. Other required originals remain mandatory.
            foreach ($files as $other) {
                if ($other['id']===$file['id'] || $other['message_id']!==$file['message_id']
                    || ($other['register_scope']??null)!=='manual_package'
                    || ($file['register_scope']??null)!=='manual_package') continue;
                $file['unselected_register_entities'][]=$other['entity_id'];
            }
            return [$file,false];
        }
    }
    return [null,true];
}

// Copy labels occur on both the replacement and the cancelled workbook.
// Verify the version in the live envelope and recompute every charge, including the footer.
function diadoc_register_copy_workbook(array $sheets,array $reference,int $total): bool {
    $populated=array_filter($sheets,static fn(array $sheet): bool=>!empty($sheet['rows']));
    if (count($populated)!==1 || !isset($reference['number'],$reference['year'])) return false;
    $rows=array_values(reset($populated)['rows']);
    if (count($rows)<7 || !preg_match('~^реестр\h*№\h*'.preg_quote($reference['number'],'~').'\h+'
        .preg_quote($reference['year'],'~').'\h*г\.?$~iuD',trim((string)($rows[1][0]??'')))) return false;
    $header=diadoc_carrier_workbook_header($rows[4]);
    if (($header[0]??'')!=='дата' || ($header[5]??'')!=='ставка, руб') return false;
    $footer=array_pop($rows);
    if (mb_strtolower(trim((string)($footer[4]??'')))!=='итого'
        || diadoc_invoice_register_minor($footer[5]??null)!==$total) return false;
    $sum=0;
    foreach (array_slice($rows,5) as $cells) {
        $minor=diadoc_invoice_register_minor($cells[5]??null);
        if (!$minor || !diadoc_transport_numeric_date((string)($cells[0]??'')) || empty($cells[3])) return false;
        $sum+=$minor;
    }
    return $sum===$total;
}

function diadoc_register_confirmed_copy(array $row,ZipArchive $zip,array $candidate,int $deadline): ?array {
    if (!diadoc_invoice_support_register_copy_name($candidate['member'][1])
        || $candidate['preview']['format']!=='XLSX' || $candidate['member'][0]>DIADOC_PRESENTATION_WORKBOOK_BYTES) return null;
    $holder=null;
    $support=diadoc_invoice_support_candidates($row,$zip,holder:$holder,deadline:$deadline);
    if (!$holder || count($support)!==1 || hrtime(true)>=$deadline) return null;
    $closing=reset($support)['closing'];
    $ref=diadoc_package_invoice_register_reference($holder['description']);
    if (!isset($ref['number'],$ref['year']) || $closing['kind']!=='upd'
        || $ref!==diadoc_package_invoice_register_reference($closing['description'])
        || $closing['date']!==$holder['date'] || $ref['year']!==substr($holder['date'],0,4)
        || array_intersect_key($holder,['number'=>true,'date'=>true])!=diadoc_invoice_document_reference($row)) return null;
    $bytes=$zip->getFromIndex((int)$candidate['archive_member']);
    if (!is_string($bytes)) return null;
    $truncated=false;
    $book=diadoc_invoice_presentation_xlsx($bytes,$truncated);
    if ($truncated || !diadoc_register_copy_workbook($book,$ref,$holder['total'])) return null;
    return ['verified_total'=>$holder['total'],'register_scope'=>'verified_copy','copy_reference'=>$ref['number']];
}

// Documents in the same envelope inherit the bill's sender and its verified UPD.
// Keep different renderings separate until the employee confirms one of them.
function diadoc_register_terminal_variant(array $file,ZipArchive $zip,array $holder,int $deadline): bool {
    if ($file['member'][0]>DIADOC_PRESENTATION_WORKBOOK_BYTES) return false;
    $bytes=DiadocPdfIndex::member($zip,$file['archive_member']);
    if ($bytes===false) return false;
    $date=date('d.m.Y',strtotime($holder['date']));
    $format=$file['preview']['format'];
    if ($format==='PDF') {
        $text=diadoc_register_pdf_text($bytes,'-layout',10,$deadline);
        if (!preg_match('~^\h*реестр\h+от\h+'.preg_quote($date,'~').'\h*\r?$~imu',$text)
            || !preg_match('~^\h*заказчик\h*:.*\bИНН\h+'.preg_quote($holder['buyer'],'~').'(?!\d)~imu',$text)) return false;
        preg_match_all('~^\h*итого\h*:?\h+([\d\h]+[,.]\d{2})\h*\r?$~imu',$text,$totals);
        $amounts=array_unique(array_map('diadoc_invoice_register_minor',$totals[1]));
        if (count($amounts)!==1 || reset($amounts)!==$holder['total']) return false;
        $sum=0;
        foreach (preg_split('/\R/u',$text) as $line) {
            if (!preg_match('~^\h*[A-ZА-Я]{4}\d{7}\h~iu',$line)) continue;
            if (!preg_match('~\h+(\d+(?:[.,]\d+)?)\h+(\d[\d\h]*?[.,]\d{2})\h+\d{1,3}\h+(\d[\d\h]*[.,]\d{2})\h*$~uD',
                preg_replace('/^.*\d{2}\.\d{2}\.\d{4}(?=\h)/u','',$line)??'',$m)) return false;
            $value=diadoc_invoice_register_minor($m[3]);
            $price=diadoc_invoice_register_minor($m[2]);
            if (!$price || !$value || diadoc_carrier_workbook_quantity_minor($m[1],$price)!==$value) return false;
            $sum+=$value;
        }
        return $sum===$holder['total'];
    }
    if ($format!=='XLSX' || !is_string($bytes)) return false;
    $truncated=false;
    $book=diadoc_invoice_presentation_xlsx($bytes,$truncated);
    if ($truncated || !$book || count($book)>2) return false;
    $rows=array_values($book[0]['rows']??[]);
    if (trim(preg_replace('/\h+/u',' ',(string)($rows[0][0]??''))??'')!=='Реестр от '.$date
        || !preg_match('~^заказчик\h*:.*\bИНН\h+'.preg_quote($holder['buyer'],'~').'(?!\d)~iu',trim((string)($rows[1][0]??'')))) return false;
    $header=diadoc_carrier_workbook_header($rows[5]??[]);
    if (($header[0]??'')!=='номер контейнера' || ($header[15]??'')!=='кол-во' || ($header[16]??'')!=='цена, руб'
        || ($header[20]??'')!=='сумма, руб') return false;
    $footer=array_pop($rows);
    if (mb_strtolower(trim((string)($footer[17]??'')))!=='итого'
        || (isset($footer[20]) && diadoc_invoice_register_minor($footer[20])!==$holder['total'])) return false;
    $total=0;
    foreach (array_slice($rows,6) as $cells) {
        $price=diadoc_invoice_register_minor($cells[16]??null);
        $amount=diadoc_invoice_register_minor($cells[20]??null);
        if (terminal_invoice_container((string)($cells[0]??''))==='' || !$price || !$amount
            || diadoc_carrier_workbook_quantity_minor((string)($cells[15]??''),$price)!==$amount) return false;
        $total+=$amount;
    }
    return $total===$holder['total'];
}

function diadoc_register_package_options(array $row,?ZipArchive $zip=null): array {
    $own=$zip===null;
    $zip??=diadoc_invoice_connection_open_archive($row);
    if (!$zip) return [];
    try {
        $files=diadoc_invoice_register_review_files($row,$zip);
        if (!$files || count($files)>DIADOC_INCOMING_INVOICE_RELATION_LIMIT) return [];
        $deadline=hrtime(true)+DIADOC_INVOICE_SUPPORT_PDF_BUDGET_NS;
        $package=diadoc_register_current_package($row);
        if (!diadoc_register_package_safe($row,$package)) return [];
        $holder=null;
        $choices=[];
        $copy=count($files)===1 && diadoc_invoice_support_register_copy_name(reset($files)['member'][1]);
        if (!$copy) {
            $facts=diadoc_invoice_support_candidates($row,$zip,holder:$holder,deadline:$deadline);
            if (!$holder || count($facts)!==1 || reset($facts)['kind']!=='upd'
                || diadoc_invoice_document_reference($row)!==['number'=>$holder['number'],'date'=>$holder['date']]) return [];
        }
        foreach ($files as $index=>$file) {
            $candidate=$file['row'];
            if (empty($package[$candidate['entity_id']]['active'])) return [];
            $file['archive_member']=$index;
            if ($copy) {
                $facts=diadoc_register_confirmed_copy($row,$zip,$file,$deadline);
                if ($facts===null) return [];
            } else {
                if (!diadoc_register_terminal_variant($file,$zip,$holder,$deadline)) return [];
                $facts=['verified_total'=>$holder['total'],'register_scope'=>'manual_package'];
            }
            $choices[]=['id'=>(int)$candidate['id'],'archive_member'=>$index,'name'=>$file['member'][1],
                'fingerprint'=>$candidate['fingerprint'],'entity_id'=>$candidate['entity_id']]+$facts+$row;
        }
        // A cancelled alternative can still be mentioned in the original UPD.
        // Never drop an attachment until a replacement has passed all checks.
        foreach ($package as $entity=>$original) {
            if ($original['active'] || $original['document_type']!=='Nonformalized'
                || !in_array($original['parent']??null,[null,'','null'],true)
                || ($original['status']??'')!=='RevocationAccepted'
                || !diadoc_invoice_register_attachment_name((string)$original['filename'])) continue;
            foreach ($choices as $key=>$_) $choices[$key]['cancelled_register_entities'][]=$entity;
        }
        return $choices;
    } finally { if ($own) $zip->close(); }
}


// The recognition index can be older than a revocation. Recheck the envelope
// before using its cached package flag in a list or in the background reader.
function diadoc_register_refresh_flags(array &$entries): void {
    $ids=[];
    foreach ($entries as [$row]) {
        if ((int)$row['register_flags'] & DIADOC_REGISTER_IN_PACKAGE) $ids[]=(int)$row['id'];
    }
    if (!$ids) return;
    $params=implode(',',array_fill(0,count($ids),'?'));
    $live=diadoc_register_active_sql('part');
    $inactive=wquery("SELECT DISTINCT bill.id FROM diadoc_documents bill
        JOIN diadoc_documents part ON part.box_id=bill.box_id AND part.message_id=bill.message_id
        JOIN diadoc_messages m ON m.box_id=bill.box_id AND m.message_id=bill.message_id
        WHERE bill.id IN ($params) AND part.document_direction='Inbound'
          AND (m.pending=1 OR NOT ($live))",$ids)->fetchAll(PDO::FETCH_COLUMN);
    $invalid=array_fill_keys($inactive,true);
    foreach ($entries as $key=>[$row]) {
        if (isset($invalid[$row['id']]) || !empty($row['review_revoked']) || !empty($row['revoked'])) {
            $entries[$key][0]['register_flags']=DIADOC_REGISTER_REQUESTED|DIADOC_REGISTER_AMBIGUOUS;
        }
    }
}

function diadoc_register_needs_lookup(array $row): bool {
    $flags=(int)$row['register_flags'];
    return !($flags & DIADOC_REGISTER_PACKAGE_CHECKED) || ($flags & DIADOC_REGISTER_AMBIGUOUS)
        || (($flags & DIADOC_REGISTER_REQUESTED) && !($flags & DIADOC_REGISTER_IN_PACKAGE));
}

function diadoc_register_current_bills(array $invoices): array {
    if (!$invoices) return [];
    $byId=array_column($invoices,null,'id');
    $placeholders=implode(',',array_fill(0,count($byId),'?'));
    $live=diadoc_register_active_sql('d');
    $rows=wquery("SELECT d.id,d.entity_id,d.message_id,d.box_id,m.archive_version,
            ".carrier_inbox_partner_expr()." AS partner
        FROM diadoc_documents d JOIN diadoc_messages m USING (box_id,message_id)
        WHERE d.id IN ($placeholders) AND m.pending=0 AND d.document_direction='Inbound' AND $live",array_keys($byId));
    $current=[];
    foreach ($rows as $record) {
        $invoice=$byId[$record['id']];
        if (!empty($invoice['revoked']) || !empty($invoice['review_revoked']) || !empty($invoice['archive_pending'])
            || array_diff_assoc($record,array_intersect_key($invoice,$record))) continue;
        $current[(int)$record['id']]=$invoice;
    }
    return $current;
}

function diadoc_register_apply_package_decisions(array $bills,array &$matches): void {
    if (!$bills) return;
    $ids=array_keys($bills);
    $rows=wquery("SELECT bill.id,part.document_type,part.payload->>'$.FileName' AS filename,
            (".diadoc_register_active_sql('part').") AS active
        FROM diadoc_documents bill JOIN diadoc_documents part
            ON part.box_id=bill.box_id AND part.message_id=bill.message_id AND part.id<>bill.id
        WHERE bill.id IN (".implode(',',array_fill(0,count($ids),'?')).") AND part.document_direction='Inbound'
          AND COALESCE(part.payload->>'$.ParentEntityId','null') IN ('','null')
          AND (part.document_type='Nonformalized' OR part.document_type='UniversalTransferDocument')", $ids);
    $inspect=[];
    foreach ($rows as $part) {
        $id=(int)$part['id'];
        $name=(string)$part['filename'];
        if (!$part['active']) {
            if ($part['document_type']==='UniversalTransferDocument') {
                unset($matches[$id],$bills[$id]);
            }
            continue;
        }
        if (diadoc_invoice_support_register_copy_name($name)
            || (((int)($bills[$id]['register_flags']??0) & DIADOC_REGISTER_AMBIGUOUS)
                && diadoc_invoice_register_attachment_name($name))) $inspect[$id]=true;
    }
    foreach (array_intersect_key($bills,$inspect) as $id=>$row) {
        if (empty($row['seller_inn']) || !empty($row['seller_conflict'])) continue;
        $files=diadoc_register_package_options($row);
        if (!$files) continue;
        $matches[$id]=[...$files,...($matches[$id]??[])];
    }
}


function diadoc_register_package_member_active(array $row,array $register): bool {
    $package=diadoc_register_current_package($row);
    if (!diadoc_register_package_safe($row,$package)) return false;
    foreach ([$register['entity_id'],...($register['equivalent_register_entities']??[])] as $entity) {
        if (empty($package[$entity]['active'])) return false;
    }
    return true;
}

function diadoc_register_separate_proof(array $request,array &$file): bool {
    if (!$request['total'] || $request['inn']!==$file['seller_inn']
        || ($file['verified_total']!==null && (int)$file['verified_total']!==$request['total'])) return false;
    $links=json_decode($file['links']??'[]',true);
    $parents=json_decode($file['parents']??'[]',true);
    if ($links!==[] || !is_array($parents) || count($parents)>1) return false;
    if (!diadoc_register_package_safe($file,diadoc_register_current_package($file))) return false;
    if (!$parents) return $file['verified_total']!==null;
    $parent=reset($parents);
    $message=integration_diadoc_id($parent['MessageId']??null);
    $entity=integration_diadoc_id($parent['EntityId']??null);
    if (!$message || !$entity) return false;
    if ($message===$request['message'] && $entity===$request['entity']) return $file['verified_total']!==null;
    if ($message!==$file['message_id']) return false;
    $party=carrier_inbox_partner_expr();
    $active=diadoc_register_active_sql('d');
    $upd=wquery("SELECT d.id,d.entity_id,d.fingerprint,d.payload,d.document_number,d.document_date
        FROM diadoc_documents d WHERE d.box_id=? AND d.message_id=? AND d.entity_id=? AND d.document_direction='Inbound'
          AND d.document_type='UniversalTransferDocument' AND $active AND $party=?",
        [$file['box_id'],$message,$entity,$request['partner']])->fetch();
    if (!$upd || $upd['document_number']!==$request['number'] || $upd['document_date']!==$request['date']) return false;
    $ref=json_decode($upd['payload'],true);
    $ids=diadoc_invoice_package_document_ids($ref['SubordinateDocumentIds']??[],$message);
    if (!$ids || !in_array($file['entity_id'],$ids,true)) return false;
    $zip=diadoc_invoice_connection_open_archive($file);
    if (!$zip) return false;
    try {
        $root=diadoc_invoice_support_root($upd,$zip);
        if (!$root || $root[1][0]>DIADOC_PRESENTATION_XML_BYTES) return false;
        $data=$zip->getFromIndex($root[0]);
        $doc=is_string($data) ? diadoc_invoice_support_upd($data) : null;
        $facts=$doc ? diadoc_invoice_support_upd_facts($doc) : null;
        if (!$facts || $facts['seller']!==$request['inn'] || $facts['number']!==$request['number']
            || $facts['date']!==$request['date'] || $facts['total']!==$request['total']) return false;
        $file['verified_total']=$facts['total'];
        $file['parent_fingerprint']=$upd['fingerprint'];
        return true;
    } finally { $zip->close(); }
}


function diadoc_register_editable(array $row,string $bucket): bool {
    return in_array($bucket,['carriers','terminals'],true) && diadoc_rate_full_archive_allowed()
        && !diadoc_rate_read_only($bucket) && !empty($row['current_recognition'])
        && empty($row['approved_at']) && !diadoc_invoice_approval_hidden($row) && empty($row['archive_pending'])
        && empty($row['revoked']) && empty($row['review_revoked']) && empty($row['seller_conflict'])
        && !diadoc_rate_receipts([(int)$row['id']]);
}

function diadoc_register_review_state(array $row,?string $inn): ?array {
    $request=diadoc_invoice_register_lookup($row,$inn);
    if (!$request) return null;
    $options=[];
    $matches=diadoc_invoice_register_matches([$request],$options);
    $files=$options[$row['id']]??[];
    if (count($files)<2 || count($files)>DIADOC_INCOMING_INVOICE_RELATION_LIMIT
        || count(array_unique(array_column($files,'id')))!==count($files)) return null;
    foreach ($files as $file) {
        if (empty($file['verified_total']) || (int)$file['verified_total']!==$request['total']) return null;
    }
    $selected=$matches[$row['id']]??[];
    $revision=diadoc_register_candidate_revision($row,$files,$inn);
    return ['files'=>array_column($files,null,'id'),'revision'=>$revision,
        'selected'=>count($selected)===1 ? (int)$selected[0]['id'] : 0,
        'token'=>hash('sha256',wjson([$revision,diadoc_register_choice($row)]))];
}

function diadoc_register_review_card(array &$item,array $row,?string $inn,string $bucket): void {
    $state=diadoc_register_review_state($row,$inn);
    if (!$state) return;
    $item['registerRevision']=$state['token'];
    $item['registerReviewMessage']=$state['selected']
        ? 'Сотрудник выбрал один реестр. В комплект входит только этот файл.'
        : 'Подходят несколько реестров. Откройте файлы и выберите один реестр для этого счёта.';
    $item['previews']=array_values(array_filter($item['previews'],static fn(array $preview): bool=>
        !str_contains($preview['previewUrl']??'','registerReview=1') && !str_contains($preview['previewUrl']??'','register=1')));
    $key=$bucket==='terminals' ? 'id' : 'document';
    foreach ($state['files'] as $id=>$file) {
        $params=['tab'=>$bucket,$key=>$row['id'],'register'=>1,'candidate'=>$id,'choiceVersion'=>$state['token'],
            'version'=>$row['archive_version'],'registerVersion'=>$file['archive_version']];
        $item['previews'][]=['name'=>$file['name']??('Реестр · документ № '.$id),'original'=>false,
            'candidateId'=>$id,'chosen'=>$state['selected']===$id,
            'previewUrl'=>app_url_path('/api/diadoc-invoices?'.http_build_query($params))];
    }
}

function diadoc_register_review_candidate(array $row,?string $inn,string $bucket,int $id,string $token): array {
    $state=diadoc_register_editable($row,$bucket) ? diadoc_register_review_state($row,$inn) : null;
    if (!$state || !hash_equals($state['token'],$token) || !isset($state['files'][$id])) {
        throw new ApiError('register_changed','Список реестров изменился. Откройте счёт заново.',409);
    }
    return $state['files'][$id];
}

function diadoc_register_save_choice(string $bucket,array $body): void {
    $id=filter_var($body['document']??null,FILTER_VALIDATE_INT,['options'=>['min_range'=>1]]);
    $file=$body['file']??null;
    $token=$body['revision']??null;
    if (!$id || !is_int($file) || $file<0 || !is_string($token)) {
        throw new ApiError('invalid_choice','Откройте счёт заново и выберите реестр.',400);
    }
    workspace_transaction(static function() use ($bucket,$id,$file,$token): void {
        workspace_current_role_codes(true);
        workspace_role_matrix_state(true);
        diadoc_invoice_require_registry();
        diadoc_rate_require_tab($bucket);
        [$row,$inn]=diadoc_invoice_catalog_find($id,$bucket,diadoc_invoice_catalog_directories(),true,manualAssignment:true);
        if (!diadoc_register_editable($row,$bucket)) {
            throw new ApiError('register_locked','Состояние счёта изменилось. Откройте счёт заново.',409);
        }
        diadoc_register_current_package($row,true);
        $state=diadoc_register_review_state($row,$inn);
        if (!$state || !hash_equals($state['token'],$token) || $state['selected']===$file
            || ($file && !isset($state['files'][$file]))) {
            throw new ApiError('register_changed','Список реестров изменился. Откройте счёт заново.',409);
        }
        foreach ($state['files'] as $option) {
            if ($option['message_id']===$row['message_id']) continue;
            $package=diadoc_register_current_package($option,true);
            if (!diadoc_register_package_safe($option,$package)) {
                throw new ApiError('register_changed','Состав комплекта изменился. Откройте счёт заново.',409);
            }
        }
        $choice=['revision'=>$state['revision'],'file'=>$file,'generation'=>bin2hex(random_bytes(16))];
        wquery('INSERT INTO workspace_meta (`key`,value) VALUES (?,?) AS proposed ON DUPLICATE KEY UPDATE value=proposed.value',
            [DIADOC_REGISTER_DECISION_PREFIX.$id,wjson($choice)]);
        workspace_audit(['label'=>$file ? 'Выбран реестр к счёту Диадока' : 'Выбор реестра отменён',
            'category'=>'diadoc-register-choice','before'=>['document'=>$id,'file'=>$state['selected']],
            'after'=>['document'=>$id,'candidates'=>array_keys($state['files'])]+$choice]);
    },true);
}
