<?php
declare(strict_types=1);
?>
<div class="vitrine-search-field">
  <input class="field-input" type="search" name="q" maxlength="160" value="<?= $escape($searchValue) ?>"
         aria-label="<?= $escape($searchLabel) ?>" placeholder="<?= $escape($searchLabel) ?>">
  <span class="vitrine-search-progress" data-vitrine-search-progress role="status" hidden>
    <span class="ui-spinner" aria-hidden="true"></span>
    <span class="vitrine-sr-only"><?= $escape($searchProgress) ?></span>
  </span>
</div>
