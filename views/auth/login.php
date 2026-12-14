<?php use App\Core\Fmt; use App\Core\Session; ?>
<main class="auth-box">
  <div class="brand"><span class="logo-badge">MUSS<small>Digital</small></span><h1>Espace admin</h1></div>
  <?php foreach ($error as $f): ?><p class="flash <?= Fmt::e($f['type']) ?>"><?= Fmt::e($f['message']) ?></p><?php endforeach ?>
  <form method="post" class="form">
    <input type="hidden" name="_csrf" value="<?= Session::csrfToken() ?>">
    <label>E-mail <input type="email" name="email" required autocomplete="username" autofocus></label>
    <label>Mot de passe <input type="password" name="password" required autocomplete="current-password"></label>
    <button class="btn primary wide">Continuer</button>
  </form>
</main>
