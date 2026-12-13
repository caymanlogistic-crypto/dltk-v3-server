<?php
declare(strict_types=1);

function workspace_trip_etrn_loading_matches(array $info,string $slot,string $plate): bool {
    $slot=vitrine_slot_input($slot)??'';
    if ($plate==='' || !preg_match('/ - (\d{2}\.\d{2}\.\d{2})$/D',$slot,$parts)) return false;
    $registered=(string)($info['vehicles']['currentVehicle']['vehicle']['registrationNumber']??'');
    if ($registered==='' || workspace_fleet_plate_key($registered)!==workspace_fleet_plate_key($plate)) return false;
    $days=[];
    foreach ($info['routePoints']??[] as $point) {
        $time=$point['actionStartedAt']??'';
        if (($point['type']??'')!=='loading' || !is_string($time)
            || !preg_match('/^\d{4}-\d{2}-\d{2}T\d{2}:\d{2}:\d{2}(?:\.\d+)?(?:Z|[+-]\d{2}:\d{2})$/D',$time)) continue;
        try {
            $days[]=(new DateTimeImmutable($time))->setTimezone(new DateTimeZone('Europe/Moscow'))->format('d.m.y');
        } catch (Exception) {
            return false;
        }
    }
    return array_values(array_unique($days))===[$parts[1]];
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
