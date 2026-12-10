<?php
declare(strict_types=1);

/** Clipboard format compatibility only; this does not define business field types. */
function vitrine_clipboard_kind(array $cell, string $letter): string {
    if ($letter === 'A') return 'status';
    $value = $cell['effectiveValue'] ?? $cell['userEnteredValue'] ?? [];
    if (array_key_exists('stringValue', $value) || array_key_exists('errorValue', $value) || array_key_exists('formulaValue', $value)) return 'text';
    if (array_key_exists('boolValue', $value)) return 'boolean';
    $format = $cell['effectiveFormat']['numberFormat']['type'] ?? $cell['userEnteredFormat']['numberFormat']['type'] ?? '';
    $numeric = array_key_exists('numberValue', $value);
    if ($numeric || $value === []) {
        if ($format === 'DATE') return 'date';
        if ($format === 'DATE_TIME') return 'datetime';
        if ($format === 'TIME') return 'time';
        if ($numeric || in_array($format, ['NUMBER', 'PERCENT', 'CURRENCY', 'SCIENTIFIC'], true)) return 'number';
    }
    return 'text';
}

function vitrine_clipboard_status_key(string $value): string {
    return mb_strtolower(trim((string)preg_replace('/[\s\x{00A0}\x{202F}]+/u', ' ', $value)), 'UTF-8');
}

function vitrine_clipboard_date(string $value): bool {
    if (preg_match('/^(\d{2})\.(\d{2})\.(\d{4})$/D', $value, $m)) return checkdate((int)$m[2], (int)$m[1], (int)$m[3]);
    if (preg_match('/^(\d{4})-(\d{2})-(\d{2})$/D', $value, $m)) return checkdate((int)$m[2], (int)$m[3], (int)$m[1]);
    return false;
}

function vitrine_clipboard_time(string $value): bool {
    if (!preg_match('/^(\d{1,2}):(\d{2})(?::(\d{2}))?$/D', $value, $m)) return false;
    return (int)$m[1] < 24 && (int)$m[2] < 60 && (!isset($m[3]) || (int)$m[3] < 60);
}

function vitrine_time_input(string $value): ?string {
    $value = trim($value);
    if ($value === '') return '';
    if (preg_match('/^\d{3,4}$/D', $value)) {
        $value = str_pad($value,4,'0',STR_PAD_LEFT);
        $value = substr($value,0,2).':'.substr($value,2,2);
    }
    if (!vitrine_clipboard_time($value)) return null;
    return str_pad($value, strlen($value) + (strpos($value,':') === 1 ? 1 : 0), '0', STR_PAD_LEFT);
}

function vitrine_time_range_input(string $value): ?string {
    $value=trim($value);
    if (preg_match('/^([0-9]{4})([0-9]{4})$/D',$value,$parts)) {
        [, $from,$to]=$parts;
    } elseif (preg_match('/^(?:с\s+)?([0-9]{1,4}(?::[0-9]{2})?)\s*(?:[-‐‑–—]|до)\s*([0-9]{1,4}(?::[0-9]{2})?)$/iuD',$value,$parts)) {
        [, $from,$to]=$parts;
        if (strlen($from)<=2 && strlen($to)<=2) {
            $from.=':00';
            $to.=':00';
        }
    } else {
        $time=vitrine_time_input($value);
        return $time!==null && ($time==='' || strlen($time)===5) ? $time : null;
    }
    $from=vitrine_time_input($from);
    $to=vitrine_time_input($to);
    return $from!==null && $to!==null ? $from.'–'.$to : null;
}

/** ISO 6346 identification of a freight container, including the check digit. */
function vitrine_container_input(string $value): ?string {
    $value = trim($value);
    if ($value === '') return '';
    $value = strtoupper(preg_replace('/[ \t\x{00A0}\x{202F}-]+/u','',$value) ?? $value);
    if (!preg_match('/^[A-Z]{3}U[0-9]{7}$/D',$value)) return null;
    $sum = 0;
    for ($position=0;$position<10;$position++) {
        $code = ord($value[$position]);
        $number = $position < 4 ? $code-55 : $code-48;
        // The ISO letter values skip multiples of 11.
        if ($position < 4) $number += intdiv($number-1,10);
        $sum += $number * (1 << $position);
    }
    return $sum % 11 % 10 === (int)$value[10] ? $value : null;
}

function vitrine_grouped_decimal_input(string $value,int $precision,bool $padFraction=false): ?string {
    $value=trim($value);
    if ($value==='') return '';
    $pattern='/^([0-9]+|[0-9]{1,3}(?:[ \x{00A0}\x{202F}][0-9]{3})+)(?:[.,]([0-9]{1,'.$precision.'}))?$/uD';
    if (!preg_match($pattern,$value,$match)) return null;
    $whole=vitrine_compact_input($match[1],'weight');
    if ($whole===null) return null;
    $fraction=rtrim($match[2]??'','0');
    return $whole.($fraction==='' ? '' : ','.($padFraction ? str_pad($fraction,$precision,'0') : $fraction));
}

function vitrine_cargo_weights_input(string $value): ?string {
    $entries=explode('/',$value,2);
    $net=vitrine_grouped_decimal_input($entries[0],3);
    if (!isset($entries[1])) return $net;
    if (trim($entries[0])==='—') $net='';
    $gross=vitrine_grouped_decimal_input($entries[1],3);
    if ($net===null || $gross===null || ($net==='' && $gross==='')) return null;
    if ($gross==='') return $net;
    return ($net==='' ? '—' : $net).' / '.$gross;
}

/** Normalize the compact fields in «Вывоз». */
function vitrine_compact_input(string $value, string $kind): ?string {
    $value = trim($value);
    if ($value === '') return '';
    if ($kind === 'container') return vitrine_container_input($value);
    if ($kind === 'documentDate') {
        if (preg_match('/^([0-9]{2})([0-9]{2})(20[0-9]{2})$/D',$value,$date)) {
            $value="$date[1].$date[2].$date[3]";
        } elseif (preg_match('/^(20[0-9]{2})-([0-9]{2})-([0-9]{2})$/D',$value,$date)) {
            $value="$date[3].$date[2].$date[1]";
        }
        return preg_match('/^[0-9]{2}\.[0-9]{2}\.20[0-9]{2}$/D',$value) && vitrine_clipboard_date($value)
            ? $value : null;
    }
    if ($kind==='decimal-weight') return vitrine_grouped_decimal_input($value,2);
    if ($kind==='cargo-value') {
        $value=preg_replace('/^\h+|\h+$/u','',$value)??$value;
        return vitrine_grouped_decimal_input($value,2,padFraction:true);
    }
    if ($kind==='cargo-weights') return vitrine_cargo_weights_input($value);
    if (vitrine_compact_integer_bounds($kind)!==null) {
        if (!preg_match('/^(?:[0-9]+|[0-9]{1,3}(?:[ \x{00A0}\x{202F}][0-9]{3})+)$/uD',$value)) return null;
        $digits = str_replace([' ',"\u{00A0}","\u{202F}"],'',$value);
        if (strlen($digits)>15000) return null;
        $digits = ltrim($digits,'0') ?: '0';
        return strrev(implode(' ',str_split(strrev($digits),3)));
    }
    if ($kind === 'time-range') return vitrine_time_range_input($value);
    if ($kind === 'time') {
        $time = vitrine_time_input($value);
        return $time !== null && strlen($time) === 5 ? $time : null;
    }
    if (preg_match('/^20([0-9]{2})-([0-9]{2})-([0-9]{2})$/D',$value,$iso)) {
        $value = "$iso[3].$iso[2].$iso[1]";
    }
    if (!preg_match('/^([0-9]{2})([0-9]{2})([0-9]{2})$/D',$value,$date)
        && !preg_match('/^([0-9]{2})\.([0-9]{2})\.(?:20)?([0-9]{2})$/D',$value,$date)) return null;
    [, $day, $month, $year] = $date;
    return checkdate((int)$month,(int)$day,2000+(int)$year) ? "$day.$month.$year" : null;
}

/** Normalize a slot request, an hourly interval or two consecutive calendar dates. */
function vitrine_slot_input(string $value): ?string {
    $value = trim($value);
    if ($value === '') return '';
    if (preg_match('/^слот[\s\x{00A0}\x{202F}]*\?$/iuD',$value)) return 'Слот?';
    if (str_contains($value,'/')) return vitrine_slot_day_range_input($value);
    if (preg_match('/^с ([0-9]{2}) до ([0-9]{2}) - ([0-9]{2})\.([0-9]{2})\.(?:20)?([0-9]{2})$/uD',$value,$parts)) {
        $value = implode('',array_slice($parts,1));
    }
    if (!preg_match('/^([0-9]{2})([0-9]{2})([0-9]{2})([0-9]{2})([0-9]{2})$/D',$value,$parts)) return null;
    [, $from, $to, $day, $month, $year] = $parts;
    if ((int)$from>23 || (int)$to>23 || !checkdate((int)$month,(int)$day,2000+(int)$year)) return null;
    return "с $from до $to - $day.$month.$year";
}

function vitrine_slot_day_range_input(string $value): ?string {
    if (!preg_match('~^([0-9]{2})(?:/([0-9]{2})(?:/([0-9]{2}))?)?\h*[-‐‑–—]\h*([0-9]{2})/([0-9]{2})/([0-9]{2})$~uD',
        $value,$parts,PREG_UNMATCHED_AS_NULL)) return null;
    [, $first, $firstMonth, $firstYear, $last, $lastMonth, $lastYear]=$parts;
    $startMonth=$firstMonth ?? $lastMonth;
    $startYear=$firstYear ?? sprintf('%02d',(int)$lastYear-($startMonth>$lastMonth ? 1 : 0));
    if ((int)$startYear<0 || !checkdate((int)$startMonth,(int)$first,2000+(int)$startYear)
        || !checkdate((int)$lastMonth,(int)$last,2000+(int)$lastYear)) return null;
    $start=new DateTimeImmutable("20$startYear-$startMonth-$first",new DateTimeZone('UTC'));
    if ($start->modify('+1 day')->format('Y-m-d')!=="20$lastYear-$lastMonth-$last") return null;
    if ($startYear!==$lastYear) return "$first/$startMonth/{$startYear}–$last/$lastMonth/$lastYear";
    if ($startMonth!==$lastMonth) return "$first/{$startMonth}–$last/$lastMonth/$lastYear";
    return "{$first}–$last/$lastMonth/$lastYear";
}

function vitrine_legacy_slot_interval(string $value): bool {
    return preg_match('/^([0-9]{1,2})-([0-9]{1,2}) ([0-9]{1,2})\.([0-9]{1,2})$/D',$value,$parts)===1
        && (int)$parts[1]<=23 && (int)$parts[2]<=23 && checkdate((int)$parts[4],(int)$parts[3],2000);
}

/** Check a normalized date against Moscow calendar days. */
function vitrine_date_in_window(string $normalized, int $daysBack, int $daysAhead, ?DateTimeImmutable $now = null): bool {
    if (!preg_match('/([0-9]{2})\.([0-9]{2})\.([0-9]{2})$/D',$normalized,$date)) return true;
    [, $day, $month, $year] = $date;
    $timezone = new DateTimeZone('Europe/Moscow');
    $today = ($now ?? new DateTimeImmutable())->setTimezone($timezone);
    $value = "20$year-$month-$day";
    $earliest = $today->modify("-$daysBack days")->format('Y-m-d');
    $latest = $today->modify("+$daysAhead days")->format('Y-m-d');
    return $value >= $earliest && $value <= $latest;
}

function vitrine_compact_display(string $value,?string $kind): string {
    if ($kind===null || (!in_array($kind,['date','documentDate','time','time-range','decimal-weight','cargo-weights','cargo-value'],true) && vitrine_compact_integer_bounds($kind)===null)) {
        return $value;
    }
    return vitrine_compact_input($value,$kind)??$value;
}

function vitrine_compact_integer_bounds(string $kind): ?array {
    return match ($kind) {
        'weight'=>[1000,50000],
        'distance'=>[1,10000],
        'money'=>[1000,9999999],
        'cargo-places'=>[1,10000],
        default=>null,
    };
}

function vitrine_compact_integer_in_range(string $formatted,array $bounds): bool {
    $digits=str_replace(' ','',$formatted);
    return $digits==='' || ($digits >= $bounds[0] && $digits <= $bounds[1]);
}

function vitrine_weight_in_range(string $formatted): bool {
    return vitrine_compact_integer_in_range($formatted,vitrine_compact_integer_bounds('weight'));
}

function vitrine_cargo_value_in_range(string $formatted): bool {
    $rubles=str_replace([' ', ','],['','.'],$formatted);
    return $rubles==='' || ($rubles>=1000 && $rubles<=99999999);
}

function vitrine_trip_weight_paste(string $table,string $column): bool {
    return $table==='vyvoz' && $column==='J';
}

function vitrine_trip_weight_paste_value(string $value): string {
    if (str_contains($value,'/')) {
        throw new ApiError('invalid_weight','Вставьте один вес. Для нетто и брутто груза используйте AI.');
    }
    $digits=preg_replace('/[^0-9]/','',$value);
    if (($digits==='' && $value!=='') || strlen($digits)>15000) {
        throw new ApiError('invalid_weight','Вставьте вес, содержащий от 1 до 15 000 цифр.');
    }
    return $digits;
}

/** Validate pasted text without coercing it, evaluating formulas, or rewriting the source. */
function vitrine_clipboard_accepts(string $value, string $kind, array $choices = []): bool {
    if (!mb_check_encoding($value, 'UTF-8') || mb_strlen($value, 'UTF-8') > 20000) return false;
    // An empty clipboard value clears the cell; missing data is not a format error.
    if ($value === '') return true;
    if ($choices !== []) {
        $found = false;
        foreach ($choices as $choice) {
            if (!is_scalar($choice)) continue;
            if ($kind === 'status' ? vitrine_clipboard_status_key($value) === vitrine_clipboard_status_key((string)$choice) : $value === (string)$choice) {
                $found = true;
                break;
            }
        }
        if (!$found) return false;
    }
    $trimmed = trim($value);
    return match ($kind) {
        'text' => true,
        'status' => $choices !== [],
        'boolean' => in_array(strtoupper($trimmed), ['TRUE', 'FALSE'], true),
        'date' => vitrine_clipboard_date($trimmed),
        'time' => vitrine_clipboard_time($trimmed),
        'slot' => vitrine_slot_input($value) !== null,
        'datetime' => preg_match('/^(.+?)[ T](\d{1,2}:\d{2}(?::\d{2})?)$/D', $trimmed, $m) === 1 && vitrine_clipboard_date($m[1]) && vitrine_clipboard_time($m[2]),
        // Displayed numbers may carry locale grouping and a percent/currency suffix.
        // Currency/percent are formats of a number, not separately inferred business types.
        'number' => preg_match('/^[+-]?(?:\d+|\d{1,3}(?:[ \x{00A0}\x{202F}]\d{3})+)(?:[.,]\d+)?(?:[eE][+-]?\d+)?(?:[ \x{00A0}\x{202F}]*(?:[%₽€$]|руб\.?))?$/uD', $trimmed) === 1,
        default => false,
    };
}
