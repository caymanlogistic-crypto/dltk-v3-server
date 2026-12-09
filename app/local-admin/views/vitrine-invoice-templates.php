<?php
$invoicePage=$data['invoiceTemplates'];
$invoicePath='/accounting/invoice-templates';
?>
<section class="vitrine-catalog-toolbar" aria-label="Шаблоны счетов">
  <h1>Шаблоны счетов</h1>
  <nav class="vitrine-catalog-actions" aria-label="Виды шаблонов">
    <?php foreach (['base'=>'Базовый шаблон','individual'=>'Индивидуальные шаблоны'] as $tab=>$label):
      $selected=$invoicePage['view']===$tab; ?>
      <a class="vitrine-tariff-back analytics-tab" href="<?= $escape($viewUrl($invoicePath.'?tab='.$tab)) ?>"
        <?= $selected ? 'aria-current="page"' : '' ?>><?= $selected ? '<strong>'.$escape($label).'</strong>' : $escape($label) ?></a>
    <?php endforeach; ?>
  </nav>
  <?php if ($invoicePage['view']==='individual'): ?>
    <form class="vitrine-catalog-search" method="get" action="<?= $escape($viewUrl($invoicePath)) ?>">
      <input type="hidden" name="tab" value="individual">
      <input class="field-input" type="search" aria-label="Поиск клиента" name="q" placeholder="Название клиента"
             maxlength="100" value="<?= $escape($invoicePage['search']) ?>">
      <button class="btn btn-secondary" type="submit">Найти</button>
    </form>
  <?php endif; ?>
</section>
<section class="vitrine-message">
  <?php if ($invoicePage['view']==='base'): ?>
    <p>Сохранённые здесь услуги и реквизиты подставляются при создании индивидуального шаблона.</p>
    <button class="btn btn-primary" type="button" data-invoice-template-open="0"
      aria-haspopup="dialog" aria-controls="client-invoice-dialog">Открыть базовый шаблон</button>
  <?php elseif (!$invoicePage['clients']): ?>
    <p><?= $invoicePage['search']==='' ? 'Введите название клиента, чтобы создать индивидуальный шаблон.' : 'Клиенты не найдены.' ?></p>
  <?php else: ?>
    <table class="vitrine-trip-tariff-table" aria-label="Индивидуальные шаблоны">
      <thead><tr><th scope="col">Клиент</th><th scope="col">Услуг в шаблоне</th><th scope="col">Действие</th></tr></thead>
      <tbody>
        <?php foreach ($invoicePage['clients'] as $client): ?>
          <tr data-invoice-template-row="<?= (int)$client['id'] ?>">
            <th scope="row"><?= $escape($client['name']) ?></th>
            <td data-invoice-template-count><?= $client['line_count']===null ? '—' : (int)$client['line_count'] ?></td>
            <td><button class="btn btn-secondary" type="button" data-invoice-template-open="<?= (int)$client['id'] ?>"
              aria-haspopup="dialog" aria-controls="client-invoice-dialog"><?= $client['revision']===null && $invoicePage['canEdit'] ? 'Создать шаблон' : 'Открыть шаблон' ?></button></td>
          </tr>
        <?php endforeach; ?>
      </tbody>
    </table>
  <?php endif; ?>
</section>
<?php require __DIR__.'/vitrine-client-invoice-dialog.php'; ?>
