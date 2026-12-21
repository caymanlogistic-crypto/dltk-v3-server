<?php
declare(strict_types=1);

require_once __DIR__.'/Integrations.php';
require_once __DIR__.'/WorkspaceCrone.php';

const WORKSPACE_INTEGRATION_DIADOC_INVOICES_ROW=9;

const WORKSPACE_INTEGRATION_ROWS=[
    1=>['provider'=>'telegram','title'=>'Telegram','fields'=>['B'=>['token','Токен бота']]],
    2=>['provider'=>'dadata','title'=>'DaData','fields'=>['B'=>['apiKey','API-ключ'],'C'=>['secretKey','Секрет для стандартизации']]],
    3=>['provider'=>'mail','title'=>'Системная почта','fields'=>['B'=>['login','Логин'],'C'=>['password','Пароль']]],
    4=>['provider'=>'max','title'=>'MAX','fields'=>['B'=>['token','Токен бота']]],
    5=>['provider'=>'onec-demo','title'=>'1С ДЛТК (Демо)','fields'=>['B'=>['login','Логин 1С'],'C'=>['password','Пароль 1С']]],
    6=>['provider'=>'kontur-logistics','title'=>'Контур.Логистика','fields'=>['B'=>['apiKey','API-ключ']]],
    7=>['provider'=>'diadoc','title'=>'Контур.Диадок','fields'=>['B'=>['clientId','Client ID'],'C'=>['clientSecret','Client Secret'],'G'=>['refreshToken','Refresh-токен']]],
    8=>['provider'=>INTEGRATION_IP_REPORTS_PROVIDER,'title'=>INTEGRATION_IP_REPORTS_TITLE,'fields'=>['B'=>['apiUrl','Адрес API'],'C'=>['token','Токен API']]],
    10=>['provider'=>INTEGRATION_ONEC_LIVE_PROVIDER,'title'=>INTEGRATION_ONEC_LIVE_TITLE,'fields'=>['B'=>['login','Логин 1С'],'C'=>['password','Пароль 1С']]],
];

function workspace_integration_require(): void {
    if (!integrations_superadmin()) throw new ApiError('forbidden','Для этого действия нет доступа.',403);
}

function workspace_integration_grid_model(): array {
    workspace_integration_require();
    return [
        'id'=>0, 'directoryKey'=>'integrations', 'slug'=>'catalog-integrations', 'title'=>'Интеграции',
        'personalLayoutForAdmin'=>true,
        'columns'=>[
            ['letter'=>'A','label'=>'Интеграция'],
            ['letter'=>'B','label'=>'Токен / API-ключ / Логин','export'=>false,'filter'=>false,'copy'=>false],
            ['letter'=>'C','label'=>'Секрет / Пароль','export'=>false,'filter'=>false,'copy'=>false],
            ['letter'=>'G','label'=>'Refresh-токен','export'=>false,'filter'=>false,'copy'=>false],
            ['letter'=>'D','label'=>'Результат проверки'],
            ['letter'=>'E','label'=>'Подключение','export'=>false,'filter'=>false,'copy'=>false],
            ['letter'=>'F','label'=>'Изменения','export'=>false,'filter'=>false,'copy'=>false],
        ],
    ];
}

function workspace_integration_grid_data(?array $requestedRows, bool $complete, bool $ignoreToolbar): array {
    $model=workspace_integration_grid_model();
    $states=integrations_read(true);
    $search=!$ignoreToolbar && is_string($_GET['q']??null) ? mb_substr(trim($_GET['q']),0,160) : '';
    $rowIds=$rows=[];
    foreach (WORKSPACE_INTEGRATION_ROWS as $id=>$rowType) {
        $state=integrations_status($rowType['provider'],$states[$rowType['provider']]);
        $values=['A'=>$rowType['title'],'D'=>$state['checkText']];
        if ($search!=='' && mb_stripos(implode(' ',$values),$search)===false) continue;
        $rowIds[]=$id;
        if (!$complete && $requestedRows!==null && !in_array($id,$requestedRows,true)) continue;
        $rows[]=[
            'rowIndex'=>$id, 'rowLabel'=>count($rowIds), 'values'=>$values, 'rowActions'=>true,
            'integration'=>$rowType+$state,
        ];
    }
    $connectionJobs=[
        WORKSPACE_INTEGRATION_DIADOC_INVOICES_ROW=>[CRONE_DIADOC_INVOICES_JOB,CRONE_DIADOC_INVOICES_TITLE,'Реквизиты Контур.Диадока'],
        11=>[CRONE_TRANSPORT_STATUS_JOB,CRONE_TRANSPORT_STATUS_TITLE,'Контур.Диадок и Контур.Логистика'],
    ];
    foreach ($connectionJobs as $id=>[$key,$title,$source]) {
        try {
            $job=crone_status($key);
        } catch (ApiError $error) {
            if ($error->publicCode!=='crone_setup') throw $error;
            continue;
        }
        $values=['A'=>$title,'B'=>(string)$job['minutes'],'C'=>$source,
            'D'=>$job['queued'] ? 'В очереди' : $job['outcome']];
        if ($search==='' || mb_stripos(implode(' ',$values),$search)!==false) {
            $rowIds[]=$id;
            if ($complete || $requestedRows===null || in_array($id,$requestedRows,true)) {
                $rows[]=['rowIndex'=>$id,'rowLabel'=>count($rowIds),'values'=>$values,
                    'crone'=>['key'=>$key,'title'=>$title,'integration'=>true]+$job];
            }
        }
    }
    return [
        'table'=>$model,'columns'=>$model['columns'],'rows'=>$rows,'rowIds'=>$rowIds,'palette'=>[],
        'catalogGrid'=>['archive'=>false,'canEdit'=>false,'search'=>$search],
    ];
}
