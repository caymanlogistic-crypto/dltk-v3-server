<?php
declare(strict_types=1);

require_once __DIR__.'/WorkspaceCarrierRegisterDocuments.php';

require_once __DIR__.'/WorkspaceDiadocPdfIndex.php';

const DIADOC_INVOICE_CONNECTION_FROM='2026-12-09';
const DIADOC_INVOICE_CONNECTION_TABS=[
    'carriers'=>'Счета перевозчиков','terminals'=>'Счета терминалов','unclassified'=>'Без категории',
    'sent'=>'Передано в работу','archive'=>'Архив',
];
const DIADOC_INVOICE_OVERVIEW_TABS=['sent','archive'];
const DIADOC_INVOICE_CONNECTION_DOCUMENT_TYPES=['ProformaInvoice','XmlProformaInvoice','Nonformalized'];
const DIADOC_INVOICE_CONNECTION_TITLE='^[[:space:]]*Сч[её]т([[:space:]_.-]+на[[:space:]_.-]+оплату([[:space:]_.-]|№|$)'
    .'|[[:space:]_.-]*№|[[:space:]_.-]+[[:digit:]]|([.]pdf)?[[:space:]]*$)';

const DIADOC_INVOICE_EXCLUSION_PREFIX='diadoc-invoice-ignore:';
const DIADOC_INVOICE_MANUAL_CARRIER_PREFIX='diadoc-invoice-manual-carrier:';

function carrier_inbox_partner_expr(string $alias='d'): string {
    return "LOWER(REPLACE(SUBSTRING_INDEX($alias.payload->>'$.CounteragentBoxId','@',1),'-',''))";
}

function diadoc_invoice_exclusions(): array {
    return array_fill_keys(wquery('SELECT `key` FROM workspace_meta WHERE `key` LIKE ?',
        [DIADOC_INVOICE_EXCLUSION_PREFIX.'%'])->fetchAll(PDO::FETCH_COLUMN),true);
}

function diadoc_invoice_exclusion_state(array $exclusions,int $document,?string $inn): array {
    return [
        'document'=>isset($exclusions[DIADOC_INVOICE_EXCLUSION_PREFIX.'document:'.$document]),
        'inn'=>$inn!==null && isset($exclusions[DIADOC_INVOICE_EXCLUSION_PREFIX.'inn:'.$inn]),
    ];
}

function diadoc_invoice_exclusion_sql(string $inn): string {
    return "NOT EXISTS (SELECT 1 FROM workspace_meta exclusion WHERE exclusion.`key` IN (
        CONCAT('".DIADOC_INVOICE_EXCLUSION_PREFIX."document:',d.id),
        CONCAT('".DIADOC_INVOICE_EXCLUSION_PREFIX."inn:', $inn)))";
}

function diadoc_invoice_connection_condition(): string {
    $types="'".implode("','",DIADOC_INVOICE_CONNECTION_DOCUMENT_TYPES)."'";
    return "d.document_direction='Inbound' AND d.document_date>='".DIADOC_INVOICE_CONNECTION_FROM."'
        AND d.document_type IN ($types)
        AND COALESCE(d.payload->>'$.IsDeleted','false') NOT IN ('true','1')
        AND COALESCE(d.payload->>'$.IsTest','false') NOT IN ('true','1')
        AND (d.document_type<>'Nonformalized' OR (
            REGEXP_LIKE(COALESCE(d.payload->>'$.Title',''),'".DIADOC_INVOICE_CONNECTION_TITLE."','i')
            AND NOT EXISTS (SELECT 1 FROM diadoc_documents parent
                WHERE parent.box_id=d.box_id AND parent.message_id=d.message_id
                    AND parent.entity_id=LOWER(REPLACE(d.payload->>'$.ParentEntityId','-',''))
                    AND parent.document_direction='Inbound'
                    AND parent.document_type IN ('ProformaInvoice','XmlProformaInvoice')
                    AND parent.document_date>='".DIADOC_INVOICE_CONNECTION_FROM."'
                    AND COALESCE(parent.payload->>'$.IsDeleted','false') NOT IN ('true','1')
                    AND COALESCE(parent.payload->>'$.IsTest','false') NOT IN ('true','1'))))";
}

function diadoc_invoice_connection_party(bool $carrier,bool $terminal,bool $carrierLinked,bool $terminalLinked): ?string {
    if ($carrierLinked || $terminalLinked) {
        $carrier=$carrier && $carrierLinked;
        $terminal=$terminal && $terminalLinked;
        if ($carrierLinked && $terminalLinked) return null;
    }
    if ($carrier===$terminal) return null;
    return $carrier ? 'carriers' : 'terminals';
}

function diadoc_invoice_connection_archive_path(array $row): ?string {
    if (!is_string($row['archive_version']) || $row['archive_version']==='') return null;
    return diadoc_archive_path($row['box_id'],$row['message_id'],$row['archive_version']);
}

function diadoc_invoice_connection_open_archive(array $row): ?ZipArchive {
    $path=diadoc_invoice_connection_archive_path($row);
    $zip=new ZipArchive();
    return $path!==null && is_file($path) && $zip->open($path,ZipArchive::RDONLY)===true ? $zip : null;
}

function diadoc_invoice_connection_members(array $row,ZipArchive $zip,int $fileLimit=PHP_INT_MAX): array {
    [$members,$parents]=workspace_carrier_register_diadoc_members($zip,$fileLimit);
    $files=[];
    foreach ($members as $index=>[$size,$name,$entity]) {
        $original=$entity===$row['entity_id'];
        $seen=[];
        while ($entity!==$row['entity_id'] && isset($parents[$entity]) && !isset($seen[$entity])) {
            $seen[$entity]=true;
            $entity=$parents[$entity];
        }
        if ($entity===$row['entity_id']) $files[$index]=[$size,$name,$original];
    }
    return $files;
}

function diadoc_invoice_connection_files(array $row): array {
    $zip=diadoc_invoice_connection_open_archive($row);
    if (!$zip) return [];
    try {
        $files=[];
        foreach (diadoc_invoice_connection_members($row,$zip) as $index=>[$size,$name,$original]) {
            $files[]=['index'=>$index,'name'=>$name,'original'=>$original];
        }
        return $files;
    } finally { $zip->close(); }
}

function diadoc_invoice_connection_attachment($stream,string $name,int $length,string $type='application/octet-stream'): void {
    header('Cache-Control: no-store');
    header('Content-Type: '.$type);
    header('X-Content-Type-Options: nosniff');
    header('Content-Length: '.$length);
    header("Content-Disposition: attachment; filename=\"document\"; filename*=UTF-8''".rawurlencode($name));
    try { fpassthru($stream); } finally { fclose($stream); }
}

function diadoc_invoice_connection_download(array $row,?int $index,?string $version): never {
    $path=diadoc_invoice_connection_archive_path($row);
    if ($path===null) throw new ApiError('not_found','Архив оригинала недоступен.',404);
    if ($version===null || !hash_equals($row['archive_version'],$version)) {
        throw new ApiError('archive_changed','Архив обновился. Откройте карточку заново.',409);
    }
    if ($index===null) {
        $stream=@fopen($path,'rb');
        if (!is_resource($stream)) throw new ApiError('not_found','Архив оригинала недоступен.',404);
        $stat=fstat($stream);
        if (!$stat) {
            fclose($stream);
            throw new ApiError('not_found','Архив оригинала недоступен.',404);
        }
        diadoc_invoice_connection_attachment($stream,'diadoc-'.(int)$row['id'].'.zip',(int)$stat['size'],'application/zip');
        exit;
    }
    $zip=diadoc_invoice_connection_open_archive($row);
    if (!$zip) throw new ApiError('not_found','Архив оригинала недоступен.',404);
    try {
        $member=diadoc_invoice_connection_members($row,$zip)[$index]??null;
        $stream=$member ? $zip->getStreamIndex($index) : false;
        if (!is_resource($stream)) throw new ApiError('not_found','Файл не найден.',404);
        diadoc_invoice_connection_attachment($stream,$member[1],$member[0]);
    } finally { $zip->close(); }
    exit;
}
