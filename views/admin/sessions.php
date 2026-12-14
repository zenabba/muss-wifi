<?php
use App\Core\Auth;
use App\Core\Fmt;
use App\Core\Session;
use App\Core\View;
use App\Domain\Settings;
$csrf = Session::csrfToken();
$label = static fn($s) => match ($s['type']) {
    'unlimited' => ['Illimité', 'amber'], 'staff' => ['Personnel', 'dark'], default => [null, null],
};
?>
<div class="page-head"><div><h1>Utilisateurs connectés</h1>
  <p><?= count($sessions) ?> appareil(s) en ligne<?= $staffCount ? ", dont $staffCount du personnel" : '' ?>. Choisissez-en un pour gérer son temps.</p></div></div>

<div class="card dark" style="display:flex;gap:30px;align-items:center;flex-wrap:wrap;margin-bottom:16px">
  <strong>Réglages du réseau</strong>
  <span><small class="muted" style="color:#c9e8da">Débit max. par client</small><br><strong><?= Settings::get('default_rate_down_kbps', $siteId) ? Settings::get('default_rate_down_kbps', $siteId) . ' kbit/s' : 'Non limité' ?></strong></span>
  <span><small style="color:#c9e8da">Heures d’ouverture du Wi-Fi</small><br><strong><?= Settings::get('open_24h', $siteId) ? '24 h/24' : Fmt::e(Settings::get('opening_start', $siteId) . ' – ' . Settings::get('opening_end', $siteId)) ?></strong></span>
  <span><small style="color:#c9e8da">Déconnexion si inactif</small><br><strong><?= (int) Settings::get('idle_timeout_minutes', $siteId) ?> minutes</strong></span>
  <a class="btn outline" style="margin-left:auto;color:#fff;border-color:#fff" href="<?= View::url('/admin/network') ?>">Modifier</a>
</div>

<div class="grid side-r">
  <div class="card">
    <?php if (!$sessions): ?><p class="muted">Aucun appareil connecté.</p><?php endif ?>
    <?php foreach ($sessions as $s): [$tag, $color] = $label($s); ?>
      <a class="list-item <?= $selected && $selected['radacctid'] === $s['radacctid'] ? 'active' : '' ?>" href="<?= View::url('/admin/sessions?id=' . (int) $s['radacctid']) ?>">
        <span><strong><span class="dot on"></span><?= Fmt::e($s['ip'] ?: 'Appareil') ?> <?php if ($tag): ?><span class="pill <?= $color ?>"><?= $tag ?></span><?php endif ?></strong>
          <small class="mono"><?= Fmt::code($s['username']) ?> · <?= Fmt::e($s['type'] === 'staff' ? ($s['beneficiary'] ?? '') : ($s['plan_name'] ?? ($s['type'] === 'unlimited' ? 'Illimité' : 'Code inconnu'))) ?></small></span>
        <span class="actions"><strong><?= $s['remaining'] === null ? 'Sans limite' : Fmt::duration($s['remaining']) ?></strong><small class="muted"><?= $s['rate_down_bps'] !== null ? Fmt::bps($s['rate_down_bps']) : '' ?></small></span>
      </a>
    <?php endforeach ?>
  </div>

  <?php if ($selected): ?>
  <div class="card">
    <h2><?= Fmt::e($selected['ip'] ?: 'Appareil') ?></h2>
    <p class="muted small mono"><?= Fmt::code($selected['username']) ?> · <?= Fmt::e($selected['mac']) ?> · <?= Fmt::e($selected['ip']) ?></p>
    <div class="grid c2e">
      <div class="card" style="background:var(--green-50)"><small class="muted">Temps restant</small><br><strong style="font-size:22px"><?= $selected['remaining'] === null ? 'Sans limite' : Fmt::duration($selected['remaining']) ?></strong></div>
      <div class="card" style="background:var(--green-50)"><small class="muted">Connecté depuis</small><br><strong style="font-size:22px"><?= Fmt::local($selected['acctstarttime'], 'H:i') ?></strong></div>
    </div>

    <?php if ($ticket && Auth::can('disconnect')): ?>
    <form method="post" action="<?= View::url('/admin/sessions/' . (int) $selected['radacctid'] . '/rate') ?>" class="boxed form" style="margin-top:14px">
      <input type="hidden" name="_csrf" value="<?= $csrf ?>">
      <label class="check" style="border:0;padding:0"><span>Limiter le débit de cet appareil<small>Facultatif. L’appareil devra retaper son code.</small></span>
        <input type="checkbox" name="enabled" value="1" data-toggle="#rate-fields" <?= $ticket['rate_down_kbps'] ? 'checked' : '' ?>></label>
      <div id="rate-fields" class="row" style="margin-top:10px">
        <label>Descendant (kbit/s)<input type="number" name="rate_down_kbps" min="64" value="<?= (int) $ticket['rate_down_kbps'] ?: '' ?>"></label>
        <label>Montant (kbit/s)<input type="number" name="rate_up_kbps" min="64" value="<?= (int) $ticket['rate_up_kbps'] ?: '' ?>"></label>
      </div>
      <button class="btn small soft">Appliquer</button>
    </form>
    <?php endif ?>

    <?php if ($ticket && $ticket['type'] === 'sold' && Auth::can('add_time')): ?>
      <h3 style="margin:14px 0 8px">Ajouter du temps</h3>
      <div class="grid k3">
        <?php foreach (['30' => '+30 min', '60' => '+1 h', '1440' => '+1 jour'] as $m => $lbl): ?>
          <form method="post" action="<?= View::url('/admin/sessions/' . (int) $selected['radacctid'] . '/add-time') ?>" data-confirm="Ajouter <?= $lbl ?> à ce ticket ?">
            <input type="hidden" name="_csrf" value="<?= $csrf ?>"><input type="hidden" name="minutes" value="<?= $m ?>">
            <button class="btn outline wide"><?= $lbl ?></button></form>
        <?php endforeach ?>
      </div>
    <?php endif ?>

    <?php if (Auth::can('disconnect')): ?>
    <div class="grid c2e" style="margin-top:14px">
      <form method="post" action="<?= View::url('/admin/sessions/' . (int) $selected['radacctid'] . '/disconnect') ?>" data-confirm="Déconnecter cet appareil ? Le ticket reste valable.">
        <input type="hidden" name="_csrf" value="<?= $csrf ?>"><button class="btn danger wide">Déconnecter</button></form>
      <form method="post" action="<?= View::url('/admin/sessions/' . (int) $selected['radacctid'] . '/block') ?>" data-confirm="Bloquer cet appareil ? Il ne pourra plus se connecter, même avec un autre ticket.">
        <input type="hidden" name="_csrf" value="<?= $csrf ?>"><button class="btn danger-outline wide">Bloquer l’appareil</button></form>
    </div>
    <?php endif ?>
  </div>
  <?php endif ?>
</div>
