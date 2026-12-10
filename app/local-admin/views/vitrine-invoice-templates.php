<?php
declare(strict_types=1);
$invoicePage=$data['invoiceTemplates'];
$tab=$invoicePage['view'];
$compose=$invoicePage['compose'];
$canEdit=$invoicePage['canEdit'];
$invoicePath='/accounting/invoice-templates';
$invoiceUrl=static fn(array $params): string=>$viewUrl($invoicePath.'?'.http_build_query($params,'','&',PHP_QUERY_RFC3986));
$draftDate=static fn(string $utc): string=>(new DateTimeImmutable($utc))->setTimezone(new DateTimeZone('Europe/Moscow'))->format('d.m.Y H:i');
$labels=match ($tab) {
    'base'=>['A'=>'Шаблон'],
    'drafts'=>['A'=>'№ в ЛК','B'=>'Создан, МСК','C'=>'Клиент','D'=>'Готовность данных','E'=>'К оплате'],
    default=>['A'=>'Клиент','B'=>'ИНН','C'=>'Услуг в шаблоне'],
};
$registerLabel=$tab==='base' ? 'Базовый шаблон' : $currentTable['title'];
?>
<section class="vitrine-catalog-toolbar vitrine-terminal-toolbar" aria-label="Работа со счетами">
  <h1><?= $tab==='drafts' ? 'Таблица: ' : ($compose ? '' : 'Справочник: ') ?><strong><?= $escape($registerLabel) ?></strong></h1>
  <nav class="vitrine-catalog-actions" aria-label="Бухгалтерия">
    <?php foreach (['individual'=>'Индивидуальные шаблоны','base'=>'Базовый шаблон','drafts'=>'Черновики','outgoing'=>'Выставленные в 1С'] as $mode=>$label):
      $selected=$tab===$mode && !$compose;
      $url=$mode==='outgoing' ? $viewUrl('/onec-data?tab=outgoing') : $invoiceUrl(['tab'=>$mode]);
    ?>
      <?php if ($mode!=='individual'): ?><span class="cell-muted" aria-hidden="true">│</span><?php endif; ?>
      <a class="vitrine-tariff-back analytics-tab" href="<?= $escape($url) ?>"<?= $selected ? ' aria-current="page"' : '' ?>>
        <?= $selected ? '<strong>'.$escape($label).'</strong>' : $escape($label) ?>
      </a>
    <?php endforeach; ?>
  </nav>
  <?php if ($tab!=='base'): ?>
    <form class="vitrine-catalog-search" method="get" action="<?= $escape($viewUrl($invoicePath)) ?>" data-invoice-search>
      <input type="hidden" name="tab" value="<?= $escape($tab) ?>">
      <?php if ($compose): ?><input type="hidden" name="compose" value="1"><?php endif; ?>
      <?php
        $searchValue=$invoicePage['search'];
        $searchLabel=$tab==='drafts' ? 'Клиент или № черновика' : 'Название клиента или ИНН';
        $searchProgress='Обновляем список…';
        require __DIR__.'/vitrine-search-field.php';
      ?>
      <?php if ($tab==='drafts' && $canEdit): ?>
        <a class="btn btn-primary analytics-tab" href="<?= $escape($invoiceUrl(['tab'=>'individual','compose'=>1])) ?>">Новый черновик</a>
      <?php endif; ?>
    </form>
  <?php endif; ?>
</section>
<div class="vitrine-grid-region" data-grid-width="<?= $escape($gridWidth) ?>" data-grid-default-width="<?= $escape($defaultGridWidth) ?>">
  <section class="table-card vitrine-table-card" aria-label="<?= $escape($registerLabel) ?>">
    <div class="table-scroll vitrine-table-scroll" tabindex="0" role="region" aria-label="Таблица, прокрутка по горизонтали и вертикали">
      <table class="table vitrine-table" aria-label="<?= $escape($registerLabel) ?>">
        <thead><tr><th scope="col" class="vitrine-row-number">Строка</th>
          <?php foreach ($labels as $letter=>$label): ?>
            <th scope="col"><span class="vitrine-column-letter"><?= $escape($letter) ?></span>
              <span class="vitrine-column-label"><?= $escape($label) ?></span></th>
          <?php endforeach; ?>
        </tr></thead>
        <tbody data-invoice-register>
        <?php
        $entries=match ($tab) {
            'base'=>[['id'=>0,'name'=>'Базовый шаблон']],
            'drafts'=>$invoicePage['drafts'],
            default=>$invoicePage['clients'],
        };
        foreach ($entries as $index=>$entry):
            $id=(int)$entry['id'];
            $number=$index+1;
            $name=$entry['name'];
            $rowLabel=$tab==='drafts' ? '№'.$id : $name;
            $hasTemplate=isset($entry['revision']);
            $openLabel=match ($tab) {
                'base'=>'Открыть базовый шаблон',
                'drafts'=>'Открыть черновик',
                default=>$compose ? 'Создать черновик' : ($hasTemplate || !$canEdit ? 'Открыть шаблон' : 'Настроить шаблон'),
            };
        ?>
          <tr <?= $tab==='drafts' ? 'data-invoice-draft-row' : 'data-invoice-template-row' ?>="<?= $id ?>">
            <th scope="row" class="vitrine-row-number"><?= $number ?>
              <button type="button" class="vitrine-row-menu-trigger" data-directory-row-menu data-directory-row-menu-shortcut
                aria-keyshortcuts="Shift+F10"
                aria-label="<?= $escape('Действия со строкой '.$number.' · '.$rowLabel) ?>" aria-haspopup="menu"
                aria-expanded="false" aria-controls="invoice-row-menu">⋯</button>
            </th>
            <td>
              <button type="button" class="vitrine-client-relations-cell" data-directory-command-target="open" data-directory-row-menu-shortcut
                aria-keyshortcuts="Shift+F10"
                data-invoice-template-open="<?= $tab==='drafts' ? (int)$entry['clientId'] : $id ?>"
                <?php if ($tab==='drafts'): ?>data-invoice-draft-open="<?= $id ?>"<?php endif; ?>
                <?= $compose ? 'data-invoice-compose' : '' ?>
                aria-label="<?= $escape($openLabel.' · '.$rowLabel) ?>"
                aria-haspopup="dialog" aria-controls="client-invoice-dialog"><?= $escape($rowLabel) ?></button>
              <?php if ($tab==='individual' && !$compose && $canEdit): ?>
                <button type="button" hidden data-directory-command-target="compose" data-invoice-compose
                  data-invoice-template-open="<?= $id ?>" aria-label="Создать черновик"<?= $hasTemplate ? '' : ' disabled' ?>></button>
              <?php endif; ?>
            </td>
            <?php if ($tab==='drafts'): ?>
              <td><?= $escape($draftDate($entry['date'])) ?></td><td><?= $escape($name) ?></td>
              <td><span data-invoice-draft-status><?= $entry['missing'] ? 'Нужно заполнить' : 'Данные заполнены' ?></span>
                <small class="vitrine-trip-tariff-source" data-invoice-draft-missing><?= $escape(implode(' · ',$entry['missing'])) ?></small></td>
              <td class="registry-ui-number" data-invoice-draft-total><?= $entry['totals'] ? $escape($entry['totals']['gross'].' '.$entry['currency']) : '—' ?></td>
            <?php elseif ($tab==='individual'): ?>
              <td><?= $escape($entry['inn']??'—') ?></td>
              <td class="registry-ui-number" data-invoice-template-count><?= $hasTemplate ? (int)$entry['line_count'] : 'По базовому' ?></td>
            <?php endif; ?>
          </tr>
        <?php endforeach; ?>
        </tbody>
      </table>
      <div class="vitrine-message vitrine-empty" data-invoice-empty role="status"<?= $entries ? ' hidden' : '' ?>>
        <?php if ($tab==='drafts'): ?>
          <?= $invoicePage['search']==='' ? 'Здесь появятся сохранённые черновики счетов.' : 'Черновики не найдены.' ?>
        <?php else: ?>
          <?= $invoicePage['search']==='' ? 'Введите название клиента или ИНН.' : 'Клиенты не найдены.' ?>
        <?php endif; ?>
      </div>
    </div>
  </section>
</div>
<nav class="vitrine-catalog-toolbar" aria-label="Страницы черновиков" data-invoice-pagination<?= !$invoicePage['before'] && !$invoicePage['older'] ? ' hidden' : '' ?>>
  <?php
  $draftQuery=['tab'=>'drafts']+($invoicePage['search']!=='' ? ['q'=>$invoicePage['search']] : []);
  if ($invoicePage['before']): ?><a class="btn btn-secondary analytics-tab" href="<?= $escape($invoiceUrl($draftQuery)) ?>">К последним</a><?php endif;
  if ($invoicePage['older']): ?><a class="btn btn-secondary analytics-tab" href="<?= $escape($invoiceUrl($draftQuery+['before'=>$invoicePage['older']])) ?>">Показать более ранние</a><?php endif; ?>
</nav>
<div id="invoice-row-menu" class="ctx-menu vitrine-directory-row-menu" data-directory-row-actions data-static-row-menu
  role="menu" aria-label="Действия со строкой" tabindex="-1" hidden>
  <button class="ctx-item" type="button" role="menuitem" data-directory-command="open">Открыть</button>
  <button class="ctx-item" type="button" role="menuitem" data-directory-command="compose">Создать черновик</button>
</div>
<?php require __DIR__.'/vitrine-client-invoice-dialog.php'; ?>
