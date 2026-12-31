<?php
declare(strict_types=1);

require_once __DIR__.'/WorkspaceDiadocCarrierServices.php';
require_once __DIR__.'/WorkspaceCarrierRegisterReconciliation.php';

function trip_billing_history_service(string $label): ?string {
    return match (true) {
        (bool)preg_match('/^(?:организаци[яи]\h+)?авто(?:перевозк[аи]|доставк[аи])\b/iu',$label) => 'X',
        (bool)preg_match('/^терминальн(?:ая|ой)\h+обработк[аи]\b/iu',$label) => 'BK',
        (bool)preg_match('/^(?:сверхнормативное\h+)?хранение\h+контейнера\b/iu',$label) => 'BF',
        default => null,
    };
}

/** A date in a storage period, unloading instruction or payment term is not a loading date. */
function trip_billing_history_loading_date(string $text,string $service): ?string {
    // Detect date-like values more broadly than the formats accepted for matching below.
    $dateSeparator='\h*[-/.]\h*';
    $day='(?:\d{4}'.$dateSeparator.'\d{1,2}'.$dateSeparator.'\d{1,2}'
        .'|\d{1,2}'.$dateSeparator.'\d{1,2}'.$dateSeparator.'(?:\d{4}|\d{2}))(?!\d|[./]\h*\d)';
    $shortValue='(?:0?[1-9]|[12]\d|3[01])\.(?:0?[1-9]|1[0-2])(?!\d|\.\d)';
    $shortDay='(?<![\d.])'.$shortValue;
    $compactDate='\b(?:0[1-9]|[12]\d|3[01])(?:0[1-9]|1[0-2])(?:20)?\d{2}\b';
    $loading='(?:загрузки|погрузки|рейса)';
    $separator='[\h\v\p{P}\p{S}]*';
    $qualifier='(?:(?:в|на|с|от|до|по|между|к|перед|после|ориентировочно|предварительно|примерно|возможно|запланирован[ао]?)\b'.$separator.')*';
    $clock='(?:[01]?\d|2[0-3])(?:\h*:\h*[0-5]\d|\h+час(?:а|ов)?)\b';
    $calendarUnit='(?:день|дня|дней|днём|днем|дню|дни|недел[яиюеь]|месяц(?:а|е|у|ев)?|сут(?:ки|ок))';
    $relativePeriod='(?:(?:следующ|ближайш|будущ|текущ|прошл)\p{L}*|эт(?:от|ой|у|ом|их|и)|начал[еа]|конц[аеу]|середин[аеы])';
    $relativeDuration='(?:через|в[\h\v]+течение)[\h\v]+(?:(?:\d+|один|одну|два|две|три|несколько)[\h\v]+)?'
        .'(?:(?:ближайш|рабоч|календарн|банковск)\p{L}*[\h\v]+)?'.$calendarUnit;
    $calendarBoundary='(?:до|после|к|на)[\h\v]+(?:выходн(?:ые|ых|ым)|праздник(?:а|ов|ам|и)?)';
    $relative='(?:позавчера|вчера|сегодня|завтра|послезавтра|понедельник[ау]?|вторник[ау]?|сред[ауы]|четверг[ау]?|пятниц[ауы]|суббот[ауы]|воскресень[ея]'
        .'|'.$relativePeriod.'[\h\v]+'.$calendarUnit.'|'.$relativeDuration.'|'.$calendarBoundary.')\b';
    $month='(?:январ[ьяе]|феврал[ьяе]|март[ае]?|апрел[ьяе]|ма[йяе]|июн[ьяе]|июл[ьяе]|август[ае]?|сентябр[ьяе]|октябр[ьяе]|ноябр[ьяе]|декабр[ьяе]|янв|февр?|мар|апр|июн|июл|авг|сент?|окт|нояб?|дек)';
    $activity='(?:загрузк[ау]|погрузк[ау]|погр|загр)';
    $transport='(?:вывоз|вывоза|(?:авто)?перевозки|(?:авто)?доставки)';
    $timingLabel='\b(?:дат[аы]|время|интервал|окно|сроки?|период|график|день)\b';
    $labelValue='[\h\v:=-]+';
    $separateTiming=$timingLabel.$labelValue
        .'(?:(?:авто)?доставки|прибытия|выгрузки|разгрузки|оплаты|(?:транспортной[\h\v]+)?заявки'
        .'|заказа|договора|согласования|сч[её]та|накладной|акта)\b';
    $otherActivity='\b(?:выгрузка|разгрузка|прибытие|оплата)\b';
    $changeWord='\b(?:перенос(?:а|е|ом|ить|ится)?|перен[её]с(?:ён|ен|ли)[аоы]?)\b';
    $schedule='(?:'.$activity.'[\h\v]+и[\h\v]+(?:'.$activity.'|вывоз)|(?:интервал|диапазон|окно|период|сроки?|график)'
        .'[\h\v]+(?:по[\h\v]+)?(?:'.$loading.'|'.$transport.'))';
    $dayNumber='(?:0?[1-9]|[12]\d|3[01])';
    $dayToken='(?<![\d./:])'.$dayNumber;
    $namedSuffix='(?:[\p{Pd}\x{2212}](?:е|ое|го|й))?[\h\v]+'.$month.'\b';
    $namedDay=$dayToken.$namedSuffix;
    $slashSuffix='[\h\v]*/[\h\v]*(?:0?[1-9]|1[0-2])(?!\d)';
    $slashDay=$dayToken.$slashSuffix;
    $scheduleValue=$separator.$qualifier.'(?:'.$relative.'|'.$month.'\b|'.$day.'|(?!'.$clock.')'.$dayNumber.'(?!\d))';
    $marker='\b(?:дат[аы][\h\v]+'.$loading.'\b|'.$activity.'\b(?='.$scheduleValue.')'
        .'|(?:загрузка|погрузка)\h*:(?!'.$separator.$clock.'))';
    if (preg_match_all('~'.$marker.$separator.'('.$day.')?~iu',$text,$markers,PREG_SET_ORDER|PREG_UNMATCHED_AS_NULL)===false) return '';
    $dates=array_column($markers,1);
    $evidence=$text;
    if (array_filter($dates)) {
        // Remove the adjacent temporal value, not the rest of the clause, so later loading changes still count.
        $otherDay='(?:'.$day.'|'.$compactDate.'|'.$relative.'|'.$namedDay.'|'.$slashDay.'|'.$shortDay.')';
        $otherMoment='(?:'.$clock.$separator.$qualifier.')?'.$otherDay.'(?:'.$separator.$qualifier.$clock.')?';
        $otherPrefix=$separator.'(?:'.$changeWord.$separator.')?'.$qualifier;
        $otherRange=$separator.'(?:[\p{Pd}\x{2212}/]|\b(?:по|до|на|и|или|либо)\b)'.$separator.$qualifier.$otherMoment;
        $evidence=preg_replace('~('.$separateTiming.'|'.$otherActivity.')'.$otherPrefix.$otherMoment.'(?:'.$otherRange.')*~iu','$1 ',$text);
    }
    // Remove only the number after a reference or address label, so «от [дата]» remains visible.
    $house='(?:дом\b|д\.|корпус\b|корп\.|строение\b|стр\.)\h*';
    $reference='(?:(?:заказ|заявк[аиу]|договор|накладн[аяой]+|терминал[ае]?|склад[ае]?|площадк[аеу]|секци[яеи]|ворот[а]?)\h*№\h*'
        .'|(?:серия|номер\h+(?:заказа|заявки|договора|накладной|терминала))\h*(?:№\h*)?)';
    // Keep calendar evidence after the identifier, including abbreviated or compact dates.
    // A marked tight slash number or year-first slash number belongs to the reference.
    $tightSlashNumber='\d{1,4}(?:/\d{1,4}){2}';
    $yearFirstNumber='\d{4}\h*/\h*\d{1,2}\h*/\h*\d{1,2}(?!\d|\h*[/.-]\h*\d)';
    $calendarTail='(?:'.$day.'|'.$shortValue.'|'.$compactDate.'|'.$dayNumber.'(?:'.$namedSuffix.'|'.$slashSuffix.'))';
    $calendarConnector='(?:[/\.\p{Pd}\x{2212}]|\b(?:по|до|или|либо|и)\b)';
    $calendarContinuation=$separator.'(?:'.$calendarConnector.$separator.'(?:\d|'.$relative.'|'.$month.'\b)'
        .'|(?:е|ое|го|й|числ[оау]|'.$month.')\b|'.$relative.')';
    $number='(?:'.$tightSlashNumber.'|'.$yearFirstNumber.'|\d+(?:(?:\h*/\h*|[\p{Pd}\x{2212}.])(?!'.$calendarTail.')\d+)*)\b'
        .'(?!'.$calendarContinuation.')';
    if ($evidence===null) return '';
    $evidence=preg_replace('~(?<!\p{L})((?:'.$house.'|'.$reference.'))'.$number.'~iu','$1 ',$evidence);
    // Transport or delivery timing can disqualify a match but cannot identify its loading day.
    if ($evidence===null || preg_match('~\b'.$schedule.'\b'.$scheduleValue.'~iu',$evidence)!==0
        || preg_match_all('~(?<!\d)'.$day.'~u',$evidence,$mentioned)===false) return '';
    if ($dates || $service==='X') {
        // Ignore calendar words in labelled street names, such as «ул. 8 Марта».
        $address='адрес(?:\h+(?:доставки|загрузки|погрузки|выгрузки|подачи|назначения))?\h*[:=]';
        $street='(?:улица|ул\.?|проспект|пр-т|переулок|пер\.?|площадь|пл\.?)';
        $dateText=preg_replace('~(?<!\p{L})((?:'.$street.'|'.$address.')\h*)'.$namedDay.'~iu','$1 ',$evidence);
        // A partial date or a rescheduled date cannot confirm a trip, even without a loading marker.
        $rescheduled=$changeWord.'[\h\v\p{P}]*'
            .'(?:дат[ауы]\b|срока?\b|времени\b|загрузк[аиу]\b|погрузк[аиу]\b|рейса?\b'
            .'|(?:возмож(?:ен|на|но)[\h\v]+)?(?:на|с|до)[\h\v]+\d|$)';
        $ordinalDay=$dayToken.'(?:[\p{Pd}\x{2212}](?:е|ое|го)\b(?!\h+(?:км\b|километр\p{L}*\b))|[\h\v]+числ[оау]\b)';
        $unknownDate='\bдат[аы][\h\v]+(?:не[\h\v]+(?:указан[аы]|известн[аы]|определен[аы])|уточня(?:ется|ются))\b';
        if ($dateText===null || preg_match('~(?:'.$shortDay.'|'.$namedDay.'|'.$slashDay.'|'.$compactDate.'|'.$rescheduled.'|'.$ordinalDay
            .'|'.$unknownDate.')~iu',$dateText)!==0) return '';
        if (preg_match('~\b'.$relative.'~iu',$dateText)!==0) return '';
        $monthPeriod='(?:\b(?:в|на|до|после)\h+'.$month.'\b|\b'.$month.'\h+\d{4}\b|[,;]\h*'.$month.'\h*(?:$|[,;]))';
        if (preg_match('~'.$monthPeriod.'~iu',$dateText)!==0) return '';
        $bound='\b(?:вплоть[\h\v]+до|не[\h\v]+(?:позднее|позже|ранее|раньше)|по|до|или|либо)\b';
        $uncertain='\b(?:ориентировочно|примерно|приблизительно|предварительно)\b';
        $join='(?:[\p{Pd}\x{2212}/\x{2026}]|\.{2,}|\bи\b)';
        // «По» and «до» start a date range only when followed by a calendar value, not a place or a time.
        $endValue='(?:(?!'.$clock.')\d|'.$relative.'|(?:конца|начала|середины)[\h\v]+(?:месяца|недели|дня)\b|$)';
        $uncertainDay=$uncertain.'(?!'.$separator.'(?:в\b'.$separator.')?'.$clock.')';
        $endsInRange=$day.$separator.'(?:'.$uncertainDay.'|'.$bound.$separator.$endValue.'|(?:'.$join.'|[,;])'.$separator.'(?!'.$clock.')\d)';
        $startsInRange='(?:\d'.$separator.'(?:'.$bound.'|'.$join.')|'.$uncertain.')'.$separator.$day;
        $bareDay=$dayToken.'(?!\d|\h*[:.]\h*\d)';
        $bareRange=$bareDay.$separator.'(?:'.$join.'|'.$bound.')'.$separator.$bareDay;
        // Check bare ranges only outside complete dates and times, so ISO dates are not a pair of numbers.
        $withoutFullDates=preg_replace('~(?<!\d)(?:'.$day.'|'.$clock.')~u',' ',$dateText);
        if ($withoutFullDates===null || preg_match('~'.$bareRange.'~iu',$withoutFullDates)!==0
            || preg_match('~(?:'.$endsInRange.'|'.$startsInRange.'|'.$day.'\h*\?)~iu',$dateText)!==0) return '';
    }
    // A date without a loading marker may be a document date, wherever it appears in the route.
    // Keep it distinct from lines without a date, which can use the unique-container fallback.
    if (!$dates) {
        $calendarLabel='\b(?:дат(?:а|ы|е|у|ой|ою|ам|ами|ах)|календарн\p{L}*[\h\v]+(?:день|число))\b';
        return $service==='X' && ($mentioned[0] || preg_match('~'.$calendarLabel.'~iu',$evidence)!==0) ? '' : null;
    }
    $values=array_unique(array_map(static fn(?string $date): ?string=>
        trip_billing_is_invoice_date($date) ? $date : workspace_trip_single_date_key($date),[...$dates,...$mentioned[0]]));
    return count($values)===1 && reset($values)!==null ? reset($values) : '';
}

function trip_billing_history_gross(array $invoice,array $line): ?int {
    $included=$invoice['СуммаВключаетНДС']??null;
    $net=workspace_trip_amount_minor($line['Сумма']??null);
    if (!is_bool($included) || $net===null || $net<=0) return null;
    if ($included) return $net;
    $vat=workspace_trip_amount_minor($line['СуммаНДС']??null);
    return $vat===null || $vat<0 ? null : $net+$vat;
}

function trip_billing_history_links_for_invoices(iterable $invoices,array $targets,array $byBox,array $byDate,array $rubles,?string $group,
    ?array &$serviceInvoices=null): array {
    $matches=$byService=$lineCounts=$totals=[];
    foreach ($invoices as $invoice) {
        $ref=onec_data_guid($invoice['Ref_Key']??null);
        $buyer=onec_data_party_reference($invoice);
        $seller=onec_data_guid($invoice['Организация_Key']??null);
        $contract=onec_data_guid($invoice['ДоговорКонтрагента_Key']??null);
        $currency=onec_data_guid($invoice['ВалютаДокумента_Key']??null);
        $date=substr((string)($invoice['Date']??''),0,10);
        $number=trim((string)($invoice['Number']??''));
        if (!$ref || !$buyer || !$seller || !$contract || !isset($rubles[$currency]) || $number==='' || !trip_billing_is_invoice_date($date)
            || ($invoice['Posted']??null)!==true || ($invoice['DeletionMark']??null)!==false
            || preg_match('/^\s*ЛК\h+ДЛТК\b/iu',(string)($invoice['Комментарий']??''))) continue;
        if ($serviceInvoices!==null) $totals[$ref]=workspace_trip_amount_minor($invoice['СуммаДокумента']??null);
        foreach ($invoice['Товары']??[] as $line) {
            $label=trim((string)($line['Содержание']??''));
            $service=trip_billing_history_service($label);
            if ($service===null || ($group!==null && trip_billing_service_group($service)!==$group)) continue;
            $boxes=diadoc_carrier_invoice_position_containers($label);
            if (count($boxes)!==1) continue;
            $box=$boxes[0];
            $loading=trip_billing_history_loading_date($label,$service);
            if ($loading==='') continue;
            // A repeat with an unresolved date cannot be ruled out by the invoice date.
            if ($loading!==null && isset($byDate[$box][''])) continue;
            $ids=$loading===null ? ($byBox[$box]??[]) : ($byDate[$box][$loading]??[]);
            if (count($ids)!==1 || !isset($targets[$ids[0]])) continue;
            $id=$ids[0];
            $trip=$targets[$id];
            if (!$trip['date'] || !in_array($id,$byDate[$box][$trip['date']]??[],true) || $trip['date']>$date
                || $trip['box']!==$box || $trip['buyer']!==$buyer
                || $trip['seller']!==$seller) continue;
            $lineCounts[$id][$service][$ref]=1+($lineCounts[$id][$service][$ref]??0);
            $amount=trip_billing_history_gross($invoice,$line);
            if ($amount===null || ($trip['amounts'][$service]??null)!==$amount) continue;
            $matches[$id][$ref]=['number'=>$number,'date'=>$date];
            $byService[$id][$service][$ref]=true;
        }
    }
    $confirmed=[];
    foreach ($byService as $id=>$services) {
        foreach ($services as $service=>$refs) {
            if (count($refs)!==1) continue;
            $ref=array_key_first($refs);
            if ($lineCounts[$id][$service][$ref]!==1) continue;
            $confirmed[$id][$ref]=$matches[$id][$ref];
            if ($serviceInvoices!==null) $serviceInvoices[$id][$service][$ref]=$matches[$id][$ref]+['total'=>$totals[$ref]];
        }
    }
    return $confirmed;
}

function trip_billing_history_matches(int $tableId,array $groups,array $contexts,?string $group,?array &$serviceInvoices=null): array {
    if (!$groups || ($schema=onec_data_schema_prefix())==='') return [];
    $targets=$buyers=$boxes=[];
    foreach ($groups as $rows) {
        $context=$contexts[$rows['id']];
        $buyer=$context['buyer'];
        $references=$context['references'];
        $seller=onec_data_guid($context['template']['seller']??$context['base']['seller']??null);
        if ($seller===null && count($references['organizations'])===1) $seller=array_key_first($references['organizations']);
        if (!$buyer || !$seller) continue;
        foreach ($rows['rows'] as $row) {
            $box=workspace_carrier_register_container($row['container']);
            $date=workspace_trip_single_date_key($row['date']);
            if (!preg_match('/^[A-Z]{4}\d{7}$/D',$box) || !$date) continue;
            $targets[$row['id']]=['buyer'=>$buyer,'seller'=>$seller,'box'=>$box,'date'=>$date,'amounts'=>$row['serviceAmounts']];
            $boxes[$box]=true;
        }
        $buyers[$buyer]=true;
    }
    if (!$targets) return [];

    // Keep archived and other clients' uses in the uniqueness check, even when a search filter hides them.
    $byBox=$byDate=[];
    foreach (wquery("SELECT id,JSON_UNQUOTE(JSON_EXTRACT(values_json,'$.H')) AS box,
            JSON_EXTRACT(values_json,'$.F') AS trip_date
        FROM records WHERE table_id=? AND JSON_EXTRACT(values_json,'$.H') IS NOT NULL",[$tableId]) as $record) {
        $box=workspace_carrier_register_container($record['box']);
        if (!isset($boxes[$box])) continue;
        $id=(int)$record['id'];
        $byBox[$box][]=$id;
        $date=workspace_trip_single_date_key(json_decode($record['trip_date']??'null',true));
        $byDate[$box][$date??''][]=$id;
    }
    $rubles=array_fill_keys(wquery("SELECT ref_key FROM {$schema}onec_data_records
        WHERE resource='currencies' AND source_present=1 AND JSON_UNQUOTE(JSON_EXTRACT(payload,'$.Code'))='643'
        AND COALESCE(JSON_UNQUOTE(JSON_EXTRACT(payload,'$.DeletionMark')),'false')='false'")->fetchAll(PDO::FETCH_COLUMN),true);
    if (!$rubles) return [];
    $slots=implode(',',array_fill(0,count($buyers),'?'));
    $invoices=wquery("SELECT i.ref_key,i.payload FROM {$schema}onec_data_records i
        WHERE i.resource='outgoing' AND i.source_present=1
        AND (JSON_UNQUOTE(JSON_EXTRACT(i.payload,'$.\"Контрагент_Key\"')) IN ($slots)
            OR (JSON_UNQUOTE(JSON_EXTRACT(i.payload,'$.\"Контрагент_Type\"'))='StandardODATA.Catalog_Контрагенты'
            AND JSON_UNQUOTE(JSON_EXTRACT(i.payload,'$.\"Контрагент\"')) IN ($slots)))
        AND JSON_UNQUOTE(JSON_EXTRACT(i.payload,'$.Posted'))='true'
        AND JSON_UNQUOTE(JSON_EXTRACT(i.payload,'$.DeletionMark'))='false'
        AND NOT EXISTS (SELECT 1 FROM trip_client_billing b JOIN client_invoice_drafts d ON d.id=b.draft_id
            WHERE b.onec_id=i.ref_key
            OR JSON_UNQUOTE(JSON_EXTRACT(d.details,'$.combined.docs.invoice.payload.Ref_Key'))=i.ref_key
            OR JSON_UNQUOTE(JSON_EXTRACT(d.details,'$.demoPayload.Ref_Key'))=i.ref_key)
        ",[...array_keys($buyers),...array_keys($buyers)]);
    $documents=(static function() use ($invoices,$schema): iterable {
        foreach (array_chunk($invoices->fetchAll(),250) as $chunk) {
            $lines=onec_data_lines('outgoingLines',$chunk,$schema);
            foreach ($chunk as $row) {
                $invoice=client_invoice_json($row);
                if (isset($lines[$row['ref_key']])) $invoice['Товары']=$lines[$row['ref_key']];
                yield $invoice;
            }
        }
    })();
    return trip_billing_history_links_for_invoices($documents,$targets,$byBox,$byDate,$rubles,$group,$serviceInvoices);
}
