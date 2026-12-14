<?php use App\Core\Fmt; use App\Core\Session; ?>
<main class="auth-box">
  <div class="brand"><span class="logo-badge">MUSS<small>Digital</small></span><h1>Double authentification</h1></div>
  <?php foreach ($errors as $f): ?><p class="flash <?= Fmt::e($f['type']) ?>"><?= Fmt::e($f['message']) ?></p><?php endforeach ?>
  <?php if ($setup): ?>
    <p>Première connexion : installez une application d’authentification (Google Authenticator, Microsoft Authenticator, Aegis…), ajoutez un compte avec cette clé, puis tapez le code à 6 chiffres affiché.</p>
    <p class="secret"><?= Fmt::e(trim(chunk_split($secret, 4, ' '))) ?></p>
    <p class="muted small">Ou ouvrez ce lien sur le téléphone : <a href="<?= Fmt::e($uri) ?>">ajouter à l’application</a></p>
  <?php else: ?>
    <p>Tapez le code à 6 chiffres de votre application d’authentification.</p>
  <?php endif ?>
  <form method="post" class="form">
    <input type="hidden" name="_csrf" value="<?= Session::csrfToken() ?>">
    <label>Code <input name="code" inputmode="numeric" autocomplete="one-time-code" pattern="[0-9 ]{6,7}" required autofocus></label>
    <button class="btn primary wide">Valider</button>
  </form>
  <form method="post" action="<?= \App\Core\View::url('/logout') ?>"><input type="hidden" name="_csrf" value="<?= Session::csrfToken() ?>"><button class="link">Annuler</button></form>
</main>
