<?php if (count($ipReport['months'])>1): ?>
<nav class="vitrine-catalog-actions" aria-label="Расчётный месяц">
  <?php foreach ($ipReport['months'] as $availableMonth): ?>
    <a class="vitrine-tariff-back analytics-tab<?= $availableMonth===$month ? ' is-active' : '' ?>"
       href="<?= $escape($ipUrl($ipSelected,$availableMonth,$calculation)) ?>"<?= $availableMonth===$month ? ' aria-current="page"' : '' ?>>
       <?= $escape(substr($availableMonth,5).'.'.substr($availableMonth,0,4)) ?>
    </a>
  <?php endforeach; ?>
</nav>
<?php endif; ?>
