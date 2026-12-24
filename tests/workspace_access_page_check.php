<?php
declare(strict_types=1);
putenv('DLTK_CONFIG_FILE='.__DIR__.'/../config/runtime.example.ini');
require __DIR__.'/../app/local-admin/src/bootstrap.php';

function access_page_check(bool $ok,string $label): void {
    if (!$ok) throw new RuntimeException($label);
}

$_SERVER=['REQUEST_METHOD'=>'GET','HTTP_ACCEPT'=>'text/html,application/xhtml+xml,*/*;q=0.8'];
access_page_check(app_is_html_navigation(),'Direct HTML request');
$_SERVER['HTTP_SEC_FETCH_MODE']='navigate';
access_page_check(app_is_html_navigation(),'Browser document');
$_SERVER['HTTP_SEC_FETCH_MODE']='same-origin';
access_page_check(!app_is_html_navigation(),'Async HTML fetch');
$_SERVER['HTTP_SEC_FETCH_MODE']='navigate';
$_SERVER['HTTP_ACCEPT']='application/vnd.dltk.trip-view+json';
access_page_check(!app_is_html_navigation(),'Trip view fragment');
$_SERVER['REQUEST_METHOD']='POST';
$_SERVER['HTTP_ACCEPT']='text/html';
access_page_check(!app_is_html_navigation(),'Mutation');

$escape=static fn(string $text): string=>htmlspecialchars($text,ENT_QUOTES|ENT_SUBSTITUTE,'UTF-8');
$vitrineStylesheet=static function (): void {};
$vitrinePageMessage=[
    'title'=>'Доступ к разделу закрыт',
    'description'=>'Текст с & и <',
    'url'=>'/dltk-v3/vitrine?table=vyvoz&tripView=main',
    'link'=>'К рабочей таблице',
];
ob_start();
require __DIR__.'/../app/local-admin/views/vitrine-tab-passive.php';
$denied=ob_get_clean();
access_page_check(str_contains($denied,'<title>Доступ к разделу закрыт — ЛК ДЛТК</title>')
    && str_contains($denied,'Текст с &amp; и &lt;')
    && str_contains($denied,'href="/dltk-v3/vitrine?table=vyvoz&amp;tripView=main"'), 'Escaped denial and back link');

unset($vitrinePageMessage);
$tabIssue='session-changed';
$tabRetryUrl='/dltk-v3/vitrine?catalog=clients';
$tabMessageEmbedded=true;
ob_start();
require __DIR__.'/../app/local-admin/views/vitrine-tab-passive.php';
$recovery=ob_get_clean();
access_page_check(str_contains($recovery,'Сеанс Витрины изменился')
    && str_contains($recovery,'href="/dltk-v3/vitrine?catalog=clients"')
    && str_contains($recovery,'data-vitrine-catalog'), 'Existing embedded tab recovery');
foreach ([$denied,$recovery] as $page) {
    access_page_check(substr_count($page,'rel="icon" href="/dltk-v3/assets/favicon-cargo.ico"')===1
        && substr_count($page,'rel="icon" href="/dltk-v3/assets/favicon-cargo.svg"')===1,
        'One cargo icon per format under the application prefix');
}
echo "Workspace access page checks passed\n";
