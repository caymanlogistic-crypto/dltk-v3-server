<?php
declare(strict_types=1);

require_once __DIR__.'/../src/IntegrationConnectionJournal.php';
$journal=integration_connection_journal_page($_GET);
$journalUrl=static function (?int $before=null) use ($journal): string {
    $query=['section'=>'connections'];
    if ($journal['search']!=='') $query['q']=$journal['search'];
    if ($before!==null) $query['before']=$before;
    return app_url_path('/workspace?'.http_build_query($query,'','&',PHP_QUERY_RFC3986));
};
$timezone=new DateTimeZone('Europe/Moscow');
$utc=new DateTimeZone('UTC');
?>
<form class="ws-toolbar" method="get" action="<?= $escape(app_url_path('/workspace')) ?>">
  <input type="hidden" name="section" value="connections">
  <label class="ws-field">Поиск по сотруднику, источнику или результату
    <input class="field-input" type="search" name="q" maxlength="120" value="<?= $escape($journal['search']) ?>">
  </label>
  <button class="btn btn-primary" type="submit">Показать</button>
  <a class="btn btn-secondary" href="<?= $escape(app_url_path('/system/integrations')) ?>">Интеграции</a>
</form>
<div class="ws-scroll">
  <table class="ws-table" aria-label="Журнал подключений">
    <thead><tr>
      <th scope="col">Время МСК</th><th scope="col">Интеграция</th><th scope="col">Результат</th>
      <th scope="col">Проверки</th><th scope="col">Длительность</th><th scope="col">Сотрудник и источник</th>
      <th scope="col">Подробности</th>
    </tr></thead>
    <tbody>
    <?php foreach ($journal['rows'] as $entry):
        $settings=json_decode($entry['parameters_json'],true,16,JSON_THROW_ON_ERROR);
        $checks=json_decode($entry['checks_json'],true,16,JSON_THROW_ON_ERROR);
        $timestamp=(new DateTimeImmutable($entry['created_at'],$utc))->setTimezone($timezone);
        $checkCount=count(array_filter($checks,static fn(array $check): bool=>$check['outcome']==='ok'));
        $detailId='connection-details-'.(int)$entry['id'];
        $transport=$settings['transport']??'vpn';
        $provider=integration_connection_journal_provider($settings,$entry['source']);
        $backup=$provider===INTEGRATION_DATABASE_DUMPS_PROVIDER;
        $transportStatus=$provider===INTEGRATION_TRANSPORT_STATUS_PROVIDER;
        $download=($settings['operation']??null)==='download';
        $kontur=in_array($provider,[INTEGRATION_KONTUR_PROVIDER,INTEGRATION_DIADOC_PROVIDER],true);
        $ipReports=$provider===INTEGRATION_IP_REPORTS_PROVIDER;
        $outcomeLabel=static fn(string $outcome): string=>match (true) {
            $backup=>integration_connection_dump_outcome($outcome),
            $transportStatus && $outcome==='upstream'=>'Ошибка сервиса',
            default=>integration_connection_outcome($outcome,$kontur || $transportStatus),
        };
        $providerTitle=match ($provider) {
            INTEGRATION_KONTUR_PROVIDER=>INTEGRATION_KONTUR_TITLE,
            INTEGRATION_DIADOC_PROVIDER=>INTEGRATION_DIADOC_TITLE,
            INTEGRATION_IP_REPORTS_PROVIDER=>INTEGRATION_IP_REPORTS_TITLE,
            INTEGRATION_DATABASE_DUMPS_PROVIDER=>INTEGRATION_DATABASE_DUMPS_TITLE,
            INTEGRATION_ONEC_LIVE_PROVIDER=>INTEGRATION_ONEC_LIVE_TITLE,
            INTEGRATION_TRANSPORT_STATUS_PROVIDER=>INTEGRATION_TRANSPORT_STATUS_TITLE,
            default=>'1С ДЛТК (Демо)',
        };
        $sync=($settings['operation']??null)==='sync';
        $showOnecMetrics=$sync && !$kontur && !$transportStatus;
        $parameters=$backup ? ['Операция'=>$download ? 'Скачивание архива' : 'Создание резервной копии']
            : ($transportStatus ? ['Операция'=>'Обновление статусов','Подключение'=>'Прямое HTTPS'] : ($ipReports ? ['API'=>'GET /api/v1/reports','Доступ'=>'Чтение отчётов'] : ($kontur ? ['API'=>trim(($settings['method']??'').' '.($settings['url']??INTEGRATION_DIADOC_API)), 'Подключение'=>'Прямое HTTPS'] : [
            'OData'=>$settings['method'].' '.$settings['url'],
            'Логин 1С'=>$settings['odataLogin']?:'—',
            'Подключение'=>match ($transport) {
                'direct'=>'Прямое HTTPS',
                'vpn'=>'OpenVPN',
                default=>'Режим не настроен',
            },
        ])));
        if ($backup && $download) {
            $parameters+=['Копия'=>($settings['group']??'')==='daily' ? 'Дневная' : 'Почасовая',
                'Файл'=>$settings['file']??'—'];
        }
        if (!$backup && !$kontur && !$transportStatus && !$ipReports && $transport==='vpn') $parameters+=[
            'Профиль OpenVPN'=>($settings['profile']??'')?:'—',
            'Сервер VPN'=>($settings['remote']??'')?:'—',
            'Логин VPN'=>($settings['vpnLogin']??'')?:'—',
            'Порт прокси'=>$settings['proxyPort']??'—',
        ];
        if ($sync && isset($settings['documentStart'])) {
            $parameters['Документы с']=(new DateTimeImmutable($settings['documentStart'],$timezone))->format('d.m.Y');
        }
    ?>
    <tr>
      <td><time datetime="<?= $escape($timestamp->format(DATE_ATOM)) ?>"><?= $escape($timestamp->format('d.m.Y H:i:s')) ?></time></td>
      <td><?= $escape($providerTitle) ?></td>
      <td><?= $escape($outcomeLabel($entry['outcome'])) ?></td>
      <td><?= $checks ? $checkCount.' из '.count($checks) : '—' ?></td>
      <td><?= (int)$entry['duration_ms'] ?>&nbsp;мс</td>
      <td><?= $escape($entry['actor_name']) ?> <span class="ws-muted">· <?= $escape($entry['source']) ?></span></td>
      <td><button class="btn btn-secondary" type="button" data-connection-details
          aria-expanded="false" aria-controls="<?= $escape($detailId) ?>">Подробнее</button></td>
    </tr>
    <tr id="<?= $escape($detailId) ?>" class="ws-connection-detail-row" hidden>
      <td colspan="7"><div class="ws-cards"><div class="ws-scroll"><table class="ws-table">
        <caption><?= $backup ? 'Параметры операции' : 'Параметры подключения' ?></caption>
        <tbody>
          <?php foreach ($parameters as $label=>$value): ?>
          <tr><th scope="row"><?= $escape($label) ?></th><td><?= $escape($value) ?></td></tr>
          <?php endforeach; ?>
        </tbody>
      </table></div><?php if (!$backup || $checks): ?><div class="ws-scroll"><table class="ws-table">
        <caption>Результат по этапам</caption>
        <thead><tr>
          <th scope="col">Этап</th><th scope="col">Результат</th>
          <?php if (!$backup): ?>
          <?php if (!$transportStatus): ?><th scope="col">VPN</th><?php endif; ?>
          <th scope="col">TLS</th><th scope="col">HTTP</th><th scope="col">Записей</th>
          <?php if ($sync && $kontur): ?><th scope="col">Сохранено</th>
          <?php elseif ($showOnecMetrics): ?><th scope="col">В 1С</th><th scope="col">Страниц</th><th scope="col">Новых</th><th scope="col">Обновлено</th><th scope="col">Скрыто</th><?php endif; ?>
          <th scope="col">Длительность</th><?php endif; ?>
        </tr></thead>
        <tbody>
          <?php foreach ($checks as $check): ?>
          <tr>
            <td><?= $escape($check['resource']==='metadata' ? 'Описание наборов 1С' : (INTEGRATION_ONEC_RESOURCES[$check['resource']][1]??$check['resource'])) ?></td>
            <td><?= $escape($outcomeLabel($check['outcome'])) ?></td>
            <?php if (!$backup): ?>
            <?php if (!$transportStatus): ?><td><?= $escape($check['proxy']??'—') ?></td><?php endif; ?>
            <td><?= ($check['tls']??false) ? 'Да' : '—' ?></td>
            <td><?= $escape($check['http']??'—') ?></td>
            <td><?= $escape($check['resource']==='metadata' ? '—' : ($check['rowCount']??'—')) ?></td>
            <?php if ($sync && $kontur): ?>
            <td><?= $escape($check['updated']??'—') ?></td>
            <?php elseif ($showOnecMetrics): ?>
            <?php foreach (['sourceCount','pages','inserted','updated','hidden'] as $metric): ?>
            <td><?= $escape($check['resource']==='metadata' ? '—' : ($check[$metric]??'—')) ?></td>
            <?php endforeach; ?>
            <?php endif; ?>
            <td><?= (int)($check['durationMs']??0) ?>&nbsp;мс</td><?php endif; ?>
          </tr>
          <?php endforeach; ?>
          <?php if (!$checks): ?><tr><td colspan="<?= $transportStatus ? 6 : ($sync ? ($kontur ? 8 : 12) : 7) ?>">Нет сведений по этапам.</td></tr><?php endif; ?>
        </tbody>
      </table></div><?php endif; ?></div></td>
    </tr>
    <?php endforeach; ?>
    </tbody>
  </table>
  <?php if (!$journal['rows']): ?><p class="ws-empty">Записей пока нет.</p><?php endif; ?>
</div>
<?php if ($journal['before'] || $journal['next']): ?>
<nav class="ws-toolbar" aria-label="Страницы журнала">
  <?php if ($journal['before']): ?><a class="btn btn-secondary" href="<?= $escape($journalUrl()) ?>">К последним</a><?php endif; ?>
  <?php if ($journal['next']): ?><a class="btn btn-secondary" href="<?= $escape($journalUrl($journal['next'])) ?>">Показать более ранние</a><?php endif; ?>
</nav>
<?php endif; ?>
