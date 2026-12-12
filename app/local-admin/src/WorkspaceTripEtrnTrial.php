<?php
declare(strict_types=1);

function workspace_trip_etrn_trial_find(string $operation,string $box): ?array {
    $result=wquery('SELECT response FROM trip_etrn_trial_responses WHERE operation_id=? AND box_id=?',
        [$operation,$box])->fetchColumn();
    return $result===false ? null : json_decode($result,true,64,JSON_THROW_ON_ERROR);
}

function workspace_trip_etrn_trial_create(array $doc): ?array {
    $operation=$doc['operation_id'];
    $box=$doc['box_id'];
    $fields=json_decode($doc['document_input'],true,32,JSON_THROW_ON_ERROR);
    if (!$fields || empty($fields['number'])) throw new ApiError('etrn_fields','Заполните реквизиты Т1.',422);
    $now=gmdate(DATE_ATOM);
    $result=['operation'=>$operation,'box'=>$box,'document'=>workspace_trip_etrn_operation_id(),
        'title'=>workspace_trip_etrn_operation_id(),'transportation'=>workspace_trip_etrn_operation_id(),
        'snapshot'=>['state'=>'new','updatedAt'=>$now,
            'titles'=>[['title'=>'Т1','actor'=>'ДЛТК','at'=>$now,'status'=>'draft','label'=>'Черновик','reason'=>'']]]];
    $insert=wquery('INSERT INTO trip_etrn_trial_responses (operation_id,box_id,response) VALUES (?,?,?)
        ON DUPLICATE KEY UPDATE response=response',[$operation,$box,wjson($result)]);
    // The test provider persists the result before simulating a disconnected client.
    if ($insert->rowCount()>0 && (runtime_config()['TRIP_ETRN_DEMO_DROP_REPLY']??'')==='1') return null;
    return workspace_trip_etrn_trial_find($operation,$box);
}
