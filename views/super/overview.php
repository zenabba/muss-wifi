<?php
use App\Core\Fmt;
use App\Core\Session;
use App\Core\View;
use App\Domain\Cron;
use App\Payments\PaymentService;
$csrf = Session::csrfToken();
$splitTotal = max(1, array_sum(array_column($split, 'amount')));
?>
<div class="page-head">
  <div><h1>Vue globale</h1><p>Tous les sites, routeurs et ventes · <?= Fmt::nowLocal('m/Y') ?></p></div>
  <a class="btn primary" href="<?= View::url('/super/sites?id=new') ?>">Ajouter un site</a>
</div>

<?php if ($simulated): ?>
  <div class="banner warn"><span><strong>Paiements simulés actifs</strong> pour <?= Fmt::e(implode(' et ', array_map([Fmt::class, 'operator'], $simulated))) ?> : aucun argent réel n’est encaissé. Branchez les opérateurs dans le .env avant la mise en service.</span></div>
<?php endif ?>
<?php foreach ($alerts as $a): ?>
  <div class="banner"><span><strong><?= $a['kind'] === 'router_offline' ? 'Routeur hors ligne' : 'Alerte' ?></strong> <?= Fmt::e($a['message']) ?> <small>(<?= Fmt::local($a['created_at']) ?>)</small></span>
    <form method="post" action="<?= View::url('/super/alerts/' . (int) $a['id'] . '/resolve') ?>"><input type="hidden" name="_csrf" value="<?= $csrf ?>"><button class="link">Masquer</button></form></div>
<?php endforeach ?>

<div class="grid k4">
  <div class="card kpi dark"><small>Connectés en ce moment</small><strong><?= (int) $online ?></strong></div>
  <div class="card kpi"><small>Sites en ligne</small><strong><?= count(array_filter($sites, static fn($s) => $s['is_online'])) ?> / <?= count($sites) ?></strong></div>
  <div class="card kpi"><small>Ventes du mois</small><strong><?= Fmt::money($monthSales['amount']) ?></strong></div>
  <div class="card kpi"><small>Tickets vendus ce mois</small><strong><?= (int) $monthSales['n'] ?></strong></div>
</div>

<div class="card" style="margin-top:16px">
  <h2>Sites et routeurs</h2>
  <div class="table-wrap"><table>
    <thead><tr><th>Site</th><th>Routeur</th><th>Connectés</th><th>Ventes du jour</th><th>Admin</th></tr></thead>
    <tbody>
    <?php if (!$sites): ?><tr><td colspan="5" class="muted">Aucun site. <a href="<?= View::url('/super/sites?id=new') ?>">Ajouter le premier site</a>.</td></tr><?php endif ?>
    <?php foreach ($sites as $s): ?>
      <tr><td><a href="<?= View::url('/super/sites?id=' . (int) $s['id']) ?>"><strong><?= Fmt::e($s['name']) ?></strong></a><small><?= Fmt::e($s['city']) ?></small></td>
        <td><span class="pill <?= $s['is_online'] ? 'green' : 'red' ?>"><?= $s['is_online'] ? 'En ligne' : 'Hors ligne' ?></span></td>
        <td><?= (int) $s['online_count'] ?></td><td><?= Fmt::money($s['sales_today']) ?></td><td><?= Fmt::e($s['admins'] ?: '—') ?></td></tr>
    <?php endforeach ?>
    </tbody>
  </table></div>
</div>

<div class="grid c2e" style="margin-top:16px">
  <div class="card">
    <h2>Paiements du mois</h2>
    <?php if (!$split): ?><p class="muted">Aucun paiement ce mois-ci.</p><?php endif ?>
    <?php foreach ($split as $row): ?>
      <div class="bar-row"><div><span><?= Fmt::operator($row['operator']) ?></span><strong><?= round(100 * $row['amount'] / $splitTotal) ?> % · <?= Fmt::money($row['amount']) ?></strong></div>
        <div class="bar"><span style="width:<?= round(100 * $row['amount'] / $splitTotal) ?>%"></span></div></div>
    <?php endforeach ?>
    <h2 style="margin-top:18px">Tâches automatiques</h2>
    <table><tbody>
      <?php $runs = array_column($crons, null, 'task'); foreach (Cron::TASKS as $task => [$period, , $label]): $r = $runs[$task] ?? null; ?>
        <tr><td><?= Fmt::e($label) ?><small>toutes les <?= $period ?> min</small></td>
          <td><span class="pill <?= !$r ? 'red' : ($r['last_status'] === 'ok' ? 'green' : ($r['last_status'] === 'error' ? 'red' : 'amber')) ?>"><?= !$r ? 'Jamais lancée' : Fmt::e($r['last_status']) ?></span></td>
          <td class="small muted"><?= $r ? Fmt::local($r['last_finished_at'], 'd/m H:i') : '' ?></td></tr>
      <?php endforeach ?>
    </tbody></table>
    <p class="small muted">Solde SMS : <?= $smsBalance === null ? 'inconnu (fournisseur non branché)' : (int) $smsBalance ?></p>
  </div>

  <div class="card">
    <h2>Paiements à vérifier</h2>
    <?php if (!$review): ?><p class="muted">Rien à vérifier.</p><?php endif ?>
    <?php foreach ($review as $p): ?>
      <div class="check" style="align-items:flex-start">
        <span><?= Fmt::e(PaymentService::reviewLabel($p['review_reason'])) ?>
          <small><?= Fmt::e($p['site_name']) ?> · <?= Fmt::local($p['updated_at']) ?> · <?= Fmt::money($p['amount']) ?><?= $p['confirmed_amount'] !== null && (int) $p['confirmed_amount'] !== (int) $p['amount'] ? ' (confirmé : ' . Fmt::money($p['confirmed_amount']) . ')' : '' ?> · <a href="<?= View::url('/super/payments/' . (int) $p['id']) ?>">détail</a></small></span>
        <span class="actions">
          <?php if ($p['review_reason'] === 'refund_request' && $p['refund_id']): ?>
            <a class="btn small outline" href="<?= View::url('/super/refunds/' . (int) $p['refund_id']) ?>">Examiner</a>
          <?php elseif (in_array($p['review_reason'], ['ticket_not_created', 'amount_mismatch'], true) && !$p['ticket_id']): ?>
            <form method="post" action="<?= View::url('/super/payments/' . (int) $p['id'] . '/create-ticket') ?>" data-confirm="Créer le ticket de ce paiement et l’envoyer par SMS ?"><input type="hidden" name="_csrf" value="<?= $csrf ?>"><button class="btn small outline">Créer le ticket</button></form>
          <?php elseif (in_array($p['status'], ['initiated', 'pending'], true)): ?>
            <form method="post" action="<?= View::url('/super/payments/' . (int) $p['id'] . '/verify') ?>"><input type="hidden" name="_csrf" value="<?= $csrf ?>"><button class="btn small outline">Vérifier</button></form>
          <?php endif ?>
          <details><summary class="small">Classer</summary>
            <form method="post" action="<?= View::url('/super/payments/' . (int) $p['id'] . '/dismiss') ?>" class="form"><input type="hidden" name="_csrf" value="<?= $csrf ?>">
              <input name="note" placeholder="Ce qui a été fait" required><button class="btn small soft" style="margin-top:4px">Classer</button></form></details>
        </span>
      </div>
    <?php endforeach ?>
  </div>
</div>
