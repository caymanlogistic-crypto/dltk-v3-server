<div class="display-column-controls">
<button type="button" class="display-column-hide" data-column-hide aria-label="<?= $escape('Скрыть столбец '.$displayLetter.' '.$column['label']) ?>" aria-haspopup="dialog">
  <svg aria-hidden="true" viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="1.7" stroke-linecap="round" stroke-linejoin="round"><path d="m3 3 18 18M10.6 10.7a2 2 0 0 0 2.7 2.7M9.2 5.3a10.8 10.8 0 0 1 2.8-.4c6 0 10 7.1 10 7.1a17.4 17.4 0 0 1-2.7 3.4M6.3 6.3A18.3 18.3 0 0 0 2 12s4 7.1 10 7.1c1.6 0 3-.5 4.3-1.2"/></svg>
</button>
<button type="button" class="display-column-drag" data-column-drag aria-label="<?= $escape('Переместить столбец '.$displayLetter.' '.$column['label']) ?>" aria-keyshortcuts="ArrowLeft ArrowRight">
  <?php require __DIR__.'/vitrine-drag-grip.php'; ?>
</button>
<button type="button" class="display-column-pin" data-column-pin aria-pressed="<?= isset($initialLayout['pinned'][$column['letter']]) ? 'true' : 'false' ?>" aria-label="<?= $escape('Закрепление столбца '.$displayLetter.' '.$column['label']) ?>">
  <svg aria-hidden="true" viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="1.7" stroke-linecap="round" stroke-linejoin="round"><path d="M12 17v5m-7-5v-1a2 2 0 0 1 1.1-1.8l1.8-.9A2 2 0 0 0 9 11.5V6H8a2 2 0 0 1 0-4h8a2 2 0 0 1 0 4h-1v5.5a2 2 0 0 0 1.1 1.8l1.8.9A2 2 0 0 1 19 16v1z"/></svg>
</button>
</div>
