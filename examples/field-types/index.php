<?php
declare(strict_types=1);

$app=dirname(__DIR__,2).'/app/local-admin';
$view=$app.'/views';
$path=parse_url($_SERVER['REQUEST_URI']??'/',PHP_URL_PATH);
$styles=['vitrine.css'];
$scripts=[
    'vitrine-theme.js','vitrine-grid-scope.js','workspace-paths.js','vitrine-notifications.js',
    'vitrine.js','vitrine-display.js','vitrine-select.js','vitrine-slot.js','vitrine-editor.js',
    'vitrine-rows.js','vitrine-catalog-search.js','vitrine-table-export.js',
];
$asset=substr($path,strlen('/assets/'));
if (str_starts_with($path,'/assets/') && in_array($asset,[...$styles,...$scripts],true)) {
    header('Content-Type: '.(in_array($asset,$styles,true) ? 'text/css' : 'text/javascript').'; charset=UTF-8');
    readfile($app.'/public/assets/'.$asset);
    return;
}
if ($path==='/favicon.ico') {
    http_response_code(204);
    return;
}
header('Cache-Control: no-store');
header("Content-Security-Policy: default-src 'self'; font-src 'self' data:; img-src 'self' data:; base-uri 'none'; form-action 'self'");

require $app.'/src/bootstrap.php';
require $app.'/src/WorkspaceFleetPhones.php';
require $app.'/src/WorkspaceFleetDetails.php';

function preview_error(string $message): never {
    json_response(['error'=>['message'=>$message]],422);
}

function preview_value(string $type, string $input, bool $paste): string {
    if ($type==='phone') $input=trim($input," \t");
    if ($input==='') return '';
    if ($type==='phone') {
        $display=preg_match('/^[+0-9(). \x{00A0}\x{202F}\-–—]+$/uD',$input)
            ? workspace_fleet_phone_number($input) : null;
        return $display ?? throw new ApiError('phone_format',
            'Введите один полный номер +7 или +375. Допустимы цифры, плюс, пробелы, скобки, точки и дефисы.');
    }
    if (preg_match('/^[0-9]{6}$/D',$input)) {
        $input=substr($input,0,2).'.'.substr($input,2,2).'.'.substr($input,4);
    } elseif ($paste || !preg_match('/^[0-9]{2}\.[0-9]{2}\.[0-9]{2}$/D',$input)) {
        throw new ApiError('date_format','Введите шесть цифр в формате ДДММГГ.');
    }
    $stored=workspace_fleet_document_date($input);
    $today=new DateTimeImmutable('today',new DateTimeZone('Europe/Moscow'));
    if ($stored<$today->modify('-10 days')->format('Y-m-d') || $stored>$today->modify('+60 days')->format('Y-m-d')) {
        throw new ApiError('trip_date_range','Дата рейса может быть от 10 дней назад до 60 дней вперёд включительно.');
    }
    [$year,$month,$day]=explode('-',$stored);
    return "$day.$month.".substr($year,-2);
}

$examples=[
    1=>['type'=>'date','label'=>'Дата','value'=>'26.11.26'],
    2=>['type'=>'phone','label'=>'Телефон','value'=>'+7 (916) 000 00 00'],
];
$method=$_SERVER['REQUEST_METHOD']??'GET';
if ($method==='POST' && $path==='/api/workspace/preferences') {
    json_response(['saved'=>true]);
}
if ($method==='POST' && in_array($path,['/api/vitrine/cell','/api/vitrine/paste-check'],true)) {
    $request=json_decode(file_get_contents('php://input',false,null,0,4096),true);
    $column=$request['column']??null;
    $input=$request['value']??null;
    $row=$request['row']??null;
    if (!is_int($row) || !isset($examples[$row]) || $column!=='F' || !is_string($input) || strlen($input)>128) {
        preview_error('Проверьте значение ячейки.');
    }
    $sample=$examples[$row];
    try {
        $shown=($request['reset']??false)===true ? $sample['value'] : preview_value($sample['type'],$input,isset($request['paste']));
    } catch (ApiError $error) {
        preview_error($error->publicMessage);
    }
    if ($path==='/api/vitrine/paste-check') json_response(['accepted'=>true]);
    json_response([
        'value'=>$shown,'original'=>$sample['value'],'baseHash'=>'preview',
        'revision'=>(int)($request['revision']??0)+1,'edited'=>$shown!==$sample['value'],
    ]);
}
if ($method!=='GET' || $path!=='/') {
    http_response_code(404);
    return;
}

$escape=static fn(mixed $value): string=>htmlspecialchars((string)$value,ENT_QUOTES|ENT_SUBSTITUTE,'UTF-8');
$columnClass=static fn(array $column): string=>$column['letter']==='G' ? ' vitrine-time-column' : '';
$columns=json_decode(file_get_contents(__DIR__.'/columns.json'),true,flags:JSON_THROW_ON_ERROR);
foreach ($columns as &$column) {
    if ($column['letter']==='F') $column['label']='Пример';
}
unset($column);
$currentTable=['title'=>'Автовывоз','slug'=>'vyvoz'];
$data=['table'=>$currentTable,'sheetTitle'=>'Автовывоз'];
$directory=$catalogGrid=$tripDraft=null;
$isAvtovyvoz=$showDraftRows=false;
$rowArchive=($_GET['archive']??null)==='1';
$gridWidth=$defaultGridWidth='full';
$rows=[];
for ($row=1;$row<=12;$row++) {
    $sample=$rowArchive ? null : ($examples[$row]??null);
    $rows[]=[
        'rowIndex'=>$row,'rowLabel'=>$sample['label']??$row,'values'=>$sample ? ['F'=>$sample['value']] : [],
        'baseHash'=>'preview','singleLine'=>$sample ? ['F'=>true] : [],
        'compactInputs'=>($sample['type']??null)==='date' ? ['F'=>'date'] : [],
        'draftTypes'=>$sample ? ['F'=>$sample['type']] : [],
        'readOnly'=>array_fill_keys(array_diff(array_column($columns,'letter'),$sample ? ['F'] : []),
            'В примере доступны для редактирования две заполненные ячейки.'),
    ];
}
$preferences=['layoutOverrides'=>['pinned'=>['F']]];
?>
<!doctype html>
<html lang="ru">
<head>
  <meta charset="utf-8">
  <meta name="viewport" content="width=device-width, initial-scale=1">
  <meta name="app-base-path" content="">
  <meta id="workspace-preferences" content="<?= $escape(json_encode($preferences)) ?>">
  <meta id="vitrine-row-manifest" content="<?= $escape(json_encode(array_column($rows,'rowIndex'))) ?>">
  <title>Автовывоз — проверка форматов</title>
  <link rel="stylesheet" href="/assets/vitrine.css">
  <?php foreach ($scripts as $script): ?>
  <script defer src="/assets/<?= $escape($script) ?>"></script>
  <?php endforeach; ?>
</head>
<body class="vitrine" data-workspace-user="preview" data-workspace-table="vyvoz">
<div class="app app--workspace">
  <header class="vitrine-topbar">
    <a class="sidebar-brand vitrine-brand" href="/"><span class="logo-mark" aria-hidden="true"></span><span class="brand-name">ЛК ДЛТК</span></a>
    <nav class="vitrine-topnav" aria-label="Основная навигация">
      <div class="vitrine-nav-start">
        <a class="nav-item is-active" href="/"><svg class="nav-icon" viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="2" stroke-linecap="round" stroke-linejoin="round" aria-hidden="true"><path d="M3 5a2 2 0 0 1 2-2h14a2 2 0 0 1 2 2v14a2 2 0 0 1-2 2H5a2 2 0 0 1-2-2zM3 10h18M10 3v18"/></svg><span class="nav-label">Автовывоз</span></a>
      </div>
    </nav>
  </header>
  <main class="content ui-detail-card" id="workspace" tabindex="-1">
    <section class="vitrine-catalog-toolbar" aria-label="Управление таблицей">
      <h1>Таблица: <strong>Автовывоз</strong></h1>
      <div class="vitrine-grid-tools">
        <?php require $view.'/vitrine-archive-filter.php'; ?>
        <?php require $view.'/vitrine-export-button.php'; ?>
      </div>
    </section>
    <?php require $view.'/vitrine-clear-cell-dialog.php'; ?>
    <?php require $view.'/vitrine-hide-column-dialog.php'; ?>
    <?php require $view.'/vitrine-table.php'; ?>
  </main>
</div>
</body>
</html>
