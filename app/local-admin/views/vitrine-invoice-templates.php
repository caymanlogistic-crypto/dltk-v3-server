<?php
declare(strict_types=1);
$invoicePage=$data['invoiceTemplates'];
$tab=$invoicePage['view'];
$canEdit=$invoicePage['canEdit'];
$invoicePath='/accounting/invoice-templates';
$invoiceUrl=static fn(array $params): string=>$viewUrl($invoicePath.'?'.http_build_query($params,'','&',PHP_QUERY_RFC3986));
$baseGrid=$tab==='base';
$editorClient=$invoicePage['editorClient'];
$templateGrid=$baseGrid || $editorClient!==null;
$hiddenColumns=$initialLayout['hidden'];
$labels=array_column($initialLayout['columns'],'label','letter');
$individualList=!$templateGrid;
$registerLabel=$baseGrid ? 'Базовый шаблон' : $currentTable['title'];
$returnSearch=$invoicePage['clientSearch']!=='' ? ['q'=>$invoicePage['clientSearch']] : [];
$individualUrl=$invoiceUrl(['tab'=>'individual']+($editorClient!==null ? $returnSearch : []));
?>
<section class="vitrine-catalog-toolbar vitrine-avtovyvoz-toolbar"<?= $templateGrid ? ' data-invoice-base-controls' : '' ?> aria-label="Работа со счетами">
  <h1>Справочник: <strong><?= $escape($registerLabel) ?></strong></h1>
  <nav class="vitrine-catalog-actions" aria-label="Шаблоны счетов">
    <?php foreach (['base'=>'Базовый шаблон','individual'=>'Индивидуальные шаблоны'] as $mode=>$label):
      $selected=$tab===$mode;
      $url=$mode==='individual' ? $individualUrl : $invoiceUrl(['tab'=>$mode]);
    ?>
      <?php if ($mode!=='base'): ?><span class="cell-muted" aria-hidden="true">│</span><?php endif; ?>
      <span class="vitrine-catalog-actions">
        <a class="vitrine-tariff-back analytics-tab" href="<?= $escape($url) ?>"<?= $selected ? ' aria-current="page"' : '' ?>>
          <?= $selected ? '<strong>'.$escape($label).'</strong>' : $escape($label) ?>
        </a>
        <?php if ($selected): $settingsViewLabel=$registerLabel; require __DIR__.'/vitrine-grid-settings-button.php'; endif; ?>
      </span>
    <?php endforeach; ?>
  </nav>
    <form class="vitrine-catalog-search" method="get" action="<?= $escape($viewUrl($invoicePath)) ?>" data-invoice-search>
      <input type="hidden" name="tab" value="<?= $escape($tab) ?>">
      <?php if ($systemLayout): ?><input type="hidden" name="layoutScope" value="system"><?php endif; ?>
      <?php if ($editorClient!==null && $invoicePage['clientSearch']!==''): ?>
        <input type="hidden" name="clientQ" value="<?= $escape($invoicePage['clientSearch']) ?>">
      <?php endif; ?>
      <?php if ($editorClient!==null): ?>
        <input type="hidden" name="client" value="<?= (int)$editorClient['id'] ?>">
      <?php endif; ?>
      <?php
        $searchValue=$invoicePage['search'];
        $searchLabel=$templateGrid ? 'Услуга или код 1С' : 'Название клиента или ИНН';
        $searchProgress='Обновляем список…';
        require __DIR__.'/vitrine-search-field.php';
      ?>
      <?php if ($editorClient!==null): ?>
        <a class="btn btn-primary analytics-tab" href="<?= $escape($individualUrl) ?>">Назад</a>
      <?php endif; ?>
    </form>
</section>
<div class="vitrine-grid-region" data-invoice-templates data-grid-width="<?= $escape($gridWidth) ?>" data-grid-default-width="<?= $escape($defaultGridWidth) ?>">
  <section class="table-card vitrine-table-card" aria-label="<?= $escape($registerLabel) ?>">
    <div class="table-scroll vitrine-table-scroll"<?= $canEdit ? ' data-quick-row-order data-invoice-base-order' : '' ?> tabindex="0" role="region" aria-label="Таблица, прокрутка по горизонтали и вертикали">
      <table class="table vitrine-table" aria-label="<?= $escape($registerLabel) ?>"
        data-invoice-layout="<?= $templateGrid ? 'base' : 'individual' ?>" data-freeze-columns
        data-original-columns="<?= $escape(implode(',',$initialLayout['schema'])) ?>"
        <?php if ($initialLayout['widths']): ?>data-initial-widths="<?= $escape(wjson($initialLayout['widths'])) ?>"<?php endif; ?>
        <?php if ($initialLayout['visiblePinned']): ?>data-initial-pinned="<?= $escape(implode(',',$initialLayout['visiblePinned'])) ?>"<?php endif; ?>>
        <colgroup><col class="vitrine-row-column">
          <?php foreach ($labels as $letter=>$label): ?>
          <col data-column="<?= $escape($letter) ?>"<?= isset($hiddenColumns[$letter]) ? ' hidden' : '' ?>>
          <?php endforeach; ?>
        </colgroup>
        <thead><tr><th scope="col" class="vitrine-row-number">Строка</th>
          <?php foreach ($labels as $letter=>$label): ?>
            <th scope="col" data-column="<?= $escape($letter) ?>"<?= isset($hiddenColumns[$letter]) ? ' hidden' : '' ?>>
              <span class="vitrine-column-letter"><?= $escape($letter) ?></span>
              <?php
                $displayLetter=$letter;
                $column=['letter'=>$letter,'label'=>$label];
                require __DIR__.'/vitrine-column-controls.php';
              ?>
              <span class="vitrine-column-label"><?= $escape($label) ?></span>
            </th>
          <?php endforeach; ?>
        </tr></thead>
        <tbody data-invoice-register data-invoice-text-tokens="<?= $escape(wjson(array_keys(TRIP_BILLING_TEXT_FIELDS))) ?>"
          <?php if ($templateGrid): ?>data-invoice-base-state="<?= $escape(wjson($invoicePage['baseState'])) ?>"
            data-invoice-template-client="<?= (int)($editorClient['id']??0) ?>"
            data-invoice-base-options="<?= $escape(wjson((object)($invoicePage['baseSources']['options']??[]))) ?>"<?php endif; ?>>
        <?php
        $entries=$templateGrid ? $invoicePage['baseRows'] : $invoicePage['clients'];
        foreach ($entries as $index=>$entry):
            if ($templateGrid):
                $saved=$entry['line']!==null;
                $source=$entry['available'] ? $entry['sources'] : [];
                $fieldByColumn=['C'=>'text','G'=>'unit','I'=>'vat'];
        ?>
          <tr data-vitrine-row data-row-number="<?= $index+1 ?>" data-invoice-base-row="<?= $escape($entry['product']) ?>"<?= $saved ? ' data-invoice-base-line="'.(int)$entry['line'].'"' : '' ?>
            <?= $saved ? 'data-invoice-grid-index="'.(int)$entry['gridIndex'].'"' : '' ?>
            data-invoice-base-fields="<?= $escape(wjson(array_keys($source??[]))) ?>">
            <th scope="row" class="vitrine-row-number cell-mono"><?= $index+1 ?>
              <?php if ($saved && $canEdit): ?>
              <button type="button" class="vitrine-cell-icon" draggable="false" data-quick-row-drag
                aria-keyshortcuts="ArrowUp ArrowDown" aria-label="<?= $escape('Переместить строку '.($index+1)) ?>"><?php require __DIR__.'/vitrine-drag-grip.php'; ?></button>
              <button type="button" class="vitrine-row-menu-trigger" data-directory-row-menu data-directory-row-menu-shortcut
                aria-keyshortcuts="Shift+F10" aria-label="<?= $escape('Действия со строкой '.($index+1)) ?>"
                aria-haspopup="menu" aria-expanded="false" aria-controls="invoice-row-menu">⋯</button>
                <button type="button" hidden data-directory-command-target="remove-service"
                  data-invoice-base-remove>Убрать из шаблона</button>
              <?php endif; ?>
            </th>
            <?php foreach ($labels as $letter=>$label): ?>
            <?php $editable=$canEdit && $saved
                && ($letter==='E' ? $entry['available'] && $source!==null : isset($fieldByColumn[$letter])); ?>
            <td data-column="<?= $escape($letter) ?>"<?= isset($hiddenColumns[$letter]) ? ' hidden' : '' ?>
              <?= $editable ? ' tabindex="0" data-invoice-base-cell="'.$escape($letter==='E' ? 'source' : $fieldByColumn[$letter]).'" aria-keyshortcuts="Enter F2"' : '' ?>>
              <?php switch ($letter):
                case 'A': ?><?= $escape($entry['code']) ?><?php break;
                case 'B': ?><?= $escape($entry['name']) ?><?php break;
                case 'C': ?>
                  <?php if ($saved): ?><?= client_invoice_text_markup($entry['text']) ?>
                  <?php elseif ($canEdit): ?>
                  <button type="button" class="vitrine-client-relations-cell vitrine-cell-link" data-invoice-base-add-row
                    aria-label="<?= $escape('Добавить в шаблон · '.$entry['name']) ?>">Добавить в шаблон</button>
                  <?php else: ?>—<?php endif; ?>
                  <?php break;
                case 'E': ?><?= !$saved ? '—' : (!$entry['available'] ? 'Недоступна в 1С' : ($source===null ? 'Не определена' :
                    ($source ? $escape(implode($entry['sum'] ? ' + ' : ' / ',$source)) : 'Вручную'))) ?><?php break;
                case 'G': ?><?= $saved ? $escape(client_invoice_service_unit($entry['details']['unit']??null,$entry['code']) ?: '—') : '—' ?><?php break;
                case 'I': ?><?= $escape(WORKSPACE_EXPENSE_VAT_OPTIONS[$entry['details']['vat']??'']??'—') ?><?php break;

              endswitch; ?>
            </td>
            <?php endforeach; ?>
          </tr>
        <?php
                continue;
            endif;
            $id=(int)$entry['id'];
            $number=$index+1;
            $name=$entry['name'];
        ?>
          <tr data-vitrine-row data-row-number="<?= $number ?>" data-invoice-template-row="<?= $id ?>">
            <th scope="row" class="vitrine-row-number cell-mono"><?= $number ?>
              <?php if ($canEdit): ?>
              <button type="button" class="vitrine-cell-icon" draggable="false" data-quick-row-drag
                aria-keyshortcuts="ArrowUp ArrowDown" aria-label="<?= $escape('Переместить строку '.$number) ?>"><?php require __DIR__.'/vitrine-drag-grip.php'; ?></button>
              <?php endif; ?>
              <button type="button" class="vitrine-row-menu-trigger" data-directory-row-menu data-directory-row-menu-shortcut
                aria-keyshortcuts="Shift+F10"
                aria-label="<?= $escape('Действия со строкой '.$number.' · '.$name) ?>" aria-haspopup="menu"
                aria-expanded="false" aria-controls="invoice-row-menu">⋯</button>
            </th>
            <?php foreach ($labels as $letter=>$label): ?>
            <td data-column="<?= $escape($letter) ?>"<?= $letter==='C' ? ' class="registry-ui-number"' : '' ?><?= isset($hiddenColumns[$letter]) ? ' hidden' : '' ?>>
              <?php if ($letter==='A'): ?>
              <a class="vitrine-client-relations-cell vitrine-cell-link" data-directory-command-target="open" data-directory-row-menu-shortcut
                href="<?= $escape($invoiceUrl(['tab'=>'individual','client'=>$id]+($invoicePage['search']!=='' ? ['clientQ'=>$invoicePage['search']] : []))) ?>"
                aria-keyshortcuts="Shift+F10" aria-label="<?= $escape('Открыть шаблон · '.$name) ?>"><?= $escape($name) ?></a>
              <?php if ($canEdit): ?>
                <button type="button" hidden data-directory-command-target="delete-template" data-invoice-template-delete
                  data-invoice-template-name="<?= $escape($name) ?>"
                  data-invoice-template-revision="<?= (int)$entry['revision'] ?>">Удалить шаблон</button>
              <?php endif; ?>
              <?php elseif ($letter==='B'): ?><?= $escape($entry['inn']??'—') ?>
              <?php else: ?><?= (int)$entry['line_count'] ?><?php endif; ?>
            </td>
            <?php endforeach; ?>
          </tr>
        <?php endforeach; ?>
        <?php if ($individualList && $canEdit): ?>
          <tr data-vitrine-row data-invoice-add-company-row>
            <th scope="row" class="vitrine-row-number"><?= count($entries)+1 ?></th>
            <?php foreach ($labels as $letter=>$label): ?>
              <td data-column="<?= $escape($letter) ?>"<?= isset($hiddenColumns[$letter]) ? ' hidden' : '' ?>>
                <?php if ($letter==='A'): ?>
                  <button type="button" class="vitrine-client-relations-cell vitrine-cell-link" data-invoice-company-open
                    data-invoice-template-url="<?= $escape($invoiceUrl(['tab'=>'individual'])) ?>" aria-haspopup="dialog">Выбрать компанию</button>
                <?php endif; ?>
              </td>
            <?php endforeach; ?>
          </tr>
        <?php endif; ?>
        <?php if ($templateGrid && $canEdit): ?>
          <tr data-vitrine-row data-invoice-add-row>
            <th scope="row" class="vitrine-row-number cell-mono"><?= count($entries)+1 ?></th>
            <?php foreach ($labels as $letter=>$label): ?>
              <td data-column="<?= $escape($letter) ?>"<?= isset($hiddenColumns[$letter]) ? ' hidden' : '' ?>>
                <?php if ($letter==='B'): ?>
                  <button type="button" class="vitrine-client-relations-cell vitrine-cell-link" data-invoice-product-open
                    aria-haspopup="dialog">Добавить услугу из 1С</button>
                <?php endif; ?>
              </td>
            <?php endforeach; ?>
          </tr>
        <?php endif; ?>
        </tbody>
      </table>
      <div class="vitrine-message vitrine-empty" data-invoice-empty role="status"<?= $entries ? ' hidden' : '' ?>>
        <?php if ($tab==='base'): ?>
          <?= $invoicePage['search']==='' ? 'В выставленных счетах 1С с 01.11.2026 услуги не найдены.' : 'Услуги не найдены.' ?>
        <?php elseif ($editorClient!==null): ?>
          <?= $invoicePage['search']==='' ? 'Для клиента действует базовый шаблон.' : 'Услуги не найдены.' ?>
        <?php elseif ($individualList && $invoicePage['search']===''): ?>
          Нет индивидуальных шаблонов.
        <?php else: ?>
          Клиенты не найдены.
        <?php endif; ?>
      </div>
    </div>
  </section>
</div>
<?php if ($editorClient!==null): ?>
<section class="vitrine-catalog-toolbar" aria-label="Действия с шаблоном">
  <button type="button" class="btn btn-secondary" data-invoice-requisites-open
    aria-haspopup="dialog" aria-controls="invoice-template-requisites">Реквизиты</button>
  <?php if ($canEdit): ?>
    <button type="button" class="btn btn-secondary" data-invoice-groups-open
      aria-haspopup="dialog" aria-controls="invoice-template-groups">Группы услуг</button>
  <?php endif; ?>
</section>
<?php if ($canEdit): ?>
<dialog class="vitrine-editor vitrine-catalog-dialog vitrine-trip-services-dialog" id="invoice-template-groups"
  aria-labelledby="invoice-template-groups-title">
  <form novalidate>
    <header class="modal-head"><h2 class="modal-title" id="invoice-template-groups-title" tabindex="-1">Группы услуг</h2></header>
    <div class="modal-body">
      <div class="vitrine-invoice-party-fields" data-invoice-groups-fields></div>
    </div>
    <footer class="modal-foot">
      <div class="vitrine-catalog-actions">
        <button class="btn btn-secondary" type="button" data-invoice-groups-close>Отмена</button>
        <button class="btn btn-primary" type="submit">Сохранить</button>
      </div>
    </footer>
  </form>
</dialog>
<?php endif; ?>
<?php endif; ?>
<div id="invoice-row-menu" class="ctx-menu vitrine-directory-row-menu" data-directory-row-actions data-static-row-menu
  role="menu" aria-label="Действия со строкой" tabindex="-1" hidden>
  <?php if ($templateGrid): ?>
  <button class="ctx-item" type="button" role="menuitem" data-directory-command="remove-service">Убрать из шаблона</button>
  <?php else: ?>
  <button class="ctx-item" type="button" role="menuitem" data-directory-command="open">Открыть</button>
  <?php if ($individualList && $canEdit): ?>
    <button class="ctx-item" type="button" role="menuitem" data-directory-command="delete-template">Удалить шаблон</button>
  <?php endif; ?>
  <?php endif; ?>
</div>
<?php if ($templateGrid): ?>
<dialog class="vitrine-status-dialog" id="invoice-base-remove-dialog" aria-labelledby="invoice-base-remove-title">
  <form method="dialog">
    <header class="modal-head"><h2 class="modal-title" id="invoice-base-remove-title">Убрать услугу из шаблона?</h2></header>
    <div class="modal-body" data-invoice-base-remove-name></div>
    <footer class="modal-foot"><div class="modal-foot-actions">
      <button type="submit" class="btn btn-primary" value="confirm">Убрать</button>
      <button type="submit" class="btn btn-secondary" value="cancel" autofocus>Отмена</button>
    </div></footer>
  </form>
</dialog>
<?php endif; ?>
<?php require __DIR__.'/vitrine-hide-column-dialog.php'; ?>
<?php if ($editorClient!==null): ?>
<dialog class="vitrine-status-dialog vitrine-catalog-dialog" id="invoice-template-requisites" aria-labelledby="invoice-template-requisites-title">
  <form novalidate>
    <header class="modal-head"><h2 class="modal-title" id="invoice-template-requisites-title" tabindex="-1">Реквизиты счёта</h2></header>
    <div class="modal-body vitrine-invoice-party-fields" data-invoice-requisites-fields></div>
    <footer class="modal-foot"><div class="modal-foot-actions">
      <?php if ($canEdit): ?><button type="submit" class="btn btn-primary">Сохранить</button><?php endif; ?>
      <button type="button" class="btn btn-secondary" data-invoice-requisites-close><?= $canEdit ? 'Отмена' : 'Закрыть' ?></button>
    </div></footer>
  </form>
</dialog>
<?php endif; ?>
<?php if ($individualList && $canEdit): ?>
<dialog class="vitrine-status-dialog" id="invoice-template-delete-dialog" aria-labelledby="invoice-template-delete-title">
  <form method="dialog">
    <header class="modal-head"><h2 class="modal-title" id="invoice-template-delete-title">Удалить индивидуальный шаблон?</h2></header>
    <div class="modal-body">
      <strong data-invoice-template-delete-name></strong>
      <p>Услуги и настройки индивидуального шаблона будут удалены. Для клиента будет применяться базовый шаблон.</p>
    </div>
    <footer class="modal-foot"><div class="modal-foot-actions">
      <button type="submit" class="btn btn-primary" value="confirm">Удалить</button>
      <button type="submit" class="btn btn-secondary" value="cancel" autofocus>Отмена</button>
    </div></footer>
  </form>
</dialog>
<?php endif; ?>
