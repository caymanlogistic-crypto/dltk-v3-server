<?php
declare(strict_types=1);

function trip_billing_print_reference(string $entity,mixed $value,?string $fields=null,bool $allowArchived=false): array {
    $ref=onec_data_guid($value);
    if ($ref===null) throw new ApiError('billing_pdf','Для печати не заполнены реквизиты в 1С.',409);
    $query=['$format'=>'json'];
    if ($fields!==null) $query['$select']=$fields;
    $url=trip_billing_onec_route()['mode']['url'].rawurlencode($entity)."(guid'$ref')?".http_build_query($query,'','&',PHP_QUERY_RFC3986);
    $response=trip_billing_onec_request('GET',$url);
    $row=$response['data'];
    if ($response['http']!==200 || ($row['Ref_Key']??null)!==$ref || (!$allowArchived && !empty($row['DeletionMark']))) {
        throw new ApiError('billing_pdf','Реквизиты для печати счёта недоступны в 1С.',409);
    }
    return $row;
}

function trip_billing_print_party(array $row,bool $seller): array {
    // Predefined contact types verified by name in Catalog_ВидыКонтактнойИнформации.
    $legalAddress=$seller ? '53f3fed7-8472-11e4-9ef0-3085a93ddca2' : INTEGRATION_ONEC_COUNTERPARTY_LEGAL_ADDRESS;
    $contacts=array_column($row['КонтактнаяИнформация']??[],'Представление','Вид_Key');
    $name=match ($row['ВариантНаименованияДляПечатныхФорм']??'') {
        'СокращенноеНаименование'=>$row['НаименованиеСокращенное']??'',
        'ПолноеНаименование'=>$row['НаименованиеПолное']??'',
        default=>$seller ? '' : ($row['НаименованиеПолное']??''),
    };
    $name=trim($name) ?: trim($row['Description']??'');
    $address=trim($contacts[$legalAddress]??'');
    $inn=trim($row['ИНН']??'');
    if ($name==='' || $inn==='' || ($seller && $address==='')) {
        throw new ApiError('billing_pdf','В 1С не заполнены наименование, ИНН или адрес организации для печати.',409);
    }
    return ['name'=>$name,'inn'=>$inn,'kpp'=>trim($row['КПП']??''),'address'=>$address,
        'phone'=>$seller ? trim($contacts['53f3fed2-8472-11e4-9ef0-3085a93ddca2']??'') : ''];
}

function trip_billing_print_signers(array $invoice): array {
    $roles=['Руководитель'=>'Руководитель_Key','ГлавныйБухгалтер'=>'ГлавныйБухгалтер_Key'];
    $people=[];
    foreach ($roles as $role=>$field) {
        $ref=onec_data_guid($invoice[$field]??null);
        if ($ref!==null) $people[$role]=$ref;
    }
    if (count($people)!==count($roles)) {
        $fallback=[];
        for ($skip=0;$skip<500 && count($fallback+$people)<count($roles);$skip+=100) {
            $query=['$format'=>'json','$orderby'=>'Period desc','$top'=>100,'$skip'=>$skip,
                '$select'=>'Period,СтруктурнаяЕдиница,СтруктурнаяЕдиница_Type,ОтветственноеЛицо,ФизическоеЛицо_Key'];
            $url=trip_billing_onec_route()['mode']['url'].rawurlencode('InformationRegister_ОтветственныеЛицаОрганизаций')
                .'?'.http_build_query($query,'','&',PHP_QUERY_RFC3986);
            $response=trip_billing_onec_request('GET',$url);
            $rows=$response['data']['value']??null;
            if ($response['http']!==200 || !is_array($rows)) {
                throw new ApiError('billing_pdf','Не удалось получить ответственных за счёт из 1С.',409);
            }
            foreach ($rows as $record) {
                $role=$record['ОтветственноеЛицо']??'';
                if (!isset($roles[$role]) || array_key_exists($role,$fallback)
                    || ($record['СтруктурнаяЕдиница_Type']??null)!=='StandardODATA.Catalog_Организации'
                    || ($record['СтруктурнаяЕдиница']??null)!==$invoice['Организация_Key']
                    || substr($record['Period']??'',0,10)>substr($invoice['Date'],0,10)) continue;
                $fallback[$role]=onec_data_guid($record['ФизическоеЛицо_Key']??null);
            }
            if (count($rows)<100) break;
        }
        $people+=$fallback;
    }
    return array_map(static function (string $role) use ($people): string {
        if (!isset($people[$role])) return '';
        // The invoice or the effective 1C appointment is the identity source, even if its old person card is archived.
        $person=trip_billing_print_reference('Catalog_ФизическиеЛица',$people[$role],
            'Ref_Key,DeletionMark,Фамилия,Имя,Отчество,Инициалы',true);
        $name=trim($person['Фамилия']??'');
        foreach (['Имя','Отчество'] as $field) {
            $part=mb_substr(trim($person[$field]??''),0,1);
            if ($part!=='') $name.=' '.$part.'.';
        }
        return trim($name) ?: trim($person['Инициалы']??'');
    },array_keys($roles));
}

function trip_billing_print_data(array $record): array {
    $details=trip_billing_details($record);
    trip_billing_require_source($details);
    $ref=$record['onec_id'];
    $response=trip_billing_onec_request('GET',trip_billing_onec_url($ref));
    $invoice=$response['data'];
    if ($response['http']!==200 || !is_array($details['demoPayload']??null)
        || ($invoice['Posted']??null)!==false || !trip_billing_demo_onec_matches($invoice,$details['demoPayload'])
        || ($invoice['Number']??null)!==$record['onec_number'] || !empty($invoice['DeletionMark'])) {
        throw new ApiError('billing_pdf','1С не подтвердила реквизиты и строки исходного счёта для печати.',409);
    }
    $number=preg_match('/^00БП-0*([1-9][0-9]*)$/uD',$invoice['Number'],$match) ? $match[1] : $invoice['Number'];
    $currency=trip_billing_print_reference(INTEGRATION_ONEC_RESOURCES['currencies'][0],$invoice['ВалютаДокумента_Key']);
    if (($currency['Code']??null)!=='643') {
        throw new ApiError('billing_pdf','Эта печатная форма поддерживает счета в рублях.',409);
    }
    $seller=trip_billing_print_reference(INTEGRATION_ONEC_RESOURCES['organizations'][0],$invoice['Организация_Key']);
    $buyer=trip_billing_print_reference(INTEGRATION_ONEC_RESOURCES['counterparties'][0],$invoice['Контрагент_Key']);
    $buyerPrint=trip_billing_print_party($buyer,false);
    foreach (['inn','kpp'] as $field) {
        if ($buyerPrint[$field]!==($details['buyerDetails'][$field]??'')) {
            throw new ApiError('billing_pdf','ИНН или КПП покупателя изменились в 1С. Сверьте исходный счёт.',409);
        }
    }
    $account=trip_billing_print_reference(INTEGRATION_ONEC_RESOURCES['bankAccounts'][0],$seller['ОсновнойБанковскийСчет_Key']??null);
    $bank=trip_billing_print_reference('Catalog_Банки',$account['Банк_Key']??null);
    $payment=['name'=>trim(($bank['Description']??'').' '.($bank['Город']??'')),
        'recipient'=>trim($seller['НаименованиеПолное']??''),'bik'=>trim($bank['Code']??''),'correspondent'=>trim($bank['КоррСчет']??''),'account'=>trim($account['НомерСчета']??'')];
    if (($account['Owner']??null)!==$seller['Ref_Key'] || !preg_match('/^\d{9}$/D',$payment['bik'])
        || !preg_match('/^\d{20}$/D',$payment['correspondent']) || !preg_match('/^\d{20}$/D',$payment['account'])) {
        throw new ApiError('billing_pdf','Проверьте банковские реквизиты поставщика в 1С.',409);
    }
    [$director,$accountant]=trip_billing_print_signers($invoice);
    $lines=$taxes=[];
    $net=0;
    foreach ($invoice['Товары'] as $index=>$row) {
        $line=$details['lines'][$index];
        $amount=workspace_trip_amount_minor($row['Сумма']);
        $vat=$line['vat'];
        $vatAmount=workspace_trip_amount_minor($row['СуммаНДС']);
        $taxes[$vat]=($taxes[$vat]??0)+$vatAmount;
        $net+=$amount;
        $lines[]=['text'=>$row['Содержание'],'quantity'=>$line['quantity'],
            'unit'=>client_invoice_service_unit($line['unit']??null,$line['code']??null),
            'price'=>workspace_trip_amount_minor($row['Цена']),'net'=>$amount,'vatRate'=>$vat,'vat'=>$vatAmount];
    }
    $gross=workspace_trip_amount_minor($invoice['СуммаДокумента']);
    if ($net+array_sum($taxes)!==$gross) throw new ApiError('billing_pdf','Строки и итог счёта в 1С расходятся.',409);
    return ['number'=>$number,'date'=>$invoice['Date'],'bank'=>$payment,
        'seller'=>trip_billing_print_party($seller,true),'buyer'=>$buyerPrint,'director'=>$director,'accountant'=>$accountant,
        'lines'=>$lines,'net'=>$net,'taxes'=>(object)$taxes,'gross'=>$gross];
}

function trip_billing_training_pdf_ready(array $record,array $details): bool {
    return trip_billing_fixture_enabled() && $record['onec_status']==='saved' && $record['diadoc_status']==='saved'
        && empty($details['rollback']) && str_starts_with($record['onec_number']??'','QA-')
        && str_starts_with($record['onec_id']??'','QA-ONEC-') && str_starts_with($record['diadoc_id']??'','QA-DIADOC-');
}

function trip_billing_training_pdf(array $record): array {
    $details=trip_billing_details($record);
    if (!trip_billing_training_pdf_ready($record,$details)) {
        throw new ApiError('not_found','Учебный PDF этого счёта недоступен.',404);
    }
    $emptyParty=['inn'=>'','kpp'=>'','address'=>'','phone'=>''];
    $number=$record['onec_number'];
    $pdf=trip_billing_print_render(['training'=>true,'number'=>$number,'date'=>$details['invoiceDate']??$record['created_at'],
        'seller'=>['name'=>$details['sellerLabel']]+$emptyParty,
        'buyer'=>array_intersect_key($details['buyerDetails'],array_flip(['name','inn','kpp']))+$emptyParty,
        'director'=>'','accountant'=>'']+trip_billing_local_print_lines($details));
    if (!str_starts_with($pdf,'%PDF-') || strlen($pdf)>8000000 || !str_contains(substr($pdf,-1024),'%%EOF')) {
        throw new ApiError('billing_pdf','Не удалось сформировать учебный PDF счёта.',503);
    }
    return ['Учебный счёт '.$number.'.pdf',$pdf];
}

function trip_billing_local_print_lines(array $details): array {
    $lines=$taxes=[];
    $net=0;
    foreach ($details['lines'] as $line) {
        $totals=client_invoice_totals([$line]);
        if ($totals===null) throw new ApiError('billing_pdf','Для печати не заполнены суммы счёта.',409);
        $amount=workspace_trip_amount_minor($totals['net']);
        $vat=$line['vat'];
        $vatAmount=workspace_trip_amount_minor($totals['vat']);
        $taxes[$vat]=($taxes[$vat]??0)+$vatAmount;
        $net+=$amount;
        $lines[]=['text'=>$line['text'],'quantity'=>$line['quantity'],'unit'=>$line['unit'],
            'price'=>workspace_trip_amount_minor($line['price']),'net'=>$amount,'vatRate'=>$vat,'vat'=>$vatAmount];
    }
    return ['lines'=>$lines,'net'=>$net,'taxes'=>(object)$taxes,'gross'=>$net+array_sum($taxes)];
}

function trip_billing_print_render(array $invoice,bool $pair=false): string {
    $config=runtime_config();
    $python=$config['TRIP_BILLING_PDF_PYTHON']??'';
    $regular=$config['TRIP_BILLING_PDF_FONT']??'';
    $bold=$config['TRIP_BILLING_PDF_FONT_BOLD']??'';
    if (!is_file($python) || !is_readable($regular) || !is_readable($bold)) {
        throw new ApiError('billing_pdf','На стенде не настроено формирование PDF счёта.',503);
    }
    $input=tmpfile();
    $output=tmpfile();
    $errors=tmpfile();
    if ($input===false || $output===false || $errors===false) throw new RuntimeException('Cannot open invoice PDF streams');
    try {
        $json=json_encode($invoice,JSON_UNESCAPED_UNICODE|JSON_THROW_ON_ERROR);
        if (fwrite($input,$json)!==strlen($json)) throw new RuntimeException('Cannot write invoice PDF data');
        rewind($input);
        $command=[$python,dirname(__DIR__).'/tools/render_trip_invoice.py',$regular,$bold];
        if ($pair) $command[]='--draft-pair';
        $process=proc_open($command,
            [$input,$output,$errors],$pipes,null,null,['bypass_shell'=>true]);
        if (!is_resource($process) || proc_close($process)!==0) {
            throw new ApiError('billing_pdf','Не удалось сформировать PDF счёта.',503);
        }
        rewind($output);
        return stream_get_contents($output,$pair ? 12000001 : 8000001);
    } finally { fclose($input); fclose($output); fclose($errors); }
}
