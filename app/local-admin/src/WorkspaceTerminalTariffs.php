<?php
declare(strict_types=1);

require_once __DIR__.'/WorkspaceTerminalTariffDiscounts.php';

const TERMINAL_TARIFF_SIZES = [20,40,45];
const TERMINAL_TARIFF_COLUMN_WIDTH = 60;
const TERMINAL_TARIFF_MODES = ['Общий','ВТТ','ГТД'];
const TERMINAL_TARIFF_SCHEMES = ['Единый','Раздельный'];
const TERMINAL_TARIFF_MAX_FREE_DAYS = 9_999;

function workspace_terminal_tariff_grid(array $catalog,?array $options=null): array {
    $key='terminal-rates-'.(int)$catalog['catalogId'];
    $catalog['directoryKey']=$key;
    $catalog['slug']='catalog-'.$key;
    $catalog['title']='Тарифы терминалов';
    if ($options===null) {
        $catalogId=(int)$catalog['catalogId'];
        $terminals=workspace_terminal_tariff_catalog($catalogId);
        $options=array_fill_keys($terminals['ids'],'');
        foreach (workspace_terminal_tariff_meta('terminal_tariff_offer_') as $offer) {
            if ((int)($offer['catalogId']??0)!==$catalogId) continue;
            foreach ($offer['groups'] as $group) $options[workspace_terminal_tariff_offer_terminal($group,$terminals)]='';
        }
    }
    $keys=['service','unit'];
    foreach (array_keys($options) as $id) {
        foreach (TERMINAL_TARIFF_MODES as $mode) {
            foreach (TERMINAL_TARIFF_SIZES as $size) $keys[]=workspace_terminal_tariff_column($id,$mode,$size);
        }
    }
    $catalog['columns']=array_map(static fn(string $key): array=>['letter'=>$key],$keys);
    return $catalog;
}

function workspace_terminal_tariff_column(int|string $id,string $mode,int $size): string {
    $terminal=is_int($id) ? $id : substr(hash('sha256',$id),0,16);
    return 'rate-'.$terminal.'-'.array_search($mode,TERMINAL_TARIFF_MODES,true).'-'.$size;
}

function workspace_terminal_tariff_date(mixed $value): ?string {
    if (!is_string($value) || !preg_match('/^([0-9]{4})-([0-9]{2})-([0-9]{2})$/D',$value,$parts)
        || !checkdate((int)$parts[2],(int)$parts[3],(int)$parts[1])) return null;
    return $value;
}

function workspace_terminal_tariff_today(): string {
    return (new DateTimeImmutable('today',new DateTimeZone('Europe/Moscow')))->format('Y-m-d');
}

function workspace_terminal_tariff_directory_query(int $catalogId): array {
    $query=['catalog'=>'entries','id'=>$catalogId];
    if (($_GET['quickCatalog']??null)==='E') $query+=['table'=>'vyvoz','quickCatalog'=>'E'];
    return $query;
}

function workspace_terminal_tariff_has_rates(array $terminal): bool {
    foreach ($terminal['rows']??[] as $row) {
        if (array_filter($row['rates']??[],static fn($price): bool=>$price!==null) ||
            array_filter($row['rawRates']??[],static fn($value): bool=>is_string($value)
                && in_array(mb_strtolower($value),['по согласованию','запрос'],true))) return true;
    }
    return false;
}

function workspace_terminal_tariff_directory_dates(int $catalogId): array {
    $today=workspace_terminal_tariff_today();
    $data=workspace_terminal_tariff_data($catalogId,$today,'');
    $dates=[];
    foreach ($data['terminals'] as $id=>$terminal) {
        if (workspace_terminal_tariff_has_rates($terminal)) $dates[$id]=$today;
    }
    foreach (array_reverse($data['editionDates']) as $date) {
        if ($date<=$today) continue;
        foreach (workspace_terminal_tariff_data($catalogId,$date)['terminals'] as $id=>$terminal) {
            if (!isset($dates[$id]) && workspace_terminal_tariff_has_rates($terminal)) $dates[$id]=$date;
        }
    }
    return ['owners'=>$data['catalog']['owners'],'dates'=>$dates,'today'=>$today,
        'discounts'=>workspace_terminal_tariff_discount_summaries($catalogId,$data,$today)];
}

function workspace_terminal_tariff_meta(string $prefix): array {
    $pattern=strtr($prefix,['!'=>'!!','%'=>'!%','_'=>'!_']).'%';
    return array_map(static fn(string $value): array => json_decode($value,true,512,JSON_THROW_ON_ERROR),
        wquery("SELECT value FROM workspace_meta WHERE `key` LIKE ? ESCAPE '!' ORDER BY `key`",
            [$pattern])->fetchAll(PDO::FETCH_COLUMN));
}

function workspace_terminal_tariff_base(string $name): string {
    return preg_replace('/\s*\(д\)$/iuD','',$name);
}

function workspace_terminal_tariff_catalog(int $catalogId): array {
    $entries=wquery("SELECT id,name,active FROM catalog_entries e WHERE catalog_id=?
        AND NOT EXISTS (SELECT 1 FROM workspace_meta WHERE `key`=CONCAT('catalog_deleted_client_',e.id))
        ORDER BY active DESC, id",[$catalogId])->fetchAll();
    $labels=[]; $names=[]; $active=[];
    $norm=static fn(string $name): string => mb_strtolower(preg_replace('/\s+/u',' ',trim($name)));
    foreach ($entries as $entry) {
        $id=(int)$entry['id'];
        $labels[$id]=$entry['name'];
        $names[$norm($entry['name'])]??=$id;
        if ($entry['active']) $active[$id]=true;
    }
    $previousNames=workspace_client_catalog_aliases($catalogId);
    foreach ($previousNames as $name=>$id) {
        if (isset($labels[$id])) $names[$norm($name)]??=(int)$id;
    }
    $aliases=workspace_client_catalog_metadata('terminal_tariff_aliases_'.$catalogId);
    $owners=$ownersByBase=[];
    foreach ($labels as $id=>$label) {
        $name=$norm($label);
        $base=workspace_terminal_tariff_base($name);
        if ($base===$name) continue;
        $owners[$id]=$label;
        $ownersByBase[$base]??=$id;
    }
    $ids=$legacyOwners=[];
    foreach (array_keys($owners) as $id) {
        $ids[$id]=$id;
        // Older revisions saved the alias in the opposite direction.
        $legacy=(int)($aliases[$id]??0);
        if (isset($labels[$legacy]) && !isset($owners[$legacy])) $legacyOwners[$legacy]??=$id;
    }
    foreach ($names as $name=>$id) {
        if (!isset($owners[$id])) continue;
        $base=workspace_terminal_tariff_base($name);
        if ($base!==$name) $ownersByBase[$base]??=$id;
    }
    foreach ($names as $name=>$id) {
        if (isset($ids[$id])) continue;
        $saved=(int)($aliases[$id]??0);
        $owner=isset($owners[$saved]) ? $saved : ($legacyOwners[$id]??$ownersByBase[$name]??null);
        if ($owner!==null) $ids[$id]=$owner;
    }
    $options=array_intersect_key($owners,$active);
    asort($options,SORT_NATURAL | SORT_FLAG_CASE);
    return compact('labels','names','ids','owners','options','active');
}

function workspace_terminal_tariff_revision_terminal(int|string $terminal,array $catalog): int|string {
    return $catalog['ids'][$terminal]??(isset($catalog['labels'][$terminal])
        ? 'КП: '.$catalog['labels'][$terminal] : $terminal);
}

function workspace_terminal_tariff_offer_terminal(array $group,array $catalog): int|string {
    $id=(int)($group['terminalId']??0);
    if (isset($catalog['ids'][$id])) return $catalog['ids'][$id];
    $base=workspace_terminal_tariff_offer_base($group['label']);
    $name=mb_strtolower($base);
    $mapped=['силикатная'=>'силикатная ппжт','люберцы'=>'тлц люберцы','тлк чехов'=>'тлц чехов',
        'кт усады'=>'усады','орехво-зуево'=>'орехово-зуево'][$name]??$name;
    return workspace_terminal_tariff_revision_terminal($catalog['names'][$mapped]??('КП: '.$base),$catalog);
}

function workspace_terminal_tariff_offer_base(string $label): string {
    return preg_replace('/(?:\s*\((?:ВТТ|ГТД)\)|\s+(?:ВТТ|ГТД))$/iu','',trim(preg_replace('/\s+/u',' ',$label)));
}

function workspace_terminal_tariff_offer_mode(string $label): ?string {
    if (!preg_match('/(?:\s*\((ВТТ|ГТД)\)|\s+(ВТТ|ГТД))$/iu',trim($label),$match)) return null;
    return mb_strtoupper($match[1]!=='' ? $match[1] : $match[2]);
}

function workspace_terminal_tariff_previous_rows(array $group, array $rows): array {
    $indexed=[];
    $sizes=TERMINAL_TARIFF_SIZES;
    $blockMode=workspace_terminal_tariff_offer_mode($group['label']);
    foreach ($rows as $row) {
        $mode=$blockMode??(in_array($row['mode'],['ВТТ','ГТД'],true) ? $row['mode'] : 'Общий');
        $condition=implode(' · ',array_filter([$row['cargo'],$row['shipment'],$row['stage'],$row['condition'],$row['containerType']],
            static fn(string $value): bool => $value!==''));
        $fromMatrix=array_key_exists('sourceSection',$row);
        $unit=!$fromMatrix && $row['unit']==='сутки' && $row['kind']==='rate' ? '₽/сутки' : $row['unit'];
        $fields=['section'=>$group['sheet'],'service'=>$row['service'],'condition'=>$condition,'unit'=>$unit,'mode'=>$mode];
        if ($fromMatrix) {
            $fields['sourceSection']=$row['sourceSection'];
            if (preg_match('/^[A-Z]+([1-9][0-9]*)$/D',$row['cell']??'',$cell)) $fields['sourceRow']=(int)$cell[1];
        }
        if (is_array($row['storage']??null)) $fields['storage']=$row['storage'];
        if (!$fromMatrix && $group['sheet']==='Терминалы') {
            $stage=match ($row['stage']) {
                'До окончания ТО'=>'before_clearance',
                'После окончания ТО'=>'after_clearance',
                default=>null,
            };
            if ($stage!==null && $row['kind']==='norm') {
                $fields['storage']=['stage'=>$stage,'kind'=>'free_days'];
            }
            if ($stage!==null && $row['kind']==='rate' && isset($row['dayFrom'])) {
                $fields['storage']=['stage'=>$stage,'kind'=>'daily_rate','dayFrom'=>$row['dayFrom'],'dayTo'=>$row['dayTo']??null];
            }
        }
        $key=wjson($fields);
        $indexed[$key]??=$fields+['rates'=>array_fill_keys($sizes,null),'rawRates'=>[],'notes'=>[],
            'matrixSection'=>workspace_terminal_tariff_legacy_section($row),'matrixCondition'=>$condition];
        $size=(int)($row['size']??0);
        $value=$row['amount']??$row['freeDays']??null;
        if (is_numeric($value)) {
            foreach (in_array($size,$sizes,true) ? [$size] : $sizes as $foot) {
                $indexed[$key]['rawRates'][$foot]=(float)$value;
            }
        }
        if (is_numeric($value) && $value>0) {
            foreach (in_array($size,$sizes,true) ? [$size] : $sizes as $foot) {
                $indexed[$key]['rates'][$foot]=(float)$value;
            }
        } elseif ($row['kind']==='norm' && $row['freeDays']!==null && (float)$row['freeDays']===0.0) {
            $indexed[$key]['notes'][]=($size ? $size.' футов: ' : '').'без бесплатного хранения';
        } elseif (!in_array($row['status'],['price','norm','dash'],true)) {
            $indexed[$key]['notes'][]=($size ? $size.' футов: ' : '').$row['raw'];
        }
        if (($row['note']??'')!=='') $indexed[$key]['notes'][]=$row['note'];
    }
    foreach ($indexed as &$item) {
        if ($item['unit']!=='сутки' && isset($group['vat']) && array_filter($item['rates'])) {
            $percentage=str_replace('.',',',(string)$group['vat']);
            $item['notes'][]=!empty($group['vatIncluded']) ? 'Включая НДС '.$percentage.'%' : 'Без НДС '.$percentage.'%';
        }
        $item['condition']=implode(' · ',array_filter([$item['condition'],...array_unique($item['notes'])]));
        unset($item['notes']);
    }
    unset($item);
    return array_values($indexed);
}

function workspace_terminal_tariff_legacy_section(array $row): string {
    if ($row['stage']!=='') {
        return ($row['kind']==='norm' ? 'Нормативный срок хранения' : 'Стоимость хранения').' · '.mb_lcfirst($row['stage']);
    }
    return $row['section']==='Досмотр' ? 'Проведение таможенного досмотра' : $row['section'];
}

function workspace_terminal_tariff_legacy_scheme(array $rows,bool $hasModeBlocks): string {
    if ($hasModeBlocks) return 'Раздельный';
    $byService=[];
    foreach ($rows as $row) {
        $key=wjson([$row['section'],$row['matrixSection'],$row['service'],$row['matrixCondition'],$row['unit']]);
        $byService[$key][$row['mode']][]=$row['rates'];
    }
    foreach ($byService as $modes) {
        if (count(array_unique(array_map('wjson',$modes)))>1) return 'Раздельный';
    }
    return 'Единый';
}

function workspace_terminal_tariff_complete_at(array $offers,string $date): ?array {
    $complete=null;
    foreach ($offers as $offer) {
        if (empty($offer['complete']) || $offer['effectiveFrom']>$date) continue;
        if (!$complete || [$offer['effectiveFrom'],$offer['sequence']]>[$complete['effectiveFrom'],$complete['sequence']]) {
            $complete=$offer;
        }
    }
    return $complete;
}

function workspace_terminal_tariff_revision_applies(array $revision,?array $complete): bool {
    return !$complete || ($revision['from']>=$complete['effectiveFrom']
        && $revision['sequence']>=($complete['auditVersion']??0));
}

function workspace_terminal_tariff_edition_dates(array $offers,array $revisions,array $catalog,string $scope): array {
    $terminal=$catalog['ids'][$scope]??$scope;
    $dates=[];
    foreach ($offers as $offer) {
        if (!empty($offer['complete'])) {
            $dates[$offer['effectiveFrom']]=true;
            continue;
        }
        foreach ($offer['groups'] as $group) {
            if (!$group['rows'] || ($terminal!=='' && $terminal!==workspace_terminal_tariff_offer_terminal($group,$catalog))) continue;
            if (!workspace_terminal_tariff_complete_at($offers,$group['effectiveFrom'])) $dates[$group['effectiveFrom']]=true;
        }
    }
    foreach ($revisions as $revision) {
        $id=workspace_terminal_tariff_revision_terminal($revision['terminalId'],$catalog);
        if (empty($revision['rows']) || ($terminal!=='' && $terminal!==$id)) continue;
        $complete=workspace_terminal_tariff_complete_at($offers,$revision['from']);
        if (!workspace_terminal_tariff_revision_applies($revision,$complete)) continue;
        if (!isset($catalog['labels'][$revision['terminalId']]) && !array_filter($complete['groups']??[],
            static fn(array $group): bool=>workspace_terminal_tariff_offer_terminal($group,$catalog)===$id)) continue;
        $dates[$revision['from']]=true;
    }
    krsort($dates,SORT_STRING);
    return array_keys($dates);
}

function workspace_terminal_tariff_source(int $catalogId): array {
    $catalog=workspace_terminal_tariff_catalog($catalogId);
    $offers=array_filter(workspace_terminal_tariff_meta('terminal_tariff_offer_'),
        static fn(array $offer): bool => ($offer['version']??null)===1 && (int)$offer['catalogId']===$catalogId);
    $savedRevisions=workspace_terminal_tariff_meta('terminal_tariff_revision_'.$catalogId.'_');
    return compact('catalog','offers','savedRevisions');
}

function workspace_terminal_tariff_project_row(array $row,array $origin,int $index,array $patches,bool $withRateKey): array {
    if (!$patches && !$withRateKey) return $row;
    $key=hash('sha256',wjson([$origin,$index]));
    foreach ($patches[$key]??[] as $size=>$value) {
        $row['rawRates'][$size]=$value;
        $row['rates'][$size]=$value>0 ? $value : null;
        $row['patchedRates'][$size]=true;
    }
    if ($withRateKey) $row['rateKey']=$key;
    return $row;
}

function workspace_terminal_tariff_write_revision(int $catalogId,int|string $terminal,array $revision,string $from,int $sequence): void {
    $key=is_int($terminal) ? $terminal : substr(hash('sha256',$terminal),0,20);
    $suffix=isset($revision['patches']) ? '_'.str_replace('-','',$from) : '';
    $record=$revision+['terminalId'=>$terminal,'from'=>$from,'sequence'=>$sequence];
    wquery('INSERT INTO workspace_meta VALUES(?,?)',["terminal_tariff_revision_{$catalogId}_{$key}_{$sequence}$suffix",wjson($record)]);
}

function workspace_terminal_tariff_data(int $catalogId,string $date,?string $editionScope=null,?array $source=null,bool $withRateKeys=false): array {
    ['catalog'=>$catalog,'offers'=>$offers,'savedRevisions'=>$savedRevisions]=$source??workspace_terminal_tariff_source($catalogId);
    $legacy=$sourceOrder=[];
    $editionDates=$editionScope===null ? [] : workspace_terminal_tariff_edition_dates($offers,$savedRevisions,$catalog,$editionScope);
    $complete=workspace_terminal_tariff_complete_at($offers,$date);
    $options=$complete ? [] : $catalog['options'];
    $offers=$complete ? [$complete] : array_filter($offers,static fn(array $offer): bool=>empty($offer['complete']));
    usort($offers,static fn(array $a,array $b): int => count($b['groups'])<=>count($a['groups']));
    foreach ($offers as $offer) {
        foreach ($offer['groups'] as $group) {
            $terminal=workspace_terminal_tariff_offer_terminal($group,$catalog);
            $options[$terminal]??=$catalog['labels'][$terminal]??
                workspace_terminal_tariff_offer_base($group['label']).($complete ? '' : ' (из КП)');
            if ($group['sheet']==='Терминалы') $sourceOrder[$terminal]=true;
            $legacy[$terminal][$group['key']][]=$group+['sequence'=>$offer['sequence'],
                'offerIdentity'=>$offer['hash']??$offer['sequence'],
                'vat'=>$offer['vat']??null,'vatIncluded'=>$offer['vatIncluded']??false];
        }
    }
    $revisions=$adjustments=[];
    foreach ($savedRevisions as $revision) {
        if (!workspace_terminal_tariff_revision_applies($revision,$complete)) continue;
        $terminal=workspace_terminal_tariff_revision_terminal($revision['terminalId'],$catalog);
        if (isset($revision['patches'])) {
            if ($revision['from']<=$date) $adjustments[$terminal][]=$revision;
            continue;
        }
        $label=$catalog['owners'][$terminal]??$catalog['labels'][$revision['terminalId']]??null;
        if ($label!==null || isset($options[$terminal])) {
            $revisions[$terminal][]=$revision;
            if ($revision['from']<=$date) $options[$terminal]??=$label;
        }
    }

    $result=[];
    foreach ($options as $terminal=>$name) {
        $patches=[];
        $orderedPatches=$adjustments[$terminal]??[];
        usort($orderedPatches,static fn(array $a,array $b): int=>$a['sequence']<=>$b['sequence']);
        foreach ($orderedPatches as $patch) {
            foreach ($patch['patches'] as $key=>$rates) $patches[$key]=array_replace($patches[$key]??[],$rates);
        }
        $versions=$revisions[$terminal]??[];
        usort($versions,static fn(array $a,array $b): int => [$b['from'],$b['sequence']] <=> [$a['from'],$a['sequence']]);
        $next=null;
        foreach ($versions as $version) {
            if ($version['from']<=$date) break;
            $next=$version['from'];
        }
        $applied=isset($version) && $version['from']<=$date ? $version : null;
        unset($version);
        if ($applied) {
            $rows=[];
            foreach ($applied['rows'] as $index=>$row) {
                $rows[]=workspace_terminal_tariff_project_row(
                    $row+['from'=>$applied['from'],'through'=>workspace_terminal_tariff_end($next)],
                    ['revision',$applied['sequence']],$index,$patches,$withRateKeys);
            }
            $result[$terminal]=['scheme'=>$applied['scheme'],'modeOrder'=>$applied['modeOrder']??null,'revised'=>true,'rows'=>$rows];
            continue;
        }
        $items=$modes=[];
        $hasModeBlocks=false;
        foreach ($legacy[$terminal]??[] as $groups) {
            usort($groups,static fn(array $a,array $b): int => [$b['effectiveFrom'],$b['sequence']] <=> [$a['effectiveFrom'],$a['sequence']]);
            $nextGroup=$next;
            foreach ($groups as $group) {
                if ($group['effectiveFrom']>$date) {
                    $nextGroup=$nextGroup===null ? $group['effectiveFrom'] : min($nextGroup,$group['effectiveFrom']);
                    continue;
                }
                $blockMode=workspace_terminal_tariff_offer_mode($group['label']);
                $hasModeBlocks=$hasModeBlocks || $blockMode!==null;
                if ($blockMode!==null) $modes[$blockMode]=true;
                foreach (workspace_terminal_tariff_previous_rows($group,$group['rows']) as $index=>$item) {
                    $items[]=workspace_terminal_tariff_project_row(
                        $item+['from'=>$group['effectiveFrom'],'through'=>workspace_terminal_tariff_end($nextGroup)],
                        ['offer',$group['offerIdentity'],$group['key'],$group['effectiveFrom']],$index,$patches,$withRateKeys);
                }
                break;
            }
        }
        $scheme=workspace_terminal_tariff_legacy_scheme($items,$hasModeBlocks);
        $modeOrder=$complete && count($modes)===2 ? array_keys($modes) : null;
        $result[$terminal]=['scheme'=>$scheme,'rows'=>$items,'modeOrder'=>$modeOrder];
    }
    $ordered=array_intersect_key($sourceOrder,$result);
    return ['options'=>$options,'terminals'=>array_replace($ordered,$result),'catalog'=>$catalog,'complete'=>$complete,
        'editionDates'=>$editionDates];
}

function workspace_terminal_tariff_end(?string $next): ?string {
    return $next===null ? null : (new DateTimeImmutable($next))->modify('-1 day')->format('Y-m-d');
}

function workspace_terminal_tariff_amount(?float $value): string {
    return $value===null ? '—' : number_format($value,floor($value)===$value ? 0 : 2,',',' ');
}

function workspace_terminal_tariff_matrix_label(string $service,string $condition,string $section,string $sheet): array {
    $parts=explode(' · ',$condition);
    $day=$stage=null;
    foreach ($parts as $part) {
        if (preg_match('/^\d+(?:\s*[-–—]\s*\d+)?\s+(?:день|дня|дней|сутки|суток)(?:[\s–—-]|$)/iu',$part)) $day=$part;
        if (in_array(mb_strtolower($part),['до окончания то','после окончания то'],true)) $stage=$part;
    }
    if (mb_strtolower($service)==='хранение контейнера' && $day!==null && $stage!==null) {
        $service=$day;
        $section='Стоимость хранения · '.mb_lcfirst($stage);
        $parts=[];
    }
    if ($sheet==='ОПАСКА') $section=($section ?: $sheet).' · опасный груз';
    $normalize=static fn(string $label): string => str_replace('ё','е',mb_strtolower($label));
    $visible=$normalize(implode(' ' ,[$service,$section]));
    foreach ($parts as $part) {
        if ($part==='') continue;
        $phrase=match ($part) {
            'Гружёный'=>'гружен', 'Порожний'=>'порожн', 'Контейнерный поезд'=>'контейнерного поезда',
            'Повагонная'=>'повагон', default=>$normalize($part),
        };
        if (!str_contains($visible,$phrase)) {
            $service.=' · '.$part;
            $visible.=' '.$phrase;
        }
    }
    return [$service,$section];
}

function workspace_terminal_tariff_matrix(array $data,int|string $selected,string $sectionFilter,string $query): array {
    $matrixTerminals=$sections=$sheetOptions=[];
    foreach ($data['terminals'] as $id=>$item) {
        if ($selected!=='' && (string)$selected!==(string)$id) continue;
        $name=$data['options'][$id];
        $modes=$item['scheme']==='Раздельный' ? ($item['modeOrder']??['ГТД','ВТТ']) : ['Общий'];
        if ($selected!=='' || $item['rows']) {
            $matrixTerminals[$id]=['name'=>$name,'modes'=>$modes];
        }
        $occurrences=[];
        foreach ($item['rows'] as $row) {
            $sheet=$row['section'];
            $sheetOptions[$sheet]=$sheet;
            if ($sectionFilter!=='' && $sheet!==$sectionFilter) continue;
            $condition=$row['matrixCondition']??$row['condition'];
            if (array_key_exists('sourceSection',$row)) {
                [$label,$section]=[$row['service'],$row['sourceSection']];
                if ($section==='' && str_starts_with(mb_strtolower($label),'терминальная обработка ')) {
                    $section='Обработка';
                }
                $sectionLabel=$section;
            } else {
                [$label,$section]=workspace_terminal_tariff_matrix_label($row['service'],$condition,$row['matrixSection']??'',$sheet);
                $sectionLabel=$section ?: $sheet;
            }
            $sectionKey=wjson([$sheet,$section]);
            $key=mb_strtolower(wjson([$row['service'],$condition,$row['unit']]));
            $mode=$row['mode'];
            $ordinal=$occurrences[$sectionKey][$key][$mode]??0;
            $occurrences[$sectionKey][$key][$mode]=$ordinal+1;
            $rowKey=$ordinal.':'.$key;
            $sections[$sectionKey][$rowKey]??=[
                'sheet'=>$sheet,'section'=>$section,'service'=>$label,
                'sectionLabel'=>$sectionLabel,
                'unit'=>$row['unit'],'prices'=>[],'matches'=>false,
            ];
            $entry=&$sections[$sectionKey][$rowKey];
            $displayMode=$modes===['Общий'] ? 'Общий' : $mode;
            $entry['prices'][$id][$displayMode]=$row;
            $entry['matches']=$entry['matches'] || $query==='' || mb_stripos(
                implode(' ',[$name,$row['service'],$row['condition'],$mode,$sheet,$section]),$query)!==false;
            unset($entry);
        }
    }
    $rows=$available=[];
    foreach ($sections as $entries) {
        foreach ($entries as $row) {
            if (!$row['matches']) continue;
            $rows[]=$row;
            foreach ($row['prices'] as $id=>$prices) {
                foreach ($matrixTerminals[$id]['modes'] as $mode) {
                    $rate=$prices[$mode]??$prices['Общий']??null;
                    foreach ($rate['rates']??[] as $size=>$amount) {
                        if ($amount!==null) $available[$id][$mode][$size]=true;
                    }
                }
            }
        }
    }
    foreach ($matrixTerminals as $id=>&$terminal) {
        $modes=[];
        foreach ($terminal['modes'] as $mode) {
            $sizes=array_values(array_intersect(TERMINAL_TARIFF_SIZES,array_keys($available[$id][$mode]??[])));
            if ($sizes) $modes[$mode]=$sizes;
        }
        if (!$modes) {
            unset($matrixTerminals[$id]);
            continue;
        }
        $terminal['modes']=$modes;
        $terminal['columnCount']=array_sum(array_map('count',$modes));
    }
    unset($terminal);
    if (!$matrixTerminals) $rows=[];
    return compact('matrixTerminals','rows','sheetOptions');
}

function workspace_terminal_tariffs(int $catalogId, array $filters): array {
    workspace_role_matrix_require('terminal.tariffs');
    workspace_require('catalog',(string)$catalogId,'view');
    $string=static fn(string $key): string => is_string($filters[$key]??null) ? mb_substr(trim($filters[$key]),0,160) : '';
    $date=workspace_terminal_tariff_date($string('tariffDate')) ?? workspace_terminal_tariff_today();
    $sheet=$string('tariffSheet');
    $query=$string('tariffQuery');
    $scope=(int)$string('tariffScope');
    $selected=$string('tariffTerminal');
    $data=workspace_terminal_tariff_data($catalogId,$date,$scope ? (string)$scope : $selected);
    $terminalOptions=$data['options'];
    if ($scope && !isset($data['catalog']['ids'][$scope])) throw new ApiError('not_found','Терминал не найден.',404);
    if ($scope) $scope=$data['catalog']['ids'][$scope];
    $terminal=$scope ?: ($data['catalog']['ids'][$selected]??$selected);
    if ($scope && !isset($data['options'][$terminal])) {
        $terminalOptions[$terminal]=$data['options'][$terminal]=$data['catalog']['labels'][$terminal];
        $data['terminals'][$terminal]=['scheme'=>'Единый','rows'=>[]];
    }
    ['matrixTerminals'=>$matrixTerminals,'rows'=>$rows,'sheetOptions'=>$sheetOptions]=
        workspace_terminal_tariff_matrix($data,$terminal,$sheet,$query);
    $canEditCatalog=workspace_can('catalog',(string)$catalogId,'edit');
    $canEdit=$canEditCatalog && workspace_role_matrix_can('tariffs.import');
    $canEditDiscount=$canEditCatalog && workspace_role_matrix_can('terminal.discounts') &&
        workspace_role_matrix_can('discounts.edit') && isset($data['catalog']['options'][$terminal]);
    $discountHistory=workspace_terminal_tariff_discount_history($catalogId);
    $canDownload=$terminal==='' || isset($data['catalog']['options'][$terminal]) ||
        (isset($data['complete']['matrix']) && isset($data['options'][$terminal]));
    $needsPrice=$scope && $canEdit && isset($data['catalog']['active'][$scope]) && isset($data['complete']['matrix']) &&
        !workspace_terminal_tariff_has_rates($data['terminals'][$terminal]??[]);
    $priceDates=array_column($data['terminals'][$terminal]['rows']??[],'from');
    $priceSince=$priceDates && workspace_terminal_tariff_has_rates($data['terminals'][$terminal]) ? max($priceDates) : null;
    $editionOptions=[];
    $editionDate='';
    $effectiveDates=array_fill_keys($data['editionDates'],true);
    $discounts=$terminal==='' ? $discountHistory : array_intersect_key($discountHistory,[$terminal=>true]);
    foreach ($discounts as $cells) {
        foreach ($cells as $versions) $effectiveDates+=array_fill_keys(array_keys($versions),true);
    }
    krsort($effectiveDates,SORT_STRING);
    foreach (array_keys($effectiveDates) as $start) {
        $editionOptions[]=['value'=>$start,'label'=>'с '.(new DateTimeImmutable($start))->format('d.m.Y')];
        if ($editionDate==='' && $start<=$date) $editionDate=$start;
    }
    return compact('date','editionDate','editionOptions','sheet','terminal','scope','query','rows','matrixTerminals',
        'terminalOptions','canEdit','canEditDiscount','discountHistory','canDownload','needsPrice','priceSince');
}
