<?php
declare(strict_types=1);

function workspace_fleet_trip_documents_can_view(int $tableId): bool {
    static $byTable=[];
    if (isset($byTable[$tableId])) return $byTable[$tableId];
    $catalogId=workspace_fleet_catalog('fleet-drivers');
    return $byTable[$tableId] = ($catalogId>0 && workspace_can('catalog',(string)$catalogId,'view',$tableId)
        && workspace_can('field','R','view',$tableId));
}

function workspace_fleet_trip_documents_summary(int $driver): string {
    if (!$driver) return '';
    $data=workspace_fleet_documents($driver);
    $date=static fn(string $key): string=>empty($data[$key]) ? '' : implode('.',array_reverse(explode('-',$data[$key])));
    $parts=[];
    $passport=array_filter([$data['passport_number'], $data['passport_issuer'] ? 'выдан '.$data['passport_issuer'] : '',
        $date('passport_issued')],'strlen');
    if ($passport) $parts[]='Паспорт '.implode(', ',$passport);
    $license=array_filter([$data['license_number'], $date('license_issued') ? 'выдано '.$date('license_issued') : '',
        $date('license_expires') ? 'действует до '.$date('license_expires') : ''],'strlen');
    if ($license) $parts[]='ВУ '.implode(', ',$license);
    if ($date('birth_date')) $parts[]='Дата рождения '.$date('birth_date');
    return implode(' · ',$parts);
}

function workspace_fleet_legacy_trip_documents(string $source): array {
    $values=array_fill_keys(array_keys(workspace_fleet_document_fields()),'');
    $additional=[];
    $dateToken='[0-9]{1,2}\.[0-9]{1,2}\.[0-9]{4}';
    $dateEnd='(?![\p{L}0-9/]|[.,-][0-9])';
    $date=$dateToken.$dateEnd;
    $yearSuffix='(?:\h+(?:года|г\.?)(?!\p{L}))?';
    $otherDate='(?:дата|до|срок|действ\p{L}*|истека\p{L}*)';
    $license='(?:в\h*[./]?\h*у|водительско(?:е|го)\h+удостоверени(?:е|я))';
    $clean=static fn(string $text): string=>preg_replace('~^[\s,;:·]+|[\s,;:·]+$~u','',$text)??trim($text);
    $text=$clean($source);
    $formatDate=static function(string $value): string {
        [$day,$month,$year]=array_map('intval',explode('.',$value));
        return $year>=1900 && checkdate($month,$day,$year) ? sprintf('%02d.%02d.%04d',$day,$month,$year) : '';
    };
    $take=static function(string &$text,string $pattern,?callable $format=null) use ($clean): string {
        if (!preg_match($pattern,$text,$matches,PREG_OFFSET_CAPTURE)) return '';
        [$match,$offset]=$matches[0];
        $value=$format ? $format($matches['value'][0]) : $clean($matches['value'][0]);
        if ($value!==null && $value!=='') $text=$clean(substr_replace($text,' ',$offset,strlen($match)));
        return $value??'';
    };
    $values['P']=$take($text,'~\bдата\s+рожденияя?\s*[:–—-]?\s*(?<value>'.$date.')'.$yearSuffix.'~iu',$formatDate);

    [$passportText,$licenseText]=array_pad(preg_split('~(?=\b(?:дата\h+выдачи\h+|(?:серия\h+и\h+)?номер\h+)?'.$license.'\b)~iu',$text,2) ?: [],2,'');
    $numberLabel='[,\h]*(?:номер\h*[:№]?\h*|№\h*)?';
    $passport='(?:\p{L}{2}'.$numberLabel.'[0-9]{7}|[0-9]{2}\h*[0-9]{2}'.$numberLabel.'[0-9]{6}|[0-9]{9})';
    $issue='(?:выдан(?:а|о)?|выдача|дата\h+выдачи(?:\h+паспорта)?)';
    $formatPassport=static fn(string $value): ?string=>workspace_fleet_passport_format(preg_replace('~номер|[:,№]~iu','',$value));
    $series='(?:серия\h*[:№]?\h*)?';
    $values['J']=$take($passportText,'~(?:^|(?<=\n))\h*паспорт(?:ные\h+данные)?\h*[:№]?\s*'.$series
        .'(?<value>'.$passport.')(?=\s|[,;·]|$)~iu',$formatPassport);
    if ($values['J']==='') {
        $values['J']=$take($passportText,'~^\h*'.$series.'(?<value>'.$passport.')(?=[\s,;·]+'.$issue.'\b)~iu',$formatPassport);
    }
    if ($values['J']!=='') {
        foreach (['Код органа'=>'код\h+органа','Код подразделения'=>'код\h+подразделения',
            'Идентификационный номер'=>'идентификационный\h+номер'] as $label=>$prefix) {
            $pattern=$label==='Идентификационный номер' ? '[0-9][\p{L}0-9-]{8,24}' : '[0-9]{3}(?:\h*-\h*[0-9]{3})?';
            $value=$take($passportText,'~\b'.$prefix.'\h*[:№]?\h*(?<value>'.$pattern.')'
                .'(?![\p{L}0-9/]|[.,][0-9]|\h*-)~iu');
            if ($value!=='') $additional[$label]=$value;
        }
        $issueLabel='дата\h+выдачи(?:\h+паспорта)?';
        if (preg_match('~^'.$issue.'\b[\h:–—-]*'
            .'(?<issuer>[^;\r\n·]{0,400}?)(?:[\h,;]*\R\s*(?:'.$issueLabel.'\b[\s:–—-]*)?)?'
            .'(?<date>(?<![0-9.])'.$date.')'.$yearSuffix.'~iu',$passportText,$match)) {
            $issuer=preg_replace('~(?:[,;]\h*)?\b'.$issueLabel.'\b[\h:–—-]*$~iu','',$match['issuer']);
            $rest=$clean(substr($passportText,strlen($match[0])));
            if (!preg_match('~\b'.$otherDate.'\b~iu',$issuer)
                && !preg_match('~^[\s–—-]*'.$otherDate.'\b~iu',$rest)) {
                $values['O']=$formatDate($match['date']);
                if ($values['O']!=='') {
                    $values['N']=$clean($issuer);
                    $passportText=$rest;
                }
            }
        }
    }

    $licenseNumber='(?:[0-9]{0,2}\h*\p{L}{2}\h*[0-9]{6,7}|[0-9]{2}\h*[0-9]{2}\h*(?:№\h*)?[0-9]{6})';
    $values['K']=$take($licenseText,'~^\s*(?:(?:серия\h+и\h+)?номер\h+)?'.$license
        .'\b[.\s:№–—-]*(?<value>'.$licenseNumber.')(?=\s|[,;·]|$)~iu');
    $licenseIssue='дата\h+выдачи(?:\h+'.$license.')?';
    if (preg_match('~^(?<label>(?:'.$licenseIssue.'|выдан(?:о)?|от)\b[.\s:–—-]*)?'
        .'(?<from>'.$dateToken.')(?:\h*[-–—]\h*(?<until>'.$dateToken.'))?'.$dateEnd.$yearSuffix.'~iu',$licenseText,$match)
        && ($match['label']!=='' || ($values['K']!=='' && isset($match['until'])))) {
        $from=$formatDate($match['from']);
        $until=isset($match['until']) ? $formatDate($match['until']) : '';
        $rest=$clean(substr($licenseText,strlen($match[0])));
        if ($from!=='' && !preg_match('~^(?:[-–—]\h*[0-9]|[\s–—-]*'.$otherDate.'\b)~iu',$rest)
            && (!isset($match['until']) || ($until!=='' && workspace_fleet_document_date($until,true)>=workspace_fleet_document_date($from,true)))) {
            $values['L']=$from;
            $values['M']=$until;
            $licenseText=$rest;
        }
    }
    if ($values['M']==='') {
        $values['M']=$take($licenseText,'~^(?:'.$license.'\b\.?\h+)?действует\h+до[\s:–—-]*(?<value>'.$date.')~iu',$formatDate);
    }
    $remaining=implode("\n",array_filter([$passportText,$licenseText],'strlen'));
    return ['values'=>$values,'additional'=>$additional,
        'remaining'=>preg_match('~^[\s.,;:·-]*$~u',$remaining) ? '' : $remaining];
}

function workspace_fleet_trip_documents_values(array $recordIds): array {
    if (!$recordIds) return [];
    $slots=implode(',',array_fill(0,count($recordIds),'?'));
    return wquery("SELECT record_id,document_text FROM fleet_trip_documents WHERE record_id IN ($slots)",$recordIds)
        ->fetchAll(PDO::FETCH_KEY_PAIR);
}

function workspace_fleet_trip_documents_for_row(int $table,int $row,bool $archive): ?string {
    $record=wquery('SELECT d.document_text,IF(d.record_id IS NULL,r.baseline_json,NULL) AS baseline_json,
        IF(d.record_id IS NULL,r.metadata_zlib,NULL) AS metadata_zlib FROM records r
        LEFT JOIN fleet_trip_documents d ON d.record_id=r.id
        WHERE r.table_id=? AND r.row_num=? AND r.archived=?',[$table,$row,(int)$archive])->fetch();
    if (!$record) return null;
    return $record['document_text']??vitrine_catalog_original_value($record,'R');
}

function workspace_fleet_trip_documents_save(array $table,array $record,int $driver,bool $reset,
    string $action,string $request,string $operation): bool {
    $id=(int)$record['id'];
    $before=wquery('SELECT document_text FROM fleet_trip_documents WHERE record_id=?',[$id])->fetchColumn();
    if ($reset) {
        if ($before===false) return false;
        wquery('DELETE FROM fleet_trip_documents WHERE record_id=?',[$id]);
        $after=vitrine_catalog_original_value($record,'R');
    } else {
        $after=workspace_fleet_trip_documents_summary($driver);
        if ($after===$before) return false;
        wquery('INSERT INTO fleet_trip_documents(record_id,document_text) VALUES(?,?)
            ON DUPLICATE KEY UPDATE document_text=VALUES(document_text)',[$id,$after]);
    }
    if ($before===false) $before=vitrine_catalog_original_value($record,'R');
    workspace_audit(['tableId'=>$table['id'],'recordId'=>$id,'row'=>(int)$record['row_num'],'column'=>'R',
        'label'=>next_label($table['columns'],'R'),'before'=>['hasDocuments'=>$before!==''],
        'after'=>['hasDocuments'=>$after!==''],'action'=>$action,'requestId'=>$request,'operationId'=>$operation]);
    workspace_event('fleet.trip_documents.changed',['tableSlug'=>$table['slug'],'row'=>(int)$record['row_num'],'action'=>$action]);
    return true;
}
