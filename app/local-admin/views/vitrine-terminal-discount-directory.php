<?php
declare(strict_types=1);
$discountDirectory=$terminalDiscountDirectory;
?>
<section class="vitrine-catalog-toolbar" aria-label="Справочник скидок">
  <h1>Скидки терминалов</h1>
  <?php if ($discountDirectory['canEdit'] && $discountDirectory['options']): ?>
  <div class="vitrine-catalog-actions">
    <button class="btn btn-primary" type="button" data-discount-add
            aria-haspopup="dialog" aria-controls="tariff-discount-editor">Добавить скидку</button>
  </div>
  <?php endif; ?>
</section>
<?php if ($discountDirectory['rows']): ?>
<section class="table-card vitrine-table-card" aria-label="Скидки по терминалам и услугам">
  <div class="table-scroll vitrine-table-scroll" tabindex="0" role="region" aria-label="Список скидок">
    <table class="table">
      <thead>
        <tr><th scope="col">Терминал</th><th scope="col">Обработка</th><th scope="col">Режим</th>
            <th scope="col">Размер</th><th scope="col">Скидка</th><th scope="col">Действует с</th></tr>
      </thead>
      <tbody>
      <?php foreach ($discountDirectory['rows'] as $entry):
          $percent=workspace_terminal_tariff_amount($entry['discount']/100).'%';
      ?>
        <tr>
          <th scope="row"><?= $escape($entry['label']) ?></th>
          <td><?= $escape($entry['service']) ?></td>
          <td><?= $escape($entry['mode']??'—') ?></td>
          <td><?= $entry['size']===null ? '—' : $entry['size'].'ф' ?></td>
          <td>
            <?php if ($entry['edit']): ?>
            <button type="button" class="btn btn-secondary" aria-haspopup="dialog" aria-controls="tariff-discount-editor"
                    data-discount-edit="<?= $escape(wjson($entry['edit'])) ?>"
                    aria-label="<?= $escape('Редактировать скидку '.$percent.' · '.$entry['label'].' · '.$entry['service']) ?>"><?= $escape($percent) ?></button>
            <?php else: ?><?= $escape($percent) ?><?php endif; ?>
          </td>
          <td><time datetime="<?= $escape($entry['date']) ?>"><?= $escape((new DateTimeImmutable($entry['date']))->format('d.m.Y')) ?></time></td>
        </tr>
      <?php endforeach; ?>
      </tbody>
    </table>
  </div>
</section>
<?php else: ?>
<p class="vitrine-message vitrine-empty" role="status">Действующих и будущих скидок пока нет.</p>
<?php endif; ?>
<?php
if ($discountDirectory['canEdit']) {
    $discountEditor=['catalogId'=>$discountDirectory['catalogId'],'today'=>$discountDirectory['today'],
        'directory'=>true,'options'=>$discountDirectory['options']];
    require __DIR__.'/vitrine-terminal-discount-dialog.php';
}
?>
