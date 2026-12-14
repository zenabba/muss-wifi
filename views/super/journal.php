<?php
use App\Core\Fmt;
use App\Core\View;
$cats = ['' => 'Tout', 'Admins' => 'Admins', 'Tickets' => 'Tickets', 'Forfaits' => 'Forfaits', 'Clients' => 'Clients', 'Connexion' => 'Connexion', 'Paiements' => 'Paiements', 'Réglages' => 'Réglages', 'Système' => 'Système'];
?>
<div class="page-head"><div><h1>Journal d’activité</h1><p>Toute action d’un admin ou du SuperAdmin. Les lignes ne sont jamais modifiées ni supprimées.</p></div></div>
<div class="card">
  <h2><nav class="filters"><?php foreach ($cats as $k => $l): ?><a class="<?= $category === $k ? 'active' : '' ?>" href="<?= View::url('/super/journal?' . http_build_query(['category' => $k, 'q' => $q])) ?>"><?= $l ?></a><?php endforeach ?></nav>
    <form method="get" class="actions" style="flex-wrap:nowrap"><input type="hidden" name="category" value="<?= Fmt::e($category) ?>"><input name="q" value="<?= Fmt::e($q) ?>" placeholder="Rechercher (code, nom…)"><button class="btn soft small">OK</button></form></h2>
  <div class="table-wrap"><table>
    <thead><tr><th>Date</th><th>Auteur</th><th>Catégorie</th><th>Action</th><th>Site</th></tr></thead>
    <tbody>
    <?php if (!$rows): ?><tr><td colspan="5" class="muted">Aucune entrée.</td></tr><?php endif ?>
    <?php foreach ($rows as $l): ?>
      <tr><td class="small muted nowrap"><?= Fmt::local($l['created_at'], 'd/m/Y H:i:s') ?></td><td><strong><?= Fmt::e($l['actor_label']) ?></strong></td>
        <td><span class="pill"><?= Fmt::e($l['category']) ?></span></td><td><?= Fmt::e($l['action']) ?></td><td class="small"><?= Fmt::e($l['site_name'] ?? '—') ?></td></tr>
    <?php endforeach ?>
    </tbody>
  </table></div>
</div>
