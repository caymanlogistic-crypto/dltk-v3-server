<?php
declare(strict_types=1);

require_once __DIR__.'/WorkspaceDiadocInvoiceCatalog.php';

const DIADOC_INVOICE_NOTICE_SHOWN=1;
const DIADOC_INVOICE_NOTICE_SEEN=2;

function diadoc_invoice_notice_tabs(): array {
    if (!diadoc_invoice_inbox_available()) return [];
    $tabs=[];
    foreach (['carriers','terminals'] as $bucket) {
        if (!diadoc_rate_tab_allowed($bucket)) continue;
        try {
            diadoc_rate_require_tab($bucket);
            $tabs[]=$bucket;
        } catch (ApiError $error) {
            if ($error->httpStatus!==403) throw $error;
        }
    }
    return $tabs;
}

function diadoc_invoice_notice_supplier(string $name,string $inn): string {
    $suffix='/\h+(?:·\h*)?(?:ИНН\h*)?'.$inn.'$/iuD';
    $names=array_map(static fn(string $part): string=>trim(preg_replace($suffix,'',trim($part))),explode(' / ',$name));
    return implode(' / ',array_unique(array_filter($names))) ?: $name;
}

function diadoc_invoice_notice_snapshot(?string $viewed,bool $announce): array {
    $tabs=diadoc_invoice_notice_tabs();
    $result=['total'=>0,'unread'=>0,'pending'=>false,'announcements'=>[],
        'versions'=>array_fill_keys($tabs,hash('sha256','[]')),'counts'=>array_fill_keys($tabs,0)];
    if (!$tabs) return $result;
    if ($viewed!==null && !in_array($viewed,$tabs,true)) {
        throw new ApiError('forbidden','Эта вкладка счетов недоступна.',403);
    }
    $actor=(int)workspace_current_user()['id'];
    $table=workspace_table('vyvoz');
    $directories=diadoc_invoice_catalog_directories($table);
    $carrierScope=in_array('carriers',$tabs,true) ? diadoc_rate_carrier_scope($table) : null;
    $slots=implode(',',array_fill(0,count($tabs),'?'));
    $rows=wquery(diadoc_invoice_catalog_query(true,true).
        " AND a.bucket IN ($slots) ORDER BY a.approved_at DESC,d.id DESC",$tabs)->fetchAll();
    if (!$rows) return $result;
    $receipts=wquery('SELECT receipts.document_id,receipts.flags,receipts.claim_until>UTC_TIMESTAMP(6) AS held
        FROM diadoc_invoice_notice_receipts receipts
        JOIN diadoc_invoice_approvals a ON a.document_id=receipts.document_id AND a.approved_at=receipts.approved_at
        WHERE receipts.user_id=?',[$actor])->fetchAll(PDO::FETCH_UNIQUE|PDO::FETCH_ASSOC);
    $posted=diadoc_rate_storage_ready() ? array_fill_keys(wquery('SELECT p.document_id FROM diadoc_invoice_rate_postings p
        JOIN diadoc_invoice_approvals a ON a.document_id=p.document_id')->fetchAll(PDO::FETCH_COLUMN),true) : [];
    $hidden=wquery('SELECT `key`,value FROM workspace_meta WHERE `key` LIKE ?',
        [DIADOC_INVOICE_SUMMARY_HIDDEN_PREFIX.'%'])->fetchAll(PDO::FETCH_KEY_PAIR);
    $boxes=[];
    $exclusions=diadoc_invoice_exclusions();
    $claim=null;
    $announcedVersions=[];
    $versions=array_fill_keys($tabs,[]);
    foreach ($rows as $row) {
        $id=(int)$row['id'];
        if (($hidden[DIADOC_INVOICE_SUMMARY_HIDDEN_PREFIX.$id]??null)===wjson($row['archive_version'])) continue;
        [$bucket,$inn,$name]=diadoc_invoice_catalog_decision($row,$directories,$boxes,$exclusions);
        if ($row['approved_bucket']!==$bucket || ($bucket==='carriers' && !diadoc_rate_carrier_allowed($inn,$directories[0],$carrierScope))
            || !diadoc_invoice_approval_current($row,$bucket,$inn)) continue;
        $versions[$bucket][]=[$id,$row['approved_at']];
        $result['total']++;
        $receipt=$receipts[$id]??null;
        $before=(int)($receipt['flags']??0);
        if (!$row['notify_recipient'] || isset($posted[$id])) continue;
        $after=$before;
        $claimed=null;
        if (!($before & DIADOC_INVOICE_NOTICE_SHOWN) && empty($receipt['held'])) {
            if ($announce) {
                $claim??=bin2hex(random_bytes(16));
                $claimed=$claim;
                $announcedVersions[]=[$id,$row['approved_at']];
                $result['announcements'][]=['supplier'=>diadoc_invoice_notice_supplier($name,$inn),'inn'=>$inn,
                    'document'=>$row['document_number'] ? 'Счёт № '.$row['document_number'] : ($row['title'] ?: 'Счёт без номера')];
            } else {
                $result['pending']=true;
            }
        }
        if ($viewed===$bucket) $after|=DIADOC_INVOICE_NOTICE_SEEN;
        if (!($after & DIADOC_INVOICE_NOTICE_SEEN)) $result['unread']++;
        if ($after===$before && $claimed===null) continue;
        wquery('INSERT INTO diadoc_invoice_notice_receipts (user_id,document_id,approved_at,flags,claim_token,claim_until)
            VALUES (?,?,?,?,?,IF(? IS NULL,NULL,TIMESTAMPADD(SECOND,15,UTC_TIMESTAMP(6)))) AS fresh
            ON DUPLICATE KEY UPDATE flags=IF(diadoc_invoice_notice_receipts.approved_at=fresh.approved_at,
                    diadoc_invoice_notice_receipts.flags|fresh.flags,fresh.flags),
                claim_token=IF(fresh.claim_token IS NOT NULL OR diadoc_invoice_notice_receipts.approved_at<>fresh.approved_at,
                    fresh.claim_token,diadoc_invoice_notice_receipts.claim_token),
                claim_until=IF(fresh.claim_token IS NOT NULL OR diadoc_invoice_notice_receipts.approved_at<>fresh.approved_at,
                    fresh.claim_until,diadoc_invoice_notice_receipts.claim_until),
                approved_at=fresh.approved_at',
            [$actor,$id,$row['approved_at'],$after,$claimed,$claimed]);
    }
    if ($claim!==null) {
        $result['claim']=$claim;
        $result['announcementKey']=hash('sha256',wjson($announcedVersions));
    }
    foreach ($versions as $bucket=>$documents) {
        $result['versions'][$bucket]=hash('sha256',wjson($documents));
        $result['counts'][$bucket]=count($documents);
    }
    return $result;
}

function diadoc_invoice_notice_api(string $method): never {
    if (!diadoc_invoice_inbox_available()) throw new ApiError('forbidden','Входящие счета недоступны.',403);
    if ($method==='GET') {
        if (!hash_equals(csrf_token(),$_SERVER['HTTP_X_CSRF_TOKEN']??'')) {
            throw new ApiError('csrf','Сеанс Витрины изменился.',403);
        }
        json_response(diadoc_invoice_notice_snapshot(null,false));
    }
    if ($method!=='POST') {
        header('Allow: GET, POST');
        throw new ApiError('method_not_allowed','Метод не поддерживается.',405);
    }
    $body=wbody();
    if (array_key_exists('displayed',$body)) {
        $claim=$body['displayed'];
        if (!is_string($claim) || !preg_match('/^[a-f0-9]{32}$/D',$claim)) {
            throw new ApiError('invalid_notice_claim','Некорректное подтверждение уведомления.',400);
        }
        workspace_transaction(static function() use ($claim): void {
            wquery('UPDATE diadoc_invoice_notice_receipts SET flags=flags|?,claim_token=NULL,claim_until=NULL
                WHERE user_id=? AND claim_token=?',
                [DIADOC_INVOICE_NOTICE_SHOWN,(int)workspace_current_user()['id'],$claim]);
        });
        json_response(['saved'=>true]);
    }
    $viewed=$body['viewed']??null;
    if ($viewed!==null && !in_array($viewed,['carriers','terminals'],true)) {
        throw new ApiError('invalid_inbox_tab','Вкладка входящих счетов не найдена.',400);
    }
    json_response(workspace_transaction(static function() use ($viewed): array {
        workspace_current_role_codes(true);
        workspace_role_matrix_state(true);
        return diadoc_invoice_notice_snapshot($viewed,true);
    },true));
}
