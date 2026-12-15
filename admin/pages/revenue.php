<?php
defined('ADMIN') or exit;
require_once __DIR__ . '/../../includes/booking.php';

$pdo = db();
if (!$pdo) {
    admin_head('Tržba', 'revenue', '');
    echo '<section class="card"><h2>Databáza nie je pripojená</h2></section>';
    admin_foot();
    return;
}

/* ---------- filter ---------- */
$today = date('Y-m-d');
$presets = [
    'today' => 'Dnes', 'yesterday' => 'Včera', 'week' => 'Tento týždeň', 'month' => 'Tento mesiac',
    'lastmonth' => 'Minulý mesiac', 'year' => 'Tento rok', 'custom' => 'Vlastné obdobie',
];
$period = (string)($_GET['period'] ?? 'month');
if (!isset($presets[$period])) $period = 'month';
[$from, $to] = match ($period) {
    'today' => [$today, $today],
    'yesterday' => [date('Y-m-d', strtotime('-1 day')), date('Y-m-d', strtotime('-1 day'))],
    'week' => [date('Y-m-d', strtotime('monday this week')), $today],
    'lastmonth' => [date('Y-m-01', strtotime('first day of last month')), date('Y-m-t', strtotime('first day of last month'))],
    'year' => [date('Y-01-01'), $today],
    'custom' => [parse_date_sk((string)($_GET['from'] ?? '')) ?? date('Y-m-01'), parse_date_sk((string)($_GET['to'] ?? '')) ?? $today],
    default => [date('Y-m-01'), $today],
};
if ($from > $to) [$from, $to] = [$to, $from];

$methods = ['cash' => 'Hotovosť', 'transfer' => 'Prevod', 'qr' => 'QR kód', 'online' => 'Online (karta)'];
$method = (string)($_GET['method'] ?? '');
if (!isset($methods[$method])) $method = '';
$kind = (string)($_GET['kind'] ?? '');
if (!in_array($kind, ['pass', 'lesson'], true)) $kind = '';
$q = trim((string)($_GET['q'] ?? ''));

/* ---------- údaje ---------- */
$rows = [];

if ($kind !== 'lesson') {                                   // predané permanentky (podľa dňa vytvorenia)
    $st = $pdo->prepare("SELECT p.id, p.created_at AS at, p.name AS what, p.price_cents AS cents, p.paid_via AS via, c.id AS cid, c.name AS client
        FROM passes p JOIN clients c ON c.id = p.client_id
        WHERE DATE(p.created_at) BETWEEN ? AND ? AND p.paid_via IS NOT NULL AND p.price_cents > 0");
    $st->execute([$from, $to]);
    foreach ($st->fetchAll() as $r) $rows[] = ['at' => $r['at'], 'type' => 'Permanentka', 'what' => $r['what'], 'client' => $r['client'], 'cid' => (int)$r['cid'],
        'via' => isset($methods[$r['via']]) ? $r['via'] : 'cash', 'cents' => (int)$r['cents'], 'est' => false];
}
if ($kind !== 'pass') {                                     // zaplatené lekcie (hotovosť, prevod, QR, online); odpočet z permanentky sa nerátá
    $st = $pdo->prepare("SELECT r.id, r.paid_at AS at, r.class_id, r.session_date, r.name, r.amount_cents, r.paid_via, r.pay_method, r.client_id
        FROM reservations r
        WHERE r.paid_at IS NOT NULL AND DATE(r.paid_at) BETWEEN ? AND ? AND r.status IN ('paid','on_site') AND (r.paid_via IS NULL OR r.paid_via <> 'pass')");
    $st->execute([$from, $to]);
    foreach ($st->fetchAll() as $r) {
        $c = $classes[$r['class_id']] ?? null;
        $cents = (int)$r['amount_cents'];
        $est = false;
        if ($cents <= 0 && $c) { $cents = (int)(price_to_cents($c['price'] ?? null) ?? 0); $est = $cents > 0; }   // cena z cenníka, ak sa pri platbe nezapísala
        $via = $r['paid_via'] ?: 'online';
        $rows[] = ['at' => $r['at'], 'type' => 'Lekcia', 'what' => ($c['name'] ?? $r['class_id']) . ' ' . date('j. n.', strtotime($r['session_date'])), 'client' => $r['name'],
            'cid' => (int)$r['client_id'], 'via' => isset($methods[$via]) ? $via : 'cash', 'cents' => $cents, 'est' => $est];
    }
}
if ($method !== '') $rows = array_values(array_filter($rows, fn($r) => $r['via'] === $method));
if ($q !== '') $rows = array_values(array_filter($rows, fn($r) => mb_stripos($r['client'] . ' ' . $r['what'], $q) !== false));
usort($rows, fn($a, $b) => strcmp($b['at'], $a['at']));

$total = 0; $by = array_fill_keys(array_keys($methods), 0); $byType = ['Permanentka' => 0, 'Lekcia' => 0]; $estN = 0; $noPrice = 0;
foreach ($rows as $r) {
    $total += $r['cents']; $by[$r['via']] += $r['cents']; $byType[$r['type']] += $r['cents'];
    if ($r['est']) $estN++;
    if ($r['cents'] <= 0) $noPrice++;
}

/* neplatené permanentky v období (len informácia) */
$st = $pdo->prepare("SELECT COUNT(*), COALESCE(SUM(price_cents),0) FROM passes WHERE DATE(created_at) BETWEEN ? AND ? AND paid_via IS NULL AND price_cents > 0");
$st->execute([$from, $to]);
[$unpaidN, $unpaidSum] = array_map('intval', $st->fetch(PDO::FETCH_NUM));

/* odpočet z permanentiek (nie je to nová tržba, len prehľad) */
$st = $pdo->prepare("SELECT COUNT(*), COALESCE(SUM(charged_cents),0), COALESCE(SUM(charged_entries),0) FROM reservations WHERE paid_via = 'pass' AND DATE(paid_at) BETWEEN ? AND ?");
$st->execute([$from, $to]);
[$passN, $passCents, $passEntries] = array_map('intval', $st->fetch(PDO::FETCH_NUM));

$money = fn(int $c): string => reservation_money($c) ?: '0 €';
$self = fn(array $o = []): string => admin_url('revenue', array_filter(array_merge(['period' => $period, 'from' => $period === 'custom' ? $from : '', 'to' => $period === 'custom' ? $to : '',
    'method' => $method, 'kind' => $kind, 'q' => $q], $o), fn($v) => $v !== ''));

/* CSV na stiahnutie (pre účtovníčku) */
if (($_GET['export'] ?? '') === '1') {
    header('Content-Type: text/csv; charset=utf-8');
    header('Content-Disposition: attachment; filename="trzba-' . $from . '-' . $to . '.csv"');
    $out = fopen('php://output', 'w'); fwrite($out, "\xEF\xBB\xBF");
    fputcsv($out, ['Dátum', 'Druh', 'Čo', 'Klientka', 'Platba', 'Suma (€)'], ';', '"', '');
    foreach ($rows as $r) fputcsv($out, [date('j. n. Y H:i', strtotime($r['at'])), $r['type'], $r['what'], $r['client'], $methods[$r['via']], number_format($r['cents'] / 100, 2, ',', '')], ';', '"', '');
    fputcsv($out, ['', '', '', 'Spolu', '', number_format($total / 100, 2, ',', '')], ';', '"', '');
    exit;
}

admin_head('Tržba', 'revenue', 'Koľko sa vybralo za zvolené obdobie: predané permanentky aj zaplatené jednotlivé lekcie.');
?>
<section class="card">
  <form method="get" action="index.php" class="rv-filter">
    <input type="hidden" name="p" value="revenue">
    <div class="grid three">
      <div class="fld"><label><span>Obdobie</span>
        <select name="period"><?php foreach ($presets as $k => $l): ?><option value="<?= e($k) ?>"<?= $k === $period ? ' selected' : '' ?>><?= e($l) ?></option><?php endforeach; ?></select></label></div>
      <div class="fld"><label><span>Od</span><input type="date" name="from" value="<?= e($from) ?>"></label><small>Používa sa pri „Vlastné obdobie“.</small></div>
      <div class="fld"><label><span>Do</span><input type="date" name="to" value="<?= e($to) ?>"></label></div>
      <div class="fld"><label><span>Spôsob platby</span>
        <select name="method"><option value="">Všetky</option><?php foreach ($methods as $k => $l): ?><option value="<?= e($k) ?>"<?= $k === $method ? ' selected' : '' ?>><?= e($l) ?></option><?php endforeach; ?></select></label></div>
      <div class="fld"><label><span>Druh</span>
        <select name="kind"><option value="">Permanentky aj lekcie</option><option value="pass"<?= $kind === 'pass' ? ' selected' : '' ?>>Len permanentky</option><option value="lesson"<?= $kind === 'lesson' ? ' selected' : '' ?>>Len lekcie</option></select></label></div>
      <div class="fld"><label><span>Hľadať (meno, lekcia)</span><input type="search" name="q" value="<?= e($q) ?>" maxlength="60"></label></div>
    </div>
    <div class="actions">
      <button class="btn primary" type="submit">Zobraziť</button>
      <a class="btn ghost" href="<?= e(admin_url('revenue')) ?>">Zrušiť filter</a>
      <a class="btn ghost" href="<?= e($self(['export' => '1'])) ?>">Stiahnuť tabuľku (CSV)</a>
    </div>
  </form>
  <p class="note" style="margin-top:1rem">Obdobie: <b><?= e(date('j. n. Y', strtotime($from))) ?></b> – <b><?= e(date('j. n. Y', strtotime($to))) ?></b></p>
</section>

<div class="kpis">
  <div class="kpi"><span>Tržba spolu</span><b><?= e($money($total)) ?></b><em><?= count($rows) ?> platieb</em></div>
  <div class="kpi"><span>Permanentky</span><b><?= e($money($byType['Permanentka'])) ?></b></div>
  <div class="kpi"><span>Jednotlivé lekcie</span><b><?= e($money($byType['Lekcia'])) ?></b></div>
</div>
<div class="kpis">
  <?php foreach ($methods as $k => $l): ?><div class="kpi"><span><?= e($l) ?></span><b><?= e($money($by[$k])) ?></b></div><?php endforeach; ?>
</div>

<?php if ($estN || $noPrice || $unpaidN || $passN): ?>
<section class="card">
  <h2>Na čo si dať pozor</h2>
  <ul>
    <?php if ($estN): ?><li><?= $estN ?> lekcií nemalo pri platbe zapísanú sumu, počítala sa cena z cenníka.</li><?php endif; ?>
    <?php if ($noPrice): ?><li><?= $noPrice ?> platieb nemá žiadnu sumu (lekcia bez ceny v cenníku), v tržbe sú ako 0 €.</li><?php endif; ?>
    <?php if ($unpaidN): ?><li><?= $unpaidN ?> permanentiek v tomto období je pridaných ako nezaplatené (spolu <?= e($money($unpaidSum)) ?>). Nepočítajú sa do tržby.</li><?php endif; ?>
    <?php if ($passN): ?><li>Odpočet z permanentiek (<?= $passN ?> lekcií: <?= e($money($passCents)) ?><?= $passEntries ? ' a ' . plural_entries($passEntries) : '' ?>) sa do tržby nepočíta, lebo permanentka bola zaplatená pri kúpe.</li><?php endif; ?>
  </ul>
</section>
<?php endif; ?>

<section class="card">
  <?php if (!$rows): ?><p>V tomto období nie sú žiadne platby.</p><?php else: ?>
  <div style="overflow-x:auto"><table class="tbl">
    <thead><tr><th>Kedy</th><th>Druh</th><th>Čo</th><th>Klientka</th><th>Platba</th><th style="text-align:right">Suma</th></tr></thead>
    <tbody>
    <?php foreach ($rows as $r): ?>
      <tr>
        <td><?= e(date('j. n. Y H:i', strtotime($r['at']))) ?></td>
        <td><?= e($r['type']) ?></td>
        <td><?= e($r['what']) ?></td>
        <td><?php if ($r['cid']): ?><a href="<?= e(admin_url('client', ['id' => $r['cid']])) ?>"><?= e($r['client']) ?></a><?php else: ?><?= e($r['client']) ?><?php endif; ?></td>
        <td><?= e($methods[$r['via']]) ?></td>
        <td style="text-align:right"><b><?= e($money($r['cents'])) ?></b><?= $r['est'] ? ' <small title="Suma z cenníka">*</small>' : '' ?></td>
      </tr>
    <?php endforeach; ?>
    </tbody>
    <tfoot><tr><td colspan="5"><b>Spolu</b></td><td style="text-align:right"><b><?= e($money($total)) ?></b></td></tr></tfoot>
  </table></div>
  <?php endif; ?>
</section>
<?php admin_foot();
