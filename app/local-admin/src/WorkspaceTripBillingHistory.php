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
    $day='(?:\d{4}-\d{2}-\d{2}|\d{2}\.\d{2}\.(?:\d{4}|\d{2}))(?!\d|\.\d)';
    $shortDay='(?<![\d.])(?:0?[1-9]|[12]\d|3[01])\.(?:0?[1-9]|1[0-2])(?!\d|\.\d)';
    preg_match_all('/\b(?:дата[\h\v]+(?:загрузки|погрузки|рейса)|(?:загрузка|погрузка)\h*:)[\h\v:№]*('.$day.')?/iu',
        $text,$markers,PREG_SET_ORDER|PREG_UNMATCHED_AS_NULL);
    $dates=array_column($markers,1);
    preg_match_all('/(?<!\d)'.$day.'/u',$text,$mentioned);
    if ($dates || $service==='X') {
        // A date without a year cannot confirm the loading day or be treated as an absent date.
        if (preg_match('~'.$shortDay.'~u',$text)) return '';
        $month='(?:январ[ья]|феврал[ья]|марта?|апрел[ья]|ма[йя]|июн[ья]|июл[ья]|августа?|сентябр[ья]|октябр[ья]|ноябр[ья]|декабр[ья]|янв|февр?|мар|апр|июн|июл|авг|сент?|окт|нояб?|дек)';
        $otherDay='(?<![\d./])(?:0?[1-9]|[12]\d|3[01])'
            .'(?:(?:[\p{Pd}\x{2212}](?:е|ое|го|й))?[\h\v]+'.$month.'\b|[\h\v]*/[\h\v]*(?:0?[1-9]|1[0-2])(?!\d))';
        if ($dates && preg_match('~'.$day.'(.*)$~su',$text,$afterDay)) {
            // Ignore the street name alone, so a later loading alternative is still checked.
            $address='адрес(?:\h+(?:доставки|загрузки|погрузки|выгрузки|подачи|назначения))?\h*[:=]';
            $street='(?:улица|ул\.?|проспект|пр-т|переулок|пер\.?|площадь|пл\.?)';
            $continuation=preg_replace('~(?<!\p{L})(?:'.$street.'|'.$address.')\h+'.$otherDay.'~iu',' ',$afterDay[1]);
            if (preg_match('~'.$otherDay.'~iu',$continuation)) return '';
        }
        // Punctuation and wrapping do not separate an adjacent bound from the date.
        $layout='[\h\v\p{P}\p{S}]*';
        $bound='\b(?:вплоть[\h\v]+до|не[\h\v]+(?:позднее|позже|ранее|раньше)|по|до|или|либо|ориентировочно|примерно|приблизительно|предварительно)\b';
        $join='(?:[\p{Pd}\x{2212}/\x{2026}]|\.{2,}|\bи\b)';
        $endsInRange=$day.$layout.'(?:'.$bound.'|(?:'.$join.'|[,;])'.$layout.'\d)';
        $startsInRange='\d'.$layout.'(?:'.$bound.'|'.$join.')'.$layout.$day;
        if (preg_match('~(?:'.$endsInRange.'|'.$startsInRange.')~iu',$text)) return '';
    }
    if (!$dates && $service==='X' && $mentioned[0]) {
        if (count($mentioned[0])!==1 || !preg_match('/\bмаршрут\b[^;\r\n]*,\h*('.$day.')\h*$/iuD',$text,$last)) {
            return '';
        }
        $dates=[$last[1]];
    }
    if (!$dates) return null;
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

function trip_billing_history_links_for_invoices(iterable $invoices,array $targets,array $byBox,array $byDate,array $rubles,?string $group): array {
    $matches=$byService=$lineCounts=[];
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
        }
    }
    return $confirmed;
}

function trip_billing_history_matches(int $tableId,array $groups,array $contexts,?string $group): array {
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
    return trip_billing_history_links_for_invoices($documents,$targets,$byBox,$byDate,$rubles,$group);
}
