<?php
declare(strict_types=1);

const WORKSPACE_TRIP_INITIAL_ROW_HEIGHT = 32;

function workspace_trip_viewport_cookie(): string {
    return runtime_config()['APP_SESSION_COOKIE'].'_trip_viewport_v2';
}

function workspace_trip_viewport_hint(array $grid): ?array {
    $raw = $_COOKIE[workspace_trip_viewport_cookie()] ?? null;
    if (!is_string($raw) || strlen($raw)>3072) return null;
    $saved = json_decode($raw,true,8);
    if (!is_array($saved) || ($saved['account']??null)!==workspace_current_user()['id']) return null;
    $position = $saved['views'][$grid['tripView']??''] ?? null;
    if (!is_array($position) || !is_numeric($position['top']??null)) return null;
    return $position;
}

function workspace_trip_viewport_number(mixed $value, int $maximum): int|float {
    return (is_int($value) || is_float($value)) && is_finite($value) ? max(0,min($maximum,$value)) : 0;
}

/** Prepare only the initial viewport, from the same ranks, gaps and records published in the manifest. */
function workspace_trip_initial_window(array $manifest, bool $canDraft, int $generalDrafts, ?array $hint, int $height,
    ?int $firstTodayRow=null, ?int $dividerHeight=null): array {
    $ids = $manifest['rowIds'];
    $markers = $manifest['tripDateGroups'] ?? [];
    $today = $manifest['tripDateToday'] ?? null;
    $entries = $byRow = $byDay = $dayEnd = [];
    $record = 0;
    $ariaRow = 2;
    $hasDatedGroup=false;
    foreach ($markers as $marker) {
        $day = $marker['key'];
        $byDay[$day] = count($entries);
        $datedGroup=$day!=='undated' && $day!=='ambiguous';
        if ($dividerHeight===null ? $day!=='undated' : ($datedGroup && $hasDatedGroup)) $entries[] = ['divider'=>$marker];
        $hasDatedGroup=$hasDatedGroup || $datedGroup;
        $dated = $canDraft && workspace_trip_move_date_valid($day);
        $gaps = $dated ? ($marker['slots']['before'] ?? []) : [];
        $previousGaps = count(array_filter($gaps,static fn(array $gap): bool=>$gap[1]<WORKSPACE_TRIP_FIRST_VACATED_SLOT));
        $tail = $dated ? max(0,3-$previousGaps,10-$marker['count']-count($gaps)) : 0;
        $next = $marker['slots']['next'] ?? 1;
        $tail = min($tail,max(0,WORKSPACE_TRIP_FIRST_VACATED_SLOT-$next));
        $vacatedLabels = [];
        if ($previousGaps<count($gaps)) {
            $reserved = array_column($gaps,1);
            sort($reserved,SORT_NUMERIC);
            $used = array_fill_keys($reserved,true);
            for ($slot=$next;$slot<$next+$tail;$slot++) $used[$slot]=true;
            $label=1;
            foreach ($reserved as $slot) {
                if ($slot<WORKSPACE_TRIP_FIRST_VACATED_SLOT) continue;
                while (isset($used[$label])) $label++;
                $vacatedLabels[$slot]=$label++;
            }
        }
        $addDraft = static function(int $slot) use (&$entries,&$ariaRow,$day,$marker,$vacatedLabels): void {
            $key = (int)('-'.str_replace('-','',$day).str_pad((string)$slot,$slot<=10 ? 2 : 4,'0',STR_PAD_LEFT));
            $entries[] = ['draft'=>$key,'draftLabel'=>$vacatedLabels[$slot]??$slot,
                'day'=>$day,'anchor'=>$marker['rowId'],'ariaRow'=>$ariaRow++];
        };
        $gap = 0;
        for ($before=0;$before<=$marker['count'];$before++) {
            while (($gaps[$gap][0]??null)===$before) $addDraft($gaps[$gap++][1]);
            if ($before===$marker['count']) break;
            $id = $ids[$record++];
            $byRow[$id] = count($entries);
            $entries[] = ['row'=>$id,'day'=>$day,'ariaRow'=>$ariaRow++];
        }
        for ($i=0;$i<$tail;$i++) $addDraft($next++);
        $dayEnd[$day] = count($entries);
    }
    for (;$record<count($ids);$record++) {
        $byRow[$ids[$record]] = count($entries);
        $entries[] = ['row'=>$ids[$record],'ariaRow'=>$ariaRow++];
    }

    $rowHeight = WORKSPACE_TRIP_INITIAL_ROW_HEIGHT;
    $offsets = [0];
    if ($dividerHeight!==null) {
        foreach ($entries as $index=>$entry) {
            $offsets[]=$offsets[$index]+(isset($entry['divider']) ? $dividerHeight : $rowHeight);
        }
    }
    $offset=static fn(int $index): int => $offsets[$index]??$index*$rowHeight;
    $unitAt=static function(int|float $position) use ($dividerHeight,$rowHeight,$offsets): int {
        if ($dividerHeight===null) return (int)floor($position/$rowHeight);
        $from=0;
        $to=count($offsets)-1;
        while ($from<$to) {
            $mid=intdiv($from+$to+1,2);
            if ($offsets[$mid]<=$position) $from=$mid;
            else $to=$mid-1;
        }
        return $from;
    };
    $anchor = $hint['row'] ?? '';
    $unit = is_string($anchor) || is_int($anchor) ? ($byRow[$anchor]??null) : null;
    $day = is_string($hint['day']??null) ? $hint['day'] : null;
    if ($hint===null) {
        $top = $offset($byDay[$today??'']??$byRow[$firstTodayRow??'']??0);
    } elseif ($unit!==null && ($day===null || ($entries[$unit]['day']??null)===$day) && is_numeric($hint['offset']??null)) {
        $top = $offset($unit) + workspace_trip_viewport_number($hint['offset'],$rowHeight-1);
    } elseif ($day!==null && isset($byDay[$day]) && is_numeric($hint['dayOffset']??null)) {
        $top = $offset($byDay[$day]) + workspace_trip_viewport_number($hint['dayOffset'],$offset($dayEnd[$day])-$offset($byDay[$day])-1);
    } else {
        $top = workspace_trip_viewport_number($hint['top']??0,30000000);
    }
    $length = count($entries);
    // A previous position can be outside a shorter search/filter result. Render its clamped viewport.
    $units = max(1,min(512,(int)workspace_trip_viewport_number($hint['units']??ceil($height/$rowHeight),512)));
    $top = min($top,max(0,$offset($length)+($generalDrafts-$units)*$rowHeight));
    $visibleStart = max(0,min($length-1,$unitAt($top)));
    // Keep the first view inside the browser's three-row refill margin without serializing its full scroll buffer.
    $start = max(0,$visibleStart-4);
    $end = min($length,$unitAt($top+$units*$rowHeight)+8);
    return ['start'=>$start,'end'=>$end,'length'=>$length,'entries'=>array_slice($entries,$start,$end-$start),
        'top'=>$top,'left'=>workspace_trip_viewport_number($hint['left']??0,1000000),'firstTodayRow'=>$firstTodayRow]
        + ($dividerHeight===null ? [] : ['topSpacer'=>$offset($start),'bottomSpacer'=>$offset($length)-$offset($end)]);
}
