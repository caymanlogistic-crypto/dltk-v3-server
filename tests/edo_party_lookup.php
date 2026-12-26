<?php
declare(strict_types=1);

require_once __DIR__.'/../app/local-admin/src/bootstrap.php';
require_once __DIR__.'/../app/local-admin/src/WorkspaceEdoPartyCard.php';

function check_edo_options(bool $ok,string $scenario): void {
    if (!$ok) throw new RuntimeException($scenario);
}

$inn='7700000000';
$old='770101001';
$new='770201001';
$party=['inn'=>$inn,'kpp'=>$new,'ogrn'=>'1000000000000','state'=>['status'=>'ACTIVE'],
    'name'=>['short'=>'Пример'],'opf'=>['short'=>'ООО']];
$options=workspace_edo_party_dadata_options([['data'=>$party]],$inn,'',true);
check_edo_options(count($options)===1 && $options[0]['values']['C']===$new,'Предложен действующий КПП');
foreach ([
    [$party,$old,false],
    [['inn'=>'7700000001']+$party,'',true],
    [['state'=>['status'=>'LIQUIDATED']]+$party,'',true],
    [['kpp'=>'']+$party,'',true],
    [['ogrn'=>'']+$party,'',true],
] as [$row,$kpp,$alternative]) {
    try {
        workspace_edo_party_dadata_options([['data'=>$row]],$inn,$kpp,$alternative);
        throw new RuntimeException('Неподходящая запись попала в выбор');
    } catch (ApiError $e) {
        check_edo_options($e->publicCode==='edo_lookup' && $e->httpStatus===422,'Ошибка поиска');
    }
}
check_edo_options(workspace_edo_party_dadata_options([['data'=>$party]],$inn,$new)===$options,'Точное совпадение');

$profile=['B'=>$inn,'C'=>$new,'F'=>'2BM-TEST'];
$previous=['B'=>$inn,'C'=>$old,'F'=>'2BM-TEST'];
$operators=['2bm'=>'Диадок'];
$lookup=static function(string $taxId,string $branch,string $code) use($inn,$new): string {
    check_edo_options([$taxId,$branch,$code]===[$inn,$new,'2BM'],'Повторная проверка текущей пары');
    return '2BM-TEST';
};
workspace_edo_party_confirm_id($profile,$previous,'2bm','2bm',$operators,true,$lookup);
$unexpected=static function(): never {throw new RuntimeException('Лишний запрос');};
foreach ([
    [$profile,false,$unexpected],
    [['B'=>'7700000001']+$profile,true,$unexpected],
    [['C'=>'']+$profile,true,$unexpected],
    [$profile,true,static fn()=>'2BM-OTHER'],
    [$profile,true,static fn()=>''],
] as [$input,$verify,$query]) {
    try {
        workspace_edo_party_confirm_id($input,$previous,'2bm','2bm',$operators,$verify,$query);
        throw new RuntimeException('Неподтверждённый ID допущен к сохранению');
    } catch (ApiError $e) {
        check_edo_options($e->publicCode==='invalid_edo_id','Отказ при неподтверждённом ID');
    }
}
$company=['type'=>'LEGAL','inn'=>$inn,'kpp'=>$new,'opf'=>['short'=>'ООО'],
    'name'=>['short'=>'"Ромашка"','short_with_opf'=>'ООО "Ромашка"',
        'full_with_opf'=>'Общество с ограниченной ответственностью «Ромашка»']];
$business=['type'=>'INDIVIDUAL','inn'=>'770000000001','name'=>['full_with_opf'=>'ИНДИВИДУАЛЬНЫЙ ПРЕДПРИНИМАТЕЛЬ Иванов Иван Иванович'],
    'fio'=>['surname'=>'Иванов','name'=>'Иван','patronymic'=>'Иванович']];
foreach ([[$company,'Ромашка'],[$business,'Иванов И.И. ИП']] as [$row,$expected]) {
    $result=workspace_edo_party_dadata_options([['data'=>$row]],$row['inn'],'',carrier:true);
    $fields=$result[0]['values'];
    check_edo_options($fields['A']===$expected && $fields['G']===$row['name']['full_with_opf']
        && !isset($fields['H']) && !isset($fields['D']),'Оба имени перевозчика при заполнении по ИНН');
}
check_edo_options(workspace_carrier_dadata_label(['name'=>['short_with_opf'=>'ООО «Ромашка»']])==='Ромашка','Кавычки и форма в кратком названии');
unset($business['fio']);
check_edo_options(workspace_carrier_dadata_label($business)==='Иванов И.И. ИП','Полное ФИО без отдельного блока fio');
$business['name']['full_with_opf']='ИП Семёнова-Лукина Яна';
check_edo_options(workspace_carrier_dadata_label($business)==='Семёнова-Лукина Я. ИП','ИП без отчества');
$edo=workspace_edo_party_dadata_options([['data'=>$company]],$inn,'');
check_edo_options($edo[0]['values']['A']==='Ромашка, ООО','Формат справочника ЭДО');
echo "OK\n";
