<?php
declare(strict_types=1);

function diadoc_invoice_service_reviews(array $ids): array {
    if (!$ids) return [];
    return array_column(wquery('SELECT invoice_id,invoice_archive_version,register_source,evidence
        FROM diadoc_invoice_service_reviews WHERE invoice_id IN ('.implode(',',array_fill(0,count($ids),'?')).')',
        $ids)->fetchAll(),null,'invoice_id');
}

function diadoc_invoice_service_register_source(array $register): string {
    return $register['box_id'].':'.$register['message_id'].':'.$register['archive_version'].':'.$register['archive_member'];
}

function diadoc_invoice_service_display(array $invoice,array $registers,array $reading,?array $review): array {
    $registerSource=count($registers)===1 ? diadoc_invoice_service_register_source($registers[0]) : null;
    $ownPackage=isset($invoice['box_id'],$invoice['message_id'])
        ? $invoice['box_id'].':'.$invoice['message_id'].':'.$invoice['archive_version'].':' : '';
    if ($review!==null && count($registers)<2 && $review['invoice_archive_version']===$invoice['archive_version']
        && ($review['register_source']===$registerSource || ($registerSource===null && $ownPackage!==''
            && is_string($review['register_source']) && str_starts_with($review['register_source'],$ownPackage)))) {
        $evidence=json_decode($review['evidence'],true,64,JSON_THROW_ON_ERROR);
        $reading['services']=$evidence['lines'];
        $reading['serviceReview']=$evidence['status'];
        $reading['serviceReviewNote']=$evidence['note'];
        $reading['serviceInvoiceTotal']=$evidence['totalMinor'];
        if (($registers[0]['register_scope']??null)==='verified_pdf' && isset($evidence['registerDocumentId'],$registers[0]['id'])
            && (int)$evidence['registerDocumentId']===(int)$registers[0]['id']) {
            foreach ($reading['services'] as &$line) $line['sourceKind']='register';
            unset($line);
            $reading['state']='ready';
            $reading['source']='register';
            $reading['pairs']=diadoc_invoice_trip_pairs($evidence['lines']);
            $reading['undated']=[];
            $reading['missing']=0;
            $reading['registerTotalChecked']=true;
            unset($reading['carrierRates'],$reading['amountSource']);
        }
    }
    if (!empty($invoice['revoked']) || ($reading['serviceReview']??'')==='revoked') {
        $reading['serviceReview']='revoked';
        foreach ($reading['services']??[] as $index=>$service) {
            $reading['services'][$index]['fields']=[];
            unset($reading['services'][$index]['fieldLabel']);
            $reading['services'][$index]['type']='review';
        }
    }
    return $reading;
}

function diadoc_invoice_service_review_store(array $invoice,?array $register,array $review): bool {
    $hash=hash('sha256',wjson($review));
    return wquery('INSERT INTO diadoc_invoice_service_reviews (invoice_id,invoice_archive_version,register_source,evidence,input_hash,reviewed_at)
        VALUES (?,?,?,?,?,UTC_TIMESTAMP(6)) AS proposed ON DUPLICATE KEY UPDATE
        reviewed_at=IF(diadoc_invoice_service_reviews.input_hash=proposed.input_hash
            AND diadoc_invoice_service_reviews.invoice_archive_version=proposed.invoice_archive_version
            AND (diadoc_invoice_service_reviews.register_source<=>proposed.register_source),
            diadoc_invoice_service_reviews.reviewed_at,proposed.reviewed_at),
        invoice_archive_version=proposed.invoice_archive_version,register_source=proposed.register_source,
        evidence=proposed.evidence,input_hash=proposed.input_hash',
        [(int)$invoice['id'],$invoice['archive_version'],$register===null ? null : diadoc_invoice_service_register_source($register),
            wjson($review),$hash])->rowCount()!==0;
}
