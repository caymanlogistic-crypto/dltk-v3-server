<?php
$invoicePage=$data['invoiceTemplates'];
$tab=$invoicePage['view'];
$compose=$invoicePage['compose'];
$canEdit=$invoicePage['canEdit'];
$invoicePath='/accounting/invoice-templates';
$invoiceUrl=static fn(array $params): string=>$viewUrl($invoicePath.'?'.http_build_query($params,'','&',PHP_QUERY_RFC3986));
$draftDate=static fn(string $utc): string=>(new DateTimeImmutable($utc))->setTimezone(new DateTimeZone('Europe/Moscow'))->format('d.m.Y H:i');
?>
<section class="vitrine-catalog-toolbar" aria-label="Работа со счетами">
  <h1><?= $escape($currentTable['title']) ?></h1>
  <nav class="vitrine-catalog-actions" aria-label="Бухгалтерия">
    <?php foreach (['individual'=>'Индивидуальные шаблоны','base'=>'Базовый шаблон','drafts'=>'Черновики'] as $mode=>$label):
      $selected=$tab===$mode; ?>
      <a class="vitrine-tariff-back analytics-tab" href="<?= $escape($invoiceUrl(['tab'=>$mode])) ?>"
        <?= $selected ? 'aria-current="page"' : '' ?>><?= $selected ? '<strong>'.$escape($label).'</strong>' : $escape($label) ?></a>
    <?php endforeach; ?>
    <a class="vitrine-tariff-back analytics-tab" href="<?= $escape($viewUrl('/onec-data?tab=outgoing')) ?>">Выставленные в 1С</a>
  </nav>
  <?php if ($tab!=='base'): ?>
    <form class="vitrine-catalog-search" method="get" action="<?= $escape($viewUrl($invoicePath)) ?>">
      <input type="hidden" name="tab" value="<?= $escape($tab) ?>">
      <?php if ($compose): ?><input type="hidden" name="compose" value="1"><?php endif; ?>
      <input class="field-input" type="search" aria-label="<?= $tab==='drafts' ? 'Поиск черновика' : 'Поиск клиента' ?>"
        name="q" placeholder="<?= $tab==='drafts' ? 'Клиент или № черновика' : 'Название клиента или ИНН' ?>"
        maxlength="100" value="<?= $escape($invoicePage['search']) ?>">
      <button class="btn btn-secondary" type="submit">Найти</button>
      <?php if ($tab==='drafts' && $canEdit): ?>
        <a class="btn btn-primary" href="<?= $escape($invoiceUrl(['tab'=>'individual','compose'=>1])) ?>">Новый черновик</a>
      <?php endif; ?>
    </form>
  <?php endif; ?>
</section>
<section class="vitrine-message">
  <?php if ($tab==='base'): ?>
    <p>Эти реквизиты и услуги подставляются при создании индивидуального шаблона.</p>
    <button class="btn btn-primary" type="button" data-invoice-template-open="0"
      aria-haspopup="dialog" aria-controls="client-invoice-dialog">Открыть базовый шаблон</button>
  <?php elseif ($tab==='drafts'): ?>
    <?php if (!$invoicePage['drafts']): ?>
      <p><?= $invoicePage['search']==='' ? 'Здесь появятся сохранённые черновики счетов.' : 'Черновики не найдены.' ?></p>
    <?php else: ?>
      <table class="vitrine-trip-tariff-table" aria-label="Черновики счетов">
        <thead><tr><th scope="col">№ в ЛК</th><th scope="col">Создан, МСК</th><th scope="col">Клиент</th>
          <th scope="col">Готовность данных</th><th scope="col">К оплате</th><th scope="col">Действие</th></tr></thead>
        <tbody>
          <?php foreach ($invoicePage['drafts'] as $draft): ?>
            <tr data-invoice-draft-row="<?= $draft['id'] ?>">
              <th scope="row">№<?= $draft['id'] ?></th>
              <td><?= $escape($draftDate($draft['date'])) ?></td><td><?= $escape($draft['name']) ?></td>
              <td><strong data-invoice-draft-status><?= $draft['missing'] ? 'Нужно заполнить' : 'Данные заполнены' ?></strong>
                <small class="vitrine-trip-tariff-source" data-invoice-draft-missing><?= $escape(implode(' · ',$draft['missing'])) ?></small></td>
              <td data-invoice-draft-total><?= $draft['totals'] ? $escape($draft['totals']['gross'].' '.$draft['details']['currencyLabel']) : '—' ?></td>
              <td><button class="btn btn-secondary" type="button" data-invoice-template-open="<?= $draft['clientId'] ?>" data-invoice-draft-open="<?= $draft['id'] ?>"
                aria-haspopup="dialog" aria-controls="client-invoice-dialog">Открыть черновик</button></td>
            </tr>
          <?php endforeach; ?>
        </tbody>
      </table>
    <?php endif; ?>
    <?php
    $draftQuery=['tab'=>'drafts']+($invoicePage['search']!=='' ? ['q'=>$invoicePage['search']] : []);
    if ($invoicePage['before']): ?><a class="btn btn-secondary" href="<?= $escape($invoiceUrl($draftQuery)) ?>">К последним</a><?php endif;
    if ($invoicePage['older']): ?><a class="btn btn-secondary" href="<?= $escape($invoiceUrl($draftQuery+['before'=>$invoicePage['older']])) ?>">Показать более ранние</a><?php endif; ?>
  <?php elseif (!$invoicePage['clients']): ?>
    <p><?= $invoicePage['search']==='' ? 'Найдите клиента по названию или ИНН, чтобы начать работу.' : 'Клиенты не найдены.' ?></p>
  <?php else: ?>
    <?php if ($compose): ?><p>Выберите клиента и услуги для нового черновика.</p><?php endif; ?>
    <table class="vitrine-trip-tariff-table" aria-label="Индивидуальные шаблоны">
      <thead><tr><th scope="col">Клиент</th><th scope="col">ИНН</th><th scope="col">Услуг в шаблоне</th><th scope="col">Действия</th></tr></thead>
      <tbody>
        <?php foreach ($invoicePage['clients'] as $client): $hasTemplate=$client['revision']!==null; ?>
          <tr data-invoice-template-row="<?= (int)$client['id'] ?>">
            <th scope="row"><?= $escape($client['name']) ?></th><td><?= $escape($client['inn']??'—') ?></td>
            <td data-invoice-template-count><?= $hasTemplate ? (int)$client['line_count'] : 'По базовому' ?></td>
            <td>
              <?php if ($canEdit && ($hasTemplate || $compose)): ?>
                <button class="btn btn-primary" type="button" data-invoice-template-open="<?= (int)$client['id'] ?>" data-invoice-compose
                  aria-haspopup="dialog" aria-controls="client-invoice-dialog">Создать черновик</button>
              <?php endif; ?>
              <?php if (!$compose): ?>
                <button class="btn btn-secondary" type="button" data-invoice-template-open="<?= (int)$client['id'] ?>"
                  aria-haspopup="dialog" aria-controls="client-invoice-dialog"><?= !$hasTemplate && $canEdit ? 'Настроить шаблон' : 'Открыть шаблон' ?></button>
              <?php endif; ?>
            </td>
          </tr>
        <?php endforeach; ?>
      </tbody>
    </table>
  <?php endif; ?>
</section>
<?php require __DIR__.'/vitrine-client-invoice-dialog.php'; ?>
