<?php
use App\Core\Auth;
use App\Core\Fmt;
use App\Core\Session;
use App\Core\View;
use App\Domain\Settings;
use App\Http\Controllers\AdminController;
$csrf = Session::csrfToken();
$blockTitles = ['hours' => 'Horaires et temps', 'bandwidth' => 'Bande passante', 'portal' => 'Portail et paiement'];
$field = static function (string $key, bool $disabled) use ($siteId) {
    echo \App\Core\View::capture('partials/setting_field', ['key' => $key, 'value' => Settings::get($key, $siteId), 'disabled' => $disabled]);
};
?>
<div class="page-head"><div><h1>Routeur et réseau</h1><p>Réglages du Wi-Fi de <?= Fmt::e($site['name']) ?>. Les blocs verrouillés sont gérés par le SuperAdmin.</p></div></div>

<div class="grid k4" style="margin-bottom:16px">
  <div class="card kpi dark"><small>Routeur</small><strong><?= $site['is_online'] ? 'En ligne' : 'Hors ligne' ?></strong></div>
  <div class="card kpi"><small>Connectés</small><strong><?= (int) $online ?></strong></div>
  <div class="card kpi"><small>Dernière nouvelle du routeur</small><strong style="font-size:18px"><?= Fmt::local($site['last_seen_at']) ?></strong></div>
  <div class="card kpi alert">🔒 <strong style="font-size:14px">Tickets illimités :</strong> créés uniquement par le SuperAdmin.</div>
</div>

<div class="grid c2e">
  <?php foreach (AdminController::NETWORK_BLOCKS as $block => $keys): $can = AdminController::canEditBlock($block, $siteId); ?>
    <form method="post" action="<?= View::url('/admin/network') ?>" class="card form">
      <h2><?= $blockTitles[$block] ?> <?php if (!$can): ?><span class="pill">🔒 Réservé au SuperAdmin</span><?php endif ?></h2>
      <input type="hidden" name="_csrf" value="<?= $csrf ?>"><input type="hidden" name="block" value="<?= $block ?>">
      <?php foreach ($keys as $k) { $field($k, !$can); } ?>
      <?php if ($block === 'hours'): ?><p class="small muted">Le mode de décompte du temps se choisit pour chaque forfait (écran Forfaits). La déconnexion pour inactivité est appliquée par pfSense : reportez la valeur dans son réglage « Idle timeout ».</p><?php endif ?>
      <?php if ($can): ?><button class="btn primary">Enregistrer</button><?php endif ?>
    </form>
  <?php endforeach ?>

  <div class="card">
    <h2>Appareils bloqués</h2>
    <?php if (!$blocked): ?><p class="muted">Aucun appareil bloqué. Bloquez un appareil depuis « Utilisateurs connectés ».</p><?php endif ?>
    <?php foreach ($blocked as $b): ?>
      <div class="list-item" style="background:var(--green-50)"><span><strong class="mono"><?= Fmt::e($b['mac']) ?></strong><small><?= Fmt::e($b['reason']) ?> · <?= Fmt::e($b['admin_name'] ?? '') ?> · <?= Fmt::local($b['created_at']) ?></small></span>
        <?php if (Auth::can('disconnect')): ?><form method="post" action="<?= View::url('/admin/blocked/' . (int) $b['id'] . '/remove') ?>" data-confirm="Débloquer cet appareil ?"><input type="hidden" name="_csrf" value="<?= $csrf ?>"><button class="btn small outline">Débloquer</button></form><?php endif ?></div>
    <?php endforeach ?>
    <p class="small muted">Le nombre d’appareils par ticket se règle dans chaque forfait.</p>
  </div>

  <div class="card">
    <h2>Routeur <?php if (!AdminController::canEditBlock('router', $siteId)): ?><span class="pill">🔒 Réservé au SuperAdmin</span><?php endif ?></h2>
    <?php $canR = AdminController::canEditBlock('router', $siteId);
    $actions = [
        'reboot' => ['Redémarrer le routeur', 'Tous les clients seront coupés 2 à 3 minutes.', 'danger-outline', 'Redémarrer'],
        'disconnect_all' => ['Déconnecter tous les clients', 'Les tickets restent valables.', 'danger-outline', 'Déconnecter'],
        'backup' => ['Sauvegarder la configuration', 'Dernière : ' . Fmt::local($lastBackup), 'outline', 'Sauvegarder'],
    ];
    foreach ($actions as $a => [$label, $hint, $cls, $btn]): ?>
      <form method="post" action="<?= View::url('/admin/network/action') ?>" class="check" <?= $a !== 'backup' ? 'data-confirm="' . Fmt::e($label) . ' ?"' : '' ?>>
        <input type="hidden" name="_csrf" value="<?= $csrf ?>"><input type="hidden" name="action" value="<?= $a ?>">
        <span><?= $label ?><small><?= Fmt::e($hint) ?></small></span><button class="btn small <?= $cls ?>" <?= $canR ? '' : 'disabled' ?>><?= $btn ?></button></form>
    <?php endforeach ?>
  </div>

  <div class="card">
    <h2>Hors version 1</h2>
    <p class="small muted">Réglages des bornes Wi-Fi (nom du réseau, canal, puissance, isolation), blocage du partage de connexion et filtrage des sites : à étudier séparément, ils se règlent directement sur les bornes ou dans pfSense.</p>
  </div>
</div>
