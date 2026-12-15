<?php
declare(strict_types=1);

return static function(DateTimeImmutable $day): array {
    $asUtc=static fn(DateTimeImmutable $date): string=>$date->setTimezone(new DateTimeZone('UTC'))->format('Y-m-d H:i:s');
    $approved=[
        'invoiceId'=>'training-42','invoiceVersion'=>'1','source'=>'incoming_diadoc','outcome'=>'approved','authorized'=>true,
        'approvedAt'=>$asUtc($day->setTime(0,5)),'approver'=>'Учебный старший логист',
        'category'=>'carriers','approverRole'=>'directory_senior_logist',
        'supplier'=>'ООО «Учебный перевозчик»','invoiceNumber'=>'УЧ-42','comment'=>'Проверены две позиции счёта.',
        'lines'=>[
            ['trip'=>'№ 101','container'=>'TEST0000001','invoiceMinor'=>970000,'tripMinor'=>1000000],
            ['trip'=>'№ 102','container'=>'TEST0000002','invoiceMinor'=>1050300,'tripMinor'=>1000000],
        ],
    ];
    $copied=static fn(string $id,array $changes=[]): array=>$changes+
        ['invoiceId'=>'training-'.$id,'invoiceNumber'=>'УЧ-'.$id]+$approved;
    return [
        $approved,
        $copied('43',['category'=>'terminals','approverRole'=>'directory_senior_manager','approver'=>'Учебный старший менеджер',
            'supplier'=>'ООО «Учебный терминал»','approvedAt'=>$asUtc($day->setTime(9,30)),'comment'=>null,'lines'=>[
            ['trip'=>'№ 103','container'=>'TEST0000003','invoiceMinor'=>1000003,'tripMinor'=>1000000],
        ]]),
        $copied('41',['approvedAt'=>$asUtc($day->modify('-7 days')->setTime(10,15))]),
        $copied('44',['outcome'=>'rejected']),
        $copied('45',['outcome'=>'pending','approvedAt'=>null]),
        $copied('46',['authorized'=>false]),
        $copied('47',['lines'=>[
            ['trip'=>'№ 104','container'=>null,'invoiceMinor'=>1000000,'tripMinor'=>1000000],
            ['trip'=>'№ 105','container'=>null,'invoiceMinor'=>null,'tripMinor'=>1000000],
        ]]),
        $copied('48',['source'=>'manual_invoice']),
        $copied('49',['category'=>'terminals']),
        $copied('50',['outcome'=>'partially_approved']),
    ];
};
