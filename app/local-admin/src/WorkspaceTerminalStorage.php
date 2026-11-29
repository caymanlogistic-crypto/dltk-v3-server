<?php
declare(strict_types=1);

require_once __DIR__.'/WorkspaceTerminalTariffs.php';

const TERMINAL_STORAGE_MODES = ['ГТД','ВТТ'];

function workspace_trip_storage_mode(string $value): string {
    $mode=mb_strtoupper(trim($value));
    return in_array($mode,TERMINAL_STORAGE_MODES,true) ? $mode : '';
}

function workspace_trip_tariff_mode(string $value): string {
    return trim($value)==='' ? 'ВТТ' : workspace_trip_storage_mode($value);
}

function workspace_terminal_storage_tiers(array $rows,string $stage,int $size,string $date,string $mode): array {
    $stageRows=array_filter($rows,static fn(array $row): bool=>
        $row['section']==='Терминалы' && ($row['storage']['stage']??null)===$stage);
    $split=array_filter($stageRows,static fn(array $row): bool=>in_array($row['mode'],TERMINAL_STORAGE_MODES,true));
    if ($split && $mode==='') throw new ApiError('storage_mode','Выберите ГТД или ВТТ в столбце AZ.');
    $tariffMode=$split ? $mode : 'Общий';
    $selected=array_filter($stageRows,static fn(array $row): bool=>$row['mode']===$tariffMode);

    $norms=$rates=[];
    foreach ($selected as $row) {
        $storage=$row['storage'];
        $value=$row['rawRates'][$size]??null;
        if (!is_numeric($value)) continue;
        if ($storage['kind']==='free_days' && (float)$value>=0 && floor((float)$value)==(float)$value) {
            $norms[]=(int)$value;
        }
        if ($storage['kind']==='daily_rate' && (float)$value>0 && (int)($storage['dayFrom']??0)>0) {
            $rates[]=['first'=>(int)$storage['dayFrom'],'last'=>$storage['dayTo']??PHP_INT_MAX,
                'cents'=>(int)round((float)$value*100)];
        }
    }
    if (count($norms)!==1) {
        $phase=$stage==='before_clearance' ? 'на СВХ' : 'после выпуска';
        $block=$split ? ' в блоке '.$tariffMode : '';
        throw new ApiError('storage_norm','Не удалось определить бесплатный срок '.$phase.$block.' на '.$date.'.');
    }
    $freeDays=$norms[0];
    $rates=array_values(array_filter($rates,static fn(array $rate): bool=>$rate['last']>$freeDays));
    foreach ($rates as &$rate) $rate['first']=max($rate['first'],$freeDays+1);
    unset($rate);
    if ($freeDays) $rates[]=['first'=>1,'last'=>$freeDays,'cents'=>0];
    usort($rates,static fn(array $a,array $b): int=>$a['first']<=>$b['first']);
    return $rates;
}

function workspace_terminal_storage_calculate(
    string $closed,string $released,?string $departed,int $size,array $editionDates,callable $rowsAt,string $mode=''
): array {
    if (workspace_terminal_tariff_date($closed)===null || workspace_terminal_tariff_date($released)===null
        || ($departed!==null && workspace_terminal_tariff_date($departed)===null)) {
        throw new ApiError('storage_date','Укажите корректные календарные даты.');
    }
    if ($closed>$released || ($departed!==null && $released>$departed)) {
        throw new ApiError('storage_date_order','Даты должны идти по порядку: закрытие, выпуск, убытие.');
    }
    if (!in_array($size,TERMINAL_TARIFF_SIZES,true)) throw new ApiError('storage_size','Выберите размер контейнера.');

    $day=static fn(string $date): DateTimeImmutable=>new DateTimeImmutable($date,new DateTimeZone('UTC'));
    $release=$day($released);
    $stages=[];
    if ($closed<$released) $stages['before_clearance']=[$day($closed),$release];
    if ($departed!==null) {
        $terminalStart=$closed===$released ? $release : $release->modify('+1 day');
        $depart=$day($departed);
        if ($terminalStart<=$depart) $stages['after_clearance']=[$terminalStart,$depart];
    }

    sort($editionDates,SORT_STRING);
    $rowsByEdition=$segments=[];
    $total=0;
    foreach ($stages as $stage=>[$first,$last]) {
        $boundaries=[$first->format('Y-m-d')];
        foreach ($editionDates as $editionDate) {
            if ($editionDate>$first->format('Y-m-d') && $editionDate<=$last->format('Y-m-d')) $boundaries[]=$editionDate;
        }
        foreach ($boundaries as $index=>$boundary) {
            $edition=null;
            foreach ($editionDates as $available) {
                if ($available>$boundary) break;
                $edition=$available;
            }
            if ($edition===null) {
                $message='Нет действующего прайса на '.$day($boundary)->format('d.m.Y').'.';
                if ($editionDates) {
                    $message.=' Первая редакция прайса действует с '.$day($editionDates[0])->format('d.m.Y').'.';
                }
                throw new ApiError('storage_tariff_date',$message);
            }
            $rowsByEdition[$boundary]??=$rowsAt($boundary);
            $tiers=workspace_terminal_storage_tiers($rowsByEdition[$boundary],$stage,$size,$boundary,$mode);
            $end=isset($boundaries[$index+1]) ? $day($boundaries[$index+1])->modify('-1 day') : $last;
            $ordinal=(int)$first->diff($day($boundary))->days+1;
            $lastOrdinal=(int)$first->diff($end)->days+1;
            foreach ($tiers as $position=>$tier) {
                if ($ordinal>$lastOrdinal) break;
                if ($tier['last']<$ordinal) continue;
                if ($tier['first']>$ordinal || ($position>0 && $tiers[$position-1]['last']>=$ordinal)) {
                    throw new ApiError('storage_rate','Проверьте ставку на '.$ordinal.'-е сутки хранения по прайсу на '.$boundary.'.');
                }
                $through=min($lastOrdinal,$tier['last']);
                $nextStart=$tiers[$position+1]['first']??PHP_INT_MAX;
                if ($nextStart<=$through) {
                    throw new ApiError('storage_rate','В прайсе на '.$boundary.' пересекаются ставки на '.$nextStart.'-е сутки хранения.');
                }
                $days=$through-$ordinal+1;
                $rate=$tier['cents'];
                $amount=$rate*$days;
                $segmentDay=$first->modify('+'.($ordinal-1).' days')->format('Y-m-d');
                $segmentEnd=$first->modify('+'.($through-1).' days')->format('Y-m-d');
                $segments[]=['stage'=>$stage,'from'=>$segmentDay,'through'=>$segmentEnd,'firstDay'=>$ordinal,
                    'lastDay'=>$through,'days'=>$days,'rate'=>$rate,'amount'=>$amount,'edition'=>$edition];
                $total+=$amount;
                $ordinal=$through+1;
            }
            if ($ordinal<=$lastOrdinal) {
                throw new ApiError('storage_rate','Нет ставки на '.$ordinal.'-е сутки хранения по прайсу на '.$boundary.'.');
            }
        }
    }
    return ['total'=>$total,'segments'=>$segments];
}
