<?php
use App\Core\Fmt;
use App\Core\Session;
use App\Core\View;
use App\Payments\PaymentService;
use App\Sms\SmsService;
$csrf = Session::csrfToken();
?>
<div class="page-head"><div><h1>Paiement <?= Fmt::e($p['reference']) ?></h1><p><?= Fmt::e($p['site_name']) ?> · <?= Fmt::local($p['created_at']) ?></p></div>
  <a class="btn outline" href="<?= View::url('/super/payments') ?>">Retour</a></div>
<div class="grid c2e">
  <div class="card">
    <h2>Détail</h2>
    <table><tbody>
      <tr><th>Numéro</th><td><?= Fmt::phone($p['phone']) ?></td></tr>
      <tr><th>Opérateur</th><td><?= Fmt::operator($p['operator']) ?> · <span class="mono small"><?= Fmt::e($p['operator_reference'] ?? '—') ?></span></td></tr>
      <tr><th>Forfait</th><td><?= Fmt::e($p['plan_name']) ?></td></tr>
      <tr><th>Montant</th><td><?= Fmt::money($p['amount']) ?><?= $p['confirmed_amount'] !== null ? ' · confirmé : ' . Fmt::money($p['confirmed_amount']) : '' ?></td></tr>
      <tr><th>État</th><td><?= PaymentService::statusLabel($p['status']) ?><?= $p['failure_reason'] ? ' (' . Fmt::e($p['failure_reason']) . ')' : '' ?></td></tr>
      <tr><th>À vérifier</th><td><?= $p['review_reason'] ? Fmt::e(PaymentService::reviewLabel($p['review_reason'])) . ($p['reviewed_at'] ? ' · classé le ' . Fmt::local($p['reviewed_at']) : '') : '—' ?></td></tr>
      <tr><th>Ticket</th><td class="mono"><?= $ticket ? Fmt::code($ticket['code']) . ' · ' . Fmt::e($ticket['status']) : '—' ?></td></tr>
      <tr><th>Relances</th><td><?= (int) $p['check_count'] ?> · dernière : <?= Fmt::local($p['last_checked_at']) ?></td></tr>
    </tbody></table>
    <?php if ($refund): ?><p class="flash info" style="margin-top:12px">Remboursement : <?= Fmt::e($refund['decision']) ?> — <?= Fmt::e($refund['request_reason']) ?><?= $refund['decision_reason'] ? ' · décision : ' . Fmt::e($refund['decision_reason']) : '' ?></p><?php endif ?>
    <h2 style="margin-top:16px">SMS</h2>
    <?php if (!$sms): ?><p class="muted">Aucun SMS.</p><?php endif ?>
    <?php foreach ($sms as $m): ?><p class="small"><?= Fmt::local($m['created_at']) ?> · <?= SmsService::statusLabel($m['status']) ?> (<?= (int) $m['attempts'] ?> essai(s)) · <?= Fmt::e($m['body']) ?></p><?php endforeach ?>
  </div>
  <div class="card">
    <h2>Échanges avec l’opérateur (litiges)</h2>
    <?php foreach ($events as $e): ?>
      <details class="rule"><summary class="small"><strong><?= $e['direction'] === 'in' ? '← reçu' : '→ envoyé' ?></strong> · <?= Fmt::e($e['kind']) ?> · HTTP <?= Fmt::e($e['http_status'] ?? '—') ?> · <?= Fmt::local($e['created_at'], 'd/m H:i:s') ?></summary>
        <pre class="small" style="white-space:pre-wrap;background:var(--green-50);padding:8px;border-radius:8px"><?= Fmt::e($e['request_body']) ?></pre>
        <pre class="small" style="white-space:pre-wrap;background:var(--green-50);padding:8px;border-radius:8px"><?= Fmt::e($e['response_body']) ?></pre></details>
    <?php endforeach ?>
  </div>
</div>
