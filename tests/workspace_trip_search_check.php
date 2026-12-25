<?php
declare(strict_types=1);

require_once __DIR__.'/../app/local-admin/src/WorkspaceTripSearch.php';

$spaces=["\u{00A0}","\u{202F}"];
$cases=[
    ['0','Рейс 0',true],
    ['00','Рейс 0',false],
    ['00','Рейс 001',true],
    ['000123','КТК 123',false],
    ['000123','КТК 000123-А',true],
    ['1234567890123456789012345','№1234567890123456789012345',true],
    ['123','',false],
    ['123','12 3',false],
    ['123',"12\u{00A0}3",false],
    ['123',"12\u{202F}3",false],
    ['123',"12\0".'3',false],
    ['123',"ABC\0".'123',true],
    ['12 345',"12\u{00A0}345,67",true],
    ['12 345',"12\u{202F}345,67",true],
    ['12 345',vitrine_compact_display('12345','money'),true],
    ['04.03',vitrine_compact_display('2026-03-04','date'),true],
    ['-0,05','-0,05 руб.',true],
    ['+7 (800)','Тел. +7 (800) 100',true],
    ['а123ве','А123ВЕ 77',true],
    ['рейс','РЕЙС 123',true],
    ['рейс 01',"РЕЙС\u{202F}01",true],
    ['１２','Рейс １２',true],
    ['12','Рейс １２',false],
    ['١٢','Рейс 12',false],
    ["1\0".'2',"1\0".'2',true],
    ["1\0".'2','12',false],
];
foreach ($cases as [$query,$value,$expected]) {
    $contains=workspace_trip_search_predicate($query,$spaces);
    if ($contains($value)!==$expected) {
        throw new RuntimeException('Unexpected search result for '.json_encode([$query,$value],JSON_UNESCAPED_UNICODE));
    }
}
echo 'Trip search: '.count($cases)." cases passed\n";
