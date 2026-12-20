<?php
declare(strict_types=1);

require_once __DIR__.'/WorkspaceDiadocInvoiceCatalog.php';
require_once __DIR__.'/WorkspaceDiadocInvoiceCompletionNotices.php';

const DIADOC_INVOICE_NOTICE_SHOWN=1;
const DIADOC_INVOICE_NOTICE_SEEN=2;
const DIADOC_INVOICE_NOTICE_RETAINED=4;
const DIADOC_INVOICE_NOTICE_DISMISSED=8;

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

function diadoc_invoice_notice_snapshot(?string $viewed,bool $announce,bool $persistent=false,array $dismissed=[],
    array $dismissedSeniorReview=[],array $dismissedCompletion=[]): array {
    $tabs=diadoc_invoice_notice_tabs();
    $result=['total'=>0,'reviewTotal'=>0,'unread'=>0,'pending'=>false,'announcements'=>[],
        'versions'=>array_fill_keys($tabs,hash('sha256','[]')),'counts'=>array_fill_keys($tabs,0),
        'seniorReview'=>['total'=>0,'announcements'=>[]],'completion'=>['announcements'=>[]]];
    if (!$tabs) return $result;
    if ($viewed!==null && !in_array($viewed,$tabs,true)) {
        throw new ApiError('forbidden','Эта вкладка счетов недоступна.',403);
    }
    $actor=(int)workspace_current_user()['id'];
    $table=workspace_table('vyvoz');
    $directories=diadoc_invoice_catalog_directories($table);
    $carrierScope=in_array('carriers',$tabs,true) ? diadoc_rate_carrier_scope($table) : null;
    $seniorCarrierInbox=in_array('carriers',$tabs,true) && diadoc_rate_senior_carrier_inbox('carriers');
    $carrierOverview=in_array('carriers',$tabs,true) && workspace_role_matrix_can('diadoc.inbox.carriers.all');
    $carrierReadOnly=$carrierOverview && diadoc_rate_read_only('carriers');
    $terminalReadOnly=in_array('terminals',$tabs,true) && diadoc_rate_read_only('terminals');
    $carrierWorkScope=$carrierOverview && !$carrierReadOnly ? diadoc_rate_carrier_scope($table,true) : null;
    $carrierWorkEscalated=$carrierOverview && diadoc_rate_senior_carrier_inbox('carriers',true);
    $slots=implode(',',array_fill(0,count($tabs),'?'));
    $rows=wquery(diadoc_invoice_catalog_query(true,true).
        " AND a.bucket IN ($slots) ORDER BY a.approved_at DESC,d.id DESC",$tabs)->fetchAll();
    if (!$rows) return $result;
    $workflowReady=diadoc_invoice_workflow_storage_ready();
    $roles=$workflowReady ? workspace_current_role_codes() : [];
    $completion=$persistent ? diadoc_invoice_completion_notice_candidates(diadoc_invoice_completion_notice_buckets($tabs,$roles),$actor) : [];
    $workflows=$workflowReady ? wquery("SELECT w.document_id,w.id,w.state,w.assigned_role,w.submitted_at,
            w.comparison_revision,w.approved_at,w.accepted_at,w.has_difference,w.updated_at
        FROM diadoc_invoice_workflow w JOIN diadoc_invoice_approvals a ON a.document_id=w.document_id
            AND a.approved_at=w.approval_at AND a.source_revision=w.source_revision AND a.bucket=w.bucket
        WHERE w.bucket IN ($slots)",$tabs)->fetchAll(PDO::FETCH_UNIQUE|PDO::FETCH_ASSOC) : [];
    $dismissedReview=$workflowReady && $persistent && array_intersect(['directory_senior_logist','directory_senior_manager'],$roles)
        ? wquery('SELECT d.workflow_id,d.submitted_at FROM diadoc_invoice_workflow_notice_dismissals d
            JOIN diadoc_invoice_workflow w ON w.id=d.workflow_id AND w.submitted_at=d.submitted_at
            WHERE d.user_id=? AND w.state=\'senior_review\'',[$actor])->fetchAll(PDO::FETCH_KEY_PAIR) : [];
    $receipts=wquery('SELECT receipts.document_id,receipts.flags,receipts.claim_until>UTC_TIMESTAMP(6) AS held
        FROM diadoc_invoice_notice_receipts receipts
        JOIN diadoc_invoice_approvals a ON a.document_id=receipts.document_id AND a.approved_at=receipts.approved_at
        WHERE receipts.user_id=?',[$actor])->fetchAll(PDO::FETCH_UNIQUE|PDO::FETCH_ASSOC);
    $posted=diadoc_rate_storage_ready() ? array_fill_keys(wquery('SELECT p.document_id FROM diadoc_invoice_rate_postings p
        JOIN diadoc_invoice_approvals a ON a.document_id=p.document_id'
        .(diadoc_incoming_invoice_updated_rules() ? ' WHERE p.reversed_at IS NULL' : ''))->fetchAll(PDO::FETCH_COLUMN),true) : [];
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
        $workflow=$workflows[$id]??null;
        if ($row['approved_bucket']!==$bucket || ($bucket==='carriers' && !diadoc_rate_carrier_allowed($inn,$directories[0],$carrierScope))
            || (!diadoc_invoice_approval_current($row,$bucket,$inn)
                && !diadoc_invoice_workflow_can_view_revocation($row,$bucket,$inn,$workflow))) continue;
        if ($bucket==='carriers' && $seniorCarrierInbox && !diadoc_invoice_workflow_carrier_escalated($workflow)) continue;
        $version=[$id,$row['approved_at'],$workflow];
        if ($bucket==='carriers' && isset($posted[$id])) $version[]='posted';
        $versions[$bucket][]=$version;
        $result['total']++;
        if (isset($completion[$id])) {
            $supplier=diadoc_invoice_notice_supplier($name,$inn);
            $item=diadoc_invoice_completion_notice_item($row,$completion[$id],$table,$bucket,$supplier,$actor,$dismissedCompletion);
            if ($item!==null) $result['completion']['announcements'][]=$item;
        }
        if (isset($posted[$id])) continue;
        if ($bucket==='terminals' && $terminalReadOnly) continue;
        if ($bucket==='carriers' && ($carrierReadOnly
            || !diadoc_rate_carrier_allowed($inn,$directories[0],$carrierWorkScope)
            || ($carrierWorkEscalated && !diadoc_invoice_workflow_carrier_escalated($workflow)))) continue;
        if ($workflow===null || in_array($workflow['state'],['senior_review','operation_failed'],true)) {
            $result['reviewTotal']++;
        }
        $seniorReview=$persistent && ($workflow['state']??null)==='senior_review' && $workflow['submitted_at']!==null
            && in_array($workflow['assigned_role'],$roles,true);
        if ($seniorReview || ($workflowReady && $persistent && $workflow===null && $bucket==='terminals'
            && in_array('directory_senior_manager',$roles,true))) $result['seniorReview']['total']++;
        if ($seniorReview) {
            $workflowId=(int)$workflow['id'];
            $submittedAt=$workflow['submitted_at'];
            $key=hash('sha256',wjson([$workflowId,$submittedAt]));
            if (($dismissedReview[$workflowId]??null)!==$submittedAt) {
                if (isset($dismissedSeniorReview[$key])) {
                    wquery('INSERT INTO diadoc_invoice_workflow_notice_dismissals(user_id,workflow_id,submitted_at)
                        VALUES (?,?,?) ON DUPLICATE KEY UPDATE user_id=user_id',[$actor,$workflowId,$submittedAt]);
                } else {
                    $result['seniorReview']['announcements'][]=['key'=>$key,'supplier'=>diadoc_invoice_notice_supplier($name,$inn),
                        'document'=>diadoc_invoice_notice_document($row),'bucket'=>$bucket];
                }
            }
        }
        if (!$row['notify_recipient']) continue;
        $receipt=$receipts[$id]??null;
        $before=(int)($receipt['flags']??0);
        $after=$before;
        $claimed=null;
        $retained=(bool)($before & DIADOC_INVOICE_NOTICE_RETAINED);
        $unshown=!($before & DIADOC_INVOICE_NOTICE_SHOWN);
        $showBlue=$workflow===null && (!$workflowReady || $bucket!=='terminals' || in_array('directory_senior_manager',$roles,true));
        if ($showBlue && $persistent && !($before & DIADOC_INVOICE_NOTICE_DISMISSED) && ($retained || $unshown)) {
            if ($retained || $announce) {
                $after|=DIADOC_INVOICE_NOTICE_RETAINED;
                $key=hash('sha256',wjson([$id,$row['approved_at']]));
                if (isset($dismissed[$key])) {
                    $after|=DIADOC_INVOICE_NOTICE_DISMISSED;
                } else {
                    $result['announcements'][]=['key'=>$key,'supplier'=>diadoc_invoice_notice_supplier($name,$inn),
                        'document'=>diadoc_invoice_notice_document($row)];
                }
            } else {
                $result['pending']=true;
            }
        } elseif ($showBlue && !$persistent && !$retained && $unshown && empty($receipt['held'])) {
            if ($announce) {
                $claim??=bin2hex(random_bytes(16));
                $claimed=$claim;
                $announcedVersions[]=[$id,$row['approved_at']];
                $result['announcements'][]=['supplier'=>diadoc_invoice_notice_supplier($name,$inn),'inn'=>$inn,
                    'document'=>diadoc_invoice_notice_document($row)];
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

function diadoc_invoice_notice_document(array $row): string {
    return $row['document_number'] ? 'Счёт № '.$row['document_number'] : ($row['title'] ?: 'Счёт без номера');
}

function diadoc_invoice_notice_keys(mixed $keys): array {
    if (!is_array($keys) || !array_is_list($keys) || !$keys) {
        throw new ApiError('invalid_notice_keys','Не удалось закрыть уведомление.',400);
    }
    $result=[];
    foreach ($keys as $key) {
        if (!is_string($key) || !preg_match('/^[a-f0-9]{64}$/D',$key)) {
            throw new ApiError('invalid_notice_keys','Не удалось закрыть уведомление.',400);
        }
        $result[$key]=true;
    }
    return $result;
}

function diadoc_invoice_notice_api(string $method): never {
    if (!diadoc_invoice_inbox_available()) throw new ApiError('forbidden','Входящие счета недоступны.',403);
    $persistent=($_GET['persistent']??null)==='1';
    if ($method==='GET') {
        if (!hash_equals(csrf_token(),$_SERVER['HTTP_X_CSRF_TOKEN']??'')) {
            throw new ApiError('csrf','Сеанс Витрины изменился.',403);
        }
        json_response(diadoc_invoice_notice_snapshot(null,false,$persistent));
    }
    if ($method!=='POST') {
        header('Allow: GET, POST');
        throw new ApiError('method_not_allowed','Метод не поддерживается.',405);
    }
    $body=wbody();
    $dismissed=$persistent && array_key_exists('dismissed',$body) ? diadoc_invoice_notice_keys($body['dismissed']) : [];
    $dismissedSeniorReview=$persistent && array_key_exists('dismissedSeniorReview',$body)
        ? diadoc_invoice_notice_keys($body['dismissedSeniorReview']) : [];
    $dismissedCompletion=$persistent && array_key_exists('dismissedCompletion',$body)
        ? diadoc_invoice_notice_keys($body['dismissedCompletion']) : [];
    if (array_key_exists('displayed',$body)) {
        $claim=$body['displayed'];
        if (!is_string($claim) || !preg_match('/^[a-f0-9]{32}$/D',$claim)) {
            throw new ApiError('invalid_notice_claim','Некорректное подтверждение уведомления.',400);
        }
        workspace_transaction(static function() use ($claim): void {
            wquery('UPDATE diadoc_invoice_notice_receipts SET flags=flags|?,claim_token=NULL,claim_until=NULL
                WHERE user_id=? AND claim_token=? AND (flags & ?)=0',
                [DIADOC_INVOICE_NOTICE_SHOWN,(int)workspace_current_user()['id'],$claim,DIADOC_INVOICE_NOTICE_RETAINED]);
        });
        json_response(['saved'=>true]);
    }
    $viewed=$body['viewed']??null;
    if ($viewed!==null && !in_array($viewed,['carriers','terminals'],true)) {
        throw new ApiError('invalid_inbox_tab','Вкладка входящих счетов не найдена.',400);
    }
    json_response(workspace_transaction(static function() use ($viewed,$persistent,$dismissed,$dismissedSeniorReview,$dismissedCompletion): array {
        workspace_current_role_codes(true);
        workspace_role_matrix_state(true);
        return diadoc_invoice_notice_snapshot($viewed,true,$persistent,$dismissed,$dismissedSeniorReview,$dismissedCompletion);
    },true));
}
