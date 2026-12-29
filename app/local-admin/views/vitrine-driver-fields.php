<?php
declare(strict_types=1);
$driverFormRequiredFields??=[];
$driverRequiredMarker=static fn(string $column): string =>
    isset($driverFormRequiredFields[$column]) ? ' <span aria-hidden="true">*</span>' : '';
?>
<?php if ($driverFormRequiredFields): ?>
        <p class="registry-ui-modal-text">Поля со звёздочкой обязательны.</p>
<?php endif; ?>
        <fieldset class="vitrine-driver-add-section">
          <legend>Данные водителя</legend>
          <div class="vitrine-driver-add-fields">
            <label class="field"><span class="field-label">Фамилия<?= $driverRequiredMarker('A') ?></span><input class="field-input" name="A" maxlength="65" required></label>
            <label class="field"><span class="field-label">Имя<?= $driverRequiredMarker('B') ?></span><input class="field-input" name="B" maxlength="45" required></label>
            <label class="field"><span class="field-label">Отчество<?= $driverRequiredMarker('C') ?></span><input class="field-input" name="C" maxlength="45"<?= isset($driverFormRequiredFields['C']) ? ' required' : '' ?>></label>
            <label class="field"><span class="field-label">Телефон</span><input class="field-input" name="D" type="tel" maxlength="100"></label>
            <label class="field"><span class="field-label">Доп. телефон</span><input class="field-input" name="E" type="tel" maxlength="100"></label>
            <label class="field"><span class="field-label">Дата рождения</span><input class="field-input" id="<?= $driverFieldPrefix ?>-F" name="F" data-calendar-kind="birth-date" maxlength="10"></label>
            <label class="field"><span class="field-label">ИНН</span><input class="field-input" name="N" inputmode="numeric" maxlength="12" placeholder="12 цифр"></label>
          </div>
        </fieldset>
        <fieldset class="vitrine-driver-add-section">
          <legend>Паспорт</legend>
          <div class="vitrine-driver-add-fields">
            <label class="field"><span class="field-label">Серия и номер паспорта<?= $driverRequiredMarker('G') ?></span><input class="field-input" name="G" maxlength="50" placeholder="00 00 000000"<?= isset($driverFormRequiredFields['G']) ? ' required' : '' ?>></label>
            <label class="field"><span class="field-label">Дата выдачи паспорта<?= $driverRequiredMarker('I') ?></span><input class="field-input" id="<?= $driverFieldPrefix ?>-I" name="I" data-calendar-kind="passport-issued" maxlength="10"<?= isset($driverFormRequiredFields['I']) ? ' required' : '' ?>></label>
            <label class="field"><span class="field-label">Код подразделения<?= $driverRequiredMarker('J') ?></span><input class="field-input" name="J" inputmode="numeric" maxlength="7" placeholder="000-000"<?= isset($driverFormRequiredFields['J']) ? ' required' : '' ?>></label>
            <label class="field vitrine-driver-add-wide"><span class="field-label">Кем выдан паспорт<?= $driverRequiredMarker('H') ?></span><input class="field-input" name="H" maxlength="400"<?= isset($driverFormRequiredFields['H']) ? ' required' : '' ?>></label>
          </div>
        </fieldset>
        <fieldset class="vitrine-driver-add-section">
          <legend>Водительское удостоверение</legend>
          <div class="vitrine-driver-add-fields">
            <label class="field"><span class="field-label">Серия и номер ВУ<?= $driverRequiredMarker('K') ?></span><input class="field-input" name="K" maxlength="80"<?= isset($driverFormRequiredFields['K']) ? ' required' : '' ?>></label>
            <label class="field"><span class="field-label">Дата выдачи ВУ<?= $driverRequiredMarker('L') ?></span><input class="field-input" id="<?= $driverFieldPrefix ?>-L" name="L" data-calendar-kind="license-issued" maxlength="10"<?= isset($driverFormRequiredFields['L']) ? ' required' : '' ?>></label>
            <label class="field"><span class="field-label">ВУ действует до</span><input class="field-input" id="<?= $driverFieldPrefix ?>-M" name="M" data-calendar-kind="license-date" maxlength="10"></label>
          </div>
        </fieldset>
