<?php
declare(strict_types=1);

function diadoc_invoice_list_document_statuses(array $documents,array $selected): array {
    $rows=array_column(array_column($selected,0),null,'id');
    $reviews=diadoc_package_register_reviews(array_values($rows));
    $workflows=diadoc_invoice_workflow_records(array_keys($rows));
    $deadline=hrtime(true)+3_000_000_000;
    foreach ($documents as &$item) {
        $id=$item['id'];
        $row=$rows[$id];
        DiadocPdfIndex::checkpoint();
        $invoice=match (true) {
            (bool)$row['revoked'] || (bool)$row['review_revoked']=>'Аннулирован',
            (bool)$row['archive_pending']=>'Обновляется',
            !$item['archive']=>'Ожидает загрузки',
            default=>'Доступен',
        };
        $closing=$register='На проверке';
        if ($invoice==='Аннулирован') $closing=$register='—';
        if ($invoice==='Доступен') {
            $decision=json_decode($workflows[$id]['decision_package']??'null',true);
            $linkedRegister=false;
            $closing=diadoc_invoice_list_closing_status($row,$decision??[],$deadline,$linkedRegister);
            $register=diadoc_invoice_list_register_status($row,$item,isset($reviews[$id]),$linkedRegister);
        }
        if ($invoice==='Доступен' && DiadocPdfIndex::incomplete()) {
            if ($closing==='На проверке') $closing='В очереди...';
            if ($register==='На проверке' && !isset($reviews[$id])) $register='В очереди...';
        }
        $item['documentStatuses']=['invoice'=>$invoice,'closing'=>$closing,'register'=>$register];
    }
    unset($item);
    return $documents;
}

function diadoc_invoice_list_register_status(array $row,array $item,bool $review,bool $linked): string {
    if (!$row['current_recognition']) return 'На проверке';
    $flags=(int)$row['register_flags'];
    // The card checks that the original file still belongs to the current register match.
    if ($linked || !isset($item['hasRegister']) || $item['hasRegister'] || $item['needsRegister']) {
        [$register,$ambiguous]=diadoc_invoice_catalog_register($row,$item['sellerInn']);
        if ($register!==null) return 'Подтверждён';
        if ($ambiguous || !empty($item['hasRegister'])) return 'На проверке';
    }
    if ($review || $linked || ($flags & DIADOC_REGISTER_AMBIGUOUS)) return 'На проверке';
    if (!empty($item['tripReading']['originalComplete'])) return 'Не требуется';
    if ($flags & DIADOC_REGISTER_REQUESTED) {
        $zip=diadoc_invoice_connection_open_archive($row);
        if ($zip!==null) try {
            if (diadoc_invoice_register_review_files($row,$zip)) return 'На проверке';
        } finally { $zip->close(); }
        return 'Ожидается';
    }
    return empty($item['needsRegister']) ? 'Не требуется' : 'На проверке';
}

function diadoc_invoice_list_closing_status(array $row,array $decision,int $deadline,bool &$linkedRegister): string {
    if (diadoc_incoming_invoice_source($row)==='manual') {
        $kinds=array_values(array_unique(array_column(diadoc_incoming_invoice_closings($row),'kind')));
        return $kinds ? diadoc_invoice_list_closing_label($kinds,true) : 'Ожидается';
    }
    $zip=diadoc_invoice_connection_open_archive($row);
    if ($zip===null) return 'На проверке';
    try {
        $entities=diadoc_invoice_support_entities($row,$zip);
        if (!$entities) return 'На проверке';
        $expected=diadoc_incoming_invoice_known_originals($row,$zip);
    } finally { $zip->close(); }

    // The card can verify a closing document in a one-invoice message with no explicit link.
    $invoice=$row['entity_id'];
    $support=array_filter(array_map('diadoc_invoice_support_kind',array_diff_key($entities,[$invoice=>true])),
        static fn(?string $kind): bool=>in_array($kind,['upd','act'],true));
    if ($support && diadoc_invoice_support_single_bill($entities,$invoice,$support)) {
        foreach ($support as $id=>$kind) {
            $relation=diadoc_invoice_support_relation($entities,$invoice,$id,$row['message_id'],$row['box_id']);
            if ($relation==='unlinked') $expected[$row['box_id'].'/'.$row['message_id'].'/'.$id]??=$kind;
        }
    }

    $linkedRegister=in_array('register',$expected,true);
    $pending=array_filter($expected,static fn(string $kind): bool=>$kind!=='register');
    if (!$pending) return 'Ожидается';
    $confirmed=[];
    if (($decision['invoice'][0]['archive_version']??null)===$row['archive_version']) {
        foreach ($decision['closings']??[] as $document) {
            $transport=$document['transport']??[];
            $key=diadoc_incoming_invoice_transport_key($transport);
            $kind=$document['kind']??null;
            if ($key===null || !in_array($kind,['upd','act'],true) || ($pending[$key]??null)!==$kind
                || !is_string($transport['archive_version']??null)) continue;
            $version=wquery('SELECT archive_version FROM diadoc_messages WHERE box_id=? AND message_id=? AND pending=0',
                [$transport['box_id'],$transport['message_id']])->fetchColumn();
            $path=diadoc_invoice_connection_archive_path($transport);
            if ($version===($transport['archive_version']??null) && $path!==null && is_file($path)) $confirmed[$key]=$kind;
        }
    }
    if (array_diff_key($pending,$confirmed) && hrtime(true)<$deadline) {
        // A slow file must not take the whole page budget.
        $fileDeadline=min($deadline,hrtime(true)+300_000_000);
        foreach (diadoc_invoice_support_files($row,$fileDeadline) as $file) {
            $key=diadoc_incoming_invoice_transport_key($file['row']);
            if ($key===null) continue;
            $pending[$key]??=$file['kind'];
            if ($pending[$key]===$file['kind']) $confirmed[$key]=$file['kind'];
        }
    }
    return diadoc_invoice_list_closing_label(array_values(array_unique($pending)),!array_diff_key($pending,$confirmed));
}

function diadoc_invoice_list_closing_label(array $kinds,bool $confirmed): string {
    if ($kinds===['upd']) return $confirmed ? 'УПД подтверждён' : 'УПД на проверке';
    if ($kinds===['act']) return $confirmed ? 'Акт подтверждён' : 'Акт на проверке';
    if (in_array('upd',$kinds,true) && in_array('act',$kinds,true)) {
        return $confirmed ? 'УПД и акт подтверждены' : 'УПД и акт на проверке';
    }
    return 'На проверке';
}
