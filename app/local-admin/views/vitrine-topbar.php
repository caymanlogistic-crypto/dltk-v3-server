  <?php
  $account=workspace_employee_records((int)$currentUser['id'])[0]??[];
  $isDiadocInvoiceData=!empty($diadocInvoiceTab) && empty($diadocInvoiceInbox);
  $isConnectionData=$isOnecData || $isKonturData || $isDiadocData || $isDiadocInvoiceData;
  ?>
  <header class="vitrine-topbar">
    <a class="sidebar-brand vitrine-brand" href="<?= htmlspecialchars(app_url_path('/vitrine'),ENT_QUOTES,'UTF-8') ?>"><span class="logo-mark" aria-hidden="true"></span><span class="brand-name">ЛК ДЛТК</span></a>
    <nav class="vitrine-topnav" aria-label="Основная навигация">
      <div class="vitrine-nav-start">
      <?php foreach($workspaceTables as $table):
          if ($table['slug']===WORKSPACE_INTERNATIONAL_REQUESTS) continue;
          $activeTable=$currentTable['id']===$table['id'] || (!empty($diadocInvoiceInbox) && $table['slug']==='vyvoz') ||
              ($table['slug']===WORKSPACE_INTERNATIONAL_TABLE && $isInternational);
          $tableSlug=$table['slug']===WORKSPACE_INTERNATIONAL_TABLE && $internationalCatalogSlug!==null
              ? $internationalCatalogSlug : $table['slug'];
          $tableQuery=['table'=>$tableSlug];
          if ($tableSlug==='vyvoz') $tableQuery['tripView']='main';
      ?>
        <a class="nav-item <?= !$isDiadocInvoiceData && $activeTable?'is-active':'' ?>" href="<?= $escape($viewUrl('/vitrine?'.http_build_query($tableQuery))) ?>"><svg class="nav-icon" viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="2" stroke-linecap="round" stroke-linejoin="round" aria-hidden="true"><path d="M3 5a2 2 0 0 1 2-2h14a2 2 0 0 1 2 2v14a2 2 0 0 1-2 2H5a2 2 0 0 1-2-2zM3 10h18M10 3v18"/></svg><span class="nav-label"><?= $escape($table['title']) ?></span></a>
      <?php endforeach; ?>
      <?php if ($showIpReportsMenu??workspace_role_matrix_can('ip.reports.view')): ?>
        <a class="nav-item<?= !empty($ipReportsView) ? ' is-active' : '' ?>" href="<?= $escape($viewUrl('/ip-reports')) ?>"<?= !empty($ipReportsView) ? ' aria-current="page"' : '' ?>><span class="nav-label">ИП</span></a>
      <?php endif; ?>
      <?php if ($showAnalyticsMenu): ?>
        <a class="nav-item<?= $analyticsView ? ' is-active' : '' ?>" href="<?= $escape($viewUrl('/analytics')) ?>"<?= $analyticsView ? ' aria-current="page"' : '' ?>><span class="nav-label">Сводный отчёт</span></a>
      <?php endif; ?>

      </div>
      <?php if ($systemDirectoryLinks || $showDiagnosticsMenu || $showActivityMenu || $showRoleMatrix || $showOnecMenu): ?>
      <details class="vitrine-folder">
        <summary class="nav-item is-parent<?= $isSystemDirectory ? ' is-active' : '' ?>"><?= $navFolder ?><span class="nav-label">Система</span><?= $navChevron ?></summary>
        <div class="vitrine-dropdown" aria-label="Система">
          <?php foreach ($systemDirectoryLinks as $key => $label): ?>
          <a class="nav-sub-item<?= $directory === $key ? ' is-active' : '' ?>" href="<?= $escape($viewUrl($key==='integrations' ? '/system/integrations' : '/vitrine?catalog='.$key)) ?>"<?= $directory === $key ? ' aria-current="page"' : '' ?>><?= $escape($label) ?></a>
          <?php endforeach; ?>
          <?php if (isset($systemDirectoryLinks['integrations']) && in_array('superadmin',workspace_current_role_codes(),true)): ?>
          <a class="nav-sub-item" href="<?= $escape($viewUrl('/workspace?section=connections')) ?>">Журнал подключений</a>
          <?php endif; ?>
          <?php if ($showOnecMenu): ?>
          <a class="nav-sub-item<?= ($isCroneDirectory??false) ? ' is-active' : '' ?>" href="<?= $escape($viewUrl('/system/crone')) ?>"<?= ($isCroneDirectory??false) ? ' aria-current="page"' : '' ?>>CRONE</a>
          <a class="nav-sub-item<?= ($isDatabaseDumpDirectory??false) ? ' is-active' : '' ?>" href="<?= $escape($viewUrl('/system/database-dumps')) ?>"<?= ($isDatabaseDumpDirectory??false) ? ' aria-current="page"' : '' ?>>Дамп БД</a>
          <?php endif; ?>
          <?php if ($showRoleMatrix): ?><a class="nav-sub-item<?= $roleMatrixView ? ' is-active' : '' ?>" href="<?= $escape($viewUrl('/system/role-access')) ?>"<?= $roleMatrixView ? ' aria-current="page"' : '' ?>>Права доступа</a><?php endif; ?>
          <?php if ($showDiagnosticsMenu): ?><a class="nav-sub-item" href="<?= $escape($viewUrl('/system/diagnostics')) ?>">Производительность</a><?php endif; ?>
          <?php if ($showActivityMenu): ?><a class="nav-sub-item" href="<?= $escape($viewUrl('/workspace?section=activity')) ?>">Активность сотрудников</a><?php endif; ?>
          <?php if (workspace_tickets_can_manage()): ?><a class="nav-sub-item" href="<?= $escape($viewUrl('/workspace?section=tickets')) ?>">Тикеты</a><?php endif; ?>
        </div>
      </details>
      <?php endif; ?>
      <?php if ($showOnecMenu || diadoc_rate_full_archive_allowed()): ?>
      <details class="vitrine-folder">
        <summary class="nav-item is-parent<?= $isConnectionData ? ' is-active' : '' ?>"><?= $navFolder ?><span class="nav-label">Данные подключений</span><?= $navChevron ?></summary>
        <div class="vitrine-dropdown" aria-label="Данные подключений">
          <?php if ($showOnecMenu): ?>
          <a class="nav-sub-item<?= $isOnecData ? ' is-active' : '' ?>" href="<?= $escape($viewUrl('/onec-data')) ?>"<?= $isOnecData ? ' aria-current="page"' : '' ?>><?= $escape((runtime_config()['ONEC_LIVE_SCHEMA']??'')!=='' ? INTEGRATION_ONEC_LIVE_TITLE : '1С-ДЕМО') ?></a>
          <a class="nav-sub-item<?= $isKonturData ? ' is-active' : '' ?>" href="<?= $escape($viewUrl('/kontur-data')) ?>"<?= $isKonturData ? ' aria-current="page"' : '' ?>>Контур.Логистика</a>
          <a class="nav-sub-item<?= $isDiadocData ? ' is-active' : '' ?>" href="<?= $escape($viewUrl('/diadoc-data')) ?>"<?= $isDiadocData ? ' aria-current="page"' : '' ?>>Контур.Диадок</a>
          <?php endif; ?>
          <?php if (diadoc_rate_full_archive_allowed()): ?>
          <a class="nav-sub-item<?= $isDiadocInvoiceData ? ' is-active' : '' ?>" href="<?= $escape($viewUrl('/diadoc-invoices')) ?>"<?= $isDiadocInvoiceData ? ' aria-current="page"' : '' ?>>Контур.Диадок — Счета</a>
          <?php endif; ?>
        </div>
      </details>
      <?php endif; ?>
      <?php if (!$embeddedCatalog): ?>
      <details class="vitrine-folder" id="vitrine-display-menu">
        <summary class="nav-item is-parent"><?= $navFolder ?><span class="nav-label">Отображение данных</span><?= $navChevron ?></summary>
        <div class="vitrine-dropdown" aria-label="Отображение данных">
          <?php if (!$analyticsView && empty($ipReportsView)): ?>
          <?php if (!$roleMatrixView && $preferences && workspace_role_matrix_can('display.system')):
              $layoutQuery=$_GET;
              unset($layoutQuery['layoutScope'],$layoutQuery['from'],$layoutQuery['viewport'],$layoutQuery['columnSettings']);
              if (!$systemLayout) $layoutQuery['layoutScope']='system';
              if ($isIntegrationDirectory || !empty($isCroneDirectory) || !empty($isDatabaseDumpDirectory) || $isConnectionData) unset($layoutQuery['catalog']);
              if (!empty($diadocInvoiceTab)) $layoutQuery['tab']=$diadocInvoiceTab;
              $layoutPath=match(true) {
                  $isDiadocInvoiceData=>'/diadoc-invoices',
                  !empty($diadocInvoiceInbox)=>'/incoming-invoices',
                  !empty($tripRegistryView)=>'/trip-registry',
                  !empty($invoiceTemplatesView)=>'/accounting/invoice-templates',
                  !empty($terminalInvoiceView)=>'/terminal-invoices',
                  !empty($carrierRegisterView)=>'/carrier-invoices',
                  ($isIntegrationDirectory || !empty($isCroneDirectory) || !empty($isDatabaseDumpDirectory) || $isConnectionData)=>$directoryUrl,
                  default=>'/vitrine',
              };
              $layoutUrl=$layoutPath.($layoutQuery ? '?'.http_build_query($layoutQuery) : '');
              foreach (['personal'=>'Только для меня','system'=>'Общие настройки'] as $scope=>$label):
                  $current=$scope===($systemLayout ? 'system' : 'personal');
          ?>
          <?php if ($current): ?>
          <span class="nav-sub-item" aria-current="true"><?= $escape($label) ?></span>
          <?php else: ?>
          <a class="nav-sub-item" href="<?= $escape($viewUrl($layoutUrl)) ?>" data-grid-layout-switch="<?= $scope ?>"><?= $escape($label) ?></a>
          <?php endif; ?>
          <?php endforeach; endif; ?>
          <?php if (workspace_role_matrix_can('display.colors')): ?><a class="nav-sub-item" href="#color-presets" data-display-open="colors">Цветовые пресеты</a><?php endif; ?>
          <?php if (workspace_role_matrix_can('display.lines')): ?><a class="nav-sub-item" href="#table-lines" data-display-open="lines">Линии таблицы</a><?php endif; ?>
          <?php if (workspace_role_matrix_can('display.width')): ?><a class="nav-sub-item" href="#grid-width" data-display-open="width">Ширина блока</a><?php endif; ?>
          <?php if (!empty($preferences['tripVatDisplay']) && !$systemLayout && workspace_role_matrix_can('display.personal')): ?>
          <a class="nav-sub-item" href="#trip-vat-display" data-display-open="trip-vat" aria-haspopup="dialog">Автовыв. НДС</a>
          <?php endif; ?>
          <?php endif; ?>
          <?php if (workspace_announcements_can_send()): ?>
          <a class="nav-sub-item" href="#workspace-announcements" data-announcement-open="compose" aria-haspopup="dialog">Центр уведомлений</a>
          <?php endif; ?>
          <a class="nav-sub-item" href="#workspace-announcements" data-announcement-open="mine" aria-haspopup="dialog">Мои уведомления</a>
        </div>
      </details>
      <?php endif; ?>
      <?php if ($canOpenStatuses || $canViewClientColors || $tripFieldColorMenu || $documentColorMenu): ?>
      <details class="vitrine-folder" id="vitrine-cell-colors">
        <summary class="nav-item is-parent<?= $isColorDirectory ? ' is-active' : '' ?>"><?= $navFolder ?><span class="nav-label">Статусы</span><?= $navChevron ?></summary>
        <div class="vitrine-dropdown" aria-label="Статусы">
          <?php if ($canOpenStatuses): ?>
          <a class="nav-sub-item<?= $directory === 'flight-statuses' ? ' is-active' : '' ?>" href="<?= $escape($viewUrl('/vitrine?catalog=flight-statuses&table='.$managementTable)) ?>"<?= $directory === 'flight-statuses' ? ' aria-current="page"' : '' ?>><?= $escape($inCatalogContext && workspace_international_table($managementTable)
              ? ($managementTable===WORKSPACE_INTERNATIONAL_REQUESTS ? 'Запросы' : 'Перевозки') : 'Рейсы') ?></a>
          <?php endif; ?>
          <?php if ($canViewClientColors): ?>
          <a class="nav-sub-item<?= $directory === 'client-order-statuses' ? ' is-active' : '' ?>" href="<?= $escape($viewUrl('/vitrine?catalog=client-order-statuses')) ?>"<?= $directory === 'client-order-statuses' ? ' aria-current="page"' : '' ?>>Клиенты</a>
          <?php endif; ?>
          <?php foreach ($tripFieldColorMenu as $column => $item): ?>
          <a class="nav-sub-item<?= $directory === $item['directory'] ? ' is-active' : '' ?>" href="<?= $escape($viewUrl('/vitrine?catalog='.$item['directory'])) ?>"<?= $directory === $item['directory'] ? ' aria-current="page"' : '' ?>><?= $escape($tripStatusNavLabels[$column]) ?></a>
          <?php endforeach; ?>
          <?php foreach ($documentColorMenu as $item): $current=$currentCatalogId===(int)$item['id']; ?>
          <a class="nav-sub-item<?= $current ? ' is-active' : '' ?>" href="<?= $escape($viewUrl('/vitrine?catalog=entries&id='.$item['id'].($internationalCatalogSlug!==null ? '&table='.$internationalCatalogSlug : ''))) ?>"<?= $current ? ' aria-current="page"' : '' ?>><?= $escape($documentStatusNavLabels[$item['kind']]) ?></a>
          <?php endforeach; ?>
        </div>
      </details>
      <?php endif; ?>
      <?php if (!$inCatalogContext || $boundCatalogMenu): ?>
      <details class="vitrine-folder" id="vitrine-catalogs">
        <summary class="nav-item is-parent<?= !$analyticsView && $directory && !$isColorDirectory && !$isSystemDirectory && !$isGroupedCatalog && !$isConnectionData ? ' is-active' : '' ?>"><?= $navFolder ?><span class="nav-label">Справочники</span><?= $navChevron ?></summary>
        <div class="vitrine-dropdown" aria-label="Справочники">
          <?php $managerCatalog = $inCatalogContext ? 0 : workspace_manager_catalog_id(); if ($managerCatalog && workspace_can('catalog',(string)$managerCatalog,'view')):
              $managerCurrent=$directory==='entries'&&($catalogGrid['id']??0)===$managerCatalog; ?>
          <a class="nav-sub-item<?= $managerCurrent ? ' is-active' : '' ?>" href="<?= $escape($viewUrl('/vitrine?catalog=entries&id='.$managerCatalog)) ?>"<?= $managerCurrent ? ' aria-current="page"' : '' ?>>Сотрудники</a>
          <?php endif; ?>
          <?php foreach ($boundCatalogMenu as $item):
            $current=$item['current']??($currentCatalogId===(int)$item['id']);
            if ($analyticsView && $item['kind']==='margin-rules'):
              if (($marginCatalogId??null)===(int)$item['id']):
          ?>
          <button type="button" class="nav-sub-item" data-analytics-margin-menu aria-haspopup="dialog"><?= $escape($item['title']) ?></button>
          <?php endif; else: ?>
          <a class="nav-sub-item<?= $current ? ' is-active' : '' ?>" href="<?= $escape($viewUrl($item['url']??('/vitrine?catalog=entries&id='.$item['id'].($internationalCatalogSlug!==null ? '&table='.$internationalCatalogSlug : '')))) ?>"<?= $current ? ' aria-current="page"' : '' ?>><?= $escape($item['title']) ?></a>
          <?php endif; endforeach; ?>
        </div>
      </details>
      <?php endif; ?>
      <?php foreach ($catalogFolders as $folder => $links):
          $links = array_filter($links);
          if (!$links) continue;
          $folderCurrent = in_array(true,array_column($links,'current'),true);
      ?>
      <details class="vitrine-folder">
        <summary class="nav-item is-parent<?= $folderCurrent ? ' is-active' : '' ?>"><?= $navFolder ?><span class="nav-label"><?= $escape($folder) ?></span><?= $navChevron ?></summary>
        <div class="vitrine-dropdown" aria-label="<?= $escape($folder) ?>">
          <?php foreach ($links as $link): ?>
          <a class="nav-sub-item<?= $link['current'] ? ' is-active' : '' ?>" href="<?= $escape($viewUrl($link['url'])) ?>"<?= $link['current'] ? ' aria-current="page"' : '' ?>><?= $escape($link['title']) ?></a>
          <?php endforeach; ?>
        </div>
      </details>
      <?php endforeach; ?>
    </nav>
    <details class="vitrine-folder vitrine-account">
      <summary class="nav-item is-parent">
        <span class="user-info">
          <strong><?= $escape($currentUser['name'] ?: $currentUser['login']) ?></strong>
          <?php if (!empty($account['roles'])): ?><span><?= $escape(implode(', ', array_column($account['roles'],'name'))) ?></span><?php endif; ?>
        </span>
        <?= $navChevron ?>
      </summary>
      <div class="vitrine-dropdown" aria-label="Учётная запись">
        <?php if ($analyticsView): ?>
        <form method="post" action="<?= $escape($viewUrl('/logout')) ?>">
          <input type="hidden" name="csrf" value="<?= $escape(csrf_token()) ?>">
          <button class="nav-sub-item" type="submit">Выйти</button>
        </form>
        <?php else: ?>
        <button class="nav-sub-item" type="button" id="workspace-logout">Выйти</button>
        <?php endif; ?>
      </div>
    </details>
    <span class="vitrine-sr-only" data-workspace-live data-live-status aria-live="polite"></span>
  </header>
