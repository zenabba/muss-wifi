<?php
use App\Core\Fmt;
use App\Core\Session;
use App\Core\View;
use App\Domain\Plans;
/** Écran partagé : forfaits d'un site (admin) et forfaits par défaut (SuperAdmin). */
$csrf = Session::csrfToken();
$base = $listUrl ?? '/admin/plans';
$err = static fn($k) => isset($errors[$k]) ? '<span class="field-error">' . Fmt::e($errors[$k]) . '</span>' : '';
?>
<div class="page-head">
  <div><h1><?= Fmt::e($heading ?? 'Forfaits') ?></h1><p><?= Fmt::e($subtitle ?? 'Le prix et la durée sont copiés dans chaque ticket vendu : les changer n’affecte que les nouvelles ventes.') ?></p></div>
  <?php if ($canEdit): ?><a class="btn primary" href="<?= View::url($base . '?id=new') ?>">Nouveau forfait</a><?php endif ?>
</div>

<div class="grid side">
  <div>
    <?php if (!$plans): ?><p class="muted">Aucun forfait.</p><?php endif ?>
    <?php foreach ($plans as $p): ?>
      <a class="list-item <?= $current && (int) $current['id'] === (int) $p['id'] ? 'active' : '' ?>" href="<?= View::url($base . '?id=' . (int) $p['id']) ?>">
        <span><strong><?= Fmt::e($p['name']) ?></strong><small><?= Fmt::planDuration((int) $p['duration_minutes']) ?> · <?= Fmt::money($p['price']) ?> · <?= $p['count_mode'] === 'consumed' ? 'temps consommé' : 'durée fixe' ?></small></span>
        <span class="pill <?= $p['sold_on_portal'] ? 'green' : '' ?>"><?= $p['sold_on_portal'] ? 'En vente' : 'Masqué' ?></span>
      </a>
    <?php endforeach ?>
  </div>

  <?php if ($current): [$dv, $du] = Plans::durationParts((int) $current['duration_minutes']); $limit = $current['rate_down_kbps'] || $current['rate_up_kbps'] || $current['volume_mb']; $allDay = $current['hours_start'] === null; ?>
  <form method="post" action="<?= Fmt::e($action) ?>" class="card form">
    <h2><?= $current['id'] ? 'Modifier : ' . Fmt::e($current['name']) : 'Nouveau forfait' ?>
      <?php if (!empty($current['sold_count'])): ?><span class="pill"><?= (int) $current['sold_count'] ?> ticket(s) vendu(s)</span><?php endif ?></h2>
    <input type="hidden" name="_csrf" value="<?= $csrf ?>">
    <input type="hidden" name="id" value="<?= Fmt::e($current['id']) ?>">
    <fieldset <?= $canEdit ? '' : 'disabled' ?> style="border:0;padding:0;margin:0">
    <div class="row">
      <label>Nom affiché<input name="name" maxlength="30" required value="<?= Fmt::e($current['name']) ?>"><?= $err('name') ?></label>
      <label>Prix<span class="suffix"><input type="number" name="price" min="1" required value="<?= Fmt::e($current['price']) ?>" placeholder="ex. 500"><span>FCFA</span></span><?= $err('price') ?></label>
    </div>
    <div class="row">
      <label>Durée<span class="suffix" style="gap:0"><input type="number" name="duration_value" min="1" required value="<?= (int) $dv ?>">
        <select name="duration_unit" style="border-radius:0 10px 10px 0;width:auto">
          <?php foreach (['minutes' => 'minutes', 'hours' => 'heures', 'days' => 'jours'] as $k => $l): ?><option value="<?= $k ?>" <?= $du === $k ? 'selected' : '' ?>><?= $l ?></option><?php endforeach ?>
        </select></span><?= $err('duration') ?></label>
      <label>Le temps se décompte
        <select name="count_mode"><?php foreach (Plans::COUNT_MODES as $k => $l): ?><option value="<?= $k ?>" <?= $current['count_mode'] === $k ? 'selected' : '' ?>><?= Fmt::e($l) ?></option><?php endforeach ?></select><?= $err('count_mode') ?></label>
    </div>
    <div class="row3">
      <label>À utiliser avant (jours)<input type="number" name="use_within_days" min="1" max="3650" value="<?= (int) $current['use_within_days'] ?>"><?= $err('use_within_days') ?></label>
      <label>Appareils par ticket<select name="devices"><?php for ($i = 1; $i <= 5; $i++): ?><option <?= (int) $current['devices'] === $i ? 'selected' : '' ?>><?= $i ?></option><?php endfor ?></select><?= $err('devices') ?></label>
      <label>Ordre d’affichage<input type="number" name="sort_order" value="<?= (int) $current['sort_order'] ?>"></label>
    </div>

    <div class="boxed">
      <label class="check" style="border:0;padding:0"><span>Heures autorisées : toute la journée<small>Limitée en plus par les heures d’ouverture du site.</small></span>
        <input type="checkbox" name="all_day" value="1" data-toggle="#plan-hours" data-toggle-invert <?= $allDay ? 'checked' : '' ?>></label>
      <div id="plan-hours" class="row" style="margin-top:10px">
        <label>De<input type="time" name="hours_start" value="<?= Fmt::e(substr((string) $current['hours_start'], 0, 5)) ?>"></label>
        <label>À<input type="time" name="hours_end" value="<?= Fmt::e(substr((string) $current['hours_end'], 0, 5)) ?>"></label>
      </div><?= $err('hours') ?>
    </div>

    <div class="boxed">
      <label class="check" style="border:0;padding:0"><span>Limiter le débit et le volume <span class="pill amber">Facultatif</span><small>Vide = non limité. Le client ne voit rien de ce réglage.</small></span>
        <input type="checkbox" name="limit_enabled" value="1" data-toggle="#plan-limits" <?= $limit ? 'checked' : '' ?>></label>
      <div id="plan-limits" class="row3" style="margin-top:10px">
        <label>Descendant (kbit/s)<input type="number" name="rate_down_kbps" min="0" value="<?= Fmt::e($current['rate_down_kbps']) ?>" placeholder="ex. 3000"></label>
        <label>Montant (kbit/s)<input type="number" name="rate_up_kbps" min="0" value="<?= Fmt::e($current['rate_up_kbps']) ?>" placeholder="ex. 1000"></label>
        <label>Volume (Mo)<input type="number" name="volume_mb" min="0" value="<?= Fmt::e($current['volume_mb']) ?>" placeholder="illimité"></label>
      </div>
    </div>

    <label class="check"><span>Vendu sur le portail<small>Masqué, il reste valable pour les tickets déjà émis.</small></span>
      <input type="checkbox" name="sold_on_portal" value="1" <?= $current['sold_on_portal'] ? 'checked' : '' ?>></label>

    <div class="actions" style="margin-top:14px">
      <button class="btn primary">Enregistrer</button>
      <a class="btn outline" href="<?= View::url($base) ?>">Annuler</a>
    </div>
    </fieldset>
  </form>
  <?php if ($canEdit && $current['id']): ?>
    <form method="post" action="<?= View::url($deleteBase . (int) $current['id'] . '/delete') ?>" class="no-print" style="grid-column:2;margin-top:-8px" data-confirm="Supprimer ce forfait ? S’il a déjà été vendu, il sera seulement masqué.">
      <input type="hidden" name="_csrf" value="<?= $csrf ?>"><button class="link">Supprimer ou masquer ce forfait</button></form>
  <?php endif ?>
  <?php endif ?>
</div>
