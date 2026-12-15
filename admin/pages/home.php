<?php
defined('ADMIN') or exit;

$ov = content_load();
$noPrice = array_keys(array_filter($classes, fn($c) => trim((string)($c['price'] ?? '')) === ''));
if (!array_filter($individual['variants'], fn($v) => $v['price'] !== '')) $noPrice[] = 'individualne';
$placeholderReviews = count(array_filter($reviews, fn($r) => $r['name'] === 'Meno Priezvisko'));
$placeholderTeam = count(array_filter($team, fn($m) => str_contains($m['name'], 'doplníme')));

$checks = [];
$dataOk = is_dir(content_dir()) && is_writable(content_dir());
$checks[] = [$dataOk ? 'ok' : 'err', $dataOk ? 'Ukladanie zmien funguje.' : 'Do priečinka data/ sa nedá zapisovať – zmeny sa neuložia. Nastavte mu oprávnenia na zápis.', null];
$upDir = dirname(__DIR__, 2) . '/assets/media/uploads';
$upOk = is_dir($upDir) && is_writable($upDir);
$checks[] = [$upOk ? 'ok' : 'warn', $upOk ? 'Nahrávanie obrázkov funguje.' : 'Do priečinka assets/media/uploads sa nedá zapisovať – nahrávanie obrázkov nebude fungovať.', null];
$checks[] = [!$noPrice ? 'ok' : 'warn', !$noPrice ? 'Všetky služby majú cenu.' : count($noPrice) . ' z ' . (count($classes) + 1) . ' služieb nemá vyplnenú cenu (v cenníku sa zobrazí „00 €“).', admin_url('prices')];
$checks[] = [!isset($ov['schedule']) ? 'warn' : 'ok', !isset($ov['schedule']) ? 'Rozvrh je zatiaľ ukážkový. Zadajte skutočný rozvrh lekcií.' : 'Rozvrh je nastavený.', admin_url('schedule')];
$checks[] = [$placeholderReviews === 0 ? 'ok' : 'warn', $placeholderReviews === 0 ? 'Recenzie sú vyplnené.' : $placeholderReviews . ' recenzií je zástupných. Vložte skutočné (so súhlasom autorov) alebo ich odstráňte.', admin_url('reviews')];
$checks[] = [$placeholderTeam === 0 ? 'ok' : 'warn', $placeholderTeam === 0 ? 'Tím je vyplnený.' : 'V tíme je zástupná osoba. Doplňte meno alebo ju odstráňte.', admin_url('team')];
$checks[] = ['warn', 'Stránka Ochrana osobných údajov obsahuje polia označené [doplniť] (obchodné meno, IČO, doby uchovávania). Upravte súbor ochrana-udajov.php.', null];
if ($announcement) $checks[] = ['ok', 'Oznam hore je zapnutý: „' . mb_substr($announcement['text'], 0, 80) . '“', admin_url('announce')];

// dnešný prehľad z databázy rezervácií a permanentiek
require_once __DIR__ . '/../../includes/booking.php';
$pdo = db();
$today = [];
$expiring = [];
if ($pdo) {
    try {
        $newReq = (int)$pdo->query("SELECT COUNT(*) FROM lesson_requests WHERE status = 'new'")->fetchColumn();
        if ($newReq > 0) array_unshift($checks, ['warn', $newReq . ' nevybavených žiadostí o individuálnu hodinu.', admin_url('requests')]);
    } catch (Throwable) {}
}
if ($pdo) {
    $cnt = [];
    foreach ($pdo->query("SELECT class_id, session_time, status, COUNT(*) n, SUM(attended) a, SUM(paid_at IS NOT NULL OR status = 'paid') p FROM reservations
        WHERE session_date = CURDATE() AND status IN ('on_site','paid','waitlist') GROUP BY class_id, session_time, status")->fetchAll() as $c) {
        $k = $c['class_id'] . '|' . $c['session_time'];
        if ($c['status'] === 'waitlist') $cnt[$k]['wait'] = (int)$c['n'];
        else { $cnt[$k]['res'] = ($cnt[$k]['res'] ?? 0) + (int)$c['n']; $cnt[$k]['came'] = ($cnt[$k]['came'] ?? 0) + (int)$c['a']; $cnt[$k]['paid'] = ($cnt[$k]['paid'] ?? 0) + (int)$c['p']; }
    }
    foreach (upcoming_sessions(1) as $s) {
        if ($s['date'] !== date('Y-m-d') || $s['cancelled']) continue;
        $today[] = $s + ['c' => $cnt[$s['class'] . '|' . $s['time']] ?? []];
    }
    $expiring = $pdo->query("SELECT p.client_id, c.name, p.name pname, p.kind, p.balance_cents, p.entries_left, p.valid_until FROM passes p JOIN clients c ON c.id = p.client_id
        WHERE p.valid_until BETWEEN CURDATE() AND DATE_ADD(CURDATE(), INTERVAL 7 DAY) AND (p.balance_cents > 0 OR p.entries_left > 0) ORDER BY p.valid_until, c.name LIMIT 8")->fetchAll();
}

admin_head('Prehľad', 'home', 'Vitajte v správe webu. Tu upravíte texty, ceny, rozvrh, fotky aj ďalšie veci.');
?>
<?php if ($pdo): ?>
<section class="card">
  <h2>Dnes <small style="font-weight:400;color:var(--muted,#5c6b66)"><?= e(days_sk()[(int)date('N')] . ' ' . date('j. n.')) ?></small></h2>
  <?php if (!$today): ?>
    <p class="lead">Dnes nie je naplánovaná žiadna lekcia.</p>
  <?php else: ?>
  <table class="tbl">
    <thead><tr><th>Čas</th><th>Lekcia</th><th>Prihlásené</th><th>Prišli</th><th>Zaplatené</th></tr></thead>
    <tbody>
    <?php foreach ($today as $t): ?>
      <tr><td><b><?= e($t['time']) ?></b></td><td><a href="<?= e(admin_url('reservations', ['slot' => $t['class'] . '|' . $t['date'] . '|' . $t['time']])) ?>"><?= e($classes[$t['class']]['name']) ?></a><?= ($who = instructor_name($t['instructor'] ?? '')) !== '' ? ' <small>· ' . e($who) . '</small>' : '' ?></td>
        <td><?= (int)($t['c']['res'] ?? 0) ?><?= !empty($t['c']['wait']) ? ' <span class="tag wood">náhradníci ' . (int)$t['c']['wait'] . '</span>' : '' ?></td>
        <td><?= (int)($t['c']['came'] ?? 0) ?></td><td><?= (int)($t['c']['paid'] ?? 0) ?></td></tr>
    <?php endforeach; ?>
    </tbody>
  </table>
  <?php endif; ?>
  <div class="actions"><a class="btn primary" href="<?= e(admin_url('reservations')) ?>">Otvoriť dnešné rezervácie</a></div>
</section>
<?php if ($expiring): ?>
<section class="card">
  <h2>Permanentky, ktorým čoskoro končí platnosť</h2>
  <table class="tbl">
    <thead><tr><th>Klientka</th><th>Permanentka</th><th>Zostatok</th><th>Platí do</th></tr></thead>
    <tbody>
    <?php foreach ($expiring as $x): ?>
      <tr><td><a href="<?= e(admin_url('client', ['id' => (int)$x['client_id']])) ?>"><b><?= e($x['name']) ?></b></a></td><td><?= e($x['pname']) ?></td>
        <td><?= $x['kind'] === 'credit' ? e(euro((int)$x['balance_cents'])) : e(plural_entries((int)$x['entries_left'])) ?></td>
        <td><?= e(date('j. n. Y', strtotime((string)$x['valid_until']))) ?></td></tr>
    <?php endforeach; ?>
    </tbody>
  </table>
</section>
<?php endif; endif; ?>

<div class="stats">
  <div class="stat"><b><?= count($classes) ?></b><span>cvičení</span></div>
  <div class="stat"><b><?= count($schedule) ?></b><span>lekcií týždenne</span></div>
  <div class="stat"><b><?= count($reviews) ?></b><span>recenzií</span></div>
  <div class="stat"><b><?= count($gallery) ?></b><span>fotiek v galérii</span></div>
</div>

<section class="card">
  <h2>Čo ešte treba doplniť</h2>
  <ul class="checks">
    <?php foreach ($checks as [$type, $text, $link]): ?>
      <li class="<?= e($type) ?>"><span class="dot"></span><div><?= e($text) ?></div><?php if ($link): ?><a href="<?= e($link) ?>">Upraviť →</a><?php endif; ?></li>
    <?php endforeach; ?>
  </ul>
</section>

<section class="card">
  <h2>Rýchle odkazy</h2>
  <div class="quick">
    <a href="<?= e(admin_url('prices')) ?>"><b>Ceny</b><span>Zmeňte ceny služieb a permanentky</span></a>
    <a href="<?= e(admin_url('schedule')) ?>"><b>Rozvrh</b><span>Dni a časy lekcií</span></a>
    <a href="<?= e(admin_url('classes')) ?>"><b>Cvičenia</b><span>Texty, fotky, kapacity</span></a>
    <a href="<?= e(admin_url('announce')) ?>"><b>Oznam hore</b><span>Sviatky, zmena rozvrhu</span></a>
    <a href="<?= e(admin_url('texts')) ?>"><b>Texty stránok</b><span>Nadpisy a odseky</span></a>
    <a href="<?= e(admin_url('gallery')) ?>"><b>Galéria</b><span>Pridať alebo odstrániť fotky</span></a>
  </div>
</section>

<section class="card">
  <h2>Ako to funguje</h2>
  <p>Každá zmena sa po kliknutí na <strong>Uložiť zmeny</strong> okamžite zobrazí na webe. Pred každým uložením sa automaticky vytvorí záloha, takže sa dá vrátiť k predchádzajúcej verzii (<a href="<?= e(admin_url('backups')) ?>">Zálohy</a>). Tlačidlo <strong>Obnoviť pôvodné</strong> vráti danú časť do pôvodného stavu.</p>
  <?php if (!empty($ov['_updated'])): ?><p class="note">Posledná zmena: <?= e(date('j. n. Y H:i', (int)strtotime((string)$ov['_updated']))) ?></p><?php endif; ?>
</section>
<?php admin_foot();
