<?php
use App\Core\Fmt;
use App\Core\View;
/** @var array $site @var string $title @var array $whatsapp @var array $config */
$logo = is_file(BASE_PATH . '/public/assets/img/logo.png') ? View::asset('img/logo.png') : null;
$wa = $whatsapp[0] ?? null;
?><!DOCTYPE html>
<html lang="fr">
<head>
<meta charset="utf-8">
<meta name="viewport" content="width=device-width, initial-scale=1, viewport-fit=cover">
<meta name="theme-color" content="#023a24">
<title><?= Fmt::e($title) ?></title>
<link rel="stylesheet" href="<?= View::asset('css/portal.css') ?>">
</head>
<body>
<div id="app" class="portal">

  <!-- Écran 1 : Acheter / J'ai un code -->
  <section class="screen" data-screen="home">
    <header class="hero">
      <div class="logo"><?php if ($logo): ?><img src="<?= $logo ?>" alt="MUSS Digital"><?php else: ?><span>MUSS<small>Digital</small></span><?php endif ?></div>
      <h1><?= Fmt::e($title) ?></h1>
    </header>
    <div class="tabs" role="tablist">
      <button type="button" role="tab" data-tab="buy" class="active">Acheter</button>
      <button type="button" role="tab" data-tab="code">J’ai un code</button>
    </div>

    <div class="tab-panel" data-panel="buy">
      <p class="notice warn" data-late hidden></p>
      <div class="plans" data-plans></div>
      <p class="empty" data-no-sale hidden>L’achat en ligne sera bientôt disponible. Vous avez déjà un code ? Touchez « J’ai un code ».</p>
      <p class="empty" data-no-plans hidden>Aucun forfait n’est en vente pour le moment.</p>
      <button type="button" class="btn primary" data-go-pay disabled>Choisissez un forfait</button>
    </div>

    <div class="tab-panel" data-panel="code" hidden>
      <form class="card" data-login-form method="post">
        <label for="code">Votre code</label>
        <input id="code" name="code_display" autocomplete="one-time-code" autocapitalize="characters" spellcheck="false"
               placeholder="MUSS-XXXX-XXXX" inputmode="text" required>
        <p class="field-error" data-login-error hidden></p>
        <input type="hidden" name="auth_user">
        <input type="hidden" name="auth_pass">
        <input type="hidden" name="zone">
        <input type="hidden" name="redirurl">
        <input type="hidden" name="accept" value="Continue">
        <button type="submit" class="btn primary">Se connecter</button>
        <p class="hint" data-no-portal hidden>Connectez-vous d’abord au réseau Wi-Fi MUSS : la page de connexion s’ouvre alors toute seule.</p>
      </form>
      <details class="card forgot">
        <summary>Code oublié ?</summary>
        <p>Le code a été envoyé par SMS au numéro qui a payé. Sinon, contactez l’agence avec ce numéro : elle peut vous le renvoyer.</p>
      </details>
    </div>
  </section>

  <!-- Écran 2 : Paiement -->
  <section class="screen" data-screen="pay" hidden>
    <header class="bar"><button type="button" class="back" data-back aria-label="Retour">‹</button><h2>Paiement</h2></header>
    <div class="content">
      <div class="chosen"><div><small>Forfait choisi</small><strong data-plan-name></strong></div><strong data-plan-price></strong></div>
      <h3>Payer avec</h3>
      <div class="operators" data-operators></div>
      <label class="h3" for="phone" data-phone-label>Numéro</label>
      <div class="phone"><span>+237</span><input id="phone" type="tel" inputmode="numeric" autocomplete="tel-national" placeholder="6XX XX XX XX" maxlength="13"></div>
      <p class="field-error" data-pay-error hidden></p>
      <button type="button" class="btn primary" data-pay>Payer</button>
      <p class="hint">Vous validez le paiement sur votre téléphone. Ne donnez jamais votre code secret sur cette page.</p>
    </div>
  </section>

  <!-- Écran 3 : Attente de validation -->
  <section class="screen center" data-screen="wait" hidden>
    <div class="content">
      <div class="spinner" aria-hidden="true"></div>
      <h2>Validez le paiement sur votre téléphone</h2>
      <p>Une demande de <strong data-wait-amount></strong> a été envoyée au <strong data-wait-phone></strong>. Tapez votre code secret Mobile Money sur votre téléphone.</p>
      <p class="timer" data-timer>5:00</p>
      <p class="hint" data-wait-hint>Pas de demande reçue ? Ouvrez le menu Mobile Money de votre téléphone pour voir les paiements en attente.</p>
      <button type="button" class="btn ghost" data-cancel>Annuler</button>
    </div>
  </section>

  <!-- Écran 4 : Paiement échoué -->
  <section class="screen center" data-screen="failed" hidden>
    <div class="content">
      <div class="status-icon fail" aria-hidden="true">!</div>
      <h2>Paiement non effectué</h2>
      <p data-fail-message></p>
      <p class="hint">Aucun montant n’a été retiré pour ce paiement.</p>
      <button type="button" class="btn primary" data-retry>Réessayer</button>
      <button type="button" class="btn ghost" data-home>Retour aux forfaits</button>
    </div>
  </section>

  <!-- Écran 4 bis : paiement reçu, ticket en cours -->
  <section class="screen center" data-screen="processing" hidden>
    <div class="content">
      <div class="spinner" aria-hidden="true"></div>
      <h2>Paiement reçu</h2>
      <p data-processing-message></p>
    </div>
  </section>

  <!-- Écran 5 : Paiement reçu -->
  <section class="screen dark" data-screen="success" hidden>
    <div class="content">
      <div class="success-head"><div class="status-icon ok" aria-hidden="true">✓</div>
        <div><h2>Paiement reçu</h2><p>Ticket envoyé par SMS au numéro qui a payé.</p></div></div>
      <div class="ticket">
        <div class="ticket-top"><span class="logo small">MUSS<small>Digital</small></span><strong>Ticket Wi-Fi</strong></div>
        <div class="ticket-code"><small>Votre code</small><output data-ticket-code></output>
          <button type="button" class="btn outline small" data-copy>Copier le code</button></div>
        <dl class="ticket-meta">
          <div><dt>Forfait</dt><dd data-ticket-plan></dd></div>
          <div><dt>Appareil</dt><dd data-ticket-devices></dd></div>
          <div class="wide"><dt>Validité</dt><dd data-ticket-validity></dd></div>
        </dl>
      </div>
      <button type="button" class="btn primary" data-enter-code>Entrer mon code</button>
      <p class="hint light">Tapez ce code dans « J’ai un code » pour vous connecter. Gardez-le pour revenir si vous perdez le réseau.</p>
    </div>
  </section>

  <footer class="help">
    <?php if ($wa): ?>Aide : <a href="https://wa.me/<?= Fmt::e(preg_replace('/\D/', '', $wa)) ?>" rel="noopener"><?= Fmt::e(implode(' / ', $whatsapp)) ?></a> (WhatsApp)<?php endif ?>
    <?php if ($config['closed']): ?><br>Le Wi-Fi est ouvert de <?= Fmt::e($config['closed'][0]) ?> à <?= Fmt::e($config['closed'][1]) ?>.<?php endif ?>
  </footer>
</div>
<script>window.MUSS = <?= json_encode($config, JSON_HEX_TAG | JSON_HEX_AMP | JSON_HEX_APOS | JSON_HEX_QUOT | JSON_UNESCAPED_UNICODE) ?>;</script>
<script src="<?= View::asset('js/portal.js') ?>"></script>
</body>
</html>
