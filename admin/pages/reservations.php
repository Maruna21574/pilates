<?php
defined('ADMIN') or exit;
require_once __DIR__ . '/../../includes/booking.php';

$pdo = db();
$labels = ['paid' => 'Zaplatené online', 'on_site' => 'Rezervované', 'waitlist' => 'Náhradník',
    'pending' => 'Čaká na platbu', 'cancelled' => 'Zrušené', 'expired' => 'Platba nedokončená', 'refunded' => 'Vrátené'];
$payLabels = PAY_VIA;

// zobrazenie: dnes (predvolené) / nadchádzajúce / minulé
$show = in_array($_GET['show'] ?? '', ['upcoming', 'past'], true) ? (string)$_GET['show'] : 'today';
$self = admin_url('reservations', $show === 'today' ? [] : ['show' => $show]);
// preklik na jednu lekciu (z prehľadu alebo z termínov)
$one = array_pad(explode('|', (string)($_GET['slot'] ?? ''), 3), 3, '');
if (preg_match('/^[a-z0-9-]{1,40}\|\d{4}-\d{2}-\d{2}\|\d{2}:\d{2}$/', implode('|', $one))) {
    $show = 'slot';
    $self = admin_url('reservations', ['slot' => implode('|', $one)]);
} else $one = null;

if ($pdo && $_SERVER['REQUEST_METHOD'] === 'POST') {
    csrf_check();
    $id = (int)($_POST['id'] ?? 0);
    if (isset($_POST['cancel'])) {
        $row = $pdo->prepare('SELECT * FROM reservations WHERE id = ?');
        $row->execute([$id]);
        $r = $row->fetch();
        $pdo->prepare("UPDATE reservations SET status = 'cancelled' WHERE id = ? AND status IN ('on_site','waitlist','paid','pending')")->execute([$id]);
        $msg = 'Rezervácia je zrušená a miesto je znova voľné.';
        if ($r && pass_refund_reservation($pdo, $r)) $msg .= ' Kredit alebo vstup sa vrátil na permanentku.';
        if ($r && in_array($r['status'], ['on_site', 'paid'], true)) {
            $o = waitlist_offer($pdo, $r['class_id'], $r['session_date'], $r['session_time']);
            if ($o) {
                $how = $o['sms'] && $o['mail'] ? 'SMS aj e-mailom' : ($o['sms'] ? 'SMS' : ($o['mail'] ? 'e-mailom' : ''));
                $msg .= $how ? " Prvému náhradníkovi ({$o['name']}) sme poslali ponuku $how. Keď sa ozve, potvrďte mu miesto v zozname."
                             : " Prvý náhradník ({$o['name']}) je na rade, ale nepodarilo sa mu napísať, zavolajte mu a potom mu potvrďte miesto.";
            }
        }
        if ($r && $r['status'] === 'paid') $msg .= ' Platba bola online, vráťte ju v Stripe (Payments → Refund).';
        flash($msg);
    } elseif (isset($_POST['confirm'])) {
        // náhradník dostane miesto a príde mu potvrdenie e-mailom aj SMS
        $u = $pdo->prepare("UPDATE reservations SET status = 'on_site', pay_method = 'on_site' WHERE id = ? AND status = 'waitlist'");
        $u->execute([$id]);
        if ($u->rowCount() === 1) {
            $row = $pdo->prepare('SELECT * FROM reservations WHERE id = ?');
            $row->execute([$id]);
            $r = $row->fetch();
            $sent = $r && filter_var($r['email'], FILTER_VALIDATE_EMAIL) && reservation_notify($r);
            $sms = $r && sms_to_client((string)$r['phone'], sms_text('confirm', $r));
            flash('Náhradník má potvrdené miesto.' . ($sent || $sms ? ' Potvrdenie sme poslali' . ($sent ? ' e-mailom' : '') . ($sent && $sms ? ' a' : '') . ($sms ? ' SMS' : '') . '.' : ' Nepodarilo sa odoslať e-mail ani SMS (alebo chýbajú kontakty), dajte klientke vedieť telefonicky.'));
        }
    } elseif (isset($_POST['pay_bulk'])) {
        // odpočítanie z permanentky všetkým označeným naraz
        $done = 0; $errors = [];
        $q = $pdo->prepare("SELECT * FROM reservations WHERE id = ? AND status = 'on_site' AND paid_at IS NULL");
        foreach (array_slice(array_unique(array_map('intval', (array)($_POST['ids'] ?? []))), 0, 80) as $rid) {
            $q->execute([$rid]);
            if (!($r = $q->fetch())) continue;
            $err = pass_charge_reservation($pdo, $r);
            if ($err) $errors[] = $r['name'] . ': ' . $err;
            else { $pdo->prepare('UPDATE reservations SET attended = 1 WHERE id = ?')->execute([$rid]); $done++; }
        }
        if (!$done && !$errors) flash('Nikto nie je označený.', 'warn');
        else flash("Odpočítané z permanentky: $done." . ($errors ? ' Nepodarilo sa: ' . implode(' · ', $errors) : ''), $errors ? 'warn' : 'ok');
    } elseif (isset($_POST['sms'])) {
        // ručná SMS jednej klientke
        $q = $pdo->prepare('SELECT name, phone FROM reservations WHERE id = ?');
        $q->execute([$id]);
        if (!($r = $q->fetch())) flash('Rezervácia sa nenašla.', 'err');
        else {
            [$ok, $m] = sms_manual((string)$r['phone'], (string)($_POST['text'] ?? ''));
            $ok ? flash('SMS odišla: ' . $r['name'] . ' (' . $m . ').') : flash('SMS sa nepodarilo odoslať: ' . $m, 'err');
        }
    } elseif (isset($_POST['sms_session'])) {
        // ručná SMS všetkým z jednej lekcie: prihláseným, náhradníkom alebo obom
        [$class, $date, $time] = array_pad(explode('|', (string)($_POST['slot'] ?? ''), 3), 3, '');
        $who = (string)($_POST['who'] ?? 'booked');
        $statuses = ['booked' => "'on_site','paid'", 'wait' => "'waitlist'", 'all' => "'on_site','paid','waitlist'"][$who] ?? "'on_site','paid'";
        $text = (string)($_POST['text'] ?? '');
        if (!sms_enabled()) flash('SMS sú vypnuté alebo nenastavené (časť SMS správy).', 'err');
        elseif (trim($text) === '') flash('Napíšte text správy.', 'err');
        else {
            $q = $pdo->prepare("SELECT phone FROM reservations WHERE class_id = ? AND session_date = ? AND session_time = ? AND status IN ($statuses)");
            $q->execute([$class, $date, $time]);
            $sent = $failed = $noPhone = 0; $seen = [];
            foreach ($q->fetchAll(PDO::FETCH_COLUMN) as $phone) {
                $to = sms_normalize_phone((string)$phone);
                if ($to === null) { $noPhone++; continue; }
                if (isset($seen[$to])) continue;
                $seen[$to] = true;
                sms_manual($to, $text)[0] ? $sent++ : $failed++;
            }
            flash("SMS odišla: $sent." . ($failed ? " Nepodarilo sa: $failed." : '') . ($noPhone ? " Bez čísla: $noPhone (dajte vedieť telefonicky)." : ''), $failed || $noPhone ? 'warn' : 'ok');
        }
    } elseif (isset($_POST['attend'])) {
        $pdo->prepare("UPDATE reservations SET attended = 1 - attended WHERE id = ? AND status IN ('on_site','paid')")->execute([$id]);
    } elseif (isset($_POST['pay'])) {
        // jedno kliknutie: zaplatené (permanentkou / hotovosťou / prevodom / QR) a zároveň „prišla“
        $via = (string)$_POST['pay'];
        $row = $pdo->prepare("SELECT * FROM reservations WHERE id = ? AND status = 'on_site' AND paid_at IS NULL");
        $row->execute([$id]);
        if (!($r = $row->fetch())) {
            flash('Táto rezervácia je už zaplatená alebo sa nedá zaplatiť.', 'warn');
        } elseif ($via === 'pass') {
            $err = pass_charge_reservation($pdo, $r);
            if ($err) flash($err, 'err');
            else { $pdo->prepare('UPDATE reservations SET attended = 1 WHERE id = ?')->execute([$id]); flash($r['name'] . ': odpočítané z permanentky.'); }
        } elseif (isset($payLabels[$via])) {
            $pdo->prepare("UPDATE reservations SET paid_via = ?, paid_at = NOW(), attended = 1 WHERE id = ?")->execute([$via, $id]);
            flash($r['name'] . ': zaplatené (' . mb_strtolower($payLabels[$via]) . ').');
        }
    } elseif (isset($_POST['unpay'])) {
        $row = $pdo->prepare("SELECT * FROM reservations WHERE id = ? AND status = 'on_site'");
        $row->execute([$id]);
        if ($r = $row->fetch()) {
            if (pass_refund_reservation($pdo, $r)) flash('Platba je zrušená, kredit alebo vstup je späť na permanentke.');
            else $pdo->prepare("UPDATE reservations SET paid_via = NULL, paid_at = NULL WHERE id = ?")->execute([$id]);
        }
    } elseif (isset($_POST['add'])) {
        // ručne pridaná rezervácia (volala, napísala, prišla bez rezervácie)
        [$class, $date, $time] = array_pad(explode('|', (string)($_POST['slot'] ?? ''), 3), 3, '');
        $name = in_line($_POST['name'] ?? '', 120);
        $email = in_line($_POST['email'] ?? '', 190);
        $phone = in_line($_POST['phone'] ?? '', 30);
        if ($name === '' || !session_info($class, $date, $time)) {
            flash('Vyplňte meno a vyberte termín.', 'err');
        } elseif ($email !== '' && !filter_var($email, FILTER_VALIDATE_EMAIL)) {
            flash('E-mail nie je platný. Nechajte ho prázdny alebo ho opravte.', 'err');
        } else {
            $clientId = (int)($_POST['client_id'] ?? 0) ?: client_for($pdo, $name, $email, $phone);
            $pdo->prepare("INSERT INTO reservations (public_id, class_id, session_date, session_time, name, email, phone, status, pay_method, client_id, created_at)
                VALUES (?,?,?,?,?,?,?,'on_site','on_site',?,NOW())")
                ->execute([bin2hex(random_bytes(16)), $class, $date, $time, $name, $email, $phone, $clientId]);
            flash('Rezervácia pre ' . $name . ' je pridaná.');
        }
    }
    redirect($self);
}

admin_head('Rezervácie', 'reservations', 'Kto je prihlásený na ktorú lekciu. Pri príchode stačí jedno kliknutie na spôsob platby.');

if (!$pdo): ?>
<section class="card">
  <h2>Databáza nie je pripojená</h2>
  <p class="lead">Rezervácie sa teraz len posielajú e-mailom. Pre ukladanie vytvorte súbor <code>data/config.php</code> podľa <code>data/config.sample.php</code>.</p>
</section>
<?php admin_foot(); return; endif;

$where = match ($show) {
    'past' => "session_date < CURDATE() AND status NOT IN ('expired','pending') ORDER BY session_date DESC, session_time DESC, id LIMIT 300",
    'upcoming' => "session_date > CURDATE() AND status NOT IN ('expired','pending') ORDER BY session_date, session_time, class_id, id LIMIT 600",
    default => "session_date = CURDATE() AND status NOT IN ('expired','pending') ORDER BY session_time, class_id, id",
};
if ($one) {
    $st = $pdo->prepare("SELECT * FROM reservations WHERE class_id = ? AND session_date = ? AND session_time = ? AND status NOT IN ('expired','pending') ORDER BY id");
    $st->execute($one);
    $rows = $st->fetchAll();
} else $rows = $pdo->query("SELECT * FROM reservations WHERE $where")->fetchAll();
$tabCounts = $pdo->query("SELECT SUM(session_date = CURDATE()) t, SUM(session_date > CURDATE()) u FROM reservations WHERE status IN ('on_site','paid','waitlist')")->fetch();

$groups = [];
foreach ($rows as $r) $groups[$r['session_date'] . '|' . $r['session_time'] . '|' . $r['class_id']][] = $r;

$slots = [];
foreach (upcoming_sessions(28) as $s) {
    if ($s['cancelled'] || new DateTimeImmutable($s['date'] . ' ' . $s['time']) < new DateTimeImmutable('now -2 hours')) continue;
    $d = new DateTimeImmutable($s['date']);
    $slots[$s['class'] . '|' . $s['date'] . '|' . $s['time']] = days_sk()[(int)$d->format('N')] . ' ' . $d->format('j. n.') . ' ' . $s['time'] . ' – ' . $classes[$s['class']]['name'];
}
$days = days_sk();
$smsOn = sms_enabled();
?>
<section class="card">
  <div class="tabs">
    <?php if ($one): ?><span class="btn primary">Vybraná lekcia</span><?php endif; ?>
    <a class="btn<?= $show === 'today' ? ' primary' : ' ghost' ?>" href="<?= e(admin_url('reservations')) ?>">Dnes <span class="cnt"><?= (int)$tabCounts['t'] ?></span></a>
    <a class="btn<?= $show === 'upcoming' ? ' primary' : ' ghost' ?>" href="<?= e(admin_url('reservations', ['show' => 'upcoming'])) ?>">Nadchádzajúce <span class="cnt"><?= (int)$tabCounts['u'] ?></span></a>
    <a class="btn<?= $show === 'past' ? ' primary' : ' ghost' ?>" href="<?= e(admin_url('reservations', ['show' => 'past'])) ?>">Minulé</a>
  </div>
</section>

<?php if ($show !== 'past'): ?>
<section class="card">
  <details>
    <summary class="sum-h plus">Pridať rezerváciu ručne</summary>
    <form method="post" action="<?= e($self) ?>" style="margin-top:1rem">
      <?= csrf_field() ?>
      <div class="grid">
        <?php f_select('slot', 'Termín', $slots, '', ['class' => 'full']); ?>
        <?php f_text('name', 'Meno a priezvisko', '', ['required' => true, 'max' => 120]); ?>
        <?php f_text('phone', 'Telefón', '', ['max' => 30]); ?>
        <?php f_text('email', 'E-mail (nepovinné)', '', ['type' => 'email', 'max' => 190, 'hint' => 'Ak ho zadáte, pri zrušení lekcie jej príde e-mail.']); ?>
      </div>
      <div class="actions"><button class="btn primary" type="submit" name="add" value="1">Pridať rezerváciu</button></div>
    </form>
  </details>
</section>
<?php endif; ?>

<?php if (!$groups): ?>
<section class="card"><p style="margin:0"><?= $show === 'slot' ? 'Na túto lekciu zatiaľ nie je nikto prihlásený.' : ($show === 'today' ? 'Na dnes nie je nikto prihlásený. Ďalšie dni nájdete v „Nadchádzajúce“.' : 'Zatiaľ tu nie sú žiadne rezervácie.') ?></p></section>
<?php endif; ?>

<?php foreach ($groups as $key => $list):
    [$date, $time, $cid] = explode('|', $key);
    $ts = strtotime($date);
    $active = count(array_filter($list, fn($r) => in_array($r['status'], ['on_site', 'paid'], true)));
    $came = count(array_filter($list, fn($r) => $r['attended'] && in_array($r['status'], ['on_site', 'paid'], true)));
    $cap = session_info($cid, $date, $time)['capacity'] ?? (int)($classes[$cid]['capacity'] ?? 0); ?>
<section class="card sess">
  <header class="sess-h">
    <div><b><?= e($time) ?></b> <span class="sess-name" style="--c:<?= e($classes[$cid]['color'] ?? '#5a8a84') ?>"><?= e($classes[$cid]['name'] ?? $cid) ?></span>
      <small><?= e($days[(int)date('N', $ts)]) ?> <?= e(date('j. n. Y', $ts)) ?><?= ($who = session_instructor($cid, $date, $time)) !== '' ? ' · ' . e($who) : '' ?></small></div>
    <div><span class="tag wood"><?= $active ?> / <?= $cap ?> miest</span><?php if ($came): ?> <span class="tag">prišlo <?= $came ?></span><?php endif; ?>
      <?php if ($smsOn && $show !== 'past'):
        $waitN = count(array_filter($list, fn($r) => $r['status'] === 'waitlist')); ?>
        <button type="button" class="btn sm ghost" data-sms-session data-slot="<?= e($cid . '|' . $date . '|' . $time) ?>" data-booked="<?= $active ?>" data-wait="<?= $waitN ?>"
          data-sms-name="<?= e(($classes[$cid]['name'] ?? $cid) . ' ' . date('j.n.', $ts) . ' ' . ltrim($time, '0')) ?>"
          data-sms-text="<?= e('Organic Pilates: ' . ($classes[$cid]['name'] ?? $cid) . ' ' . date('j.n.', $ts) . ' ' . ltrim($time, '0') . ' – ') ?>">✉ SMS lekcii</button>
      <?php endif; ?></div>
  </header>
  <?php $bulk = 'bulk' . md5($key);
  $eligible = [];
  foreach ($list as $r) {
      if ($r['status'] === 'on_site' && $r['paid_at'] === null && $r['client_id'] && pass_find($pdo, (int)$r['client_id'], $r['class_id'], $r['session_date'])) $eligible[$r['id']] = true;
  }
  if ($eligible): ?>
  <form method="post" action="<?= e($self) ?>" id="<?= $bulk ?>" class="bulkbar"><?= csrf_field() ?>
    <span>Označené klientky majú platnú permanentku (<?= count($eligible) ?>).</span>
    <button class="btn sm primary" type="submit" name="pay_bulk" value="1" data-confirm="Odpočítať lekciu z permanentky všetkým označeným?">✓ Odpočítať označeným</button>
  </form>
  <?php endif; ?>
  <div class="rlist">
  <?php foreach ($list as $r):
    $state = $r['status'];
    $live = in_array($state, ['on_site', 'paid'], true);
    $isPaid = $r['paid_at'] !== null || $state === 'paid';
    $pf = ($state === 'on_site' && !$isPaid && $r['client_id']) ? pass_find($pdo, (int)$r['client_id'], $r['class_id'], $r['session_date']) : null;
    $bal = $r['client_id'] ? client_balance($pdo, (int)$r['client_id']) : null; ?>
    <div class="rrow<?= in_array($state, ['cancelled', 'refunded'], true) ? ' dim' : '' ?>">
      <div class="who">
        <?php if (isset($eligible[$r['id']])): ?><input type="checkbox" class="pick" form="<?= $bulk ?>" name="ids[]" value="<?= (int)$r['id'] ?>" checked aria-label="Odpočítať – <?= e($r['name']) ?>"><?php endif; ?>
        <?php if ($r['client_id']): ?><a href="<?= e(admin_url('client', ['id' => (int)$r['client_id']])) ?>"><b><?= e($r['name']) ?></b></a><?php else: ?><b><?= e($r['name']) ?></b><?php endif; ?>
        <?php if ($state !== 'on_site'): ?><span class="tag<?= $state === 'waitlist' ? ' wood' : '' ?>"><?= e($labels[$state] ?? $state) ?></span><?php endif; ?>
        <?php if ($state === 'waitlist' && !empty($r['offered_at'])): ?><span class="tag ok">miesto ponúknuté <?= e(date('j.n. H:i', strtotime((string)$r['offered_at']))) ?></span><?php endif; ?>
        <small><?= e($r['phone']) ?><?= $r['email'] !== '' ? ' · ' . e($r['email']) : '' ?></small>
        <?php if ($bal && ($bal['cents'] > 0 || $bal['entries'] > 0)): ?>
          <small class="bal">Permanentka: <b><?= e(implode(' · ', array_filter([$bal['cents'] > 0 ? reservation_money($bal['cents']) : '', $bal['entries'] > 0 ? plural_entries($bal['entries']) : '']))) ?></b></small>
        <?php endif; ?>
      </div>
      <form method="post" action="<?= e($self) ?>" class="acts"><?= csrf_field() ?><input type="hidden" name="id" value="<?= (int)$r['id'] ?>">
        <?php if ($state === 'on_site' && !$isPaid): ?>
          <?php if ($pf): ?>
            <button class="btn sm primary" name="pay" value="pass">✓ Permanentka −<?= e($pf['cost']['cents'] ? reservation_money($pf['cost']['cents']) : '1 vstup') ?></button>
          <?php endif; ?>
          <button class="btn sm" name="pay" value="cash">Hotovosť</button>
          <button class="btn sm" name="pay" value="transfer">Prevod</button>
          <button class="btn sm" name="pay" value="qr">QR</button>
        <?php elseif ($state === 'paid'): ?>
          <span class="tag ok">✓ Zaplatené online</span>
          <button class="btn sm<?= $r['attended'] ? ' primary' : ' ghost' ?>" name="attend" value="1"><?= $r['attended'] ? '✓ Prišla' : 'Prišla' ?></button>
        <?php elseif ($state === 'on_site'): ?>
          <span class="tag ok">✓ <?= e($r['paid_via'] === 'pass' ? 'Permanentka (' . ((int)$r['charged_cents'] ? reservation_money((int)$r['charged_cents']) : '1 vstup') . ')' : ($payLabels[$r['paid_via']] ?? 'Zaplatené')) ?></span>
          <?php if (!$r['attended']): ?><button class="btn sm ghost" name="attend" value="1">Prišla</button><?php else: ?><span class="tag">prišla</span><?php endif; ?>
          <button class="btn sm ghost" name="unpay" value="1" data-confirm="Zrušiť označenie platby? Ak bola z permanentky, kredit sa vráti." title="Zrušiť platbu">↺</button>
        <?php endif; ?>
        <?php if ($state === 'waitlist'): ?><button class="btn sm primary" name="confirm" value="1">Potvrdiť miesto</button><?php endif; ?>
        <?php if ($smsOn && in_array($state, ['on_site', 'paid', 'waitlist'], true) && sms_normalize_phone((string)$r['phone'])): ?>
          <button type="button" class="btn sm ghost" data-sms data-sms-id="<?= (int)$r['id'] ?>" data-sms-name="<?= e($r['name']) ?>"
            data-sms-text="<?= e('Organic Pilates: ' . sms_when($r) . ' – ') ?>" title="Poslať SMS">✉ SMS</button>
        <?php endif; ?>
        <?php if (in_array($state, ['on_site', 'waitlist', 'paid', 'pending'], true)): ?>
          <button class="btn sm ghost danger" name="cancel" value="1" data-confirm="Zrušiť túto rezerváciu?" title="Zrušiť rezerváciu">Zrušiť</button>
        <?php endif; ?>
      </form>
    </div>
  <?php endforeach; ?>
  </div>
</section>
<?php endforeach; ?>
<?php if ($smsOn):
    admin_sms_dialog('smsOne', $self, 'sms', 'SMS pre', '<input type="hidden" name="id" value="">');
    admin_sms_dialog('smsSession', $self, 'sms_session', 'SMS lekcii', '<input type="hidden" name="slot" value="">
      <div class="fld"><label><span>Komu</span><select name="who"><option value="booked" data-label="Prihláseným">Prihláseným</option><option value="wait" data-label="Náhradníkom">Náhradníkom</option><option value="all" data-label="Všetkým">Všetkým</option></select></label></div>');
endif; ?>
<?php admin_foot();
