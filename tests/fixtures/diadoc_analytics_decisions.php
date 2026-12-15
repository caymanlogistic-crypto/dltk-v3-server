<?php
declare(strict_types=1);

return static function(DateTimeImmutable $day): array {
    $asUtc=static fn(DateTimeImmutable $date): string=>$date->setTimezone(new DateTimeZone('UTC'))->format('Y-m-d H:i:s');
    $line=static fn(int $trip,?string $container,?int $incomingMinor,int $baseMinor,
        string $key='transport',string $service='Перевозка'): array=>
        compact('trip','container','incomingMinor','baseMinor','key','service')+
        ['recordId'=>200000+$trip,'issue'=>null,'differenceMinor'=>$incomingMinor===null ? null : $incomingMinor-$baseMinor];
    $approved=[
        'id'=>42,'document_id'=>10042,'bucket'=>'carriers','state'=>'approved','has_difference'=>1,
        'source_revision'=>'archive-1','comparison_revision'=>'comparison-1','assigned_role'=>'directory_senior_logist',
        'approved_at'=>$asUtc($day->setTime(0,5)),'accepted_at'=>null,
        'decided_by'=>11,'decided_by_name'=>'Учебный старший логист','comment'=>'Сверены реестр и услуги.',
        'comparison'=>['number'=>'УЧ-42','supplier'=>'ООО «Учебный перевозчик»','lines'=>[
            ['trip'=>901]+$line(101,'TEST0000001',970000,1000000),
            $line(102,'TEST0000002',1050300,1000000),
            $line(102,'TEST0000002',49700,100000,'idle','Простой'),
            ['type'=>'part_of_carrier_rate']+$line(104,'TEST0000004',900000,1000000),
            ['issue'=>'Рейс не сопоставлен']+$line(105,'TEST0000005',900000,1000000),
        ],'registryTripTotals'=>[
            $line(101,'TEST0000001',970000,1000000),$line(102,'TEST0000002',1100000,1100000),
        ]],
    ];
    $copied=static function(int $id,array $changes=[],array $comparison=[]) use ($approved): array {
        return $changes+['id'=>$id,'document_id'=>10000+$id,
            'comparison'=>$comparison+['number'=>'УЧ-'.$id]+$approved['comparison']]+$approved;
    };
    return [
        $approved,
        $copied(43,['bucket'=>'terminals','assigned_role'=>'directory_senior_manager','decided_by'=>12,
            'decided_by_name'=>'Учебный старший менеджер','approved_at'=>$asUtc($day->setTime(9,30)),'comment'=>null],
            ['supplier'=>'ООО «Учебный терминал»','lines'=>[$line(103,'TEST0000003',1000003,1000000,'BF','Хранение')],
                'registryTripTotals'=>[]]),
        $copied(61,['document_id'=>10042,'source_revision'=>'archive-older','comparison_revision'=>'comparison-older',
            'approved_at'=>$asUtc($day->modify('-1 day')->setTime(23,59))]),
        $copied(40,['document_id'=>10042,'source_revision'=>'archive-tied','comparison_revision'=>'comparison-tied']),
        $copied(41,['state'=>'accepted','approved_at'=>$asUtc($day->modify('-7 days')->setTime(10,15)),
            'accepted_at'=>$asUtc($day->setTime(10,15))]),
        $copied(44,['state'=>'rejected','approved_at'=>null]),
        $copied(45,['state'=>'review','approved_at'=>null]),
        $copied(46,['bucket'=>'terminals','state'=>'review','approved_at'=>null]),
        $copied(47,['has_difference'=>0],['lines'=>[
            $line(104,null,1000000,1000000),$line(105,null,null,1000000),
        ]]),
        $copied(50,['state'=>'review','approved_at'=>null],['lines'=>[$line(104,null,900000,1000000)]]),
    ];
};
