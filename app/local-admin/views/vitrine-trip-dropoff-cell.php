<div class="vitrine-cell-with-action"><span data-trip-dropoff-value<?= $dropoffRelease!=='' ? ' data-dropoff-release="'.$escape($dropoffRelease).'"' : '' ?>><?= $escape($displayValue) ?></span><button
    type="button" class="vitrine-cell-icon" data-trip-dropoff-copy tabindex="-1" aria-keyshortcuts="Alt+Enter"
    aria-label="Скопировать данные сдачи"<?= trim((string)$value)==='' ? ' hidden' : '' ?>><svg
    aria-hidden="true" viewBox="0 0 24 24"><rect x="8" y="8" width="12" height="12" rx="2"/><path d="M16 8V6a2 2 0 0 0-2-2H6a2 2 0 0 0-2 2v8a2 2 0 0 0 2 2h2"/></svg></button></div><?php
