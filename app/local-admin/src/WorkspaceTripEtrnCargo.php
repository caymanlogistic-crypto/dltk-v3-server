<?php
declare(strict_types=1);

function workspace_trip_etrn_moscow_day(string $date): ?string {
    if (!preg_match('/^\d{4}-\d{2}-\d{2}(?:T(?:[01]\d|2[0-3]):[0-5]\d:[0-5]\d(?:\.\d+)?(?:Z|[+-](?:0\d|1[0-4]):[0-5]\d))?$/D',$date)
        || !workspace_trip_move_date_valid(substr($date,0,10))) return null;
    $moscow=new DateTimeZone('Europe/Moscow');
    return (new DateTimeImmutable($date,$moscow))->setTimezone($moscow)->format('Y-m-d');
}

function workspace_trip_etrn_loading_day(array $info,string $slot,string $plate): ?string {
    $slot=vitrine_slot_input($slot)??'';
    if ($plate==='' || !preg_match('/ - (\d{2}\.\d{2}\.\d{2})$/D',$slot,$parts)) return null;
    $registered=(string)($info['vehicles']['currentVehicle']['vehicle']['registrationNumber']??'');
    if ($registered==='' || workspace_fleet_plate_key($registered)!==workspace_fleet_plate_key($plate)) return null;
    $slotDay=workspace_trip_date_key($parts[1]);
    $days=[];
    foreach ($info['routePoints']??[] as $point) {
        $time=$point['actionStartedAt']??'';
        if (($point['type']??'')!=='loading' || $time==='') continue;
        if (!is_string($time) || strlen($time)<=10 || ($day=workspace_trip_etrn_moscow_day($time))===null) return null;
        $days[]=$day;
    }
    return array_values(array_unique($days))===[$slotDay] ? $slotDay : null;
}

function workspace_trip_etrn_kontur_cargo(array $info): array {
    $items=$info['cargoInfo']['cargoItems']??[];
    if (!is_array($items) || count($items)!==1) return [];
    $item=reset($items);
    $result=['cargoPlaces'=>workspace_trip_etrn_cargo_places((string)($item['numberOfCargoSpaces']??''))];
    foreach (['gross','net'] as $name) {
        $weight=$item['plannedWeight'][$name]??[];
        $number=(string)($weight['value']??'');
        if (($weight['unit']??null)==='kilograms' && workspace_trip_etrn_weight_number($number)!==null) {
            $result[$name]=$number;
        }
    }
    return array_filter($result,static fn(string $value): bool=>$value!=='');
}
