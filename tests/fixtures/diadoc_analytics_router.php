<?php
declare(strict_types=1);

$app=dirname(__DIR__,2).'/app/local-admin';
require_once $app.'/src/bootstrap.php';
if (PHP_SAPI!=='cli-server' || parse_url(runtime_config()['APP_URL'],PHP_URL_HOST)!=='127.0.0.1' ||
    !str_starts_with(runtime_config()['DB_NAME'],'analytics_diadoc_fixture')) {
    http_response_code(404);
    return;
}
$path=app_route_path(parse_url($_SERVER['REQUEST_URI'],PHP_URL_PATH)??'/');
if ($path!=='/api/workspace/analytics' || $_SERVER['REQUEST_METHOD']!=='GET') {
    return require $app.'/router.php';
}
require_once $app.'/src/Workspace.php';
require_once $app.'/src/WorkspaceAnalytics.php';
try {
    secure_request();
    workspace_auth_route($path);
    $fixture=require __DIR__.'/diadoc_analytics_decisions.php';
    $data=workspace_analytics_report($_GET,static fn(): array=>$fixture(workspace_trip_today()));
    if ($data['selected']==='diadoc-discrepancies') $data['detail']['note']='Учебные данные. '.$data['detail']['note'];
    header('Cache-Control: no-store');
    json_response($data);
} catch (ApiError $error) {
    json_response(['error'=>['code'=>$error->publicCode,'message'=>$error->publicMessage]],$error->httpStatus);
}
