<?php use App\Core\Fmt; ?>
<main class="auth-box" style="max-width:340px;text-align:center">
  <div class="brand" style="justify-content:space-between"><span class="logo-badge">MUSS<small>Digital</small></span><strong>Ticket Wi-Fi</strong></div>
  <p class="muted">Votre code</p>
  <p class="mono" style="font-size:26px;font-weight:900;margin:0 0 14px"><?= Fmt::code($t['code']) ?></p>
  <p><strong><?= Fmt::e($plan['name'] ?? '') ?></strong> · <?= (int) $t['devices'] ?> appareil(s) à la fois</p>
  <p class="small"><?= Fmt::e($validity) ?></p>
  <p class="small muted">Connectez-vous au Wi-Fi <?= Fmt::e($site['name']) ?>, puis tapez ce code dans « J’ai un code ».</p>
  <button class="btn primary no-print" onclick="window.print()">Imprimer</button>
</main>
