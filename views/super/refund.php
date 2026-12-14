<?php
use App\Core\Fmt;
use App\Core\Session;
use App\Core\View;
$csrf = Session::csrfToken();
$used = $usage && $usage['first_login'] !== null;
?>
<div class="page-head"><div><h1>Examiner un remboursement</h1><p><?= Fmt::e($p['site_name']) ?> · demandé par <?= Fmt::e($r['requester'] ?? '—') ?> le <?= Fmt::local($r['created_at']) ?></p></div></div>
<div class="grid c2e">
  <div class="card">
    <h2>Paiement</h2>
    <table><tbody>
      <tr><th>Référence</th><td class="mono"><?= Fmt::e($p['reference']) ?> · <?= Fmt::e($p['operator_reference'] ?? '') ?></td></tr>
      <tr><th>Numéro</th><td><?= Fmt::phone($p['phone']) ?> (<?= Fmt::operator($p['operator']) ?>)</td></tr>
      <tr><th>Forfait / montant</th><td><?= Fmt::e($p['plan_name']) ?> · <?= Fmt::money($p['amount']) ?></td></tr>
      <tr><th>Payé le</th><td><?= Fmt::local($p['paid_at']) ?></td></tr>
      <tr><th>Motif de la demande</th><td><?= Fmt::e($r['request_reason']) ?></td></tr>
    </tbody></table>
  </div>
  <div class="card">
    <h2>Ticket <?= $t ? '<span class="mono">' . Fmt::code($t['code']) . '</span>' : '' ?></h2>
    <?php if ($t): ?>
      <p><span class="pill <?= $used ? 'red' : 'green' ?>"><?= $used ? 'Déjà utilisé' : 'Jamais utilisé' ?></span></p>
      <p>Temps consommé : <strong><?= Fmt::duration($usage['used_seconds']) ?></strong><?= $usage['first_login'] ? ' · 1re connexion le ' . Fmt::local($usage['first_login']) : '' ?></p>
      <?php if ($used && $onlyUnused): ?><p class="flash error">Règle active : seuls les tickets jamais utilisés sont remboursables (modifiable dans « Règles et réglages »).</p><?php endif ?>
    <?php endif ?>
    <?php if ($r['decision'] === 'pending'): ?>
      <form method="post" action="<?= View::url('/super/refunds/' . (int) $r['id']) ?>" class="form" data-confirm="Confirmer la décision ?">
        <input type="hidden" name="_csrf" value="<?= $csrf ?>">
        <label>Motif de la décision (obligatoire)<textarea name="reason" required></textarea></label>
        <div class="actions"><button class="btn primary" name="decision" value="accepted">Accepter</button><button class="btn danger-outline" name="decision" value="refused">Refuser</button></div>
        <p class="small muted">Accepter désactive le ticket, coupe ses sessions et passe le paiement en « Remboursé ». Le remboursement lui-même se fait chez l’opérateur (hors plateforme en V1).</p>
      </form>
    <?php else: ?>
      <p class="flash info">Décision : <?= Fmt::e($r['decision']) ?> — <?= Fmt::e($r['decision_reason']) ?></p>
    <?php endif ?>
  </div>
</div>
