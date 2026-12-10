<?php
declare(strict_types=1);
require_once __DIR__.'/../app/local-admin/src/WorkspaceDiadocSync.php';

$send=diadoc_sync_ticks(new DateTimeImmutable('2026-09-30 20:59:00 UTC'));
$receive=diadoc_sync_ticks(new DateTimeImmutable('2026-09-30 21:00:00 UTC'));
$inbound=['DocumentDirection'=>'Inbound','SendTimestampTicks'=>$send,'DeliveryTimestampTicks'=>$receive];
$cases=[
    [$inbound+['DocumentDate'=>'30.09.2026'],'2026-09-30'],
    [$inbound+['DocumentDate'=>'01.10.2026'],'2026-10-01'],
    [$inbound,'2026-10-01'],
    [['DocumentDirection'=>'Outbound','SendTimestampTicks'=>$send,'DeliveryTimestampTicks'=>$receive],'2026-09-30'],
    [[],null],
];
foreach ($cases as [$doc,$expected]) {
    if (diadoc_sync_document_date($doc)!==$expected) throw new RuntimeException('Unexpected Diadoc document date.');
}
echo "Diadoc document dates and Moscow cutoff passed.\n";
