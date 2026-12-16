<?php
declare(strict_types=1);

const DIADOC_COMMERCEML_NAMESPACE='urn:1C.ru:commerceml_2';

function diadoc_commerceml_invoice(DOMDocument $xml): ?DOMElement {
    $root=$xml->documentElement;
    if ($xml->doctype || !$root || $root->localName!=='КоммерческаяИнформация'
        || $root->namespaceURI!==DIADOC_COMMERCEML_NAMESPACE) return null;
    $xpath=diadoc_commerceml_xpath($xml);
    $documents=$xpath->query('c:Документ',$root);
    $invoice=$documents->length===1 ? $documents->item(0) : null;
    if (!$invoice instanceof DOMElement) return null;
    $operation=mb_strtolower(str_replace('ё','е',diadoc_commerceml_value($xpath,'c:ХозОперация',$invoice)));
    return $operation==='счет на оплату' ? $invoice : null;
}

function diadoc_commerceml_xpath(DOMDocument $xml): DOMXPath {
    $xpath=new DOMXPath($xml);
    $xpath->registerNamespace('c',DIADOC_COMMERCEML_NAMESPACE);
    return $xpath;
}

function diadoc_commerceml_value(DOMXPath $xpath,string $path,DOMNode $element): string {
    $nodes=$xpath->query($path,$element);
    return $nodes->length===1 ? trim($nodes->item(0)->textContent) : '';
}

function diadoc_commerceml_invoice_reference(DOMElement $invoice): ?array {
    $xpath=diadoc_commerceml_xpath($invoice->ownerDocument);
    $number=diadoc_commerceml_value($xpath,'c:Номер',$invoice);
    $date=diadoc_commerceml_value($xpath,'c:Дата',$invoice);
    if (!preg_match('~^[\p{L}\d][\p{L}\d./-]{0,79}$~uD',$number)
        || !preg_match('/^(\d{4})-(\d{2})-(\d{2})$/D',$date,$parts)
        || !checkdate((int)$parts[2],(int)$parts[3],(int)$parts[1])) return null;
    return ['number'=>mb_strtoupper($number),'date'=>$date];
}

function diadoc_commerceml_party_inns(DOMElement $invoice,string $role): array {
    $xpath=diadoc_commerceml_xpath($invoice->ownerDocument);
    $result=[];
    foreach ($xpath->query('c:Контрагенты/c:Контрагент[c:Роль="'.$role.'"]/c:ИНН',$invoice) as $node) {
        $inn=diadoc_original_invoice_inn($node->textContent);
        if ($inn!==null) $result[$inn]=$inn;
    }
    return array_values($result);
}

function diadoc_commerceml_invoice_items(DOMElement $invoice): array {
    $xpath=diadoc_commerceml_xpath($invoice->ownerDocument);
    if (diadoc_rate_currency_value(diadoc_commerceml_value($xpath,'c:Валюта',$invoice))!==true) return [];
    foreach ($xpath->query('.//c:Налог | .//c:Скидка | .//c:ДопРасход',$invoice) as $addition) {
        $included=mb_strtolower(diadoc_commerceml_value($xpath,'c:УчтеноВСумме',$addition));
        if (!in_array($included,['true','1'],true)
            && diadoc_invoice_register_minor(diadoc_commerceml_value($xpath,'c:Сумма',$addition))!==0) return [];
    }
    $total=diadoc_invoice_register_minor(diadoc_commerceml_value($xpath,'c:Сумма',$invoice));
    $positions=$xpath->query('c:Товары/c:Товар',$invoice);
    if ($total===null || $positions->length>DIADOC_PRESENTATION_ROW_LIMIT) return [];
    $items=[];
    foreach ($positions as $position) {
        $name=diadoc_commerceml_value($xpath,'c:Наименование',$position);
        $amount=diadoc_invoice_register_minor(diadoc_commerceml_value($xpath,'c:Сумма',$position));
        if ($name==='' || $amount===null) return [];
        $items[]=['label'=>$name,'amountMinor'=>$amount,
            'quantity'=>diadoc_commerceml_value($xpath,'c:Количество',$position),
            'unitPrice'=>diadoc_commerceml_value($xpath,'c:ЦенаЗаЕдиницу',$position)];
    }
    return array_sum(array_column($items,'amountMinor'))===$total ? $items : [];
}
