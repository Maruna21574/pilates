<?php
defined('ADMIN') or exit;
require_once __DIR__ . '/../../includes/booking.php';

$pdo = db();

if ($pdo && $_SERVER['REQUEST_METHOD'] === 'POST') {
    csrf_check();
    if (isset($_POST['add'])) {
        $name = in_line($_POST['name'] ?? '', 120); $email = in_line($_POST['email'] ?? '', 190); $phone = in_line($_POST['phone'] ?? '', 30);
        if ($name === '') { flash('Vyplňte meno.', 'err'); redirect(admin_url('clients')); }
        if ($email !== '' && !filter_var($email, FILTER_VALIDATE_EMAIL)) { flash('E-mail nie je platný.', 'err'); redirect(admin_url('clients')); }
        redirect(admin_url('client', ['id' => client_for($pdo, $name, $email, $phone)]));
    }
    if (isset($_POST['import']) && !is_staff()) {
        // riadok: meno ; e-mail ; telefón ; kredit v € ; platnosť do   (oddelené tabulátorom, bodkočiarkou alebo čiarkou)
        $type = pass_catalog()[(string)($_POST['rates'] ?? '')] ?? pass_catalog()['k38'];
        $made = 0; $passes = 0; $bad = [];
        foreach (preg_split('/\r\n|\r|\n/', in_str($_POST['rows'] ?? '', 400000)) ?: [] as $n => $line) {
            if (trim($line) === '') continue;
            $cols = str_contains($line, "\t") ? explode("\t", $line) : (str_contains($line, ';') ? explode(';', $line) : explode(',', $line));
            $cols = array_map('trim', $cols);
            if ($n === 0 && !preg_match('/\d/', (string)($cols[3] ?? '')) && stripos($line, 'meno') !== false) continue;   // hlavička
            [$name, $email, $phone] = [in_line($cols[0] ?? '', 120), in_line($cols[1] ?? '', 190), in_line($cols[2] ?? '', 30)];
            $cents = parse_cents($cols[3] ?? '');
            $until = ($cols[4] ?? '') !== '' ? parse_date_sk($cols[4]) : date('Y-m-d', strtotime('+3 months'));
            if ($name === '' || ($email !== '' && !filter_var($email, FILTER_VALIDATE_EMAIL)) || (($cols[3] ?? '') !== '' && $cents === null) || $until === null) { $bad[] = $n + 1; continue; }
            $cid = client_for($pdo, $name, $email, $phone); $made++;
            if ($cents && $cents > 0) {
                $pdo->prepare("INSERT INTO passes (client_id, type_id, name, kind, rates, price_cents, balance_cents, valid_until, created_at)
                    VALUES (?, 'import', 'Prenesený kredit', 'credit', ?, NULL, ?, ?, NOW())")->execute([$cid, json_encode($type['rates']), $cents, $until]);
                pass_log($pdo, (int)$pdo->lastInsertId(), null, $cents, 0, 'import', 'prenesené z predchádzajúceho systému');
                $passes++;
            }
        }
        flash("Importovaných klientok: $made, z toho s kreditom: $passes." . ($bad ? ' Preskočené riadky (neplatné údaje): ' . implode(', ', array_slice($bad, 0, 20)) . '.' : ''), $bad ? 'warn' : 'ok');
        redirect(admin_url('clients'));
    }
    redirect(admin_url('clients'));
}


if (!$pdo) {
    admin_head('Klienti', 'clients', 'Všetky klientky, ich permanentky a zostatok kreditu.');
    echo '<section class="card"><h2>Databáza nie je pripojená</h2><p class="lead">Klienti a permanentky fungujú až s databázou (<code>data/config.php</code>).</p></section>';
    admin_foot(); return;
}

/* ---------- filter, zoradenie, stránkovanie ---------- */
$FILTERS = ['all' => 'Všetci', 'active' => 'S platnou permanentkou', 'credit' => 'S kreditom', 'entries' => 'So vstupmi', 'expiring' => 'Vyprší do 14 dní', 'none' => 'Bez permanentky'];
$SORTS = ['name' => 'Meno', 'balance' => 'Kredit', 'until' => 'Platnosť', 'last' => 'Posledná návšteva', 'visits' => 'Počet návštev'];
$q = trim((string)($_GET['q'] ?? ''));
$f = isset($FILTERS[$_GET['f'] ?? '']) ? (string)$_GET['f'] : 'all';
$s = isset($SORTS[$_GET['s'] ?? '']) ? (string)$_GET['s'] : 'name';
$perPage = 40;
$page = max(1, (int)($_GET['page'] ?? 1));

$base = "FROM clients c
    LEFT JOIN (SELECT client_id, SUM(balance_cents) cents, SUM(entries_left) entries, MIN(valid_until) until FROM passes
               WHERE valid_until >= CURDATE() AND (balance_cents > 0 OR entries_left > 0) GROUP BY client_id) b ON b.client_id = c.id
    LEFT JOIN (SELECT client_id, SUM(attended) visits, MAX(CASE WHEN attended = 1 THEN session_date END) last_visit FROM reservations
               WHERE client_id IS NOT NULL GROUP BY client_id) v ON v.client_id = c.id";
$where = []; $args = [];
if ($q !== '') { $where[] = '(c.name LIKE ? OR c.email LIKE ? OR c.phone LIKE ?)'; array_push($args, "%$q%", "%$q%", "%$q%"); }
$cond = [
    'all' => '1=1',
    'active' => 'b.client_id IS NOT NULL',
    'credit' => 'b.cents > 0',
    'entries' => 'b.entries > 0',
    'expiring' => 'b.until <= DATE_ADD(CURDATE(), INTERVAL 14 DAY)',
    'none' => 'b.client_id IS NULL',
];
if ($f !== 'all') $where[] = $cond[$f];
$whereSql = $where ? ' WHERE ' . implode(' AND ', $where) : '';
$order = match ($s) {
    'balance' => 'COALESCE(b.cents, 0) DESC, c.name',
    'until' => 'b.until IS NULL, b.until, c.name',
    'last' => 'v.last_visit IS NULL, v.last_visit DESC, c.name',
    'visits' => 'COALESCE(v.visits, 0) DESC, c.name',
    default => 'c.name',
};

// počty pri filtroch (ohľadom hľadaného textu)
$cw = $q !== '' ? ' WHERE (c.name LIKE ? OR c.email LIKE ? OR c.phone LIKE ?)' : '';
$cs = $pdo->prepare("SELECT COUNT(*) total, SUM(b.client_id IS NOT NULL) active, SUM(b.cents > 0) credit, SUM(b.entries > 0) entries,
    SUM(b.until <= DATE_ADD(CURDATE(), INTERVAL 14 DAY)) expiring, SUM(b.client_id IS NULL) none $base$cw");
$cs->execute($q !== '' ? ["%$q%", "%$q%", "%$q%"] : []);
$cnt = array_map('intval', $cs->fetch());
$counts = ['all' => $cnt['total'], 'active' => $cnt['active'], 'credit' => $cnt['credit'], 'entries' => $cnt['entries'], 'expiring' => $cnt['expiring'], 'none' => $cnt['none']];

$select = "SELECT c.*, b.cents, b.entries, b.until, v.visits, v.last_visit $base$whereSql ORDER BY $order";

if (($_GET['export'] ?? '') === '1' && !is_staff()) {      // export aktuálneho výberu do CSV (otvorí sa v Exceli)
    $st = $pdo->prepare($select); $st->execute($args);
    header('Content-Type: text/csv; charset=utf-8');
    header('Content-Disposition: attachment; filename="klienti-' . date('Y-m-d') . '.csv"');
    $o = fopen('php://output', 'w');
    fwrite($o, "\xEF\xBB\xBF");
    fputcsv($o, ['Meno', 'E-mail', 'Telefón', 'Kredit (€)', 'Vstupy', 'Platné do', 'Návštev', 'Posledná návšteva'], ';', '"', '');
    foreach ($st->fetchAll() as $c) {
        fputcsv($o, [$c['name'], $c['email'], $c['phone'], $c['cents'] ? number_format($c['cents'] / 100, 2, ',', '') : '', $c['entries'] ?: '',
            $c['until'] ? date('j.n.Y', strtotime($c['until'])) : '', (int)$c['visits'], $c['last_visit'] ? date('j.n.Y', strtotime($c['last_visit'])) : ''], ';', '"', '');
    }
    exit;
}

$total = $counts[$f];
$pages = max(1, (int)ceil($total / $perPage));
$page = min($page, $pages);
$st = $pdo->prepare($select . ' LIMIT ' . $perPage . ' OFFSET ' . (($page - 1) * $perPage));
$st->execute($args);
$rows = $st->fetchAll();
$url = fn(array $o = []) => admin_url('clients', array_filter(array_merge(['q' => $q, 'f' => $f === 'all' ? '' : $f, 's' => $s === 'name' ? '' : $s], $o), fn($v) => $v !== '' && $v !== null && $v !== 1));
$creditTypes = array_filter(pass_catalog(), fn($t) => $t['kind'] === 'credit');

admin_head('Klienti', 'clients', 'Všetky klientky, ich permanentky a zostatok kreditu. Klientka vznikne sama pri prvej rezervácii.');
?>
<section class="card">
  <form method="get" class="searchbar" role="search">
    <input type="hidden" name="p" value="clients">
    <?php if ($f !== 'all'): ?><input type="hidden" name="f" value="<?= e($f) ?>"><?php endif; ?>
    <div class="search">
      <svg viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="2" stroke-linecap="round" stroke-linejoin="round" aria-hidden="true"><circle cx="11" cy="11" r="7"/><path d="m20 20-3.5-3.5"/></svg>
      <input type="search" name="q" value="<?= e($q) ?>" placeholder="Hľadať podľa mena, e-mailu alebo telefónu" aria-label="Hľadať klientku" autocomplete="off">
    </div>
    <label class="sort">Zoradiť
      <select name="s" data-autosubmit><?php foreach ($SORTS as $k => $l): ?><option value="<?= e($k) ?>"<?= $k === $s ? ' selected' : '' ?>><?= e($l) ?></option><?php endforeach; ?></select>
    </label>
    <button class="btn primary" type="submit">Hľadať</button>
    <?php if ($q !== ''): ?><a class="btn ghost" href="<?= e($url(['q' => ''])) ?>">Zrušiť hľadanie</a><?php endif; ?>
  </form>
  <p style="display:flex;gap:.5rem;flex-wrap:wrap;margin:1rem 0 0">
    <?php foreach ($FILTERS as $k => $l): ?>
      <a class="btn sm<?= $k === $f ? ' primary' : ' ghost' ?>" href="<?= e($url(['f' => $k === 'all' ? '' : $k, 'page' => 1])) ?>"><?= e($l) ?> <span style="opacity:.75">(<?= (int)$counts[$k] ?>)</span></a>
    <?php endforeach; ?>
  </p>
</section>

<section class="card">
  <div style="display:flex;justify-content:space-between;gap:1rem;flex-wrap:wrap;align-items:center;margin-bottom:.8rem">
    <span class="note" style="padding:.4rem .8rem">Zobrazených <?= count($rows) ?> z <?= $total ?><?= $q !== '' ? ' (hľadanie „' . e($q) . '“)' : '' ?></span>
    <?php if (!is_staff()): ?><a class="btn sm ghost" href="<?= e($url(['export' => '1'])) ?>">⬇ Exportovať do CSV</a><?php endif; ?>
  </div>
  <?php if (!$rows): ?><p>Nikto sa nenašiel.</p><?php else: ?>
  <div style="overflow-x:auto"><table class="tbl">
    <thead><tr><th>Klientka</th><th>Kontakt</th><th>Kredit / vstupy</th><th>Platné do</th><th>Návštev</th><th>Posledná</th></tr></thead>
    <tbody>
    <?php foreach ($rows as $c):
        $soon = $c['until'] && $c['until'] <= date('Y-m-d', strtotime('+14 days')); ?>
      <tr>
        <td><a href="<?= e(admin_url('client', ['id' => (int)$c['id']])) ?>"><b><?= e($c['name']) ?></b></a></td>
        <td><small><?= e((string)$c['email']) ?><?= $c['phone'] !== '' ? '<br>' . e($c['phone']) : '' ?></small></td>
        <td><?php
            $bits = [];
            if ((int)$c['cents'] > 0) $bits[] = reservation_money((int)$c['cents']);
            if ((int)$c['entries'] > 0) $bits[] = (int)$c['entries'] . ' ' . ((int)$c['entries'] === 1 ? 'vstup' : ((int)$c['entries'] < 5 ? 'vstupy' : 'vstupov'));
            echo $bits ? '<span class="tag wood">' . e(implode(' · ', $bits)) . '</span>' : '<span style="color:var(--muted)">–</span>'; ?></td>
        <td><?= $c['until'] ? e(date('j. n. Y', strtotime($c['until']))) . ($soon ? ' <span class="tag">čoskoro</span>' : '') : '–' ?></td>
        <td><?= (int)$c['visits'] ?: '–' ?></td>
        <td><?= $c['last_visit'] ? e(date('j. n. Y', strtotime($c['last_visit']))) : '–' ?></td>
      </tr>
    <?php endforeach; ?>
    </tbody>
  </table></div>
  <?php if ($pages > 1): ?>
  <p style="display:flex;gap:.4rem;flex-wrap:wrap;justify-content:center;margin:1.2rem 0 0">
    <?php if ($page > 1): ?><a class="btn sm ghost" href="<?= e($url(['page' => $page - 1])) ?>">← Späť</a><?php endif; ?>
    <?php for ($i = 1; $i <= $pages; $i++): if ($i === 1 || $i === $pages || abs($i - $page) <= 2): ?>
      <a class="btn sm<?= $i === $page ? ' primary' : ' ghost' ?>" href="<?= e($url(['page' => $i])) ?>"><?= $i ?></a>
    <?php elseif (abs($i - $page) === 3): ?><span style="padding:.4rem">…</span><?php endif; endfor; ?>
    <?php if ($page < $pages): ?><a class="btn sm ghost" href="<?= e($url(['page' => $page + 1])) ?>">Ďalej →</a><?php endif; ?>
  </p>
  <?php endif; ?>
  <?php endif; ?>
</section>

<section class="card">
  <details>
    <summary class="sum-h plus">Pridať klientku</summary>
    <form method="post" style="margin-top:1rem">
      <?= csrf_field() ?>
      <div class="grid three">
        <?php f_text('name', 'Meno a priezvisko', '', ['required' => true, 'max' => 120]); ?>
        <?php f_text('email', 'E-mail', '', ['type' => 'email', 'max' => 190]); ?>
        <?php f_text('phone', 'Telefón', '', ['max' => 30]); ?>
      </div>
      <div class="actions"><button class="btn primary" type="submit" name="add" value="1">Pridať a otvoriť</button></div>
    </form>
  </details>
</section>

<?php if (!is_staff()): ?>
<section class="card">
  <details>
    <summary class="sum-h plus">Import klientok a kreditu (z Calendiari alebo z tabuľky)</summary>
    <form method="post" style="margin-top:1rem">
      <?= csrf_field() ?>
      <p class="lead">Vložte riadky z Excelu alebo CSV, jeden riadok = jedna klientka. Stĺpce v poradí:
        <b>meno · e-mail · telefón · kredit v € · platnosť do</b> (platnosť napr. 31.12.2026; ak chýba, použijú sa 3 mesiace odteraz).
        Kto už existuje (podľa e-mailu), sa nezduplikuje, len sa jej pridá kredit.</p>
      <?php f_select('rates', 'Sadzby odpočtu pre prenesený kredit', array_map(fn($t) => $t['name'] . ' – ' . $t['hint'], $creditTypes), 'k38',
          ['hint' => 'Koľko sa z kreditu strhne za lekciu. Pri klientke ju viete neskôr upraviť.']); ?>
      <?php f_area('rows', 'Riadky na import', '', ['rows' => 8, 'max' => 400000, 'hint' => 'Príklad: Jana Nováková; jana@gmail.com; 0900 123 456; 28,50; 31.1.2027']); ?>
      <div class="actions"><button class="btn primary" type="submit" name="import" value="1">Importovať</button></div>
    </form>
  </details>
</section>
<?php endif; ?>
<?php admin_foot();
