<?php
use App\Core\Fmt;
use App\Core\Session;
use App\Core\View;
$csrf = Session::csrfToken();
?>
<div class="page-head"><div><h1>Paramètres</h1><p>Votre profil et la sécurité de votre compte.</p></div></div>
<div class="grid c2e">
  <form method="post" action="<?= View::url('/admin/settings/profile') ?>" class="card form">
    <h2>Profil</h2>
    <input type="hidden" name="_csrf" value="<?= $csrf ?>">
    <label>Nom<input name="name" required maxlength="80" value="<?= Fmt::e($user['name']) ?>"></label>
    <label>E-mail<input value="<?= Fmt::e($user['email']) ?>" disabled><small class="muted" style="font-weight:400">Modifiable par le SuperAdmin.</small></label>
    <label>Téléphone<input name="phone" type="tel" value="<?= Fmt::e($user['phone'] ? substr($user['phone'], 3) : '') ?>" placeholder="6XX XX XX XX"></label>
    <button class="btn primary">Enregistrer</button>
  </form>
  <div>
    <form method="post" action="<?= View::url('/admin/settings/password') ?>" class="card form">
      <h2>Mot de passe</h2>
      <input type="hidden" name="_csrf" value="<?= $csrf ?>">
      <label>Mot de passe actuel<input type="password" name="current_password" required autocomplete="current-password"></label>
      <label>Nouveau mot de passe (10 caractères minimum)<input type="password" name="new_password" required minlength="10" autocomplete="new-password"></label>
      <label>Confirmer<input type="password" name="new_password_confirm" required minlength="10" autocomplete="new-password"></label>
      <button class="btn primary">Changer le mot de passe</button>
    </form>
    <div class="card" style="margin-top:16px">
      <h2>Double authentification <span class="pill green">Activée</span></h2>
      <p class="small muted">Obligatoire pour tous les comptes. En cas de perte du téléphone, demandez au SuperAdmin de la réinitialiser : vous la configurerez à nouveau à la prochaine connexion.</p>
    </div>
  </div>
</div>
