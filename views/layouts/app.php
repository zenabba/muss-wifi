<?php
use App\Core\Auth;
use App\Core\Db;
use App\Core\Fmt;
use App\Core\Session;
use App\Core\View;

$user = Auth::user();
$super = Auth::isSuper();
$area = $area ?? 'admin';
$page = $page ?? '';
$adminMenu = [
    'dashboard' => ['/admin', 'Tableau de bord'],
    'sessions' => ['/admin/sessions', 'Utilisateurs connectés'],
    'plans' => ['/admin/plans', 'Forfaits'],
    'tickets' => ['/admin/tickets', 'Tickets'],
    'payments' => ['/admin/payments', 'Ventes et paiements'],
    'network' => ['/admin/network', 'Routeur et réseau'],
    'settings' => ['/admin/settings', 'Paramètres'],
];
if (!Auth::can('view_sales')) {
    unset($adminMenu['payments']);
}
$superMenu = [
    'overview' => ['/super', 'Vue globale'],
    'sites' => ['/super/sites', 'Sites et intégrations'],
    'unlimited' => ['/super/unlimited', 'Tickets illimités'],
    'admins' => ['/super/admins', 'Admins'],
    'default-plans' => ['/super/default-plans', 'Forfaits par défaut'],
    'spayments' => ['/super/payments', 'Paiements'],
    'rules' => ['/super/rules', 'Règles et réglages'],
    'journal' => ['/super/journal', 'Journal d’activité'],
    'account' => ['/admin/settings', 'Mon compte (mot de passe)'],
];
$sites = Auth::siteIds() ? Db::all('SELECT id, name, is_online FROM sites WHERE id IN (' . implode(',', Auth::siteIds()) . ') ORDER BY id') : [];
$currentSiteId = $area === 'admin' && $sites ? Auth::siteId() : null;
$currentSite = null;
foreach ($sites as $s) {
    if ((int) $s['id'] === $currentSiteId) {
        $currentSite = $s;
    }
}
$csrf = Session::csrfToken();
?><!DOCTYPE html>
<html lang="fr">
<head>
<meta charset="utf-8">
<meta name="viewport" content="width=device-width, initial-scale=1">
<meta name="robots" content="noindex">
<meta name="csrf" content="<?= $csrf ?>">
<title><?= Fmt::e($title ?? 'MUSS Wi-Fi') ?> · MUSS Wi-Fi</title>
<link rel="stylesheet" href="<?= View::asset('css/admin.css') ?>">
</head>
<body>
<aside class="sidebar">
  <a class="logo-badge" href="<?= View::url($super ? '/super' : '/admin') ?>">MUSS<small>Digital</small></a>
  <?php if ($area === 'super'): ?>
    <span class="pill green">SuperAdmin</span>
  <?php elseif ($currentSite): ?>
    <form class="site-box" method="post" action="<?= View::url('/admin/site') ?>">
      <input type="hidden" name="_csrf" value="<?= $csrf ?>">
      <small>Site</small>
      <?php if (count($sites) > 1): ?>
        <select name="site_id" onchange="this.form.submit()">
          <?php foreach ($sites as $s): ?><option value="<?= (int) $s['id'] ?>" <?= (int) $s['id'] === $currentSiteId ? 'selected' : '' ?>><?= Fmt::e($s['name']) ?></option><?php endforeach ?>
        </select>
      <?php else: ?><strong><?= Fmt::e($currentSite['name']) ?></strong><?php endif ?>
      <span class="dot <?= $currentSite['is_online'] ? 'on' : 'off' ?>"></span><?= $currentSite['is_online'] ? 'Routeur en ligne' : 'Routeur hors ligne' ?>
    </form>
  <?php endif ?>
  <nav>
    <?php foreach ($area === 'super' ? $superMenu : $adminMenu as $key => [$href, $label]): ?>
      <a href="<?= View::url($href) ?>" class="<?= $key === $page ? 'active' : '' ?>"><?= Fmt::e($label) ?></a>
    <?php endforeach ?>
  </nav>
  <div class="sidebar-foot">
    <?php if ($super): ?>
      <a class="switch" href="<?= View::url($area === 'super' ? '/admin' : '/super') ?>"><?= $area === 'super' ? '→ Espace admin du site' : '→ Espace SuperAdmin' ?></a>
    <?php endif ?>
    <span><?= Fmt::e($user['name'] ?? '') ?> · <?= $super ? 'SuperAdmin' : 'Admin' ?></span>
    <form method="post" action="<?= View::url('/logout') ?>"><input type="hidden" name="_csrf" value="<?= $csrf ?>"><button class="link light">Se déconnecter</button></form>
  </div>
</aside>
<main class="main">
  <?php foreach (Session::takeFlashes() as $f): ?><p class="flash <?= Fmt::e($f['type']) ?>"><?= Fmt::e($f['message']) ?></p><?php endforeach ?>
  <?= $content ?>
</main>
<script src="<?= View::asset('js/admin.js') ?>"></script>
</body>
</html>
