<?php
declare(strict_types=1);

$assets=dirname(__DIR__,2).'/app/local-admin/public/assets';
$path=parse_url($_SERVER['REQUEST_URI']??'/', PHP_URL_PATH);
$files=[
    '/assets/vitrine.css'=>[$assets.'/vitrine.css','text/css; charset=UTF-8'],
    '/assets/vitrine-notifications.js'=>[$assets.'/vitrine-notifications.js','text/javascript; charset=UTF-8'],
    '/example.js'=>[__DIR__.'/example.js','text/javascript; charset=UTF-8'],
];
if (isset($files[$path])) {
    [$file,$type]=$files[$path];
    header('Content-Type: '.$type);
    readfile($file);
    return;
}
if ($path!=='/') {
    http_response_code(404);
    return;
}
header('Cache-Control: no-store');
header("Content-Security-Policy: default-src 'self'; font-src 'self' data:; img-src 'self' data:; base-uri 'none'; form-action 'self'");

$src=dirname(__DIR__,2).'/app/local-admin/src';
require $src.'/bootstrap.php';
require $src.'/WorkspaceFleetPhones.php';
require $src.'/WorkspaceFleetDetails.php';

if (($_SERVER['REQUEST_METHOD']??'GET')==='POST') {
    $key=$_POST['field']??null;
    $input=$_POST['value']??null;
    if (!in_array($key,['phone','date'],true) || !is_string($input) || strlen($input)>128) {
        json_response(['error'=>'Проверьте значение.'],422);
    }
    $input=trim($input," \t");
    if ($input==='') json_response(['storage'=>'','display'=>'']);
    if ($key==='phone') {
        $display=preg_match('/^[+0-9(). \x{00A0}\x{202F}\-–—]+$/uD',$input)
            ? workspace_fleet_phone_number($input) : null;
        if ($display===null) {
            json_response(['error'=>'Введите один полный номер +7 или +375. Допустимы цифры, плюс, пробелы, скобки, точки и дефисы.'],422);
        }
        json_response(['storage'=>'+'.preg_replace('/[^0-9]/','',$display),'display'=>$display]);
    }
    if (preg_match('/^[0-9]{6}$/D',$input)) {
        $input=substr($input,0,2).'.'.substr($input,2,2).'.'.substr($input,4);
    }
    try {
        $stored=workspace_fleet_document_date($input);
    } catch (ApiError $error) {
        json_response(['error'=>'Введите действительную дату цифрами. Например, 261126 или 26.11.2026.'],422);
    }
    json_response(['storage'=>$stored,'display'=>implode('.',array_reverse(explode('-',$stored)))]);
}

$fields=[
    ['phone','Телефон','Согласован','tel','8 916 000-00-00','Цифры, плюс, пробелы, скобки, точки и дефисы. Один номер +7 или +375; поле можно очистить.'],
    ['date','Дата','На согласовании','numeric','261126','Цифры, точки или дефисы по формату. Примеры: 261126, 26112026, 26.11.2026, 2026-11-26.'],
];
$escape=static fn(string $value): string=>htmlspecialchars($value,ENT_QUOTES,'UTF-8');
?>
<!doctype html>
<html lang="ru">
<head>
  <meta charset="utf-8">
  <meta name="viewport" content="width=device-width, initial-scale=1">
  <title>Типы данных — ЛК ДЛТК</title>
  <link rel="stylesheet" href="/assets/vitrine.css">
  <script defer src="/assets/vitrine-notifications.js"></script>
  <script defer src="/example.js"></script>
</head>
<body class="vitrine">
<div class="app app--workspace">
  <header class="vitrine-topbar">
    <a class="sidebar-brand vitrine-brand" href="/"><span class="logo-mark" aria-hidden="true"></span><span class="brand-name">ЛК ДЛТК</span></a>
  </header>
  <main class="content ui-detail-card">
    <div class="table-scroll" role="region" aria-label="Проверка типов данных" tabindex="0">
    <section class="demo-page demo-stack">
    <div class="page-head"><div class="page-head-left"><h1 class="page-title">Типы данных</h1></div></div>
    <p>Введите своё значение и нажмите «Проверить». Примеры проверяются локально.</p>
    <div class="table-card registry-ui-card">
      <div class="table-scroll vitrine-table-scroll" role="region" aria-label="Примеры типов данных" tabindex="0">
        <table class="table vitrine-table">
          <thead><tr>
            <th scope="col">Тип</th>
            <th scope="col">Проверка значения</th>
          </tr></thead>
          <tbody>
          <?php foreach ($fields as [$key,$label,$state,$inputMode,$sample,$description]): ?>
            <tr data-example="<?= $escape($key) ?>">
              <th scope="row"><?= $escape($label) ?><br><span data-state><?= $escape($state) ?></span></th>
              <td><form method="post" aria-label="<?= $escape('Проверить поле «'.$label.'»') ?>">
                <input name="field" type="hidden" value="<?= $escape($key) ?>">
                <label class="field"><span class="field-label"><?= $escape($label) ?></span>
                  <input class="field-input" name="value" <?= $inputMode==='tel'?'type="tel"':'type="text"' ?> inputmode="<?= $escape($inputMode) ?>" autocomplete="off" maxlength="32" aria-describedby="<?= $escape($key) ?>-rules" value="<?= $escape($sample) ?>">
                </label>
                <button type="submit" class="btn btn-primary">Проверить</button>
              </form>
                <div><strong>Хранение</strong> <output data-storage aria-label="<?= $escape($label.' при хранении') ?>">—</output></div>
                <div><strong>Отображение</strong><br><output data-display aria-label="<?= $escape($label.' при отображении') ?>">—</output></div>
              </td>
            </tr>
          <?php endforeach; ?>
          </tbody>
        </table>
      </div>
    </div>
    <section class="panel-section">
      <?php foreach ($fields as [$key,$label,$state,$inputMode,$sample,$description]): ?>
        <p id="<?= $escape($key) ?>-rules"><strong><?= $escape($label) ?>.</strong> <?= $escape($description) ?></p>
      <?php endforeach; ?>
      <p>Для даты рейса отдельно действует интервал от 10 дней назад до 60 дней вперёд включительно. Для даты рождения вводится полный год.</p>
      <button class="btn btn-secondary" type="button" data-confirm-date disabled>Подтвердить вариант даты</button>
      <output data-confirmation aria-live="polite"></output>
    </section>
    </section>
    </div>
  </main>
</div>
</body>
</html>
