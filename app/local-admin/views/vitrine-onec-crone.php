<?php
declare(strict_types=1);
$crone=onec_crone_status();
?>
<div class="vitrine-role-access">
  <section class="vitrine-catalog-toolbar">
    <h1>CRONE</h1>
    <div class="vitrine-catalog-actions">
      <a class="vitrine-tariff-back" href="<?= $escape($viewUrl('/workspace?section=connections&q=CRONE')) ?>">Журнал подключений</a>
    </div>
  </section>
  <section class="panel-section" aria-labelledby="onec-crone-title">
    <h2 class="section-title" id="onec-crone-title">Синхронизация с 1С</h2>
    <form class="ws-toolbar" novalidate data-onec-crone data-endpoint="<?= $escape($viewUrl('/api/system/crone')) ?>"
          data-version="<?= (int)$crone['version'] ?>">
      <label class="ws-field"><span>Автообновление</span>
        <input type="checkbox" name="enabled"<?= $crone['enabled'] ? ' checked' : '' ?>>
      </label>
      <label class="ws-field">Интервал, минут
        <input class="field-input" type="number" name="minutes" min="1" max="1440" step="1" required value="<?= (int)$crone['minutes'] ?>">
      </label>
      <button class="btn btn-primary" type="submit">Сохранить</button>
      <button class="btn btn-secondary" type="button" data-onec-run<?= $crone['queued'] || $crone['running'] ? ' disabled' : '' ?>>Запустить</button>
    </form>
    <div class="ws-scroll">
      <table class="ws-table" aria-label="Состояние задания 1С"><thead><tr>
        <th scope="col">Следующий запуск, МСК</th>
        <th scope="col">Последний запуск, МСК</th>
        <th scope="col">Последняя успешная загрузка, МСК</th>
        <th scope="col">Результат</th>
      </tr></thead><tbody><tr>
        <td data-onec-state="next"><?= $escape($crone['next']) ?></td>
        <td data-onec-state="last"><?= $escape($crone['last']) ?></td>
        <td data-onec-state="success"><?= $escape($crone['success']) ?></td>
        <td data-onec-state="outcome"><?= $escape($crone['queued'] ? 'В очереди' : $crone['outcome']) ?></td>
      </tr></tbody></table>
    </div>
  </section>
</div>
