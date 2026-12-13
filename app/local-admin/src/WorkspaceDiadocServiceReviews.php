<?php
declare(strict_types=1);

function diadoc_invoice_service_reviews(array $ids): array {
    if (!$ids) return [];
    return array_column(wquery('SELECT invoice_id,invoice_archive_version,register_version,evidence
        FROM diadoc_invoice_service_reviews WHERE invoice_id IN ('.implode(',',array_fill(0,count($ids),'?')).')',
        $ids)->fetchAll(),null,'invoice_id');
}

function diadoc_invoice_service_display(array $invoice,array $registers,array $reading,?array $review): array {
    $registerVersion=count($registers)===1 ? $registers[0]['archive_version'] : null;
    if ($registerVersion===null && ((int)($invoice['register_flags']??0)&DIADOC_REGISTER_IN_PACKAGE)) {
        $registerVersion=$invoice['archive_version'];
    }
    if ($review!==null && $review['invoice_archive_version']===$invoice['archive_version']
        && ($review['register_version']===$registerVersion
            || ($registerVersion===null && $review['register_version']===$invoice['archive_version']))) {
        $evidence=json_decode($review['evidence'],true,64,JSON_THROW_ON_ERROR);
        $reading['services']=$evidence['lines'];
        $reading['serviceReview']=$evidence['status'];
        $reading['serviceReviewNote']=$evidence['note'];
        $reading['serviceInvoiceTotal']=$evidence['totalMinor'];
    }
    if (!empty($invoice['revoked']) || ($reading['serviceReview']??'')==='revoked') {
        $reading['serviceReview']='revoked';
        foreach ($reading['services']??[] as $index=>$service) {
            $reading['services'][$index]['fields']=[];
            $reading['services'][$index]['type']='review';
        }
    }
    return $reading;
}

function diadoc_invoice_service_review_store(array $invoice,?array $register,array $review): bool {
    $hash=hash('sha256',wjson($review));
    return wquery('INSERT INTO diadoc_invoice_service_reviews (invoice_id,invoice_archive_version,register_version,evidence,input_hash,reviewed_at)
        VALUES (?,?,?,?,?,UTC_TIMESTAMP(6)) AS proposed ON DUPLICATE KEY UPDATE
        reviewed_at=IF(diadoc_invoice_service_reviews.input_hash=proposed.input_hash
            AND diadoc_invoice_service_reviews.invoice_archive_version=proposed.invoice_archive_version
            AND (diadoc_invoice_service_reviews.register_version<=>proposed.register_version),
            diadoc_invoice_service_reviews.reviewed_at,proposed.reviewed_at),
        invoice_archive_version=proposed.invoice_archive_version,register_version=proposed.register_version,
        evidence=proposed.evidence,input_hash=proposed.input_hash',
        [(int)$invoice['id'],$invoice['archive_version'],$register['archive_version']??null,wjson($review),$hash])->rowCount()!==0;
}
