<?php
use App\Core\Fmt;
use App\Domain\Settings;
/** @var string $key @var mixed $value @var bool $disabled @var ?string $inherited */
$def = Settings::DEFINITIONS[$key];
$dis = !empty($disabled) ? 'disabled' : '';
$help = $def['help'] ?? null;
?>
<?php if ($def['type'] === 'bool'): ?>
  <label class="check"><span><?= Fmt::e($def['label']) ?><?php if ($help): ?><small><?= Fmt::e($help) ?></small><?php endif ?><?php if (!empty($inherited)): ?><small><?= Fmt::e($inherited) ?></small><?php endif ?></span>
    <input type="hidden" name="<?= $key ?>" value="0" <?= $dis ?>>
    <input type="checkbox" name="<?= $key ?>" value="1" <?= $value ? 'checked' : '' ?> <?= $dis ?>></label>
<?php else: ?>
  <label class="f"><?= Fmt::e($def['label']) ?>
    <?php if ($def['type'] === 'text' || $def['type'] === 'list'): ?>
      <textarea name="<?= $key ?>" <?= $dis ?>><?= Fmt::e(is_array($value) ? implode("\n", $value) : $value) ?></textarea>
    <?php else: ?>
      <input name="<?= $key ?>" type="<?= ['int' => 'number', 'time' => 'time'][$def['type']] ?? 'text' ?>" <?= $def['type'] === 'int' ? 'min="0"' : '' ?> value="<?= Fmt::e($value) ?>" <?= $dis ?>>
    <?php endif ?>
    <?php if ($help): ?><small class="muted" style="font-weight:400"><?= Fmt::e($help) ?></small><?php endif ?>
    <?php if (!empty($inherited)): ?><small class="muted" style="font-weight:400"><?= Fmt::e($inherited) ?></small><?php endif ?>
  </label>
<?php endif ?>
