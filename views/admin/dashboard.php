<?php
use App\Core\Auth;
use App\Core\Fmt;
use App\Core\Session;
use App\Core\View;
$csrf = Session::csrfToken();
$max = max(1, ...array_map(static fn($p) => (int) $p['n'], $byPlan ?: [['n' => 1]]));
?>
<div class="page-head" data-live="<?= View::url('/admin/live') ?>">
  <div><h1>Tableau de bord</h1><p>Aujourd’hui, <?= Fmt::nowLocal('d/m/Y') ?> · mis à jour toutes les 30 s</p></div>
</div>

<?php foreach ($alerts as $a): ?><div class="banner"><strong><?= Fmt::e($a['message']) ?></strong><span class="small"><?= Fmt::local($a['created_at']) ?></span></div><?php endforeach ?>

<div class="grid k4">
  <div class="card kpi dark"><small>Connectés maintenant</small><strong data-live-value="online"><?= (int) $online ?></strong></div>
  <div class="card kpi"><small>Ventes du jour</small><strong data-live-value="sales"><?= Auth::can('view_sales') ? Fmt::money($sales['amount']) : '—' ?></strong></div>
  <div class="card kpi"><small>Tickets vendus aujourd’hui</small><strong data-live-value="tickets"><?= (int) $sales['n'] ?></strong></div>
  <div class="card kpi"><small>Bande passante utilisée</small><strong><?= $bandwidth !== null ? Fmt::bps((int) $bandwidth) : '—' ?></strong></div>
</div>

<div class="grid c2" style="margin-top:16px">
  <div class="card">
    <h2>Utilisateurs connectés sur 24 h</h2>
    <?php if (count($curve) < 2): ?>
      <p class="muted">La courbe apparaît après quelques passages de la tâche « Statistiques » (toutes les 15 min).</p>
    <?php else:
      $w = 600; $h = 160; $n = count($curve); $peak = max(1, ...array_map(static fn($c) => (int) $c['online_count'], $curve));
      $pts = [];
      foreach ($curve as $i => $c) { $pts[] = round($i * $w / ($n - 1), 1) . ',' . round($h - ((int) $c['online_count'] / $peak) * ($h - 10), 1); }
    ?>
      <svg class="chart" viewBox="0 0 <?= $w ?> <?= $h ?>" preserveAspectRatio="none" role="img" aria-label="Connectés sur 24 heures, maximum <?= $peak ?>">
        <polygon points="0,<?= $h ?> <?= implode(' ', $pts) ?> <?= $w ?>,<?= $h ?>" fill="#c9e8da"/>
        <polyline points="<?= implode(' ', $pts) ?>" fill="none" stroke="#00834f" stroke-width="2.5" vector-effect="non-scaling-stroke"/>
      </svg>
      <div class="actions small muted" style="justify-content:space-between"><span><?= Fmt::local($curve[0]['taken_at'], 'H\h') ?></span><span>max <?= $peak ?></span><span>Maintenant</span></div>
    <?php endif ?>
  </div>
  <div class="card">
    <h2>Ventes par forfait</h2>
    <?php if (!$byPlan): ?><p class="muted">Aucune vente aujourd’hui.</p><?php endif ?>
    <?php foreach ($byPlan as $p): ?>
      <div class="bar-row"><div><span><?= Fmt::e($p['name']) ?></span><strong><?= (int) $p['n'] ?></strong></div>
        <div class="bar"><span style="width:<?= round(100 * $p['n'] / $max) ?>%"></span></div></div>
    <?php endforeach ?>
  </div>
</div>

<div class="card" style="margin-top:16px">
  <h2>Sessions actives <a href="<?= View::url('/admin/sessions') ?>" class="small">Tout voir et contrôler</a></h2>
  <div class="table-wrap"><table>
    <thead><tr><th>Appareil</th><th>Ticket</th><th>Forfait</th><th>Temps restant</th><th></th></tr></thead>
    <tbody>
    <?php if (!$sessions): ?><tr><td colspan="5" class="muted">Aucun appareil connecté.</td></tr><?php endif ?>
    <?php foreach ($sessions as $s): ?>
      <tr>
        <td><strong><?= Fmt::e($s['ip'] ?: 'Appareil') ?></strong><small><?= Fmt::e($s['mac']) ?></small></td>
        <td class="mono"><?= Fmt::code($s['username']) ?></td>
        <td><?= Fmt::e($s['plan_name'] ?? ($s['type'] === 'unlimited' ? 'Illimité' : ($s['type'] === 'staff' ? 'Personnel' : '—'))) ?></td>
        <td><strong><?= Fmt::duration($s['remaining']) ?></strong></td>
        <td class="right"><?php if (Auth::can('disconnect')): ?>
          <form method="post" action="<?= View::url('/admin/sessions/' . (int) $s['radacctid'] . '/disconnect') ?>" class="inline" data-confirm="Déconnecter cet appareil ? Le ticket reste valable.">
            <input type="hidden" name="_csrf" value="<?= $csrf ?>"><button class="btn small danger-outline">Déconnecter</button></form>
        <?php endif ?></td>
      </tr>
    <?php endforeach ?>
    </tbody>
  </table></div>
</div>
