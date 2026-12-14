<?php
use App\Core\Fmt;
use App\Core\Session;
use App\Core\View;
$csrf = Session::csrfToken();
$cur = $isNew ? ['id' => null, 'name' => '', 'city' => '', 'nas_identifier' => '', 'router_ip' => ''] : $current;
?>
<div class="page-head"><div><h1>Sites et intégrations</h1><p>Routeur (adresse Tailscale, secret RADIUS), opérateurs de paiement et passerelle SMS.</p></div>
  <a class="btn primary" href="<?= View::url('/super/sites?id=new') ?>">Ajouter un site</a></div>

<div class="grid side">
  <div>
    <?php foreach ($sites as $s): ?>
      <a class="list-item <?= !$isNew && $current && (int) $current['id'] === (int) $s['id'] ? 'active' : '' ?>" href="<?= View::url('/super/sites?id=' . (int) $s['id']) ?>">
        <span><strong><?= Fmt::e($s['name']) ?></strong><small><?= Fmt::e($s['city']) ?> · <?= Fmt::e($s['nas_identifier']) ?></small></span>
        <span class="pill <?= $s['is_online'] ? 'green' : 'red' ?>"><?= $s['is_online'] ? 'En ligne' : 'Hors ligne' ?></span></a>
    <?php endforeach ?>

    <div class="card" style="margin-top:12px">
      <h2>Intégrations</h2>
      <p class="small muted">Les clés sont dans le fichier .env du serveur, jamais dans la base ni dans le code. Seuls les 4 derniers caractères sont affichés.</p>
      <table><tbody>
        <?php foreach ($integrations as $name => [$driver, $key]): ?>
          <tr><td><strong><?= Fmt::e($name) ?></strong><small><?= Fmt::e($driver) ?></small></td><td class="mono small"><?= Fmt::e($key) ?></td></tr>
        <?php endforeach ?>
      </tbody></table>
      <p class="small">Solde SMS : <strong><?= $smsBalance === null ? 'inconnu' : (int) $smsBalance ?></strong></p>
      <form method="post" action="<?= View::url('/super/sms-test') ?>" class="actions" style="flex-wrap:nowrap">
        <input type="hidden" name="_csrf" value="<?= $csrf ?>"><input name="phone" type="tel" placeholder="6XX XX XX XX" required><button class="btn small outline">Envoyer un SMS test</button></form>
    </div>
  </div>

  <div class="card">
    <h2><?= $isNew ? 'Nouveau site' : Fmt::e($cur['name']) ?></h2>
    <form method="post" action="<?= View::url('/super/sites') ?>" class="form">
      <input type="hidden" name="_csrf" value="<?= $csrf ?>"><input type="hidden" name="id" value="<?= Fmt::e($cur['id']) ?>">
      <div class="row"><label>Nom du site<input name="name" required value="<?= Fmt::e($cur['name']) ?>"></label><label>Ville<input name="city" value="<?= Fmt::e($cur['city']) ?>"></label></div>
      <div class="row">
        <label>NAS-Identifier<input name="nas_identifier" required pattern="[A-Za-z0-9._\-]{2,64}" value="<?= Fmt::e($cur['nas_identifier']) ?>" placeholder="ex. muss-site1">
          <small class="muted" style="font-weight:400">Identique au « NAS Identifier » du serveur RADIUS dans pfSense.</small></label>
        <label>Adresse Tailscale du routeur<input name="router_ip" value="<?= Fmt::e($cur['router_ip']) ?>" placeholder="100.x.y.z">
          <small class="muted" style="font-weight:400">Adresse d’où partent les requêtes RADIUS.</small></label>
      </div>
      <label>Secret RADIUS <?= $isNew ? '(laisser vide pour en générer un)' : '(laisser vide pour le garder)' ?><input name="radius_secret" minlength="20" autocomplete="off" placeholder="20 caractères minimum"></label>
      <?php if (!$isNew && $secret): ?>
        <details class="boxed"><summary class="small">Afficher le secret actuel (à copier dans pfSense)</summary><p class="secret"><?= Fmt::e($secret) ?></p></details>
      <?php endif ?>
      <?php if ($isNew): ?><p class="small muted">Les forfaits par défaut seront copiés dans ce site.</p><?php endif ?>
      <button class="btn primary">Enregistrer</button>
    </form>

    <?php if (!$isNew): ?>
      <h2 style="margin-top:20px">Tests</h2>
      <div class="actions">
        <?php foreach (['router' => 'Tester le routeur', 'orange' => 'Tester Orange Money', 'mtn' => 'Tester MTN MoMo'] as $w => $l): ?>
          <form method="post" action="<?= View::url('/super/sites/' . (int) $cur['id'] . '/test') ?>"><input type="hidden" name="_csrf" value="<?= $csrf ?>"><input type="hidden" name="what" value="<?= $w ?>"><button class="btn outline small"><?= $l ?></button></form>
        <?php endforeach ?>
      </div>
      <h2 style="margin-top:20px">Réglages pfSense de ce site</h2>
      <p class="small">Services › Captive Portal › zone › Authentication : serveur RADIUS <strong><?= Fmt::e(parse_url((string) \App\Core\Config::get('APP_URL'), PHP_URL_HOST)) ?></strong> via son adresse Tailscale, ports 1812/1813, NAS Identifier <strong class="mono"><?= Fmt::e($cur['nas_identifier']) ?></strong>. La liste complète est dans <span class="mono">pfsense/REGLAGES.md</span>.</p>
    <?php endif ?>
  </div>
</div>
