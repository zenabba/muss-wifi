<?php
use App\Core\Fmt;
use App\Core\Session;
use App\Core\View;
$csrf = Session::csrfToken();
$siteNames = array_column($sites, 'name', 'id');
?>
<div class="page-head"><div><h1>Tickets illimités</h1><p>Seul le SuperAdmin les crée. Ils ne s’achètent pas sur le portail et ne comptent pas dans les ventes. Le bénéficiaire tape son code sur le portail comme un ticket normal.</p></div></div>
<div class="grid k3" style="margin-bottom:16px">
  <div class="card kpi dark"><small>Tickets illimités actifs</small><strong><?= (int) $stats['active'] ?></strong></div>
  <div class="card kpi"><small>Connectés en ce moment</small><strong><?= (int) $connected ?></strong></div>
  <div class="card kpi"><small>Suspendus</small><strong><?= (int) $stats['suspended'] ?></strong></div>
</div>
<div class="grid side">
  <form method="post" action="<?= View::url('/super/unlimited') ?>" class="card form">
    <h2>Créer un ticket illimité</h2>
    <input type="hidden" name="_csrf" value="<?= $csrf ?>">
    <div class="row"><label>Bénéficiaire<input name="beneficiary" required maxlength="80" placeholder="Nom"></label>
      <label>Téléphone<input name="phone" type="tel" placeholder="6XX XX XX XX"></label></div>
    <label>Motif<select name="reason"><?php foreach (['Partenaire', 'Direction', 'Technicien', 'Client important', 'Autre'] as $m): ?><option><?= $m ?></option><?php endforeach ?></select></label>
    <label>Sites où il fonctionne</label>
    <div class="actions" style="margin:-6px 0 12px">
      <label class="pill green"><input type="checkbox" name="sites[]" value="all" checked> Tous les sites</label>
      <?php foreach ($sites as $s): ?><label class="pill"><input type="checkbox" name="sites[]" value="<?= (int) $s['id'] ?>"> <?= Fmt::e($s['name']) ?></label><?php endforeach ?>
    </div>
    <label>Validité<select name="validity" onchange="document.getElementById('until').hidden = this.value !== 'date'"><option value="none">Sans fin</option><option value="date">Jusqu’à une date</option></select></label>
    <label id="until" hidden>Jusqu’au<input type="date" name="until"></label>
    <div class="row"><label>Appareils<select name="devices"><?php for ($i = 1; $i <= $maxDevices; $i++): ?><option <?= $i === 2 ? 'selected' : '' ?>><?= $i ?></option><?php endfor ?></select></label>
      <label>Heures<select name="hours"><option value="24h">24 h/24</option><option value="opening">Heures d’ouverture</option></select></label></div>
    <div class="row"><label>Débit<select name="rate_kbps"><option value="0">Non limité</option><?php foreach ([1000, 2000, 3000, 5000, 10000] as $r): ?><option value="<?= $r ?>"><?= $r / 1000 ?> Mbit/s</option><?php endforeach ?></select></label>
      <label>Données<select name="volume_mb"><option value="0">Illimitées</option><?php foreach ([1024, 2048, 4095] as $v): ?><option value="<?= $v ?>"><?= round($v / 1024, 1) ?> Go par session</option><?php endforeach ?></select></label></div>
    <button class="btn primary wide">Créer le ticket illimité</button>
  </form>

  <div class="card">
    <h2>Tous les tickets illimités
      <nav class="filters"><?php foreach (['all' => 'Tous', 'active' => 'Actifs', 'suspended' => 'Suspendus'] as $k => $l): ?><a class="<?= $filter === $k ? 'active' : '' ?>" href="<?= View::url('/super/unlimited?filter=' . $k) ?>"><?= $l ?></a><?php endforeach ?></nav></h2>
    <?php if (!$tickets): ?><p class="muted">Aucun ticket illimité.</p><?php endif ?>
    <?php foreach ($tickets as $t):
        $allowed = json_decode((string) $t['allowed_sites'], true);
        $where = $allowed === [] ? 'Tous les sites' : implode(', ', array_map(static fn($id) => $siteNames[$id] ?? '?', (array) $allowed)); ?>
      <div class="check">
        <span><strong class="mono"><?= Fmt::code($t['code']) ?></strong> <?= $t['online'] ? '<span class="pill green">' . $t['online'] . ' connecté(s)</span>' : '' ?>
          <small><?= Fmt::e($t['beneficiary']) ?> · <?= Fmt::e($t['reason']) ?> · <?= Fmt::e($where) ?> · <?= (int) $t['devices'] ?> appareil(s) · <?= $t['expires_at'] ? 'jusqu’au ' . Fmt::date($t['expires_at']) : 'sans fin' ?> · <?= $t['all_hours'] ? '24 h/24' : 'heures d’ouverture' ?></small></span>
        <span class="actions">
          <span class="pill <?= $t['status'] === 'active' ? 'green' : 'red' ?>"><?= $t['status'] === 'active' ? 'Actif' : ($t['status'] === 'suspended' ? 'Suspendu' : 'Expiré') ?></span>
          <form method="post" action="<?= View::url('/super/tickets/' . (int) $t['id'] . '/status') ?>"><input type="hidden" name="_csrf" value="<?= $csrf ?>">
            <input type="hidden" name="status" value="<?= $t['status'] === 'active' ? 'suspended' : 'active' ?>">
            <button class="btn small outline"><?= $t['status'] === 'active' ? 'Suspendre' : 'Réactiver' ?></button></form>
          <form method="post" action="<?= View::url('/super/tickets/' . (int) $t['id'] . '/delete') ?>" data-confirm="Supprimer ce ticket ? S’il a déjà servi, il sera archivé."><input type="hidden" name="_csrf" value="<?= $csrf ?>"><button class="btn small danger-outline">Supprimer</button></form>
        </span>
      </div>
    <?php endforeach ?>
  </div>
</div>
