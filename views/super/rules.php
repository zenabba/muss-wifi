<?php
use App\Core\Fmt;
use App\Core\Session;
use App\Core\View;
use App\Domain\Settings;
$csrf = Session::csrfToken();
?>
<div class="page-head"><div><h1>Règles et réglages</h1>
  <p>Toutes les règles métier du cahier des charges, modifiables ici. Une valeur « tous les sites » s’applique partout, sauf si un site a sa propre valeur.</p></div></div>

<nav class="filters" style="margin-bottom:16px">
  <a class="<?= $siteId === 0 ? 'active' : '' ?>" href="<?= View::url('/super/rules') ?>">Tous les sites</a>
  <?php foreach ($sites as $s): ?><a class="<?= $siteId === (int) $s['id'] ? 'active' : '' ?>" href="<?= View::url('/super/rules?site=' . (int) $s['id']) ?>"><?= Fmt::e($s['name']) ?></a><?php endforeach ?>
</nav>

<form method="post" action="<?= View::url('/super/rules') ?>">
  <input type="hidden" name="_csrf" value="<?= $csrf ?>"><input type="hidden" name="site" value="<?= $siteId ?>">
  <div class="grid c2e">
  <?php foreach (Settings::groups() as $group => $defs): ?>
    <div class="card form">
      <h2><?= Fmt::e($group) ?></h2>
      <?php foreach ($defs as $key => $def):
          $stored = $siteId ? Settings::stored($key, $siteId) : null;
          $value = $siteId ? Settings::get($key, $siteId) : Settings::get($key);
          $default = $def['default'];
          $note = $siteId
              ? null
              : ('Défaut du cahier des charges : ' . (is_bool($default) ? ($default ? 'oui' : 'non') : (is_array($default) ? implode(', ', $default) : $default)));
      ?>
        <div class="rule-field">
          <?= View::capture('partials/setting_field', ['key' => $key, 'value' => $value, 'disabled' => false, 'inherited' => $note]) ?>
          <?php if ($siteId): ?>
            <label class="small muted" style="display:flex;gap:6px;align-items:center;margin:-6px 0 10px;font-weight:400">
              <input type="checkbox" name="inherit_<?= $key ?>" value="1" <?= $stored === null ? 'checked' : '' ?>> Utiliser la valeur « tous les sites »</label>
          <?php endif ?>
        </div>
      <?php endforeach ?>
    </div>
  <?php endforeach ?>
  </div>
  <div class="card actions" style="position:sticky;bottom:0;margin-top:16px;box-shadow:0 -4px 20px rgba(0,0,0,.06)">
    <button class="btn primary">Enregistrer les réglages</button>
    <span class="small muted">Les changements d’horaires et de débit sont appliqués à FreeRADIUS immédiatement (connexions suivantes et réauthentifications).</span>
  </div>
</form>
