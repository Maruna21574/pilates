<?php
defined('ADMIN') or exit;
require_once __DIR__ . '/../../includes/booking.php';

$pdo = db();
if (!$pdo) redirect(admin_url('clients'));
$id = (int)($_GET['id'] ?? 0);
$st = $pdo->prepare('SELECT * FROM clients WHERE id = ?');
$st->execute([$id]);
$client = $st->fetch();
if (!$client) { flash('Klientka sa nenašla.', 'err'); redirect(admin_url('clients')); }
$self = admin_url('client', ['id' => $id]);
$catalog = pass_catalog();

if ($_SERVER['REQUEST_METHOD'] === 'POST') {
    csrf_check();
    if (isset($_POST['save'])) {
        $name = in_line($_POST['name'] ?? '', 120); $email = in_line($_POST['email'] ?? '', 190);
        if ($name === '' || ($email !== '' && !filter_var($email, FILTER_VALIDATE_EMAIL))) {
            flash('Vyplňte meno a platný e-mail (alebo ho nechajte prázdny).', 'err');
        } else {
            $pdo->prepare('UPDATE clients SET name = ?, email = ?, phone = ?, note = ? WHERE id = ?')
                ->execute([$name, $email ?: null, in_line($_POST['phone'] ?? '', 30), in_line($_POST['note'] ?? '', 500), $id]);
            flash('Údaje sú uložené.');
        }
    } elseif (isset($_POST['add_pass'])) {
        $type = (string)($_POST['type'] ?? '');
        $via = (string)($_POST['via'] ?? '');
        $start = parse_date_sk((string)($_POST['start'] ?? '')) ?? date('Y-m-d');
        // prenos z predchádzajúceho systému: koľko jej ešte zostáva a dokedy platí (nepovinné)
        $leftRaw = trim((string)($_POST['left'] ?? ''));
        $untilRaw = trim((string)($_POST['valid_until'] ?? ''));
        $until = $untilRaw === '' ? null : parse_date_sk($untilRaw);
        $total = $type === 'custom' ? in_int($_POST['c_entries'] ?? '', 1, 100, 0) : (int)($catalog[$type]['credit'] ?? $catalog[$type]['entries'] ?? 0);
        $isCredit = ($catalog[$type]['kind'] ?? '') === 'credit';
        $left = $leftRaw === '' ? null : ($isCredit ? parse_cents($leftRaw) : (preg_match('/^\d{1,3}$/', $leftRaw) ? (int)$leftRaw : null));
        if ($untilRaw !== '' && !$until) { flash('Dátum „Platí do“ zadajte napr. 31.12.2026.', 'err'); redirect($self); }
        if ($leftRaw !== '' && ($left === null || $left < 0 || $left > $total)) {
            flash('Zostatok musí byť od 0 po ' . ($isCredit ? reservation_money($total) : $total) . '. Permanentka nebola pridaná.', 'err'); redirect($self);
        }
        $newId = 0;
        if ($type === 'custom') {
            // vlastná vstupová permanentka (napr. 10 vstupov, platí na všetky lekcie)
            $n = in_int($_POST['c_entries'] ?? '', 1, 100, 0);
            $m = in_int($_POST['c_months'] ?? '', 1, 24, 0);
            $priceRaw = trim((string)($_POST['c_price'] ?? ''));
            $price = $priceRaw === '' ? null : parse_cents($priceRaw);
            if (!$n || !$m || ($priceRaw !== '' && ($price === null || $price < 0))) {
                flash('Vyplňte počet vstupov a platnosť v mesiacoch (cenu zadajte napr. 80 alebo nechajte prázdnu).', 'err');
            } else {
                $newId = pass_issue_custom($pdo, $id, $n, $m, $price, isset(PAY_VIA[$via]) ? $via : null, $start);
                flash('Permanentka na ' . plural_entries($n) . ' je pridaná.');
            }
        } elseif (!isset($catalog[$type])) {
            flash('Vyberte permanentku.', 'err');
        } else {
            $newId = pass_issue($pdo, $id, $type, isset(PAY_VIA[$via]) ? $via : null, $start);
            flash('Permanentka „' . $catalog[$type]['name'] . '“ je pridaná.');
        }
        if ($newId) {
            if ($left !== null && $left < $total) {
                $used = $total - $left;
                $pdo->prepare('UPDATE passes SET ' . ($isCredit ? 'balance_cents' : 'entries_left') . ' = ? WHERE id = ?')->execute([$left, $newId]);
                pass_log($pdo, $newId, null, $isCredit ? -$used : 0, $isCredit ? 0 : -$used, 'adjust', 'vyčerpané ešte pred zapísaním do systému');
            }
            if ($until) $pdo->prepare('UPDATE passes SET valid_until = ? WHERE id = ?')->execute([$until, $newId]);
        }
    } elseif (isset($_POST['spend'])) {
        // rýchle odpočítanie jednej lekcie (klientka prišla bez rezervácie)
        $pid = (int)($_POST['pass_id'] ?? 0);
        $p = $pdo->prepare('SELECT * FROM passes WHERE id = ? AND client_id = ? AND valid_until >= CURDATE()');
        $p->execute([$pid, $id]);
        $kind = (string)$_POST['spend'];
        if ($pass = $p->fetch()) {
            if ($pass['kind'] === 'credit') {
                $rates = json_decode((string)$pass['rates'], true) ?: [];
                $cents = (int)($rates[$kind] ?? 0);
                $u = $pdo->prepare('UPDATE passes SET balance_cents = balance_cents - ? WHERE id = ? AND balance_cents >= ?');
                $ok = $cents > 0 && $u->execute([$cents, $pid, $cents]) && $u->rowCount() === 1;
                if ($ok) { pass_log($pdo, $pid, null, -$cents, 0, 'use', 'odpočítané ručne: ' . ($kind === 'reformer' ? 'reformer' : 'podložky/barre')); flash('Odpočítané ' . reservation_money($cents) . '.'); }
                else flash('Na permanentke nie je dosť kreditu.', 'err');
            } else {
                $u = $pdo->prepare('UPDATE passes SET entries_left = entries_left - 1 WHERE id = ? AND entries_left >= 1');
                $ok = $u->execute([$pid]) && $u->rowCount() === 1;
                if ($ok) { pass_log($pdo, $pid, null, 0, -1, 'use', 'odpočítaný vstup ručne'); flash('Odpočítaný 1 vstup.'); }
                else flash('Na permanentke už nie je vstup.', 'err');
            }
        } else flash('Permanentka už nie je platná.', 'err');
    } elseif (isset($_POST['delete_pass'])) {
        // permanentka pridaná omylom: odstráni sa aj s históriou; rezervácie ostanú, len sa odpoja od permanentky
        $pid = (int)($_POST['pass_id'] ?? 0);
        $p = $pdo->prepare('SELECT name FROM passes WHERE id = ? AND client_id = ?');
        $p->execute([$pid, $id]);
        if ($pname = $p->fetchColumn()) {
            $pdo->prepare('UPDATE reservations SET pass_id = NULL WHERE pass_id = ?')->execute([$pid]);
            $pdo->prepare('DELETE FROM pass_log WHERE pass_id = ?')->execute([$pid]);
            $pdo->prepare('DELETE FROM passes WHERE id = ? AND client_id = ?')->execute([$pid, $id]);
            flash('Permanentka „' . $pname . '“ je odstránená.');
        } else flash('Permanentka sa nenašla.', 'err');
    } elseif (isset($_POST['adjust'])) {
        // ručná oprava zostatku (prenos z iného systému, omyl, bonus); do histórie sa zapíše s poznámkou
        $pid = (int)($_POST['pass_id'] ?? 0);
        $p = $pdo->prepare('SELECT * FROM passes WHERE id = ? AND client_id = ?');
        $p->execute([$pid, $id]);
        if ($pass = $p->fetch()) {
            $raw = trim((string)($_POST['delta'] ?? ''));
            $note = in_line($_POST['note'] ?? '', 150);
            if ($raw === '') {
                // len zmena platnosti
            } elseif ($pass['kind'] === 'credit') {
                $d = parse_cents($raw);
                if ($d === null || $d === 0) { flash('Zadajte sumu v € (napr. 9,50 alebo -9,50).', 'err'); redirect($self); }
                $d = max($d, -(int)$pass['balance_cents']);
                $pdo->prepare('UPDATE passes SET balance_cents = balance_cents + ? WHERE id = ?')->execute([$d, $pid]);
                pass_log($pdo, $pid, null, $d, 0, 'adjust', $note ?: 'ručná úprava');
            } else {
                if (!preg_match('/^-?\d{1,3}$/', $raw) || (int)$raw === 0) { flash('Zadajte počet vstupov (napr. 1 alebo -1).', 'err'); redirect($self); }
                $d = max((int)$raw, -(int)$pass['entries_left']);
                $pdo->prepare('UPDATE passes SET entries_left = entries_left + ? WHERE id = ?')->execute([$d, $pid]);
                pass_log($pdo, $pid, null, 0, $d, 'adjust', $note ?: 'ručná úprava');
            }
            $until = parse_date_sk((string)($_POST['until'] ?? ''));
            if ($until && $until !== $pass['valid_until']) {
                $pdo->prepare('UPDATE passes SET valid_until = ? WHERE id = ?')->execute([$until, $pid]);
                pass_log($pdo, $pid, null, 0, 0, 'adjust', 'platnosť zmenená na ' . date('j. n. Y', strtotime($until)));
            } elseif (!$until && trim((string)($_POST['until'] ?? '')) !== '') {
                flash('Dátum platnosti zadajte napr. 31.12.2026.', 'err'); redirect($self);
            }
            flash('Permanentka je upravená.');
        }
    } elseif (isset($_POST['sms']) && !is_staff()) {
        [$ok, $m] = sms_manual((string)$client['phone'], (string)($_POST['text'] ?? ''));
        $ok ? flash('SMS odišla na ' . $m . '.') : flash('SMS sa nepodarilo odoslať: ' . $m, 'err');
    } elseif (isset($_POST['walkin'])) {
        // klientka prišla (aj bez rezervácie): zapíše sa na vybranú lekciu a rovno sa zaplatí / odpočíta z permanentky
        [$class, $date, $time] = array_pad(explode('|', (string)($_POST['slot'] ?? ''), 3), 3, '');
        $how = (string)$_POST['walkin'];
        if (!session_info($class, $date, $time)) {
            flash('Vyberte lekciu zo zoznamu.', 'err');
        } else {
            $q = $pdo->prepare("SELECT * FROM reservations WHERE client_id = ? AND class_id = ? AND session_date = ? AND session_time = ? AND status IN ('on_site','paid') ORDER BY (status = 'paid') DESC LIMIT 1");
            $q->execute([$id, $class, $date, $time]);
            $r = $q->fetch();
            if (!$r) {
                $pdo->prepare("INSERT INTO reservations (public_id, class_id, session_date, session_time, name, email, phone, status, pay_method, client_id, created_at)
                    VALUES (?,?,?,?,?,?,?,'on_site','on_site',?,NOW())")
                    ->execute([bin2hex(random_bytes(16)), $class, $date, $time, $client['name'], (string)$client['email'], $client['phone'], $id]);
                $q = $pdo->prepare('SELECT * FROM reservations WHERE id = ?');
                $q->execute([(int)$pdo->lastInsertId()]);
                $r = $q->fetch();
            }
            if ($r['paid_at'] !== null) {
                flash('Táto lekcia je už zaplatená.', 'warn');
            } elseif ($how === 'pass') {
                $err = pass_charge_reservation($pdo, $r);
                if ($err) flash('Klientka je zapísaná, ale ' . mb_strtolower(mb_substr($err, 0, 1)) . mb_substr($err, 1), 'warn');
                else { $pdo->prepare('UPDATE reservations SET attended = 1 WHERE id = ?')->execute([$r['id']]); flash('Zapísaná na lekciu a odpočítané z permanentky.'); }
            } elseif (isset(PAY_VIA[$how])) {
                $pdo->prepare('UPDATE reservations SET paid_via = ?, paid_at = NOW(), attended = 1 WHERE id = ?')->execute([$how, $r['id']]);
                flash('Zapísaná na lekciu, zaplatené (' . mb_strtolower(PAY_VIA[$how]) . ').');
            } else {
                $pdo->prepare('UPDATE reservations SET attended = 1 WHERE id = ?')->execute([$r['id']]);
                flash('Zapísaná na lekciu (platba ostáva otvorená).');
            }
        }
    }
    redirect($self);
}

admin_head($client['name'], 'clients', 'Zostatok permanentky, zápis na lekciu a história klientky.');

$passes = $pdo->prepare('SELECT * FROM passes WHERE client_id = ? ORDER BY (valid_until >= CURDATE() AND (balance_cents > 0 OR entries_left > 0)) DESC, valid_until DESC, id DESC');
$passes->execute([$id]);
$passes = $passes->fetchAll();
// pôvodná hodnota permanentky (z nákupu/prenosu) pre ukazovateľ čerpania
$init = [];
foreach ($pdo->query('SELECT pass_id, SUM(delta_cents) c, SUM(delta_entries) n FROM pass_log WHERE reason IN (\'purchase\',\'import\') AND pass_id IN (SELECT id FROM passes WHERE client_id = ' . $id . ') GROUP BY pass_id')->fetchAll() as $x) $init[$x['pass_id']] = $x;
$log = $pdo->prepare('SELECT l.*, p.name pname FROM pass_log l JOIN passes p ON p.id = l.pass_id WHERE p.client_id = ? ORDER BY l.id DESC LIMIT 40');
$log->execute([$id]);
$log = $log->fetchAll();
$res = $pdo->prepare("SELECT * FROM reservations WHERE client_id = ? AND status NOT IN ('expired','pending') ORDER BY session_date DESC, session_time DESC LIMIT 20");
$res->execute([$id]);
$res = $res->fetchAll();
$bal = client_balance($pdo, $id);
$stat = $pdo->prepare('SELECT COALESCE(SUM(attended),0) v, MAX(CASE WHEN attended = 1 THEN session_date END) l FROM reservations WHERE client_id = ?');
$stat->execute([$id]);
$stat = $stat->fetch();
$today = date('Y-m-d');
$reasons = ['purchase' => 'Nákup', 'use' => 'Lekcia', 'refund' => 'Vrátené', 'adjust' => 'Úprava', 'import' => 'Prenos'];
$fmt = fn(int $c, int $n): string => implode(' · ', array_filter([$c ? ($c > 0 ? '+' : '−') . reservation_money(abs($c)) : '', $n ? ($n > 0 ? '+' : '−') . abs($n) . ' vstup' : '']));
$daysLeft = fn(string $d): int => (int)((strtotime($d) - strtotime($today)) / 86400);
$ini = implode('', array_map(fn($w) => mb_strtoupper(mb_substr($w, 0, 1)), array_slice(preg_split('/\s+/u', trim($client['name'])) ?: [], 0, 2)));

// lekcie, na ktoré je klientka prihlásená (tie sa v zozname ukážu ako prvé a označia sa)
$booked = [];
$qb = $pdo->prepare("SELECT class_id, session_date, session_time FROM reservations WHERE client_id = ? AND status IN ('paid','on_site') AND session_date >= CURDATE() ORDER BY session_date, session_time");
$qb->execute([$id]);
foreach ($qb->fetchAll() as $r) $booked[$r['class_id'] . '|' . $r['session_date'] . '|' . substr((string)$r['session_time'], 0, 5)] = true;

// lekcie na rýchly zápis: dnes a nasledujúce 2 týždne
$slots = [];
foreach (upcoming_sessions(14) as $s) {
    if ($s['cancelled'] || new DateTimeImmutable($s['date'] . ' ' . $s['time']) < new DateTimeImmutable('now -3 hours')) continue;
    $d = new DateTimeImmutable($s['date']);
    $key = $s['class'] . '|' . $s['date'] . '|' . $s['time'];
    $slots[$key] = (isset($booked[$key]) ? '✓ PRIHLÁSENÁ: ' : '') . ($s['date'] === $today ? 'Dnes' : days_sk()[(int)$d->format('N')] . ' ' . $d->format('j. n.')) . ' ' . $s['time'] . ' – ' . $classes[$s['class']]['name'];
}
// prihlásené lekcie hore, ostatné za nimi; ak nie je prihlásená nikam, treba lekciu vybrať ručne
$slots = array_intersect_key($slots, $booked) + $slots;
$slotDefault = (string)(array_key_first(array_intersect_key($slots, $booked)) ?? '');
$slots = ['' => $slotDefault === '' ? '— vyberte lekciu —' : '— iná lekcia —'] + $slots;

// permanentky zoskupené podľa cvičenia pre výber v okne
$groups = [];
foreach ($catalog as $t) $groups[$t['group']][] = $t;
?>
<p><a href="<?= e(admin_url('clients')) ?>">← Všetci klienti</a></p>

<section class="card chead">
  <div class="avatar" aria-hidden="true"><?= e($ini) ?></div>
  <div class="cinfo">
    <h2><?= e($client['name']) ?></h2>
    <p><?= e(implode(' · ', array_filter([$client['phone'], (string)$client['email']]))) ?: 'Bez kontaktu' ?><?= $client['note'] !== '' ? ' · ' . e($client['note']) : '' ?></p>
  </div>
  <div class="cact">
    <?php if (!is_staff() && sms_enabled() && sms_normalize_phone((string)$client['phone'])): ?>
      <button type="button" class="btn" data-sms data-sms-name="<?= e($client['name']) ?>" data-sms-text="Organic Pilates: ">✉ Poslať SMS</button>
    <?php endif; ?>
    <?php if (!is_staff() && !empty($client['email'])): ?><a class="btn ghost" href="<?= e(admin_url('mailing', ['to' => (int)$client['id']])) ?>">✉ Napísať e-mail</a><?php endif; ?>
    <button type="button" class="btn primary" data-dialog-open="addPass">+ Pridať permanentku</button>
  </div>
</section>

<div class="kpis">
  <div class="kpi"><span>Kredit</span><b><?= $bal['cents'] > 0 ? e(reservation_money($bal['cents'])) : '–' ?></b></div>
  <div class="kpi"><span>Vstupy</span><b><?= $bal['entries'] > 0 ? (int)$bal['entries'] : '–' ?></b></div>
  <div class="kpi"><span>Najbližšie vyprší</span><b><?= $bal['until'] ? e(date('j. n. Y', strtotime($bal['until']))) : '–' ?></b><?php if ($bal['until'] && $daysLeft($bal['until']) <= 14): ?><em class="warn">o <?= $daysLeft($bal['until']) ?> dní</em><?php endif; ?></div>
  <div class="kpi"><span>Návštev</span><b><?= (int)$stat['v'] ?: '–' ?></b><?php if ($stat['l']): ?><em>posledná <?= e(date('j. n.', strtotime($stat['l']))) ?></em><?php endif; ?></div>
</div>

<section class="card">
  <h2>Prišla na lekciu</h2>
  <p class="lead" style="margin-bottom:1rem">Vyberte lekciu a spôsob platby. Ak klientka nemá rezerváciu, vytvorí sa. Ak ju má, použije sa tá existujúca.</p>
  <form method="post" action="<?= e($self) ?>">
    <?= csrf_field() ?>
    <?php f_select('slot', 'Lekcia', $slots, $slotDefault, ['hint' => $slotDefault !== '' ? 'Predvolená je lekcia, na ktorú je klientka prihlásená.' : 'Klientka nie je prihlásená na žiadnu lekciu. Vyberte lekciu, na ktorú prišla.']); ?>
    <div class="actions" style="margin-top:1rem">
      <?php if ($bal['cents'] > 0 || $bal['entries'] > 0): ?><button class="btn primary" name="walkin" value="pass">✓ Odpočítať z permanentky</button><?php endif; ?>
      <button class="btn" name="walkin" value="cash">Hotovosť</button>
      <button class="btn" name="walkin" value="transfer">Prevod</button>
      <button class="btn" name="walkin" value="qr">QR</button>
      <button class="btn ghost" name="walkin" value="none">Len zapísať</button>
    </div>
  </form>
</section>

<section class="card">
  <h2>Permanentky</h2>
  <?php if (!$passes): ?>
    <p class="lead" style="margin:0">Klientka zatiaľ nemá žiadnu permanentku. Pridajte ju tlačidlom hore.</p>
  <?php else: ?>
  <div class="pcards">
  <?php foreach ($passes as $p):
      $expired = $p['valid_until'] < $today;
      $empty = (int)$p['balance_cents'] <= 0 && (int)$p['entries_left'] <= 0;
      $dead = $expired || $empty;
      $rates = $p['kind'] === 'credit' ? json_decode((string)$p['rates'], true) : null;
      $i = $init[$p['id']] ?? null;
      $total = $p['kind'] === 'credit' ? max((int)($i['c'] ?? 0), (int)$p['balance_cents']) : max((int)($i['n'] ?? 0), (int)$p['entries_left']);
      $left = $p['kind'] === 'credit' ? (int)$p['balance_cents'] : (int)$p['entries_left'];
      $pct = $total > 0 ? max(0, min(100, (int)round($left / $total * 100))) : 0;
      $dl = $daysLeft($p['valid_until']); ?>
    <article class="pcard<?= $dead ? ' dead' : '' ?>">
      <header>
        <b><?= e($p['name']) ?></b>
        <?= $expired ? '<span class="tag">vypršala</span>' : ($empty ? '<span class="tag">vyčerpaná</span>' : ($dl <= 14 ? '<span class="tag warn">čoskoro vyprší</span>' : '<span class="tag ok">platná</span>')) ?>
      </header>
      <div class="big">
        <?php if ($p['kind'] === 'credit'): ?><b><?= e(reservation_money($left) ?: '0 €') ?></b><span>z <?= e(reservation_money($total)) ?><?= $total > $left ? ' · vyčerpané ' . e(reservation_money($total - $left)) : '' ?></span>
        <?php else: ?><b><?= $left ?></b><span>z <?= $total ?> <?= $total === 1 ? 'vstupu' : 'vstupov' ?><?= $total > $left ? ' · vyčerpané ' . ($total - $left) : '' ?></span><?php endif; ?>
      </div>
      <div class="bar" role="progressbar" aria-valuenow="<?= $pct ?>" aria-valuemin="0" aria-valuemax="100"><i style="width:<?= $pct ?>%"></i></div>
      <p class="meta">Platná do <b><?= e(date('j. n. Y', strtotime($p['valid_until']))) ?></b><?= !$expired ? ' (' . ($dl === 0 ? 'dnes posledný deň' : 'ešte ' . $dl . ' ' . ($dl === 1 ? 'deň' : ($dl < 5 ? 'dni' : 'dní'))) . ')' : '' ?>
        <?php if ($rates): ?><br>Odpočet: <?= e(reservation_money((int)($rates['mat'] ?? 0))) ?> podložky/barre · <?= e(reservation_money((int)($rates['reformer'] ?? 0))) ?> reformer<?php endif; ?></p>
      <?php if (!$dead): ?>
      <form method="post" action="<?= e($self) ?>" class="pact"><?= csrf_field() ?><input type="hidden" name="pass_id" value="<?= (int)$p['id'] ?>">
        <?php if ($rates): ?>
          <button class="btn sm" name="spend" value="mat" data-confirm="Odpočítať podložky/barre?">− <?= e(reservation_money((int)($rates['mat'] ?? 0))) ?> podložky/barre</button>
          <button class="btn sm" name="spend" value="reformer" data-confirm="Odpočítať reformer?">− <?= e(reservation_money((int)($rates['reformer'] ?? 0))) ?> reformer</button>
        <?php else: ?>
          <button class="btn primary" name="spend" value="entry" data-confirm="Odpočítať 1 vstup?">− 1 vstup</button>
        <?php endif; ?>
      </form>
      <?php endif; ?>
      <details class="padj">
        <summary class="plus">Upraviť zostatok alebo platnosť</summary>
        <form method="post" action="<?= e($self) ?>"><?= csrf_field() ?><input type="hidden" name="pass_id" value="<?= (int)$p['id'] ?>">
          <div class="grid three">
            <?php f_text('delta', $p['kind'] === 'credit' ? 'Zmena kreditu (€)' : 'Zmena vstupov', '', ['max' => 10, 'placeholder' => $p['kind'] === 'credit' ? '+10 alebo -9,50' : '+1 alebo -1']); ?>
            <?php f_text('note', 'Dôvod', '', ['max' => 150]); ?>
            <?php f_text('until', 'Platná do', date('j.n.Y', strtotime($p['valid_until'])), ['max' => 12]); ?>
          </div>
          <div class="actions"><button class="btn sm primary" name="adjust" value="1" data-confirm="Uložiť zmenu tejto permanentky?">Uložiť zmenu</button></div>
        </form>
        <form method="post" action="<?= e($self) ?>" style="margin-top:.8rem"><?= csrf_field() ?><input type="hidden" name="pass_id" value="<?= (int)$p['id'] ?>">
          <button class="btn sm ghost danger" name="delete_pass" value="1" data-confirm="Odstrániť permanentku „<?= e($p['name']) ?>“ navždy, aj s jej históriou? Použite to len, ak bola pridaná omylom.">Odstrániť permanentku</button>
        </form>
      </details>
    </article>
  <?php endforeach; ?>
  </div>
  <?php endif; ?>
</section>

<?php if ($log): ?>
<section class="card">
  <details>
    <summary class="sum-h plus">História kreditu a vstupov <span class="tag"><?= count($log) ?></span></summary>
    <table class="tbl" style="margin-top:1rem">
      <thead><tr><th>Kedy</th><th>Čo</th><th>Zmena</th><th>Poznámka</th></tr></thead>
      <tbody>
      <?php foreach ($log as $l): ?>
        <tr>
          <td><?= e(date('j. n. Y H:i', strtotime($l['created_at']))) ?></td>
          <td><?= e($reasons[$l['reason']] ?? $l['reason']) ?><br><small><?= e($l['pname']) ?></small></td>
          <td><b><?= e($fmt((int)$l['delta_cents'], (int)$l['delta_entries']) ?: '–') ?></b></td>
          <td><small><?= e($l['note']) ?></small></td>
        </tr>
      <?php endforeach; ?>
      </tbody>
    </table>
  </details>
</section>
<?php endif; ?>

<?php if ($res): ?>
<section class="card">
  <details>
    <summary class="sum-h plus">Posledné rezervácie <span class="tag"><?= count($res) ?></span></summary>
    <table class="tbl" style="margin-top:1rem">
      <thead><tr><th>Termín</th><th>Lekcia</th><th>Stav</th><th>Platba</th></tr></thead>
      <tbody>
      <?php foreach ($res as $r): ?>
        <tr<?= in_array($r['status'], ['cancelled', 'refunded'], true) ? ' style="opacity:.55"' : '' ?>>
          <td><?= e(date('j. n. Y', strtotime($r['session_date']))) ?> <b><?= e($r['session_time']) ?></b></td>
          <td><?= e($classes[$r['class_id']]['name'] ?? $r['class_id']) ?></td>
          <td><?= e(['paid' => 'Zaplatené online', 'on_site' => 'Rezervované', 'waitlist' => 'Náhradník', 'cancelled' => 'Zrušené', 'refunded' => 'Vrátené'][$r['status']] ?? $r['status']) ?><?= $r['attended'] ? ' · prišla' : '' ?></td>
          <td><?= $r['paid_at'] || $r['status'] === 'paid' ? e($r['paid_via'] === 'pass' ? 'Permanentka' : (PAY_VIA[$r['paid_via']] ?? 'Online')) : '–' ?></td>
        </tr>
      <?php endforeach; ?>
      </tbody>
    </table>
  </details>
</section>
<?php endif; ?>

<section class="card">
  <details>
    <summary class="sum-h plus">Upraviť kontakt</summary>
    <form method="post" action="<?= e($self) ?>" style="margin-top:1rem">
      <?= csrf_field() ?>
      <div class="grid">
        <?php f_text('name', 'Meno a priezvisko', $client['name'], ['required' => true, 'max' => 120]); ?>
        <?php f_text('email', 'E-mail', (string)$client['email'], ['type' => 'email', 'max' => 190]); ?>
        <?php f_text('phone', 'Telefón', $client['phone'], ['max' => 30]); ?>
        <?php f_text('note', 'Poznámka', $client['note'], ['max' => 500]); ?>
      </div>
      <div class="actions"><button class="btn primary" type="submit" name="save" value="1">Uložiť</button></div>
    </form>
  </details>
</section>

<?php
$smsHist = [];
if ($to = sms_normalize_phone((string)$client['phone'])) {
    $q = $pdo->prepare('SELECT * FROM sms_log WHERE to_phone = ? ORDER BY id DESC LIMIT 20');
    $q->execute([$to]);
    $smsHist = $q->fetchAll();
}
if ($smsHist): ?>
<section class="card">
  <details>
    <summary class="sum-h plus">Odoslané SMS <span class="tag"><?= count($smsHist) ?></span></summary>
    <table class="tbl" style="margin-top:1rem">
      <thead><tr><th>Kedy</th><th>Správa</th><th>Stav</th></tr></thead>
      <tbody>
      <?php foreach ($smsHist as $m): ?>
        <tr><td><?= e(date('j. n. Y H:i', strtotime($m['created_at']))) ?></td>
          <td><?= e($m['body']) ?><br><small><?= $m['kind'] === 'manual' ? 'napísané ručne' : 'automatická' ?></small></td>
          <td><?= $m['ok'] ? '<span class="tag ok">odišla</span>' : '<span class="tag warn">zlyhala</span>' ?></td></tr>
      <?php endforeach; ?>
      </tbody>
    </table>
  </details>
</section>
<?php endif; ?>

<?php if (!is_staff() && sms_enabled()) admin_sms_dialog('smsOne', $self, 'sms', 'SMS pre', ''); ?>

<dialog id="addPass" class="card" style="max-width:520px;width:calc(100% - 2rem);border:0;padding:1.5rem">
  <form method="post" action="<?= e($self) ?>">
    <?= csrf_field() ?>
    <h2 style="margin-top:0">Pridať permanentku: <?= e($client['name']) ?></h2>
    <div class="fld"><label><span>Permanentka</span>
      <select name="type" required data-reveal="customPass" data-reveal-value="custom">
        <option value="">— vyberte —</option>
        <option value="custom">Vlastná permanentka na počet vstupov (napr. 10 vstupov)</option>
        <?php foreach ($groups as $g => $list): ?>
          <optgroup label="<?= e($g) ?>">
            <?php foreach ($list as $t): ?><option value="<?= e($t['id']) ?>" data-kind="<?= e($t['kind']) ?>" data-total="<?= $t['kind'] === 'credit' ? $t['credit'] / 100 : (int)$t['entries'] ?>"><?= e($t['name']) ?> · <?= e(reservation_money($t['price'])) ?> (<?= e($t['hint']) ?>)</option><?php endforeach; ?>
          </optgroup>
        <?php endforeach; ?>
      </select></label></div>
    <div id="customPass" hidden>
      <p class="note" style="margin:.2rem 0 1rem">Vlastná permanentka platí na všetky lekcie. Jedna lekcia = jeden vstup, škrtá sa po jednom.</p>
      <div class="grid three">
        <?php f_text('c_entries', 'Počet vstupov', '10', ['type' => 'number', 'min' => 1, 'max_n' => 100]); ?>
        <?php f_text('c_months', 'Platnosť (mesiace)', '3', ['type' => 'number', 'min' => 1, 'max_n' => 24]); ?>
        <?php f_text('c_price', 'Cena € (nepovinné)', '', ['max' => 10, 'placeholder' => 'napr. 80']); ?>
      </div>
    </div>
    <div class="used-box" data-used>
      <p class="note" style="margin:.2rem 0 .8rem">Ak už z nej niečo minula (prepis zo starého systému), napíšte, koľko jej <b>ešte zostáva</b>. Inak nechajte prázdne.</p>
      <div class="grid">
        <?php f_text('left', 'Zostáva (€ alebo počet vstupov)', '', ['max' => 10, 'placeholder' => 'prázdne = nová', 'attrs' => 'inputmode="decimal"']); ?>
        <?php f_text('valid_until', 'Platí do (nepovinné)', '', ['max' => 12, 'placeholder' => 'napr. 31.1.2027']); ?>
      </div>
      <p class="used-out" aria-live="polite"></p>
    </div>
    <?php f_select('via', 'Ako zaplatila', ['' => 'Zatiaľ nezaplatené'] + PAY_VIA, 'cash'); ?>
    <?php f_text('start', 'Platí od', date('j.n.Y'), ['max' => 12, 'hint' => 'Platnosť sa počíta od tohto dňa (napr. 1 mesiac = do rovnakého dňa o mesiac).']); ?>
    <div class="actions">
      <button class="btn primary" type="submit" name="add_pass" value="1">Pridať permanentku</button>
      <button class="btn ghost" type="button" data-dialog-close>Zavrieť</button>
    </div>
  </form>
</dialog>
<?php admin_foot();
