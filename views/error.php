<?php use App\Core\Fmt; ?>
<main class="auth-box">
  <h1><?= (int) $status ?></h1>
  <p><?= Fmt::e($message) ?></p>
  <p><a href="javascript:history.back()">Retour</a></p>
</main>
