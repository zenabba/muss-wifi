<?php use App\Core\Fmt; use App\Core\View; use App\Payments\PaymentService; ?>
<main class="auth-box" style="max-width:1000px">
  <h1>Outils de test (APP_ENV=local)</h1>
  <p class="small">Paiements simulés : le résultat dépend des 2 derniers chiffres du numéro (00 refusé, 11 solde insuffisant, 22 sans réponse, 33 mauvais montant, autre : payé après 8 s). Vous pouvez aussi forcer un résultat ici. « ×2 » envoie deux callbacks pour vérifier qu’un seul ticket est créé.</p>
  <p><a href="<?= View::url('/') ?>" target="_blank">Ouvrir le portail</a> · <a href="<?= View::url('/login') ?>">Espace admin</a></p>
  <?php foreach ($result as $f): ?><p class="flash info"><?= Fmt::e($f['message']) ?></p><?php endforeach ?>
  <form method="post" action="<?= View::url('/dev/login-test') ?>" class="actions"><input type="hidden" name="_csrf" value="<?= $csrf ?>">
    <input name="code" placeholder="Code à tester (simule la réponse RADIUS)" style="max-width:340px"><button class="btn outline">Tester la connexion</button></form>
  <table style="margin-top:14px"><thead><tr><th>Date</th><th>Réf.</th><th>Numéro</th><th>Forfait</th><th>État</th><th>Ticket</th><th>Forcer</th></tr></thead><tbody>
  <?php foreach ($payments as $p): ?>
    <tr><td class="small"><?= Fmt::local($p['created_at'], 'H:i:s') ?></td><td class="mono small"><?= Fmt::e($p['reference']) ?></td><td><?= Fmt::e($p['phone']) ?></td>
      <td><?= Fmt::e($p['plan_name']) ?></td><td><?= PaymentService::statusLabel($p['status']) ?><?= $p['review_reason'] ? ' · ' . Fmt::e($p['review_reason']) : '' ?></td>
      <td class="mono small"><?= $p['ticket_id'] ? Fmt::code((string) \App\Core\Db::value('SELECT code FROM tickets WHERE id = ?', [$p['ticket_id']])) : '' ?></td>
      <td><?php foreach (['paid' => 'Payé', 'refused' => 'Refus', 'insufficient_funds' => 'Solde'] as $d => $l): ?>
        <form method="post" action="<?= View::url('/dev/payments/' . (int) $p['id']) ?>" class="inline"><input type="hidden" name="_csrf" value="<?= $csrf ?>"><input type="hidden" name="decision" value="<?= $d ?>"><button class="btn small outline"><?= $l ?></button></form>
      <?php endforeach ?>
        <form method="post" action="<?= View::url('/dev/payments/' . (int) $p['id']) ?>" class="inline"><input type="hidden" name="_csrf" value="<?= $csrf ?>"><input type="hidden" name="decision" value="paid"><input type="hidden" name="twice" value="1"><button class="btn small soft">Payé ×2</button></form></td></tr>
  <?php endforeach ?>
  </tbody></table>
  <h2>Derniers SMS (storage/logs/sms.log)</h2>
  <pre class="small" style="white-space:pre-wrap"><?= Fmt::e(implode('', $sms)) ?></pre>
</main>
