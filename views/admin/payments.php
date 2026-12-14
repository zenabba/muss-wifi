<?php
use App\Core\Fmt;
use App\Core\Request;
use App\Core\View;
use App\Payments\PaymentService;
use App\Sms\SmsService;
$statusClass = ['paid' => 'status-paid', 'pending' => 'status-pending', 'initiated' => 'status-pending', 'to_verify' => 'status-pending'];
$detailBase = $detailBase ?? null;
?>
<div class="page-head">
  <div><h1><?= Fmt::e($heading ?? 'Ventes et paiements') ?></h1><p>Ventes comptées sur les paiements « Payé » seulement.</p></div>
  <?php if (!empty($csvUrl)): ?><a class="btn outline" href="<?= View::url($csvUrl) ?>">Exporter en CSV</a><?php endif ?>
</div>

<form class="card actions" method="get" style="margin-bottom:16px;align-items:flex-end">
  <label class="f">Du<input type="date" name="from" value="<?= Fmt::e($from) ?>"></label>
  <label class="f">Au<input type="date" name="to" value="<?= Fmt::e($to) ?>"></label>
  <label class="f">Opérateur<select name="operator"><option value="">Tous</option>
    <?php foreach (['orange' => 'Orange Money', 'mtn' => 'MTN MoMo'] as $k => $l): ?><option value="<?= $k ?>" <?= Request::str('operator') === $k ? 'selected' : '' ?>><?= $l ?></option><?php endforeach ?></select></label>
  <label class="f">État<select name="status"><option value="">Tous</option>
    <?php foreach (['paid', 'pending', 'failed', 'expired', 'to_verify', 'refunded'] as $s): ?><option value="<?= $s ?>" <?= Request::str('status') === $s ? 'selected' : '' ?>><?= PaymentService::statusLabel($s) ?></option><?php endforeach ?></select></label>
  <button class="btn primary" style="margin-bottom:12px">Filtrer</button>
</form>

<div class="grid k4" style="margin-bottom:16px">
  <div class="card kpi dark"><small>Total encaissé</small><strong><?= Fmt::money($totals['paid']) ?></strong></div>
  <div class="card kpi"><small>Paiements réussis</small><strong><?= (int) $totals['n'] ?></strong></div>
  <div class="card kpi"><small>Orange Money</small><strong><?= Fmt::money($totals['orange']) ?></strong></div>
  <div class="card kpi"><small>MTN MoMo</small><strong><?= Fmt::money($totals['mtn']) ?></strong></div>
</div>

<div class="card"><div class="table-wrap"><table>
  <thead><tr><th>Date</th><?php if ($showSite): ?><th>Site</th><?php endif ?><th>Numéro</th><th>Opérateur</th><th>Référence opérateur</th><th>Forfait</th><th class="right">Montant</th><th>État</th><th>Ticket</th><th>SMS</th></tr></thead>
  <tbody>
  <?php if (!$rows): ?><tr><td colspan="10" class="muted">Aucun paiement sur cette période.</td></tr><?php endif ?>
  <?php foreach ($rows as $r): ?>
    <tr>
      <td class="nowrap"><?= $detailBase ? '<a href="' . View::url($detailBase . (int) $r['id']) . '">' . Fmt::local($r['created_at']) . '</a>' : Fmt::local($r['created_at']) ?></td>
      <?php if ($showSite): ?><td><?= Fmt::e($r['site_name']) ?></td><?php endif ?>
      <td class="nowrap"><?= Fmt::maskPhone($r['phone']) ?></td>
      <td><?= Fmt::operator($r['operator']) ?></td>
      <td class="mono small"><?= Fmt::e($r['operator_reference'] ?? '—') ?></td>
      <td><?= Fmt::e($r['plan_name']) ?></td>
      <td class="right nowrap"><?= Fmt::money($r['amount']) ?></td>
      <td><span class="<?= $statusClass[$r['status']] ?? 'status-failed' ?>"><?= PaymentService::statusLabel($r['status']) ?></span>
        <?php if ($r['failure_reason']): ?><small><?= Fmt::e(\App\Payments\FailureReason::MESSAGES[$r['failure_reason']] ?? '') ?></small><?php endif ?></td>
      <td class="mono small"><?= $r['ticket_code'] ? Fmt::code($r['ticket_code']) : '—' ?></td>
      <td class="small"><?= SmsService::statusLabel($r['sms_status']) ?></td>
    </tr>
  <?php endforeach ?>
  </tbody>
</table></div></div>
