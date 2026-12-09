<button class="auth-password-toggle<?= !empty($passwordEyeInline) ? ' vitrine-cell-icon' : '' ?>" type="button" aria-label="<?= htmlspecialchars($passwordEyeLabel??'Показать пароль',ENT_QUOTES,'UTF-8') ?>" aria-controls="<?= htmlspecialchars($passwordEyeField,ENT_QUOTES,'UTF-8') ?>" hidden>
  <?php require __DIR__.'/vitrine-eye-icon.php'; ?>
</button>
