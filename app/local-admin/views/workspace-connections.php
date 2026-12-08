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
      <th scope="col">Время МСК</th><th scope="col">Интеграция</th><th scope="col">Сотрудник и источник</th>
      <th scope="col">Параметры подключения</th><th scope="col">Результат по этапам</th>
      <th scope="col">Длительность</th><th scope="col">Результат</th>
    </tr></thead>
    <tbody>
    <?php foreach ($journal['rows'] as $entry):
        $settings=json_decode($entry['parameters_json'],true,16,JSON_THROW_ON_ERROR);
        $checks=json_decode($entry['checks_json'],true,16,JSON_THROW_ON_ERROR);
        $timestamp=(new DateTimeImmutable($entry['created_at'],$utc))->setTimezone($timezone);
    ?>
    <tr>
      <td><time datetime="<?= $escape($timestamp->format(DATE_ATOM)) ?>"><?= $escape($timestamp->format('d.m.Y H:i:s')) ?></time></td>
      <td>1С ДЛТК (Демо)</td>
      <td><?= $escape($entry['actor_name']) ?><br><?= $escape($entry['source']) ?></td>
      <td>
        <div>OData · <?= $escape($settings['method']) ?> <wbr><?= $escape($settings['url']) ?></div>
        <div>Логин 1С · <?= $escape($settings['odataLogin']?:'—') ?></div>
        <div>OpenVPN · <?= $escape($settings['profile']?:'—') ?> · <?= $escape($settings['remote']?:'—') ?></div>
        <div>Логин VPN · <?= $escape($settings['vpnLogin']?:'—') ?></div>
        <div>Локальный порт прокси · <?= $escape($settings['proxyPort']??'—') ?></div>
      </td>
      <td>
      <?php foreach ($checks as $check): ?>
        <div>
          <?= $escape(INTEGRATION_ONEC_RESOURCES[$check['resource']][1]??$check['resource']) ?> ·
          <?= $escape(INTEGRATION_ONEC_OUTCOMES[$check['outcome']]??$check['outcome']) ?> ·
          VPN <?= $escape($check['proxy']??'—') ?> · TLS <?= $check['tls'] ? 'да' : '—' ?> ·
          HTTP <?= $escape($check['http']??'—') ?>
          <?php if ($check['rowCount']!==null): ?> · Записей <?= (int)$check['rowCount'] ?><?php endif; ?>
          · <?= (int)$check['durationMs'] ?> мс
        </div>
      <?php endforeach; ?>
      <?php if (!$checks): ?>—<?php endif; ?>
      </td>
      <td><?= (int)$entry['duration_ms'] ?> мс</td>
      <td><?= $escape(INTEGRATION_ONEC_OUTCOMES[$entry['outcome']]??$entry['outcome']) ?></td>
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
