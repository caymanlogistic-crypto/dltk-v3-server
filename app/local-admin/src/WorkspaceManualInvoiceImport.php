<?php
declare(strict_types=1);

require_once __DIR__.'/WorkspaceManualInvoiceRecognition.php';
require_once __DIR__.'/WorkspaceDiadocRateAccess.php';

const MANUAL_INVOICE_FILE_LIMIT=12_000_000;
const MANUAL_INVOICE_TOTAL_LIMIT=24_000_000;
const MANUAL_INVOICE_MAX_FILES=8;

function manual_invoice_is_local(array $row): bool {
    return ($row['box_id']??null)===MANUAL_INVOICE_BOX;
}

function manual_invoice_upload_allowed(): bool {
    return (runtime_config()['DIADOC_INCOMING_INVOICE_WORKFLOW_V2']??'')==='1'
        && (bool)array_intersect(['logist','manager','directory_senior_logist','directory_senior_manager'],
        workspace_current_role_codes()) && (diadoc_rate_tab_allowed('carriers') || diadoc_rate_tab_allowed('terminals'));
}

function manual_invoice_storage_ready(): bool {
    static $ready=null;
    return $ready??=(int)wquery("SELECT COUNT(*) FROM information_schema.TABLES WHERE TABLE_SCHEMA=DATABASE()
        AND TABLE_NAME IN ('incoming_invoice_manual_packages','incoming_invoice_manual_closings')")->fetchColumn()===2;
}

function manual_invoice_own_organization(array $invoice): bool {
    $allowed=preg_split('/[\h,;]+/',trim((string)(runtime_config()['INCOMING_INVOICE_BUYER_INNS']??'')),-1,PREG_SPLIT_NO_EMPTY);
    if ($allowed) return in_array($invoice['buyerInn'],$allowed,true) && !in_array($invoice['sellerInn'],$allowed,true);
    require_once __DIR__.'/WorkspaceContracts.php';
    try {
        $buyers=workspace_contract_party_records('organizations',[$invoice['buyerInn'],$invoice['sellerInn']],live:true);
    } catch (ApiError|PDOException) {
        return false;
    }
    $buyer=workspace_contract_parties('organizations',$invoice['buyerInn'],$invoice['buyerKpp']??'',$buyers[$invoice['buyerInn']]??[]);
    $seller=workspace_contract_parties('organizations',$invoice['sellerInn'],'',$buyers[$invoice['sellerInn']]??[]);
    return count($buyer)===1 && !$seller;
}

function manual_invoice_register_reading(array $row): ?array {
    if (!manual_invoice_is_local($row) || !manual_invoice_storage_ready()) return null;
    $json=wquery('SELECT invoice_facts FROM incoming_invoice_manual_packages WHERE document_id=?',[(int)$row['id']])->fetchColumn();
    return is_string($json) ? (json_decode($json,true,128,JSON_THROW_ON_ERROR)['registerReading']??null) : null;
}

function manual_invoice_closing_documents(array $row): array {
    if (!manual_invoice_is_local($row) || !manual_invoice_storage_ready()) return [];
    $json=wquery('SELECT closing_documents FROM incoming_invoice_manual_packages WHERE document_id=?',[(int)$row['id']])->fetchColumn();
    return is_string($json) ? json_decode($json,true,32,JSON_THROW_ON_ERROR) : [];
}

function manual_invoice_number_key(string $number): string {
    return mb_strtoupper((string)preg_replace('~[\h\x{00a0}\x{202f}]~u','',trim($number)));
}

function manual_invoice_identity(array $invoice): string {
    return hash('sha256',wjson([$invoice['sellerInn'],$invoice['date'],manual_invoice_number_key($invoice['number'])]));
}

function manual_invoice_closing_key(array $doc): string {
    return hash('sha256',implode("\0",[$doc['kind'],$doc['sellerInn'],$doc['buyerInn'],
        manual_invoice_number_key($doc['number']),$doc['date']]));
}

function manual_invoice_remote_duplicate(array $invoice): ?int {
    $rows=wquery("SELECT d.id,d.document_date,d.document_number,d.document_type,d.payload,r.invoice_title
        FROM diadoc_documents d JOIN diadoc_invoice_recognition r ON r.document_id=d.id
        WHERE d.box_id<>? AND d.document_date=? AND d.document_direction='Inbound'
          AND r.is_invoice=1 AND r.seller_inn=? AND r.seller_conflict=0
          AND COALESCE(d.payload->>'$.IsDeleted','false') NOT IN ('true','1')
        ORDER BY d.id", [MANUAL_INVOICE_BOX,$invoice['date'],$invoice['sellerInn']])->fetchAll();
    foreach ($rows as $row) {
        $reference=diadoc_invoice_document_reference($row);
        if (manual_invoice_number_key($reference['number']??$row['document_number'])
            !==manual_invoice_number_key($invoice['number'])) continue;
        $payload=json_decode($row['payload'],true,32,JSON_THROW_ON_ERROR);
        $buyer=$payload['ProformaInvoiceMetadata']['BuyerInn']??null;
        if ($buyer!==null && $buyer!=='' && $buyer!==$invoice['buyerInn']) continue;
        return (int)$row['id'];
    }
    return null;
}

function manual_invoice_duplicate_of(array $row): ?int {
    if (!manual_invoice_storage_ready()) return null;
    $id=(int)$row['id'];
    if (manual_invoice_is_local($row)) {
        foreach (manual_invoice_closing_documents($row) as $closing) {
            $other=wquery('SELECT document_id FROM incoming_invoice_manual_closings WHERE closing_key=?',
                [manual_invoice_closing_key($closing)])->fetchColumn();
            if ($other!==false && (int)$other!==$id) return (int)$other;
        }
        $data=wquery('SELECT invoice_facts FROM incoming_invoice_manual_packages WHERE document_id=?',[$id])->fetchColumn();
        return is_string($data) ? manual_invoice_remote_duplicate(json_decode($data,true,32,JSON_THROW_ON_ERROR)) : null;
    }
    $reference=diadoc_invoice_document_reference($row);
    $seller=$row['approved_inn']??$row['seller_inn']??null;
    $number=$reference['number']??$row['document_number']??null;
    if ($seller===null || $number===null || $number==='') return null;
    $key=manual_invoice_identity(['sellerInn'=>$seller,'date'=>$reference['date']??$row['document_date'],'number'=>$number]);
    $other=wquery('SELECT document_id FROM incoming_invoice_manual_packages WHERE invoice_key=? LIMIT 1',[$key])->fetchColumn();
    if ($other===false) return null;
    // Once a manual package has entered work, it remains the source of the decision.
    $approved=wquery('SELECT 1 FROM diadoc_invoice_approvals WHERE document_id=?',[(int)$other])->fetchColumn();
    return $approved===false ? null : (int)$other;
}

function manual_invoice_receive_files(array $input): array {
    $names=$input['name']??null;
    if (!is_array($names) || !$names || count($names)>MANUAL_INVOICE_MAX_FILES) {
        throw new ApiError('manual_upload_files','Выберите от одного до восьми файлов комплекта.',422);
    }
    $files=[];
    $size=0;
    foreach ($names as $i=>$name) {
        $path=$input['tmp_name'][$i]??'';
        if (!is_string($name) || !is_string($path) || ($input['error'][$i]??null)!==UPLOAD_ERR_OK || !is_uploaded_file($path)) {
            throw new ApiError('manual_upload_failed','Не удалось загрузить файл. Выберите комплект и повторите.',422);
        }
        $bytes=filesize($path);
        if ($bytes===false || $bytes<=0 || $bytes>MANUAL_INVOICE_FILE_LIMIT || ($size+=$bytes)>MANUAL_INVOICE_TOTAL_LIMIT) {
            throw new ApiError('manual_upload_size','Допустимо до 12 МБ на файл и до 24 МБ на весь комплект.',413);
        }
        $name=mb_substr(trim((string)preg_replace('~[/\\\\<>:"|?*\x00-\x1f]+~u','_',$name),'. '),0,145);
        $extension=strtolower(pathinfo($name,PATHINFO_EXTENSION));
        $mime=(new finfo(FILEINFO_MIME_TYPE))->file($path);
        $allowed=match ($extension) {
            'pdf'=>$mime==='application/pdf',
            'xlsx'=>in_array($mime,['application/zip','application/vnd.openxmlformats-officedocument.spreadsheetml.sheet'],true),
            'xml'=>in_array($mime,['text/xml','application/xml','text/plain'],true),
            default=>false,
        };
        if (!$allowed) throw new ApiError('manual_upload_format','Поддерживаются счёт и закрывающие документы в PDF или XML, а также реестр в PDF или XLSX.',422);
        $digest=hash_file('sha256',$path);
        if ($digest===false) throw new RuntimeException('Manual invoice digest');
        $files[$digest]=['name'=>$name,'path'=>$path,'sha256'=>$digest,'extension'=>$extension];
    }
    return $files;
}

function manual_invoice_read_files(array $files,int $deadline): array {
    $documents=[];
    foreach ($files as $digest=>$file) {
        $path=$file['path'];
        $extension=$file['extension'];
        $fileEvidence=['file'=>$digest,'page'=>null,'identity'=>$digest];
        if ($extension==='pdf') {
            $found=false;
            foreach (manual_invoice_pdf_pages($path,$deadline) as $page=>$text) {
                $facts=manual_invoice_page_document($text);
                if ($facts===null) continue;
                $found=true;
                $documents[]=$facts+['file'=>$digest,'page'=>$page,'identity'=>$digest.':'.$page];
            }
            if ($found) continue;
        } else {
            $data=file_get_contents($path);
            if (!is_string($data)) throw new RuntimeException('Manual invoice file read');
            if ($extension==='xlsx') {
                $truncated=false;
                try { $sheets=diadoc_invoice_presentation_xlsx($data,$truncated); }
                catch (RuntimeException) { $sheets=[]; }
                require_once __DIR__.'/WorkspaceDiadocInvoiceCatalog.php';
                $reading=$truncated ? null : manual_invoice_xlsx_reading($sheets);
                $workbook=diadoc_invoice_trip_workbook($sheets,$truncated);
                if ($reading!==null || ($workbook['complete'] && $workbook['pairs'])) {
                    $documents[]=['kind'=>'register','reading'=>$reading]+$fileEvidence;
                    continue;
                }
            } elseif (strlen($data)<=DIADOC_PRESENTATION_XML_BYTES && ($facts=manual_invoice_xml_document($data))!==null) {
                $documents[]=$facts+$fileEvidence;
                continue;
            }
        }
        throw new ApiError('manual_document_unknown','Не удалось распознать тип документа и данные одного из файлов.',422);
    }
    return manual_invoice_package_evidence($documents);
}

function manual_invoice_archive(array $package,array $files,string $message,string $version): string {
    $path=diadoc_archive_path(MANUAL_INVOICE_BOX,$message,$version);
    $root=dirname($path);
    if (!is_dir($root) && !@mkdir($root,0700,true) && !is_dir($root)) throw new RuntimeException('Manual invoice archive directory');
    $temp=tempnam($root,'incoming-');
    if ($temp===false) throw new RuntimeException('Manual invoice archive staging');
    $zip=new ZipArchive();
    if ($zip->open($temp,ZipArchive::OVERWRITE)!==true) {
        unlink($temp);
        throw new RuntimeException('Manual invoice archive open');
    }
    try {
        $entities=[];
        $invoice=$package['invoice'];
        $rootFile=$invoice['file'];
        $all=[$invoice,...$package['closing']];
        if ($package['register']!==null) $all[]=$package['register'];
        $seen=[];
        foreach ($all as $evidence) {
            $digest=$evidence['file'];
            if (isset($seen[$digest]) && $evidence['kind']!=='register') continue;
            $file=$files[$digest];
            $type=$evidence['kind'];
            $name=$type==='register' ? 'Реестр.'.$file['extension'] : $file['name'];
            $primary=$entities===[];
            $entity=['EntityId'=>$primary ? $message : substr(hash('sha256',$digest."\0".$type),0,32),
                'EntityType'=>'Attachment','AttachmentType'=>'Nonformalized','FileName'=>$name,'LocalFileSha256'=>$digest];
            if (!$primary) $entity['ParentEntityId']=$message;
            if (!$zip->addFile($file['path'],sprintf('%03d-',count($entities)+1).$name)) {
                throw new RuntimeException('Manual invoice archive entry');
            }
            $entities[]=$entity;
            $seen[$digest]=true;
        }
        if (!isset($seen[$rootFile]) || count($seen)!==count($files)) {
            throw new ApiError('manual_file_unrelated','В комплекте есть файл, который не удалось связать со счётом.',422);
        }
        if (!$zip->addFromString('diadoc-message.json',wjson(['LocalUpload'=>true,'Entities'=>$entities]))
            || !$zip->close() || !rename($temp,$path)) throw new RuntimeException('Manual invoice archive publish');
        chmod($path,0600);
        return $path;
    } catch (Throwable $error) {
        try { $zip->close(); } catch (ValueError) {}
        if (is_file($temp)) unlink($temp);
        throw $error;
    }
}

function manual_invoice_archive_entries(string $path): array {
    $zip=new ZipArchive();
    if ($zip->open($path,ZipArchive::RDONLY)!==true) throw new RuntimeException('Manual invoice archive read');
    try {
        $manifest=$zip->getFromName('diadoc-message.json',2_000_000);
        if (!is_string($manifest)) throw new RuntimeException('Manual invoice archive manifest');
        $entries=[];
        foreach (json_decode($manifest,true,32,JSON_THROW_ON_ERROR)['Entities'] as $index=>$entity) {
            $entries[$entity['LocalFileSha256']]??=['name'=>$entity['FileName'],
                'member'=>sprintf('%03d-',$index+1).$entity['FileName']];
        }
        return $entries;
    } finally { $zip->close(); }
}

function manual_invoice_classification(array $invoice): string {
    require_once __DIR__.'/WorkspaceDiadocInvoiceCatalog.php';
    [$carriers,$terminals]=diadoc_invoice_catalog_directories();
    $inn=$invoice['sellerInn'];
    $carrier=isset($carriers[1][$inn]);
    $terminal=isset($terminals[$inn]);
    if ($carrier===$terminal) return 'unclassified';
    return $carrier ? 'carriers' : 'terminals';
}

function manual_invoice_prime_reading(int $id,string $category): bool {
    if (!in_array($category,['carriers','terminals'],true)) return false;
    try {
        $row=wquery(diadoc_invoice_catalog_query(point:true).' AND d.id=? AND d.box_id=?',[$id,MANUAL_INVOICE_BOX])->fetch();
        if (!$row) return false;
        $deadline=hrtime(true)+7_000_000_000;
        $source=diadoc_invoice_trip_source($row,[]);
        $reading=$category==='terminals'
            ? diadoc_terminal_service_reading($id,diadoc_invoice_catalog_directories(),$deadline)
            : diadoc_invoice_trip_extract($row,$source,$row['seller_inn'],$deadline,$source==='invoice');
        if ($reading===null || hrtime(true)>=$deadline || empty($reading['services'])) return false;
        diadoc_invoice_trip_store_reading($id,$row,$source,DIADOC_INVOICE_TRIP_READING_VERSION,wjson($reading));
        return true;
    } catch (Throwable $error) {
        diadoc_invoice_trip_log_failure($error,$id);
        return false;
    }
}

function manual_invoice_save(array $package,array $files,int $actor): array {
    $invoice=$package['invoice'];
    if (!manual_invoice_own_organization($invoice)) {
        throw new ApiError('manual_invoice_organization','Покупателя не удалось подтвердить среди наших организаций. Проверьте реквизиты счёта.',422);
    }
    if (!empty($package['register']['reading'])) $invoice['registerReading']=$package['register']['reading'];
    $key=manual_invoice_identity($invoice);
    if (manual_invoice_remote_duplicate($invoice)!==null) {
        throw new ApiError('manual_invoice_duplicate','Этот счёт уже получен через Диадок.',409);
    }
    $message=bin2hex(random_bytes(16));
    $digests=array_keys($files);
    sort($digests);
    $version=hash('sha256',wjson($digests));
    $archive=manual_invoice_archive($package,$files,$message,$version);
    try {
        $archiveEntries=manual_invoice_archive_entries($archive);
        $package['closing']=array_map(static function (array $doc) use ($archive,$archiveEntries): array {
            $entry=$archiveEntries[$doc['file']];
            $relative=substr($archive,strlen(private_dir())+1);
            return $doc+['sha256'=>$doc['file'],'locator'=>['path'=>$relative,'name'=>$entry['name'],
                'member'=>$entry['member'],'page'=>$doc['page']]];
        },$package['closing']);
        $classification=manual_invoice_classification($invoice);
        $saved=workspace_transaction(static function() use ($invoice,$package,$key,$message,$version,$actor,$classification): array {
            $title='Счёт № '.$invoice['number'].' от '.implode('.',array_reverse(explode('-',$invoice['date'])));
            $payload=['Title'=>$title,'DocumentDate'=>$invoice['date'],'LocalUpload'=>true,'InitialDocumentIds'=>[],
                'ProformaInvoiceMetadata'=>['Total'=>sprintf('%d.%02d',intdiv($invoice['totalMinor'],100),$invoice['totalMinor']%100),
                    'BuyerInn'=>$invoice['buyerInn'],'SellerInn'=>$invoice['sellerInn']]];
            if (($invoice['currencyRubles']??null)===true) $payload['ProformaInvoiceMetadata']['Currency']='RUB';
            wquery('INSERT INTO diadoc_messages (box_id,message_id,archive_version,pending) VALUES (?,?,?,0)',
                [MANUAL_INVOICE_BOX,$message,$version]);
            wquery("INSERT INTO diadoc_documents (box_id,message_id,entity_id,document_type,type_label,document_date,
                document_number,document_direction,payload,fingerprint) VALUES (?,?,?,'Nonformalized','Загружен файлом',?,?,'Inbound',?,?)",
                [MANUAL_INVOICE_BOX,$message,$message,$invoice['date'],$invoice['number'],wjson($payload),$version]);
            $id=(int)workspace_db()->lastInsertId();
            wquery('INSERT INTO incoming_invoice_manual_packages (document_id,invoice_key,buyer_inn,uploaded_by,invoice_facts,closing_documents)
                VALUES (?,?,?,?,?,?)',[$id,$key,$invoice['buyerInn'],$actor,wjson($invoice),wjson($package['closing'])]);
            try {
                foreach ($package['closing'] as $closing) {
                    wquery('INSERT INTO incoming_invoice_manual_closings (closing_key,document_id) VALUES (?,?)',
                        [manual_invoice_closing_key($closing),$id]);
                }
            } catch (PDOException $error) {
                if (($error->errorInfo[1]??null)===1062) {
                    throw new ApiError('manual_closing_duplicate','Этот УПД или акт уже связан с другим счётом. Проверьте комплект.',409);
                }
                throw $error;
            }
            $flags=DIADOC_REGISTER_PACKAGE_CHECKED | ($package['register']!==null ? DIADOC_REGISTER_IN_PACKAGE : 0);
            if ($invoice['needsRegister']) $flags|=DIADOC_REGISTER_REQUESTED;
            diadoc_original_invoice_store(['id'=>$id,'box_id'=>MANUAL_INVOICE_BOX,'message_id'=>$message,'archive_version'=>$version],
                ['is_invoice'=>true,'seller_inn'=>$invoice['sellerInn'],'seller_conflict'=>false,'invoice_title'=>$title,
                    'retry'=>false,'register_flags'=>$flags]);
            workspace_audit(['label'=>'Входящий счёт','category'=>'diadoc-invoices','action'=>'incoming-invoice-upload',
                'after'=>['documentId'=>$id,'source'=>'manual','classification'=>$classification]]);
            return ['id'=>$id,'bucket'=>$classification];
        },true);
    } catch (Throwable $error) {
        if (is_file($archive)) unlink($archive);
        if ($error instanceof PDOException && ($error->errorInfo[1]??null)===1062) {
            throw new ApiError('manual_invoice_duplicate','Такой комплект уже загружен.',409);
        }
        throw $error;
    }
    $saved['readingReady']=manual_invoice_prime_reading($saved['id'],$saved['bucket']);
    return $saved;
}

function manual_invoice_upload_endpoint(): never {
    if (($_SERVER['REQUEST_METHOD']??null)!=='POST') throw new ApiError('method','Метод не поддерживается.',405);
    if (!hash_equals(csrf_token(),$_SERVER['HTTP_X_CSRF_TOKEN']??'')) throw new ApiError('csrf','Сеанс Витрины изменился.',403);
    if (!manual_invoice_upload_allowed()) throw new ApiError('forbidden','Загрузка входящих счетов недоступна.',403);
    $table=workspace_table('vyvoz');
    workspace_require('table',(string)$table['id'],'view',$table['id']);
    $actor=(int)workspace_current_user()['id'];
    if (!manual_invoice_storage_ready()) throw new ApiError('manual_invoice_storage','Загрузка входящих счетов временно недоступна.',503);
    $files=manual_invoice_receive_files($_FILES['files']??[]);
    $package=manual_invoice_read_files($files,hrtime(true)+65_000_000_000);
    $saved=manual_invoice_save($package,$files,$actor);
    json_response(['invoice'=>$saved,'message'=>'Комплект загружен и доступен администратору для проверки.'],201);
}
