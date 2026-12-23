<?php
$compactTripRows = ($data['table']['slug'] ?? null)==='vyvoz' && empty($catalogGrid);
$selectableSavedRows = empty($catalogGrid) && !in_array($_GET['archive']??null,['1','all'],true) && workspace_vitrine_supports_row_selection($data['table']['slug']??'');
$exportTripValues = $compactTripRows && !empty($exportTripValues);
$tripServicesCopyVisible=$compactTripRows && $selectableSavedRows && !$exportTripValues &&
    in_array(true,array_column($columns,'tripServicesCard'),true) && workspace_trip_services_copy_can_view((int)$data['table']['id']);
$tripServicesPasteAvailable=$tripServicesCopyVisible &&
    (workspace_can('field','BF','edit',(int)$data['table']['id']) ||
        in_array(true,array_intersect_key(workspace_trip_services_access($data['table']),
            array_fill_keys(WORKSPACE_TRIP_SERVICE_FIELDS,true)),true)) &&
    workspace_can('table',(string)$data['table']['id'],'edit',(int)$data['table']['id']);
$compactRowBase = $compactTripRows && !$exportTripValues
    && ((isset($tripViewFragment) && !$tripViewFragment) || ($_GET['rowBase']??null)==='1');
$deliveredOverride = !empty($data['tripDeliveredOverride']);
$settlementView = $compactTripRows && !$exportTripValues && ($data['table']['tripView']??null)==='counterparty-settlements';
$settlementAmountAttributes = static fn(mixed $value): string => ' data-settlement-amount'.
    ((workspace_trip_amount_minor($value)??0)<0 ? ' data-settlement-negative' : '');
$legacyInvoiceLayout=$compactTripRows && !$exportTripValues && ($_GET['tripInvoiceColumns']??null)==='3'
    && !in_array(true,array_column($columns,'tripInvoiceResult'),true);
$invoiceFacts=$compactTripRows && !$exportTripValues ? array_filter($columns,
    static fn(array $column): bool=>isset($column['tripInvoiceGroup']) && empty($column['tripInvoiceResult'])) : [];
$invoiceGroupAccess=array_fill_keys(array_column($invoiceFacts,'tripInvoiceGroup'),true);
if ($settlementView && in_array(WORKSPACE_TRIP_IDLE_INVOICE_COLUMN,array_column($columns,'letter'),true)) {
    $invoiceTableId=(int)$data['table']['id'];
    $invoiceGroupAccess['idle']=(bool)array_filter(WORKSPACE_TRIP_IDLE_INVOICE_FACTS,
        static fn(string $column): bool=>workspace_trip_invoice_field_allowed($column,'view',$invoiceTableId));
}
$legacyInvoiceAnchors=$legacyInvoicePriorities=[];
if ($legacyInvoiceLayout) foreach ($columns as $column) {
    $group=$column['tripInvoiceGroup']??null;
    if ($group===null) continue;
    $letter=$column['letter'];
    $priority=(isset($initialColumnHidden[$letter]) ? 0 : 2)+(int)isset(WORKSPACE_TRIP_INVOICE_NUMBERS[$letter]);
    if ($priority>($legacyInvoicePriorities[$group]??-1)) {
        $legacyInvoiceAnchors[$group]=$letter;
        $legacyInvoicePriorities[$group]=$priority;
    }
}
?>
          <?php foreach ($initialTripRows ?? $rows as $row): ?>
            <?php if (isset($row['divider'])):
                $divider=$row['divider'];
                $todayKey=$data['tripDateToday']??'';
                $month=$divider['month']??null;
                $today=$month!==null ? $month===substr($todayKey,0,7) : $divider['key']===$todayKey; ?>
            <tr data-trip-date-divider="<?= $escape($divider['key']) ?>" data-trip-date-key="<?= $escape($divider['key']) ?>"
                data-trip-date-label="<?= $escape($divider['label']) ?>"<?= $month===null ? ' aria-hidden="true"' : '' ?><?= $today ? ' data-trip-today' : '' ?>><td colspan="<?= $visibleColspan ?>"><span><?= $escape($divider['label'].($today && $month===null ? ' — СЕГОДНЯ' : '')) ?></span></td></tr>
            <?php continue; endif; ?>
            <?php
            $rowLabel = $row['rowLabel'] ?? $row['rowIndex'];
            if (($compactTripRows || !empty($isAvtovyvoz)) && !$exportTripValues) {
                if (!empty($row['tripDraft'])) $rowLabel = ' ';
                elseif (isset($tripRowOrdinals[$row['rowIndex']])) $rowLabel = $tripRowOrdinals[$row['rowIndex']]+1;
            }
            $blankRowLabel = $rowLabel === ' ';
            if ($exportTripValues): ?>
            <tr data-vitrine-row data-row-number="<?= (int)$row['rowIndex'] ?>">
            <?php else: ?>
            <tr data-vitrine-row
                <?= !empty($row['archived']) ? 'data-directory-archived' : '' ?>
                <?= !empty($row['tripManualGrey']) ? 'data-trip-row-manual-grey' : '' ?>
                <?= !empty($row['tripCancelled']) ? 'data-trip-row-cancelled' : '' ?>
                <?php if (isset($row['tripCancelled'])): ?>data-trip-status-revision="<?= (int)($row['edits']['A']['revision']??0) ?>"<?php endif; ?>
                <?= !empty($row['tripManualGrey']) || !empty($row['tripCancelled']) ? 'data-trip-row-grey' : '' ?>
                <?= !empty($row['tripDelivered']) ? 'data-trip-delivered' : '' ?>
                <?= !empty($row['tripTerminalFieldsBlocked']) ? 'data-trip-terminal-fields-blocked' : '' ?>
                <?php if (isset($row['tripRowVersion'])): ?>data-trip-row-version="<?= $escape($row['tripRowVersion']) ?>"<?php endif; ?>
                <?php if (isset($row['integration'])): ?>data-integration-provider="<?= $escape($row['integration']['provider']) ?>"
                data-integration-title="<?= $escape($row['integration']['title']) ?>" data-integration-version="<?= (int)$row['integration']['version'] ?>"<?php endif; ?>
                <?php if (isset($row['actionLabel'])): ?>data-directory-action-label="<?= $escape($row['actionLabel']) ?>"<?php endif; ?>
                <?php if (isset($row['rowToken'])): ?>data-row-token="<?= $escape($row['rowToken']) ?>"<?php endif; ?><?php if ($compactRowBase && isset($row['baseHash'])): ?> data-row-base="<?= $escape($row['baseHash']) ?>"<?php endif; ?>
                <?php if (isset($row['discountStop'])): ?>data-discount-stop="<?= $escape(wjson($row['discountStop'])) ?>"<?php endif; ?>
                <?php if (isset($row['dropoffDetails'])): ?>data-dropoff-details="<?= $escape(wjson($row['dropoffDetails'])) ?>"<?php endif; ?>
                <?php if (!empty($row['fieldColorStatuses'])): ?>data-field-color-statuses="<?= $escape(wjson($row['fieldColorStatuses'])) ?>"<?php endif; ?>
                <?php if (!empty($row['relatedUrl'])): ?>data-related-url="<?= $escape(function_exists('app_url_path') ? app_url_path($row['relatedUrl']) : $row['relatedUrl']) ?>"<?php endif; ?>
                <?= !empty($row['draftSlot']) ? 'data-draft-slot' : '' ?>
                <?= !empty($row['tripDraft']) ? 'data-trip-draft' : '' ?>
                <?php if (!empty($row['ezzContractDefault'])): ?>data-ezz-contract-default="<?= $escape($row['ezzContractDefault']) ?>"<?php endif; ?>
                <?php if (!empty($row['ezzOwnerDefault'])): ?>data-ezz-owner-default="<?= $escape($row['ezzOwnerDefault']) ?>"<?php endif; ?>
                <?php if (!empty($row['tripDate'])): ?>data-trip-date="<?= $escape($row['tripDate']) ?>"<?php endif; ?>
                <?php if (isset($row['ariaRow'])): ?>aria-rowindex="<?= (int)$row['ariaRow'] ?>"<?php endif; ?>
                <?php if (isset($row['tripDraftDate'])): ?>data-trip-day-slot data-trip-draft-date="<?= $escape($row['tripDraftDate']) ?>"
                    aria-label="<?= $escape('Новая строка на '.$row['tripDraftDate']) ?>"<?php if (isset($row['tripDraftAnchor'])): ?> data-trip-draft-anchor="<?= (int)$row['tripDraftAnchor'] ?>"<?php endif; ?><?php endif; ?>
                data-row-number="<?= (int)$row['rowIndex'] ?>">
            <?php endif; ?><th scope="row" class="vitrine-row-number cell-mono"<?= !$exportTripValues && (($selectableSavedRows && $row['rowIndex']>0) ||
                !empty($row['selectableDraft'])) && empty($row['archived']) ? ' data-trip-row-selector tabindex="0"' : '' ?>><?= $escape($rowLabel) ?><?php if (($compactTripRows || !empty($isAvtovyvoz)) && !$exportTripValues && ($data['table']['tripView']??null)!=='ezz'): ?>
              <button type="button" class="vitrine-cell-icon" data-trip-copy-details title="Скопировать данные рейса" aria-label="Скопировать данные рейса<?= $blankRowLabel ? '' : ', строка '.$escape($rowLabel) ?>">
                <svg aria-hidden="true" viewBox="0 0 24 24"><rect x="8" y="8" width="12" height="12" rx="2"/><path d="M16 8V6a2 2 0 0 0-2-2H6a2 2 0 0 0-2 2v8a2 2 0 0 0 2 2h2"/></svg>
              </button>
            <?php endif; ?><?php if (!$exportTripValues && !empty($row['rowActions'])): ?>
              <button type="button" class="vitrine-row-menu-trigger" data-directory-row-menu aria-label="<?= $blankRowLabel ? 'Действия с пустой строкой' : 'Действия со строкой '.$escape($rowLabel) ?>" aria-haspopup="menu" aria-expanded="false" aria-controls="directory-row-menu" tabindex="-1">⋯</button>
            <?php endif; ?></th>
            <?php foreach ($columns as $column): ?>
            <?php
              $letter = $column['letter'];
              if (!empty($column['tripEtrnIssuer'])):
            ?>
            <td data-edit-cell data-row="<?= (int)$row['rowIndex'] ?>" data-column="DX" data-kind="text"
                data-label="Оформитель ЭТрН" aria-readonly="true" data-readonly-cell="" tabindex="-1"<?= isset($initialColumnHidden[$letter]) ? ' hidden' : '' ?>>
              <?php if (!empty($row['recordId']) && $selectableSavedRows && !$exportTripValues): ?>
              <button type="button" data-trip-etrn-record="<?= (int)$row['recordId'] ?>" data-trip-etrn-issuer
                      aria-haspopup="dialog" aria-controls="trip-etrn-dialog"<?= !empty($row['etrnIssuerDefault'])
                        ? ' title="ДЛТК по умолчанию для нового оформления"' : '' ?>><?= $escape($row['values']['DX']) ?></button>
              <?php else: ?><?= $escape($row['values']['DX']??'') ?><?php endif; ?>
            </td>
            <?php continue; endif;
              if (($data['table']['tripView']??null)==='etrn' && $letter!=='EZS'):
              $value=$row['values'][$letter]??'';
              $etrnColor=$letter==='DY' && !$exportTripValues ? ($row['catalogFills']['DY']??'') : '';
              $cellStyle=$etrnColor!=='' ? '--status-fill: '.$etrnColor : '';
            ?>
            <td data-edit-cell data-row="<?= (int)$row['rowIndex'] ?>" data-column="<?= $escape($letter) ?>"
                data-kind="text" data-label="<?= $escape($column['label']) ?>" aria-readonly="true" data-readonly-cell=""
                class="<?= trim($columnClass($column)) ?><?= $etrnColor!=='' ? ' has-status-color' : '' ?>" tabindex="-1"<?= isset($initialColumnHidden[$letter]) ? ' hidden' : '' ?>
                <?php if ($etrnColor!==''): ?>data-status-color="<?= $escape($etrnColor) ?>"<?php endif; ?><?= $cellStyle!=='' ? ' style="' . $escape($cellStyle) . '"' : '' ?>>
              <?php if ($letter==='DY' && !empty($row['tripEtrnAction']) && !$exportTripValues): ?>
              <button type="button" data-trip-etrn-record="<?= $row['tripEtrnAction'] ?>"
                      <?php if (isset($row['etrnReadiness'])): ?>
                      data-etrn-readiness aria-label="<?= $escape($row['etrnReadiness']===100 ? 'ЭТрН готова к сохранению черновика, 100%, открыть карточку' : 'Готовность ЭТрН '.$row['values'][$letter].', открыть карточку') ?>"<?= $row['etrnReadiness']===100 ? ' data-etrn-complete title="Можно сохранить черновик ЭТрН"' : '' ?>
                      <?php endif; ?>
                      aria-haspopup="dialog" aria-controls="trip-etrn-dialog"><span data-etrn-status-label<?= isset($row['etrnReadiness']) ? ' class="vitrine-tariff-back"' : '' ?>><?= $escape($row['values']['DY']) ?></span></button>
              <?php else: ?><?= $escape($value) ?><?php endif; ?>
            </td>
            <?php continue; endif;
              if ((($data['table']['tripView']??null)==='ezz' || $letter==='EZS') && !$exportTripValues): ?>
              <?php if (isset($data['preferences']['settings']['hidden'])
                    && in_array($letter,$data['preferences']['settings']['hidden'],true)) continue;
              $ezzColor=$letter==='EZS' ? ($row['ezzStatusColor']??null) : null;
              $cellStyle=$ezzColor ? '--status-fill: '.$ezzColor : ''; ?>
              <td data-edit-cell data-column="<?= $escape($letter) ?>" data-row="<?= (int)$row['rowIndex'] ?>"
                  <?php if ($letter==='EZS' && array_key_exists('ezzAction',$row)): ?>data-ezz-record="<?= (int)$row['recordId'] ?>"<?php endif; ?>
                  data-label="<?= $escape($column['label']) ?>" data-kind="text" aria-readonly="true"
                  data-readonly-cell="" class="<?= trim($columnClass($column)) ?><?= $ezzColor ? ' has-status-color' : '' ?>" tabindex="-1"<?= isset($initialColumnHidden[$letter]) ? ' hidden' : '' ?><?php if ($ezzColor): ?> data-status-color="<?= $escape($ezzColor) ?>"<?php endif; ?><?= $cellStyle !== '' ? ' style="' . $escape($cellStyle) . '"' : '' ?>>
                <?php if ($letter==='EZS' && !empty($row['ezzAction'])): ?>
                  <button<?= $ezzColor ? '' : ' class="vitrine-tariff-back"' ?> type="button" data-ezz-open="<?= (int)$row['recordId'] ?>"
                          <?= $ezzColor ? ' data-ezz-document' : '' ?>
                          <?= ($row['ezzState']??null)==='replacement' ? ' data-ezz-replacement' : '' ?>
                          <?php if (($row['ezzState']??null)==='discrepancy'): ?>
                          data-ezz-discrepancy title="<?= $escape($row['values'][$letter]) ?>"
                          <?php endif; ?>
                          <?php if ($row['ezzReadiness']!==null): ?>
                          aria-label="<?= $escape('Готовность ЭЗЗ '.$row['values'][$letter].', открыть карточку') ?>"<?= $row['ezzReadiness']===100 ? ' data-ezz-complete' : '' ?>
                          <?php endif; ?>
                          aria-haspopup="dialog" aria-controls="ezz-dialog"><?= $escape($row['values'][$letter]) ?></button>
                <?php else: ?><?= $escape($row['values'][$letter]??'') ?><?php endif; ?>
              </td>
              <?php continue; endif;
              $discountEdit = in_array($letter,['E','F'],true) ? ($row['discountEdit']??null) : null;
              $kind = $row['kinds'][$letter] ?? $column['kind'] ?? 'text';
              if (isset($row['integration'])) {
                  require __DIR__.'/vitrine-integration-cell.php';
                  continue;
              }
              if (isset($row['crone'])) {
                  require __DIR__.'/vitrine-crone-cell.php';
                  continue;
              }
              if ($kind==='database-dump-download' && isset($row['dumpDownload'])):
            ?>
            <td data-edit-cell data-column="<?= $escape($letter) ?>" data-row="<?= (int)$row['rowIndex'] ?>"
                data-kind="text" data-label="<?= $escape($column['label']) ?>" data-no-copy data-no-export
                data-readonly-cell aria-readonly="true" tabindex="-1"<?= isset($initialColumnHidden[$letter]) ? ' hidden' : '' ?>>
              <a class="vitrine-cell-link vitrine-client-relations-cell" data-vitrine-cell-link href="<?= $escape(app_url_path($row['dumpDownload'])) ?>"
                 aria-label="<?= $escape('Скачать архив за '.$row['values']['A']) ?>"><?= $escape($row['values'][$letter]) ?></a>
            </td>
            <?php continue; endif;
              if ($kind==='terminal-price-action'):
            ?>
            <td data-edit-cell data-column="<?= $escape($letter) ?>" data-row="<?= $escape($row['rowIndex']) ?>"
                data-kind="terminal-price-action" data-label="Тарифы" aria-readonly="true"
                data-readonly-cell=""
                class="<?= trim($columnClass($column)) ?>"<?= isset($initialColumnHidden[$letter]) ? ' hidden' : '' ?> tabindex="-1">
              <?php if (isset($row['terminalPriceAction'])): ?>
              <a data-terminal-price-link href="<?= $escape(app_url_path($row['relatedUrl'])) ?>"
                <?php if (isset($row['terminalPriceExcelUrl'])): ?>
                 data-terminal-price-open data-price-excel="<?= $escape(app_url_path($row['terminalPriceExcelUrl'])) ?>"
                 data-terminal-name="<?= $escape($row['values']['A']) ?>" aria-haspopup="dialog" aria-controls="terminal-price-import"
                <?php else: ?>
                 class="btn btn-secondary"
                <?php endif; ?>><span><?= $escape($row['terminalPriceAction']) ?></span></a>
              <?php elseif (empty($row['draftSlot'])): ?>—<?php endif; ?>
            </td>
            <?php continue; endif;
              $compactInput = $row['compactInputs'][$letter] ?? $column['compactInput'] ?? null;
              $deliveredField=$compactTripRows && !$exportTripValues && array_key_exists('tripDelivered',$row)
                  && $row['rowIndex']>0 && in_array($letter,['A','B','S','X','Y'],true);
              $deliveredLocked=$deliveredField && !empty($row['tripDelivered']);
              $tripCarrierValue = $compactTripRows && !$exportTripValues && $letter==='S' && $row['rowIndex']>0;
              // Keep the stored amount as the sole text node for editor and clipboard reads.
              $tripVatAmount = $compactTripRows && !$exportTripValues && in_array($letter,['X','Y'],true);
              $wrappedTripValue = $deliveredField || $tripCarrierValue;
              $tripTransportCard = !empty($column['tripTransportCard']);
              $tripLogistEditor = !empty($column['tripLogistEditor']) && $row['rowIndex']>1;
              $tripDriverCard = !empty($column['tripDriverCard']) || !empty($row['tripDriverCards'][$letter]);
              $terminalField=isset($row['tripTerminalFieldsBlocked'],WORKSPACE_TRIP_TERMINAL_FIELDS[$letter]);
              $terminalFieldBlocked=$terminalField && $row['tripTerminalFieldsBlocked'];
              $tripServicesCard = !empty($column['tripServicesCard']) && $row['rowIndex']>0;
              $settlementMoney = $settlementView && ($tripServicesCard || in_array($compactInput,['money','decimalMoney','cargo-value'],true)
                  || in_array($kind,['money','cargo-value'],true) || (WORKSPACE_TRIP_CALC_INPUTS[$letter]??null)==='money');
              $invoiceGroup = $compactTripRows && !$exportTripValues && $row['rowIndex']>0 ? ($column['tripInvoiceGroup']??null) : null;
              $invoiceResult = $invoiceGroup!==null && !empty($column['tripInvoiceResult']);
              $invoiceInteractive = $invoiceGroup!==null && !empty($invoiceGroupAccess[$invoiceGroup]) && ($invoiceResult || $legacyInvoiceLayout);
              $invoiceFact = $invoiceGroup!==null && !$invoiceResult && !$legacyInvoiceLayout;
              $invoiceButton = $invoiceInteractive && ($invoiceResult || ($legacyInvoiceAnchors[$invoiceGroup]??null)===$letter);
              $value = $row['values'][$letter] ?? '';
              if (is_bool($value)) $value = $value ? 'TRUE' : 'FALSE';
              $tripPersonName = $compactTripRows && in_array($letter,['AL','AM'],true);
              $displayValue = $tripPersonName ? workspace_account_short_names((string)$value) : $value;
              $terminalRequisite = ($data['table']['catalogKind']??null)==='terminals-main' && in_array($letter,['F','G','H'],true);
              $tripMargin = $compactTripRows && !$exportTripValues && $letter==='Z' && isset($column['derivedSource']);
              $globalMarginRule = $letter==='D' && ($data['table']['catalogKind']??null)==='margin-rules'
                  && $value===WORKSPACE_MARGIN_GLOBAL_LABEL;
              $dropoffSummary = $letter==='M' && !$exportTripValues
                  ? implode(' · ', array_filter([
                      $row['dropoffDetails']['stock'] ?? '',
                      $row['dropoffDetails']['release'] ?? '',
                  ], static fn(string $part): bool => $part!==''))
                  : '';
              $dropoffCopy = !$exportTripValues && $letter==='M' && $row['rowIndex']>0
                  && isset($row['dropoffDetails'],$row['catalogBindings']['M']) && ($column['copy']??true);
              $tripUnload = $letter==='K' && !$exportTripValues ? ($row['tripUnload']??null) : null;
              if ($tripUnload) $displayValue=$tripUnload['label'];
              $tripUnloadContacts=!$exportTripValues && !empty($column['tripUnloadContacts']);
              $unloadContactPreview=$tripUnloadContacts ? workspace_unload_contact_preview((string)$value) : null;
              $passwordCell = $kind==='password' || ($row['draftTypes'][$letter] ?? '')==='password';
              $passwordCellAction = false;
              if ($exportTripValues):
            ?>
            <td data-column="<?= $escape($letter) ?>"<?php if ($compactInput!==null): ?> data-compact-input="<?= $escape($compactInput) ?>"<?php endif; ?><?php if ($tripPersonName): ?> data-trip-person-name="<?= $escape($value) ?>"<?php endif; ?>><?php else:
              $opensCard = in_array($kind,['unload-contacts','client-unload-points','client-managers','carrier-logists','carrier-fleet'],true);
              $orderStatus = $row['orderStatuses'][$letter] ?? ($letter==='B' && !isset($catalogGrid) ? ($row['orderStatus'] ?? null) : null);
              $orderFill = $letter==='B' ? ($row['orderFill'] ?? ($orderStatus ? workspace_client_order_status($orderStatus)['color'] : '')) : '';
              $orderFill = $row['fieldColorFills'][$letter] ?? $orderFill;
              $cellStyle = $orderFill ? '--order-status-fill: '.$orderFill : '';
              $catalogFill = $row['catalogFills'][$letter] ?? '';
              if (preg_match('/^#[0-9a-fA-F]{6}$/D', $catalogFill)) $cellStyle = '--catalog-fill: '.$catalogFill;
              if ($letter==='AE' && !empty($row['multipleConsigneesFill'])) {
                  $cellStyle .= ($cellStyle!=='' ? '; ' : '').'--multiple-consignees-fill: '.$row['multipleConsigneesFill'];
              }
              $catalogReadOnly = !empty($row['archived']) || (isset($catalogGrid) && ($catalogGrid['archive'] || !$catalogGrid['canEdit']));
              $derivedSource = $row['derivedSources'][$letter] ?? $column['derivedSource'] ?? null;
              $emptyLabel = $row['derivedLabels'][$letter] ?? $column['derivedEmptyLabel'] ?? '';
              $original = $row['originalValues'][$letter] ?? $value;
              if (is_bool($original)) $original = $original ? 'TRUE' : 'FALSE';
              $edit = $row['edits'][$letter] ?? [];
              $edited = !empty($edit['active']);
              $conflict = !empty($edit['conflict']);
              $readOnlyMessage = $column['readOnly'] ?? $row['readOnly'][$letter] ?? (!empty($row['archived']) ? 'Запись в архиве.' : ($catalogReadOnly ? 'Запись доступна только для просмотра.' : ''));
              if ($terminalRequisite && $letter==='H' && $value!=='') {
                  $readOnlyMessage.=' '.implode(' · ',array_filter(explode("\n",$value),static fn(string $line): bool=>$line!==''));
              }
              if ($tripLogistEditor) $readOnlyMessage='';
              $expenseCarrierControlled = $letter==='Y' && isset($row['expenseCarrierSelected']) && $readOnlyMessage==='';
              if ($expenseCarrierControlled && !$row['expenseCarrierSelected']) $readOnlyMessage=VITRINE_TRIP_EXPENSE_CARRIER_REQUIRED;
              $passwordCellAction = $kind==='password' && empty($row['draftSlot']) && !empty($catalogGrid['passwordEdit']) && $readOnlyMessage==='';
              $requiredChoice = !empty($row['requiredChoices'][$letter]);
              $statusColor = $letter === 'A' ? (string)($row['statusColor'] ?? '') : '';
              $hasStatusColor = preg_match('/^#[0-9a-fA-F]{6}$/D', $statusColor) === 1;
              if ($hasStatusColor) $cellStyle = '--status-fill: '.$statusColor;
              $statusId = $letter === 'A' ? ($row['statusId'] ?? '') : '';
              $sharedChoice = $row['sharedChoices'][$letter] ?? null;
              $choices = json_encode($sharedChoice ? [] : ($row['choices'][$letter] ?? []), JSON_UNESCAPED_UNICODE | JSON_HEX_TAG | JSON_HEX_AMP | JSON_HEX_APOS | JSON_HEX_QUOT | JSON_INVALID_UTF8_SUBSTITUTE);
            ?>
            <td data-edit-cell<?php if (in_array($column['colorGroup']??null,['yellow','green'],true)): ?> data-international-fill="<?= $escape($column['colorGroup']) ?>"<?php endif; ?><?php if (isset($column['editor'])): ?> data-international-editor="<?= $escape($column['editor']) ?>" data-international-checks="<?= $escape(wjson($column['checks']??[])) ?>"<?php endif; ?><?php if ($letter==='AG' && isset($row['tripObservers'])): ?> data-trip-observers="<?= $escape(wjson($row['tripObservers'])) ?>"<?php endif; ?><?php if ($letter==='AE' && isset($row['tripConsignees'])): ?> data-trip-consignees="<?= $escape(wjson($row['tripConsignees'])) ?>"<?php endif; ?><?php if (($letter==='AG' && isset($row['tripObservers'])) || $letter===WORKSPACE_TRIP_OBSERVER_EDO_COLUMN || ($terminalRequisite && $letter==='H' && $value!=='')): ?> title="<?= $escape($value) ?>"<?php endif; ?><?= $tripVatAmount ? ' data-trip-vat-amount' : '' ?><?= $letter==='Y' && !empty($row['expenseVatNeedsReview']) ? ' data-expense-vat-needs-review' : '' ?><?php if ($letter==='Y' && isset($row['expenseVatRate'])): ?> data-expense-vat-rate="<?= $escape($row['expenseVatRate']) ?>"<?php endif; ?><?php if ($globalMarginRule): ?> data-global-margin-rule<?php endif; ?><?php if ($letter==='Z' && isset($row['tripMarginColor'])): ?> data-trip-margin-color="<?= $escape($row['tripMarginColor']) ?>"<?php endif; ?><?= $letter==='Y' && !empty($row['expenseMarginOverride']) ? ' data-expense-margin-override' : '' ?><?php if ($tripLogistEditor): ?> data-trip-logist-editor<?php endif; ?><?php if (isset($row['selectedChoices'][$letter])): ?> data-selected-choice="<?= $escape($row['selectedChoices'][$letter]) ?>"<?php endif; ?><?php if ($terminalField): ?> data-trip-terminal-field<?php if ($terminalFieldBlocked && $derivedSource===null): ?> data-empty-label="<?= $escape($emptyLabel) ?>"<?php if ($readOnlyMessage==='' && !$deliveredLocked): ?> aria-readonly="true"<?php endif; ?><?php endif; ?><?php endif; ?><?php if ($tripUnloadContacts): ?> data-trip-unload-contacts data-unload-value="<?= $escape($value) ?>"<?= $value!=='' ? ' aria-haspopup="dialog"' : '' ?><?php endif; ?><?php if ($tripUnload): ?> data-unload-points="<?= $escape(wjson($tripUnload['details'])) ?>" data-unload-value="<?= $escape($tripUnload['value']) ?>"<?= $tripUnload['redirected'] ? ' data-unload-redirected' : '' ?><?php if (isset($tripUnload['pointId'])): ?> data-unload-primary-point="<?= (int)$tripUnload['pointId'] ?>"<?php endif; ?><?php endif; ?><?= $deliveredField ? ' data-trip-delivered-field' : '' ?><?php if (!empty($column['multiline']) && !$terminalRequisite): ?> data-multiline<?php endif; ?><?php if ($tripPersonName): ?> data-trip-person-name="<?= $escape($value) ?>"<?php endif; ?><?php if (($compactTripRows || !empty($row['tripDraft'])) && workspace_trip_supports_formula('vyvoz',$letter)): ?> data-formula-input<?php if (isset($row['tripFormulas'][$letter])): ?> data-formula="<?= $escape($row['tripFormulas'][$letter]) ?>"<?php endif; ?><?php endif; ?><?php if (isset($column['derivedFrom'])): ?> data-derived-from="<?= $escape($column['derivedFrom']) ?>"<?php endif; ?><?php if ($tripTransportCard): ?> data-trip-transport-cell<?php endif; ?><?php if (!empty($column['tripTransportEditor'])): ?> data-trip-transport-editor<?php endif; ?><?php if ($tripDriverCard): ?> data-trip-driver-cell<?php endif; ?><?php if ($tripServicesCard): ?> data-trip-services-cell<?php endif; ?><?php if ($invoiceInteractive): ?> data-trip-invoice-group="<?= $escape($invoiceGroup) ?>"<?= $legacyInvoiceLayout && isset(WORKSPACE_TRIP_INVOICE_NUMBERS[$letter]) ? ' data-trip-invoice-number-cell' : '' ?><?php elseif ($invoiceFact): ?> data-trip-invoice-fact<?php endif; ?><?php if (!empty($column['tripServiceResult'])): ?> data-trip-service-result<?php endif; ?><?php if (!empty($column['tripStorageDate'])): ?> data-trip-storage-date<?php endif; ?><?php if (!empty($column['fleetDocumentsVisible'])): ?> data-fleet-documents-visible<?php endif; ?><?php if ($tripLogistEditor || $invoiceInteractive || $discountEdit || ($opensCard && empty($row['draftSlot']))): ?> aria-haspopup="dialog"<?php endif; ?><?php if ($compactInput!==null): ?> data-compact-input="<?= $escape($compactInput) ?>"<?php endif; ?><?php if (($row['kinds'][$letter] ?? '') === 'slot' && $value === 'Слот?' && !$orderFill): ?> data-slot-request<?php endif; ?><?php if (isset($row['draftTypes'][$letter])): ?> data-draft-type="<?= $escape($row['draftTypes'][$letter]) ?>"<?php endif; ?><?php if (!empty($row['singleLine'][$letter])): ?> data-single-line<?php endif; ?><?php if ($orderStatus !== null): ?> data-order-status="<?= $escape($orderStatus) ?>"<?php endif; ?><?php if ($requiredChoice): ?> data-required-choice<?php endif; ?><?php if ($expenseCarrierControlled): ?> data-expense-carrier-message="<?= $escape(VITRINE_TRIP_EXPENSE_CARRIER_REQUIRED) ?>"<?php endif; ?><?php if ($readOnlyMessage !== ''): ?> aria-readonly="true" data-readonly-cell="<?= $escape($readOnlyMessage) ?>"<?php elseif ($deliveredLocked && !$deliveredOverride): ?> aria-readonly="true"<?php endif; ?><?php if ($derivedSource !== null): ?><?php if (!$tripLogistEditor): ?> aria-readonly="true"<?php endif; ?> data-derived-source="<?= $escape($derivedSource) ?>" data-empty-label="<?= $escape($emptyLabel) ?>"<?php if ($value === ''): ?> aria-label="<?= $escape($emptyLabel) ?>"<?php endif; ?><?php endif; ?><?php if (!$compactTripRows || !empty($row['references'][$letter]['id'])): ?> data-reference-id="<?= (int)($row['references'][$letter]['id']??0) ?>"<?php endif; ?> data-catalog-id="<?= (int)($row['catalogBindings'][$letter]??0) ?>" data-kind="<?= $escape($kind) ?>" data-row="<?= $escape($row['rowIndex']) ?>" data-column="<?= $escape($letter) ?>" data-label="<?= $escape($column['label']) ?>"<?php if ($dropoffCopy): ?> data-trip-dropoff-cell<?php elseif ($dropoffSummary!==''): ?> data-dropoff-release="<?= $escape($dropoffSummary) ?>"<?php endif; ?> data-revision="<?= (int)($edit['revision'] ?? 0) ?>" <?php if (!$compactRowBase || !isset($row['baseHash']) || (isset($edit['baseHash']) && $edit['baseHash']!==$row['baseHash'])): ?>data-base="<?= $escape($edit['baseHash'] ?? $row['baseHash'] ?? '') ?>"<?php endif; ?> data-original="<?= $escape($original) ?>"<?php if ($sharedChoice): ?> data-shared-choices="<?= $escape($sharedChoice) ?>"<?php endif; ?><?php if (!$compactTripRows || (!$sharedChoice && $choices!=='[]')): ?> data-choices="<?= $escape($choices) ?>"<?php endif; ?><?php if (!$compactTripRows || $letter==='A'): ?> data-status-id="<?= $escape($statusId) ?>" data-status-color="<?= $escape($hasStatusColor ? $statusColor : '') ?>"<?php endif; ?> class="<?= trim($columnClass($column)) ?> <?= $edited ? 'local-edited' : '' ?><?= $conflict ? ' conflict' : '' ?><?= $hasStatusColor ? ' has-status-color' : '' ?>"<?= isset($initialColumnHidden[$letter]) ? ' hidden' : '' ?><?= $cellStyle !== '' ? ' style="' . $escape($cellStyle) . '"' : '' ?> tabindex="-1"><?php endif; ?><?php if ($tripTransportCard || $tripDriverCard): ?><?php require __DIR__.'/vitrine-trip-transport-cell.php'; ?><?php elseif ($dropoffCopy): ?><?php require __DIR__.'/vitrine-trip-dropoff-cell.php'; ?><?php elseif ($unloadContactPreview!==null): ?><div class="vitrine-unload-contact-preview"><span data-unload-contact-label><?= $escape($unloadContactPreview['label']) ?></span> <span data-unload-contact-count<?= $unloadContactPreview['count']==='' ? ' hidden' : '' ?>><?= $escape($unloadContactPreview['count']) ?></span></div><?php elseif ($tripServicesCard):
                $clientTotal=$row['tripServicesClientTotal']??null;
                $pendingClientProcessing=$row['tripServicesPendingClientProcessing']??null;
              ?><div class="vitrine-cell-with-action"><span data-trip-services-display><span data-trip-services-value<?= $settlementMoney ? $settlementAmountAttributes($displayValue) : '' ?>><?= $escape($displayValue) ?></span><wbr><span data-trip-services-client-total<?= $settlementMoney ? $settlementAmountAttributes($clientTotal) : '' ?><?= $clientTotal===null || $pendingClientProcessing!==null ? ' hidden' : '' ?>><?= $clientTotal===null ? '' : $escape(' / '.$clientTotal) ?></span><span data-trip-services-client-processing<?= $pendingClientProcessing===null ? ' hidden' : '' ?>><?= $pendingClientProcessing===null ? '' : $escape(' / '.$pendingClientProcessing) ?></span></span><span data-trip-services-storage-pending<?= $pendingClientProcessing===null ? ' hidden' : '' ?> title="<?= $escape($row['tripServicesStoragePendingNote']??'') ?>"><?= $escape($row['tripServicesStoragePendingNote']??'') ?></span><button class="vitrine-cell-icon" type="button" data-trip-services-button<?php if (!$terminalFieldBlocked && $tripServicesCopyVisible): ?> data-trip-services-copy-version="<?= $escape(workspace_trip_services_copy_version($row)) ?>"<?= $tripServicesPasteAvailable ? ' data-trip-services-paste' : '' ?><?php endif; ?><?= $terminalFieldBlocked ? ' hidden' : '' ?> tabindex="-1" aria-haspopup="dialog" aria-controls="trip-services-dialog" aria-label="Услуги терминала" aria-keyshortcuts="Alt+Enter"><svg viewBox="0 0 24 24" aria-hidden="true"><path d="M6 3h12v18l-3-2-3 2-3-2-3 2zM9 7h6m-6 4h6m-6 4h3"/></svg></button></div><?php elseif ($invoiceResult || $invoiceInteractive): ?><?php require __DIR__.'/vitrine-trip-invoice-cell.php'; ?><?php elseif ($letter === 'A' && isset($row['employeeAccess'])): ?><?php require __DIR__.'/vitrine-employee-access.php'; ?><?php elseif ($passwordCell): ?><span data-password-cell-value><?= $escape($displayValue) ?></span><?php if ($passwordCellAction): ?><button class="vitrine-cell-icon" type="button" data-password-cell-action aria-label="Задать новый пароль" aria-keyshortcuts="Alt+Enter" tabindex="-1"><svg viewBox="0 0 24 24" aria-hidden="true"><path d="m15 5 4 4M5 19l4-1L20 7l-3-3L6 15l-1 4Z"/></svg></button><?php endif; ?><?php elseif ($discountEdit): ?><span data-discount-edit="<?= $escape(wjson($discountEdit)) ?>" data-directory-command-target="edit-discount"><?= $escape($displayValue) ?></span><?php elseif ($tripMargin): ?><span data-trip-margin-value="<?= $escape($value) ?>"<?= $settlementMoney ? $settlementAmountAttributes($value) : '' ?>><?= $escape(workspace_trip_margin_display((string)$value)) ?></span><?php elseif ($tripVatAmount): ?><span data-trip-vat-gross data-trip-delivered-value<?= $settlementMoney ? $settlementAmountAttributes($displayValue) : '' ?>><?= $escape($displayValue) ?></span><span data-trip-vat-net="<?= $escape($row['tripVatNet'][$letter]??'') ?>" aria-hidden="true"></span><?php elseif ($settlementMoney || $wrappedTripValue): ?><?php if ($tripCarrierValue): ?><span data-trip-carrier-placeholder="—"><?php endif; ?><span<?= $settlementMoney ? $settlementAmountAttributes($displayValue) : '' ?><?= $wrappedTripValue ? ' data-trip-delivered-value' : '' ?>><?= $escape($displayValue) ?></span><?php if ($tripCarrierValue): ?></span><?php endif; ?><?php elseif ($terminalRequisite && $displayValue!==''): ?><?= implode("\n",array_map(
                static fn(string $line): string=>'<div class="nowrap">'.($line==='' ? '<br>' : $escape($line)).'</div>',explode("\n",$displayValue)
            )) ?><?php else: ?><?= $escape($displayValue) ?><?php endif; ?><?php if ($deliveredField) require __DIR__.'/vitrine-trip-delivered-lock.php'; ?></td>
            <?php endforeach; ?>
            <?php if (!empty($row['draftSlot']) && empty($row['tripDraft'])): ?><td class="vitrine-draft-note" hidden role="status">Черновик. Не добавлено в справочник</td><?php endif; ?>
            </tr>
          <?php endforeach; ?>
