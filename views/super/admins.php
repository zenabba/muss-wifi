<?php
use App\Core\Auth;
use App\Core\Fmt;
use App\Core\Session;
use App\Core\View;
$csrf = Session::csrfToken();
$cur = $isNew ? ['id' => null, 'name' => '', 'email' => '', 'phone' => null, 'role' => 'admin', 'active' => 1, 'sites' => [], 'permissions' => null, 'staff' => null, 'totp_enabled' => 0] : $current;
$perms = $cur ? (json_decode((string) $cur['permissions'], true) ?: []) + Auth::DEFAULT_PERMISSIONS : Auth::DEFAULT_PERMISSIONS;
$catColor = ['Admins' => 'dark', 'Clients' => 'red', 'Tickets' => 'green', 'Forfaits' => 'amber', 'Connexion' => '', 'Paiements' => 'green', 'Réglages' => 'amber', 'Système' => ''];
?>
<div class="page-head"><div><h1>Admins et journal</h1><p>Seul le SuperAdmin crée les admins et leur donne un accès Wi-Fi personnel.</p></div>
  <a class="btn primary" href="<?= View::url('/super/admins?id=new') ?>">Nouvel admin</a></div>

<div class="grid c2e">
  <div class="card">
    <?php foreach ($admins as $a): ?>
      <a class="list-item <?= $cur && !$isNew && (int) $cur['id'] === (int) $a['id'] ? 'active' : '' ?>" href="<?= View::url('/super/admins?id=' . (int) $a['id']) ?>">
        <span><strong><?= Fmt::e($a['name']) ?> <?= $a['role'] === 'superadmin' ? '<span class="pill dark">SuperAdmin</span>' : '' ?></strong>
          <small><?= Fmt::e(implode(' et ', array_map(static fn($id) => $siteNames[$id] ?? '?', $a['sites'])) ?: ($a['role'] === 'superadmin' ? 'Tous les sites' : 'Aucun site')) ?> · Wi-Fi : <?= $a['staff'] ? ($a['staff']['status'] === 'active' ? 'actif' : 'suspendu') : 'aucun' ?></small></span>
        <span class="pill <?= $a['active'] ? 'green' : '' ?>"><?= $a['active'] ? 'Actif' : 'Désactivé' ?></span></a>
    <?php endforeach ?>
  </div>

  <?php if ($cur): ?>
  <div class="card">
    <h2><?= $isNew ? 'Nouvel admin' : Fmt::e($cur['name']) ?></h2>
    <?php if (!$isNew): ?>
    <div class="card dark" style="margin-bottom:14px">
      <h2>Accès Wi-Fi personnel <span class="pill <?= $cur['staff'] && $cur['staff']['status'] === 'active' ? 'green' : '' ?>"><?= $cur['staff'] ? ($cur['staff']['status'] === 'active' ? 'Actif' : 'Suspendu') : 'Aucun' ?></span></h2>
      <?php if ($cur['staff']): ?>
        <p class="small">Code personnel <strong class="mono"><?= Fmt::code($cur['staff']['code']) ?></strong> · <?= (int) $cur['staff']['devices'] ?> appareils maximum · sans limite de durée</p>
      <?php endif ?>
      <p class="small" style="color:#c9e8da">Se tape dans le même champ que les tickets. Gratuit, jamais vendu, non compté dans les ventes.</p>
      <form method="post" action="<?= View::url('/super/admins/' . (int) $cur['id'] . '/staff-code') ?>" class="actions">
        <input type="hidden" name="_csrf" value="<?= $csrf ?>">
        <select name="devices" style="width:auto"><?php for ($i = 1; $i <= $staffMax; $i++): ?><option value="<?= $i ?>" <?= $i === (int) ($cur['staff']['devices'] ?? 2) ? 'selected' : '' ?>><?= $i ?> appareil(s)</option><?php endfor ?></select>
        <button class="btn soft" name="action" value="new"><?= $cur['staff'] ? 'Nouveau code' : 'Créer l’accès' ?></button>
        <?php if ($cur['staff']): ?><button class="btn outline" style="color:#fff;border-color:#fff" name="action" value="<?= $cur['staff']['status'] === 'active' ? 'suspend' : 'resume' ?>"><?= $cur['staff']['status'] === 'active' ? 'Suspendre l’accès' : 'Réactiver l’accès' ?></button><?php endif ?>
      </form>
    </div>
    <?php endif ?>

    <form method="post" action="<?= View::url('/super/admins') ?>" class="form">
      <input type="hidden" name="_csrf" value="<?= $csrf ?>"><input type="hidden" name="id" value="<?= Fmt::e($cur['id']) ?>">
      <div class="row"><label>Nom<input name="name" required value="<?= Fmt::e($cur['name']) ?>"></label><label>E-mail<input type="email" name="email" required value="<?= Fmt::e($cur['email']) ?>"></label></div>
      <div class="row"><label>Téléphone<input name="phone" type="tel" value="<?= Fmt::e($cur['phone'] ? substr($cur['phone'], 3) : '') ?>"></label>
        <label>Rôle<select name="role"><option value="admin">Admin</option><option value="superadmin" <?= $cur['role'] === 'superadmin' ? 'selected' : '' ?>>SuperAdmin</option></select></label></div>
      <label>Sites</label>
      <div class="actions" style="margin:-6px 0 12px"><?php if (!$sites): ?><span class="hint">Aucun site pour l’instant : <a href="<?= View::url('super/sites?id=new') ?>">créez d’abord le site</a>, puis revenez créer l’admin.</span><?php endif ?><?php foreach ($sites as $s): ?><label class="pill"><input type="checkbox" name="sites[]" value="<?= (int) $s['id'] ?>" <?= in_array((int) $s['id'], $cur['sites'], true) ? 'checked' : '' ?>> <?= Fmt::e($s['name']) ?></label><?php endforeach ?></div>
      <h3 style="margin:6px 0 0">Droits dans l’espace admin</h3>
      <p class="small muted">Retrouver un ticket par numéro de téléphone est toujours permis.</p>
      <?php foreach (Auth::PERMISSIONS as $k => $label): ?>
        <label class="check"><span><?= Fmt::e($label) ?><?= $k === 'print_tickets' ? '<small>V2, bloqué par défaut</small>' : '' ?></span><input type="checkbox" name="perm_<?= $k ?>" value="1" <?= !empty($perms[$k]) ? 'checked' : '' ?>></label>
      <?php endforeach ?>
      <button class="btn primary" style="margin-top:12px">Enregistrer</button>
    </form>

    <?php if (!$isNew && (int) $cur['id'] !== Auth::id()): ?>
      <div class="grid c2e" style="margin-top:14px">
        <form method="post" action="<?= View::url('/super/admins/' . (int) $cur['id'] . '/reset-2fa') ?>" data-confirm="Réinitialiser la double authentification de ce compte ?"><input type="hidden" name="_csrf" value="<?= $csrf ?>"><button class="btn outline wide">Réinitialiser la 2FA</button></form>
        <form method="post" action="<?= View::url('/super/admins/' . (int) $cur['id'] . '/toggle') ?>" data-confirm="<?= $cur['active'] ? 'Désactiver ce compte admin ?' : 'Réactiver ce compte ?' ?>"><input type="hidden" name="_csrf" value="<?= $csrf ?>"><button class="btn <?= $cur['active'] ? 'danger-outline' : 'soft' ?> wide"><?= $cur['active'] ? 'Désactiver ce compte admin' : 'Réactiver ce compte' ?></button></form>
      </div>
    <?php endif ?>
  </div>
  <?php endif ?>
</div>

<div class="card" style="margin-top:16px">
  <h2>Journal d’activité <a class="small" href="<?= View::url('/super/journal') ?>">Tout voir et filtrer</a></h2>
  <table><tbody>
  <?php foreach ($log as $l): ?>
    <tr><td class="small muted nowrap"><?= Fmt::local($l['created_at']) ?></td><td><strong><?= Fmt::e($l['actor_label']) ?></strong></td>
      <td><span class="pill <?= $catColor[$l['category']] ?? '' ?>"><?= Fmt::e($l['category']) ?></span></td><td><?= Fmt::e($l['action']) ?></td></tr>
  <?php endforeach ?>
  </tbody></table>
</div>
