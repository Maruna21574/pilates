<?php
// odhlásenie z noviniek – odkaz je v pätičke každého hromadného e-mailu
require_once __DIR__ . '/includes/data.php';
require_once __DIR__ . '/includes/booking.php';
require_once __DIR__ . '/includes/newsletter.php';

$id = (int)($_GET['c'] ?? 0);
$token = (string)($_GET['t'] ?? '');
$client = null;
if ($id && ($pdo = db())) {
    $st = $pdo->prepare('SELECT id, email, no_mail FROM clients WHERE id = ?');
    $st->execute([$id]);
    $row = $st->fetch();
    if ($row && hash_equals(nl_token($id, (string)$row['email']), $token)) $client = $row;
}
$done = $client && $client['no_mail'];
if ($client && $_SERVER['REQUEST_METHOD'] === 'POST') {   // tlačidlo nižšie alebo „odhlásiť“ priamo v poštovom programe
    db()->prepare('UPDATE clients SET no_mail = 1 WHERE id = ?')->execute([$id]);
    $done = true;
}

$pageTitle = 'Odhlásenie z noviniek';
$noindex = true;
require __DIR__ . '/includes/header.php';
require __DIR__ . '/includes/partials.php';
page_hero('E-maily', 'Odhlásenie z <span class="script" style="font-size:1.15em">noviniek</span>', 'Správy o vašich rezerváciách budete dostávať naďalej.');
?>
<section class="section">
  <div class="wrap">
    <article class="prose">
      <?php if ($done): ?>
        <p class="lead">Hotovo, novinky vám už posielať nebudeme.</p>
      <?php elseif ($client): ?>
        <p class="lead">Chcete prestať dostávať novinky na adresu <strong><?= e($client['email']) ?></strong>?</p>
        <form method="post"><button class="btn" type="submit">Áno, odhlásiť</button></form>
      <?php else: ?>
        <p class="lead">Odkaz na odhlásenie nie je platný. Napíšte nám na <a href="mailto:<?= e($site['email']) ?>"><?= e($site['email']) ?></a> a adresu vyradíme.</p>
      <?php endif; ?>
    </article>
  </div>
</section>
<?php require __DIR__ . '/includes/footer.php'; ?>
