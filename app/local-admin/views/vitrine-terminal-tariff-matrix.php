<?php
declare(strict_types=1);
$terminals=$tariffs['matrixTerminals'];
$hasSplit=(bool)array_filter($terminals,static fn(array $terminal): bool => !isset($terminal['modes']['Общий']));
$headerRows=$hasSplit ? 3 : 2;
$printedSection=null;
?>
<div class="vitrine-grid-region" data-grid-width="<?= $escape($gridWidth) ?>" data-grid-default-width="<?= $escape($defaultGridWidth) ?>">
  <section class="table-card vitrine-table-card" aria-label="Тарифы терминалов">
    <div class="table-scroll vitrine-table-scroll vitrine-tariff-scroll"<?= $terminals ? '' : ' data-tariff-empty-grid' ?> tabindex="0" role="region"
         aria-label="Тарифы по терминалам и размерам контейнеров, прокрутка">
      <?php if ($terminals): ?>
      <table class="table vitrine-tariff-matrix" data-tariff-default-width="<?= TERMINAL_TARIFF_COLUMN_WIDTH ?>">
        <caption class="vitrine-sr-only">Тарифы на <?= $escape((new DateTimeImmutable($tariffs['date']))->format('d.m.Y')) ?></caption>
        <colgroup><col class="tariff-service-column" data-tariff-column="service"><col class="tariff-unit-column" data-tariff-column="unit"></colgroup>
        <?php foreach ($terminals as $terminalId=>$terminal): ?>
        <colgroup>
          <?php foreach ($terminal['modes'] as $mode=>$sizes): ?>
          <?php foreach ($sizes as $size): ?>
          <col class="tariff-price-column" data-tariff-column="<?= $escape(workspace_terminal_tariff_column($terminalId,$mode,$size)) ?>">
          <?php endforeach; ?>
          <?php endforeach; ?>
        </colgroup>
        <?php endforeach; ?>
        <thead>
          <tr>
            <th class="tariff-service" scope="col" data-tariff-width-key="service" rowspan="<?= $headerRows ?>">Вид услуги</th>
            <th class="tariff-unit" scope="col" data-tariff-width-key="unit" rowspan="<?= $headerRows ?>">Ед. изм.</th>
            <?php foreach ($terminals as $terminal): ?>
            <th scope="colgroup" colspan="<?= $terminal['columnCount'] ?>"<?= $hasSplit && isset($terminal['modes']['Общий']) ? ' rowspan="2"' : '' ?>
                class="tariff-terminal-name tariff-terminal-end"><?= $escape($terminal['name']) ?></th>
            <?php endforeach; ?>
          </tr>
          <?php if ($hasSplit): ?>
          <tr>
            <?php foreach ($terminals as $terminal): ?>
            <?php if (isset($terminal['modes']['Общий'])) continue; ?>
            <?php foreach ($terminal['modes'] as $mode=>$sizes): ?>
            <th colspan="<?= count($sizes) ?>"<?= $mode===array_key_last($terminal['modes']) ? ' class="tariff-terminal-end"' : '' ?>><?= $escape($mode) ?></th>
            <?php endforeach; ?>
            <?php endforeach; ?>
          </tr>
          <?php endif; ?>
          <tr>
            <?php foreach ($terminals as $terminalId=>$terminal): ?>
            <?php foreach ($terminal['modes'] as $mode=>$sizes): ?>
            <?php foreach ($sizes as $size): ?>
            <th scope="col" data-tariff-width-key="<?= $escape(workspace_terminal_tariff_column($terminalId,$mode,$size)) ?>"
                class="tariff-size<?= $size===end($sizes) && $mode===array_key_last($terminal['modes']) ? ' tariff-terminal-end' : '' ?>" aria-label="<?= $escape($terminal['name'].', '.$mode.', '.$size.' футов') ?>"><?= $size ?>ф</th>
            <?php endforeach; ?>
            <?php endforeach; ?>
            <?php endforeach; ?>
          </tr>
        </thead>
        <tbody>
          <?php foreach ($tariffs['rows'] as $row):
              $sectionKey=[$row['sheet'],$row['section']];
              $sectionLabel=$row['sectionLabel'];
              if ($sectionKey!==$printedSection && $sectionLabel!==''):
                  $printedSection=$sectionKey;
          ?>
          <tr class="tariff-section">
            <th class="tariff-service"><?= $escape($sectionLabel) ?></th>
            <td class="tariff-unit"></td>
            <?php foreach ($terminals as $terminal): ?>
            <td colspan="<?= $terminal['columnCount'] ?>" class="tariff-terminal-end"></td>
            <?php endforeach; ?>
          </tr>
          <?php endif; ?>
          <tr>
            <th scope="row" class="tariff-service"><?= $escape($row['service']) ?></th>
            <td class="tariff-unit"><?= $escape(mb_strtolower(trim(preg_replace('/\s+/u',' ',$row['unit'])))==='за 1 контейнер' ? 'за 1 конт.' : $row['unit']) ?></td>
            <?php foreach ($terminals as $terminalId=>$terminal): ?>
            <?php foreach ($terminal['modes'] as $mode=>$sizes):
                $rate=$row['prices'][$terminalId][$mode]??$row['prices'][$terminalId]['Общий']??null;
            ?>
            <?php foreach ($sizes as $size):
                $base=$rate['rates'][$size]??null;
                $cell=$rate && is_int($terminalId) ? workspace_terminal_tariff_discount_cell(
                    $rate,$terminalId,$rate['mode'],$size,$tariffs['discountHistory'],$tariffs['date']) : null;
                $discount=$cell['discount']??null;
                $payment=$discount===null ? $base : workspace_terminal_tariff_discount_amount($base,$discount);
                $editable=$cell!==null && $tariffs['canEditDiscount'];
            ?>
            <td class="tariff-price<?= $size===end($sizes) && $mode===array_key_last($terminal['modes']) ? ' tariff-terminal-end' : '' ?>"
                <?= $discount===null ? '' : 'data-discount-column="'.$escape(workspace_terminal_tariff_column($terminalId,$mode,$size)).'"' ?>>
              <?php if ($editable): ?>
              <button type="button" class="tariff-discount-cell" data-tariff-discount-cell="<?= $escape($cell['key']) ?>"
                      data-base="<?= $escape($base) ?>" data-discount="<?= $discount??'' ?>"
                      aria-controls="tariff-discount-editor" aria-expanded="false"
                      aria-label="<?= $escape($row['service'].' · '.$mode.' · '.$size.'ф · Скидка') ?>">
              <?php endif; ?>
              <span<?= $discount===null ? '' : ' class="tariff-discount-payment"' ?>><?= $escape(workspace_terminal_tariff_amount($payment)) ?></span>
              <?php if ($discount!==null): ?>
                <small class="tariff-discount-base">прайс <?= $escape(workspace_terminal_tariff_amount($base)) ?></small>
              <?php endif; ?>
              <?php if ($editable): ?></button><?php endif; ?>
            </td>
            <?php endforeach; ?>
            <?php endforeach; ?>
            <?php endforeach; ?>
          </tr>
          <?php endforeach; ?>
          <?php if ($tariffs['canEditDiscount']): ?>
          <tr id="tariff-discount-editor" hidden>
            <td colspan="<?= 2+array_sum(array_column($terminals,'columnCount')) ?>">
              <form class="tariff-discount-editor" data-tariff-discount-editor
                    data-endpoint="<?= $escape($viewUrl('/api/vitrine/terminal-tariff-discount')) ?>"
                    data-today="<?= $escape((new DateTimeImmutable(workspace_terminal_tariff_today()))->format('d.m.Y')) ?>">
                <div class="vitrine-editor-field-group">
                  <label class="field-label" for="terminal-handling-discount">Скидка, %</label>
                  <input class="field-input" type="text" name="discount" id="terminal-handling-discount"
                         inputmode="decimal" maxlength="6" placeholder="По прайсу" autocomplete="off">
                </div>
                <div class="vitrine-editor-field-group">
                  <label class="field-label" for="terminal-handling-discount-date">Действует с</label>
                  <input class="field-input" type="text" name="effectiveFrom" id="terminal-handling-discount-date"
                         inputmode="numeric" required>
                </div>
                <output class="tariff-discount-total" aria-live="polite"></output>
                <button class="btn btn-primary" type="submit">Сохранить</button>
                <button class="btn btn-secondary" type="button" data-discount-cancel>Отмена</button>
              </form>
            </td>
          </tr>
          <?php endif; ?>
        </tbody>
      </table>
      <?php endif; ?>
      <?php if (!$tariffs['rows']): ?>
      <p class="vitrine-message vitrine-empty" role="status"><?= $tariffs['query']==='' ? 'На выбранную дату нет тарифов.' : 'По вашему запросу ничего не найдено.' ?></p>
      <?php endif; ?>
    </div>
  </section>
</div>
