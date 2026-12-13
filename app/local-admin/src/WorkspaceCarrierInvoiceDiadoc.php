<?php
declare(strict_types=1);

require_once __DIR__.'/WorkspaceDiadocInvoiceRecognition.php';

function workspace_carrier_invoice_diadoc_candidates(array $table,?int $documentId=null): array {
    workspace_role_matrix_require('trip.carrier-invoice-review');
    $carriers=array_filter(workspace_carrier_register_carriers($table),static fn(array $carrier): bool=>
        $carrier['logist']===(int)workspace_current_user()['id'] || ($documentId!==null && workspace_carrier_register_manage_all()));
    if (!$carriers) return [];
    $placeholders=implode(',',array_fill(0,count($carriers),'?'));
    $parameters=array_keys($carriers);
    if ($documentId!==null) $parameters[]=$documentId;
    $titleIdentity='№[[:space:]]*[^[:space:]]{1,40}[[:space:]]+от[[:space:]]+'
        .'([[:digit:]]{1,2}[.][[:digit:]]{1,2}[.][[:digit:]]{4}|[[:digit:]]{1,2}[[:space:]]+[[:alpha:]]+[[:space:]]+[[:digit:]]{4})';
    $eligible=diadoc_invoice_exclusion_source_sql("REGEXP_REPLACE(carrier_details.value->>'$.B','[[:space:]]+','')");
    return wquery("SELECT d.id,d.box_id,d.message_id,d.entity_id,d.document_type,d.document_date,d.document_number,m.archive_version,
        d.payload->>'$.DocumentDate' AS provider_document_date,d.payload->>'$.Title' AS provider_title,
        b.carrier_id,b.organization_key,i.register_id
        FROM carrier_invoice_diadoc_boxes b JOIN diadoc_documents d ON d.box_id=b.box_id
        AND LOWER(REPLACE(SUBSTRING_INDEX(d.payload->>'$.CounteragentBoxId','@',1),'-',''))=b.partner_box_id
        JOIN diadoc_messages m ON m.box_id=d.box_id AND m.message_id=d.message_id
        LEFT JOIN carrier_invoice_diadoc_intake i ON i.document_id=d.id
        LEFT JOIN workspace_meta carrier_details ON carrier_details.`key`=CONCAT('carrier_details_',b.carrier_id)
        WHERE b.carrier_id IN ($placeholders) AND d.document_direction='Inbound' AND $eligible
        AND d.document_type IN ('Invoice','UniversalTransferDocument','Nonformalized')
        AND (d.document_type<>'Nonformalized' OR NOT EXISTS(
            SELECT 1 FROM diadoc_documents typed WHERE typed.box_id=d.box_id AND typed.message_id=d.message_id
            AND typed.document_direction='Inbound' AND typed.document_type IN ('Invoice','UniversalTransferDocument')
            AND typed.entity_id=LOWER(REPLACE(d.payload->>'$.ParentEntityId','-',''))))
        AND NOT (d.document_type='Nonformalized' AND REGEXP_LIKE(COALESCE(d.payload->>'$.Title',''),
            '^[[:space:]]*(УПД|Универсальный передаточный документ)([[:space:]]|$)','i') AND EXISTS (
            SELECT 1 FROM diadoc_documents n WHERE n.box_id=d.box_id AND n.message_id=d.message_id
            AND n.document_direction='Inbound' AND n.document_type='Nonformalized'
            AND n.payload->>'$.CounteragentBoxId'=d.payload->>'$.CounteragentBoxId'
            AND REGEXP_LIKE(n.payload->>'$.Title','^[[:space:]]*Сч[её]т[[:space:]]+на[[:space:]]+оплату[[:space:]]+№','i')
            AND REGEXP_REPLACE(REGEXP_SUBSTR(LOWER(n.payload->>'$.Title'),'$titleIdentity'),'[[:space:]]+','')
                =REGEXP_REPLACE(REGEXP_SUBSTR(LOWER(d.payload->>'$.Title'),'$titleIdentity'),'[[:space:]]+','')))
        AND m.archive_version IS NOT NULL".
        ($documentId===null ? ' AND i.document_id IS NULL ORDER BY d.id DESC LIMIT 10' : ' AND d.id=?'),$parameters)->fetchAll();
}

function workspace_carrier_invoice_diadoc_notices(array $table): array {
    $notices=[];
    foreach (workspace_carrier_invoice_diadoc_candidates($table) as $document) {
        if (!is_file(diadoc_archive_path($document['box_id'],$document['message_id'],$document['archive_version']))) continue;
        $number=trim((string)$document['document_number']);
        $label=null;
        if ($number==='' && $document['document_type']==='Nonformalized' &&
            preg_match('~^\s*Сч[её]т\s+на\s+оплату\s+№\s*([\p{L}\d][\p{L}\d./-]{0,39})\s+от\s+\d~ui',
                (string)$document['provider_title'],$header)) {
            $number=$header[1];
            $label='Счёт на оплату №'.$number;
        }
        $notices[]=['id'=>(int)$document['id'],'number'=>$number,'label'=>$label,'date'=>$document['document_date']];
    }
    return $notices;
}

function workspace_carrier_invoice_diadoc_open(array $table,array $body): array {
    $documentId=filter_var($body['document']??null,FILTER_VALIDATE_INT,['options'=>['min_range'=>1]]);
    if (!$documentId) throw new ApiError('not_found','Входящий документ не найден.',404);
    return workspace_transaction(static function() use ($table,$documentId): array {
        $document=workspace_carrier_invoice_diadoc_candidates($table,$documentId)[0]??null;
        if (!$document) throw new ApiError('not_found','Входящий документ не найден.',404);
        wquery('SELECT archive_version FROM diadoc_messages WHERE box_id=? AND message_id=? FOR UPDATE',
            [$document['box_id'],$document['message_id']]);
        $document=workspace_carrier_invoice_diadoc_candidates($table,$documentId)[0]??null;
        if (!$document) throw new ApiError('not_found','Входящий документ не найден.',404);
        if ($document['register_id']) return workspace_carrier_register_details($table,(int)$document['register_id']);
        $carrier=workspace_carrier_register_carrier($table,(int)$document['carrier_id']);
        $profile=workspace_carrier_invoice_profile($carrier['id']);
        if ($document['organization_key']!==($profile['organization_key']??null)) {
            throw new ApiError('diadoc_organization','Проверьте соответствие ящика Диадока и юрлица плательщика.',409);
        }
        $path=diadoc_archive_path($document['box_id'],$document['message_id'],$document['archive_version']);
        $siblings=(int)wquery("SELECT COUNT(*) FROM diadoc_documents WHERE box_id=? AND message_id=? AND document_direction='Inbound'
            AND document_type IN ('Invoice','UniversalTransferDocument','Nonformalized')",[$document['box_id'],$document['message_id']])->fetchColumn();
        $files=workspace_carrier_register_read_diadoc_archive($path,$document['box_id'],$document['message_id'],
            ['snapshot'=>wjson(['columns'=>[],'trips'=>[]])],$siblings>1 ? $document['entity_id'] : null);
        $draft=workspace_carrier_invoice_diadoc_existing($table,$carrier,$document,$files)
            ?? workspace_carrier_invoice_create_intake($table,$files,'diadoc',$carrier);
        wquery('INSERT INTO carrier_invoice_diadoc_intake(document_id,register_id) VALUES(?,?)',[$documentId,$draft['id']]);
        return $draft;
    },true);
}

function workspace_carrier_invoice_diadoc_existing(array $table,array $carrier,array $document,array $files): ?array {
    $providerNumber=trim((string)$document['document_number']);
    $providerDate=$document['document_date'];
    if ($document['document_type']==='Nonformalized') {
        $providerDate=workspace_carrier_register_date($document['provider_document_date']??null);
    } elseif ($providerNumber==='') {
        return null;
    }
    $header=null;
    foreach ($files as $file) {
        $data=$file['extracted']??[];
        if (empty($data['invoice']) || empty($data['invoiceDate']) || empty($data['total'])) continue;
        try {
            $candidate=workspace_carrier_invoice_header($data);
        } catch (ApiError) {
            continue;
        }
        if (($providerNumber!=='' && $candidate['invoice']!==$providerNumber) ||
            ($providerDate!==null && $candidate['invoiceDate']!==$providerDate)) continue;
        if ($header && $header!==$candidate) return null;
        $header=$candidate;
    }
    if (!$header) return null;
    $identity=workspace_carrier_invoice_identity($carrier['id'],$document['organization_key'],$header,0);
    $existing=wquery('SELECT register_id,total_minor FROM carrier_register_invoices WHERE identity_hash=?',[$identity])->fetch();
    if (!$existing || (int)$existing['total_minor']!==$header['total']) return null;
    $id=(int)$existing['register_id'];
    $register=workspace_carrier_register_read($id,true);
    return workspace_carrier_register_save_files($table,['id'=>$id,'revision'=>(int)$register['revision']],$files,
        allowAcceptedOriginal:$register['status']==='posted');
}
