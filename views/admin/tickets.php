<?php
use App\Core\Fmt;
use App\Core\Session;
use App\Core\View;
use App\Payments\PaymentService;
$csrf = Session::csrfToken();
$pillColor = ['active' => 'green', 'unused' => 'amber', 'expired' => '', 'exhausted' => '', 'suspended' => 'red', 'refunded' => 'red', 'archived' => ''];
?>
<div class="page-head"><div><h1>Tickets</h1>
  <p>Les clients paient sur le portail et reçoivent leur ticket tout de suite. Chaque ticket est lié au numéro qui a payé. Les tickets illimités et les accès du personnel sont créés par le SuperAdmin.</p></div></div>

<div class="grid side">
  <div>
    <div class="card dark">
      <h2>Retrouver un ticket oublié</h2>
      <p class="small" style="color:#c9e8da">Demandez au client le numéro Orange Money ou MTN avec lequel il a payé. Le SMS part toujours vers ce numéro.</p>
      <form method="get" action="<?= View::url('/admin/tickets') ?>" class="actions" style="flex-wrap:nowrap">
        <input name="phone" type="tel" inputmode="numeric" placeholder="6XX XX XX XX" value="<?= Fmt::e($phoneInput) ?>" required>
        <button class="btn soft">Chercher</button>
      </form>
      <?php if ($searchError): ?><p class="flash error" style="margin-top:10px"><?= Fmt::e($searchError) ?></p><?php endif ?>
      <?php if ($found !== null): ?>
        <p class="small" style="margin:12px 0 8px"><?= count($found) ?> ticket(s) payé(s) avec ce numéro</p>
        <?php foreach ($found as $t): $u = $t['usage']; ?>
          <div class="ticket-result">
            <div class="actions" style="justify-content:space-between"><strong class="mono"><?= Fmt::code($t['code']) ?></strong><span class="pill <?= $pillColor[$u['state']] ?? '' ?>"><?= $u['label'] ?></span></div>
            <small class="muted"><?= Fmt::e($t['plan_name']) ?> · payé par <?= Fmt::operator($t['operator']) ?> · <?= Fmt::local($t['paid_at'] ?? $t['issued_at']) ?></small>
            <?php if (in_array($u['state'], ['active', 'unused'], true)): ?>
            <div class="grid c2e" style="margin-top:8px">
              <form method="post" action="<?= View::url('/admin/tickets/' . (int) $t['id'] . '/resend') ?>"><input type="hidden" name="_csrf" value="<?= $csrf ?>"><button class="btn primary small wide">Renvoyer par SMS</button></form>
              <a class="btn outline small" target="_blank" href="<?= View::url('/admin/tickets/' . (int) $t['id'] . '/print') ?>">Imprimer</a>
            </div>
            <?php endif ?>
            <?php if ($u['state'] === 'unused'): ?>
            <details style="margin-top:6px"><summary class="small">Demander un remboursement</summary>
              <form method="post" action="<?= View::url('/admin/tickets/' . (int) $t['id'] . '/refund-request') ?>" class="form" style="margin-top:6px">
                <input type="hidden" name="_csrf" value="<?= $csrf ?>"><input name="reason" placeholder="Motif" required>
                <button class="btn small outline" style="margin-top:6px">Envoyer au SuperAdmin</button></form></details>
            <?php endif ?>
          </div>
        <?php endforeach ?>
      <?php endif ?>
    </div>

    <div class="card" style="margin-top:16px">
      <h2>Tickets imprimés <span class="pill"><?= $printEnabled ? 'Activé' : '🔒 Bloqué' ?></span></h2>
      <p class="small muted">La création de tickets à imprimer pour la vente au comptoir est prévue en V2. Seul le SuperAdmin pourra la débloquer.</p>
      <button class="btn soft wide" disabled>Générer des tickets</button>
    </div>
  </div>

  <div class="card">
    <h2><span>Tickets vendus<?php if ($pending): ?><br><small class="status-pending small"><?= count($pending) ?> paiement(s) en cours de validation</small><?php endif ?></span>
      <nav class="filters">
        <?php foreach (['all' => 'Tous', 'pending' => 'En attente', 'unused' => 'Non utilisé', 'active' => 'Actif', 'expired' => 'Expiré'] as $k => $l): ?>
          <a href="<?= View::url('/admin/tickets?filter=' . $k) ?>" class="<?= $filter === $k ? 'active' : '' ?>"><?= $l ?></a>
        <?php endforeach ?>
      </nav></h2>
    <div class="table-wrap"><table>
      <thead><tr><th>Code</th><th>Téléphone</th><th>Forfait</th><th>Paiement</th><th>Ticket</th><th>Temps restant</th></tr></thead>
      <tbody>
      <?php foreach ($pending as $p): ?>
        <tr><td>—</td><td><?= Fmt::maskPhone($p['phone']) ?></td><td><?= Fmt::e($p['plan_name']) ?></td>
          <td><span class="status-pending">En cours de validation</span><small><?= Fmt::operator($p['operator']) ?></small></td><td><span class="pill">En attente</span></td><td></td></tr>
      <?php endforeach ?>
      <?php foreach ($rows as $t): $u = $t['usage']; ?>
        <tr><td class="mono"><?= Fmt::code($t['code']) ?></td><td><?= Fmt::maskPhone($t['phone']) ?></td><td><?= Fmt::e($t['plan_name']) ?></td>
          <td><span class="status-paid"><?= Fmt::e(PaymentService::statusLabel($t['pay_status'] ?? 'paid')) ?></span><small><?= Fmt::operator($t['operator']) ?></small></td>
          <td><span class="pill <?= $pillColor[$u['state']] ?? '' ?>"><?= $u['label'] ?></span></td>
          <td class="nowrap"><?= in_array($u['state'], ['active', 'unused'], true) ? Fmt::duration($u['remaining_seconds']) : '—' ?></td></tr>
      <?php endforeach ?>
      <?php if (!$pending && !$rows): ?><tr><td colspan="6" class="muted">Aucun ticket.</td></tr><?php endif ?>
      </tbody>
    </table></div>
  </div>
</div>
