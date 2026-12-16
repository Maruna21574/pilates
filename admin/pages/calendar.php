<?php
defined('ADMIN') or exit;
require_once __DIR__ . '/../../includes/booking.php';

$pdo = db();
$days = days_sk();

// zobrazený týždeň (pondelok – nedeľa)
$w = DateTimeImmutable::createFromFormat('!Y-m-d', (string)($_GET['w'] ?? '')) ?: new DateTimeImmutable('today');
$monday = $w->modify('-' . ((int)$w->format('N') - 1) . ' day');
$sunday = $monday->modify('+6 day');
$back = fn() => admin_url('calendar', ['w' => $monday->format('Y-m-d')]);

if ($pdo && $_SERVER['REQUEST_METHOD'] === 'POST') {
    csrf_check();
    [$class, $date, $time] = array_pad(explode('|', (string)($_POST['slot'] ?? ''), 3), 3, '');
    $newTime = (string)($_POST['time'] ?? '');
    $who = (string)($_POST['instructor'] ?? '');
    $capacity = in_int($_POST['capacity'] ?? '', 1, 60, 0) ?: null;
    $validTime = (bool)preg_match('/^([01][0-9]|2[0-3]):[0-5][0-9]$/', $newTime);

    if (isset($_POST['add'])) {
        $class = (string)($_POST['class'] ?? ''); $date = (string)($_POST['date'] ?? '');
        $d = DateTimeImmutable::createFromFormat('!Y-m-d', $date);
        if (!isset($classes[$class]) || !$d || $d->format('Y-m-d') !== $date || $date < date('Y-m-d') || !$validTime) {
            flash('Vyberte cvičenie a čas.', 'err');
        } elseif (session_info($class, $date, $newTime)) {
            flash('Takáto lekcia v ten deň už je.', 'err');
        } else {
            session_save_extra($pdo, $class, $date, $newTime, $capacity, $who);
            flash('Lekcia ' . $classes[$class]['name'] . ' ' . $d->format('j. n.') . ' o ' . $newTime . ' je pridaná a hneď sa zobrazí na webe.');
        }
    } elseif (isset($_POST['restore'])) {
        $pdo->prepare("DELETE FROM session_overrides WHERE class_id = ? AND session_date = ? AND session_time = ? AND kind = 'cancelled'")->execute([$class, $date, $time]);
        flash('Lekcia je znova v ponuke. Zrušené rezervácie sa neobnovia.');
    } elseif (!session_info($class, $date, $time) || new DateTimeImmutable("$date $time") < new DateTimeImmutable('now')) {
        flash('Túto lekciu už nie je možné zmeniť.', 'err');
    } elseif (isset($_POST['cancel'])) {
        $st = $pdo->prepare("SELECT name, phone FROM reservations WHERE class_id = ? AND session_date = ? AND session_time = ? AND status IN ('paid','on_site','waitlist','pending')");
        $st->execute([$class, $date, $time]);
        $call = array_map(fn($p) => trim($p['name'] . ' ' . $p['phone']), $st->fetchAll());
        $r = session_cancel_slot($pdo, $class, $date, $time);
        $msg = 'Lekcia je zrušená a zmizla z webu.';
        if ($r['cancelled']) $msg .= " Zrušených rezervácií: {$r['cancelled']}. Dajte vedieť: " . implode(', ', $call) . '.';
        flash($msg, $r['cancelled'] ? 'warn' : 'ok');
    } elseif (isset($_POST['save'])) {
        if (!$validTime) {
            flash('Zadajte čas začiatku.', 'err');
        } elseif ($newTime === $time) {
            session_save_extra($pdo, $class, $date, $time, $capacity, $who);
            flash('Úprava je uložená (platí len pre tento deň).');
        } elseif (session_info($class, $date, $newTime)) {
            flash('O ' . $newTime . ' už v ten deň rovnaká lekcia je.', 'err');
        } else {
            $st = $pdo->prepare("SELECT name, phone FROM reservations WHERE class_id = ? AND session_date = ? AND session_time = ? AND status IN ('paid','on_site','waitlist','pending')");
            $st->execute([$class, $date, $time]);
            $call = array_map(fn($p) => trim($p['name'] . ' ' . $p['phone']), $st->fetchAll());
            session_save_extra($pdo, $class, $date, $newTime, $capacity, $who);
            $pdo->prepare("UPDATE reservations SET session_time = ? WHERE class_id = ? AND session_date = ? AND session_time = ? AND status IN ('paid','on_site','waitlist','pending')")
                ->execute([$newTime, $class, $date, $time]);
            session_hide($pdo, $class, $date, $time);
            flash('Lekcia je presunutá na ' . $newTime . ' (len v tento deň).' . ($call ? ' Rezervácie sa presunuli s ňou. O novom čase dajte vedieť: ' . implode(', ', $call) . '.' : ''), $call ? 'warn' : 'ok');
        }
    }
    redirect($back());
}

admin_head('Týždenný kalendár', 'calendar', 'Všetky lekcie a prihlásení v jednom týždni. Zmeny tu platia len pre vybraný deň, pravidelný týždeň upravujete v časti Rozvrh.');

if (!$pdo): ?>
<section class="card"><h2>Databáza nie je pripojená</h2></section>
<?php admin_foot(); return; endif;

$range = [$monday->format('Y-m-d'), $sunday->format('Y-m-d')];
$st = $pdo->prepare('SELECT class_id, session_date, session_time, kind, capacity, instructor FROM session_overrides WHERE session_date BETWEEN ? AND ?');
$st->execute($range);
$over = [];
foreach ($st->fetchAll() as $x) $over[session_key($x['class_id'], $x['session_date'], $x['session_time'])] = $x;

$st = $pdo->prepare("SELECT class_id, session_date, session_time, status, name, client_id, attended FROM reservations
    WHERE session_date BETWEEN ? AND ? AND status IN ('on_site','paid','waitlist') ORDER BY id");
$st->execute($range);
$people = [];
foreach ($st->fetchAll() as $x) $people[session_key($x['class_id'], $x['session_date'], $x['session_time'])][] = $x;

$week = [];
for ($i = 0; $i < 7; $i++) {
    $d = $monday->modify("+$i day");
    $date = $d->format('Y-m-d');
    $list = [];
    $put = function (string $class, string $time) use (&$list, $date, $over, $classes, $schedule, $d) {
        if (!isset($classes[$class])) return;
        $k = session_key($class, $date, $time);
        $o = $over[$k] ?? null;
        $instr = '';
        foreach ($schedule as $s) if ($s['class'] === $class && $s['day'] === (int)$d->format('N') && $s['time'] === $time) $instr = $s['instructor'] ?? '';
        if ($o && $o['kind'] === 'extra') $instr = (string)$o['instructor'];
        $list[$k] = ['class' => $class, 'time' => $time, 'instructor' => $instr, 'cancelled' => $o && $o['kind'] === 'cancelled',
            'capacity' => (int)(($o['capacity'] ?? 0) ?: $classes[$class]['capacity'])];
    };
    foreach ($schedule as $s) if ($s['day'] === $i + 1) $put($s['class'], $s['time']);
    foreach ($over as $o) if ($o['session_date'] === $date && $o['kind'] === 'extra') $put($o['class_id'], $o['session_time']);
    foreach ($people as $k => $rows) if ($rows[0]['session_date'] === $date) $put($rows[0]['class_id'], $rows[0]['session_time']);   // minulé týždne: aj po zmene rozvrhu
    uasort($list, fn($a, $b) => [$a['time'], $a['class']] <=> [$b['time'], $b['class']]);
    $week[$date] = $list;
}

$classOpts = array_map(fn($c) => $c['name'], $classes);
$whoOpts = ['' => '— neurčená —'] + array_column($instructors, 'name', 'id');
$select = function (string $name, array $opts, string $sel) {
    echo '<select name="' . e($name) . '">';
    foreach ($opts as $v => $l) echo '<option value="' . e((string)$v) . '"' . ((string)$v === $sel ? ' selected' : '') . '>' . e($l) . '</option>';
    echo '</select>';
};
$now = new DateTimeImmutable('now');
?>
<section class="card cal-nav">
  <a class="btn sm ghost" href="<?= e(admin_url('calendar', ['w' => $monday->modify('-7 day')->format('Y-m-d')])) ?>">← Predošlý</a>
  <strong><?= e($monday->format('j. n.')) ?> – <?= e($sunday->format('j. n. Y')) ?></strong>
  <a class="btn sm ghost" href="<?= e(admin_url('calendar')) ?>">Tento týždeň</a>
  <a class="btn sm ghost" href="<?= e(admin_url('calendar', ['w' => $monday->modify('+7 day')->format('Y-m-d')])) ?>">Ďalší →</a>
</section>

<div class="cal">
<?php foreach ($week as $date => $list): $d = new DateTimeImmutable($date); $past = $date < date('Y-m-d'); ?>
  <section class="cal-day<?= $date === date('Y-m-d') ? ' today' : '' ?><?= $past ? ' past' : '' ?>">
    <h3><?= e($days[(int)$d->format('N')]) ?> <small><?= e($d->format('j. n.')) ?></small></h3>
    <?php if (!$list): ?><p class="cal-empty">Žiadne lekcie</p><?php endif; ?>
    <?php foreach ($list as $k => $s):
        $all = $people[$k] ?? [];
        $in = array_values(array_filter($all, fn($p) => $p['status'] !== 'waitlist'));
        $wait = array_values(array_filter($all, fn($p) => $p['status'] === 'waitlist'));
        $slot = $s['class'] . '|' . $date . '|' . $s['time'];
        $open = !$s['cancelled'] && new DateTimeImmutable("$date {$s['time']}") >= $now; ?>
      <article class="cal-item<?= $s['cancelled'] ? ' off' : '' ?><?= count($in) >= $s['capacity'] ? ' full' : '' ?>" style="border-left-color:<?= e($classes[$s['class']]['color'] ?? '#5a8a84') ?>">
        <div class="cal-top"><b><?= e($s['time']) ?></b><?php if (!$s['cancelled'] && is_staff()): ?><span><?= count($in) ?> / <?= (int)$s['capacity'] ?></span><?php elseif (!$s['cancelled']): ?><a href="<?= e(admin_url('reservations', ['slot' => $slot])) ?>" title="Otvoriť lekciu a odpočítať"><?= count($in) ?> / <?= (int)$s['capacity'] ?> →</a><?php else: ?><span class="tag">zrušená</span><?php endif; ?></div>
        <div class="cal-name"><?= e($classes[$s['class']]['name']) ?><?= ($n = instructor_name($s['instructor'])) !== '' ? ' <small>· ' . e($n) . '</small>' : '' ?></div>
        <?php if ($in || $wait): ?>
        <ul class="cal-people">
          <?php foreach ($in as $p): ?><li><?= $p['attended'] ? '✓ ' : '' ?><?php if ($p['client_id']): ?><a href="<?= e(admin_url('client', ['id' => (int)$p['client_id']])) ?>"><?= e($p['name']) ?></a><?php else: ?><?= e($p['name']) ?><?php endif; ?></li><?php endforeach; ?>
          <?php foreach ($wait as $p): ?><li class="wait"><?= e($p['name']) ?> (náhradník)</li><?php endforeach; ?>
        </ul>
        <?php endif; ?>
        <?php if ($open): ?>
        <details class="cal-edit">
          <summary>Upraviť</summary>
          <form method="post"><?= csrf_field() ?><input type="hidden" name="slot" value="<?= e($slot) ?>">
            <label>Čas <input type="time" name="time" value="<?= e($s['time']) ?>" required></label>
            <label>Inštruktorka <?php $select('instructor', $whoOpts, (string)$s['instructor']); ?></label>
            <label>Počet miest <input type="number" name="capacity" min="1" max="60" value="<?= (int)$s['capacity'] ?>"></label>
            <button class="btn sm primary" type="submit" name="save" value="1">Uložiť</button>
            <button class="btn sm ghost danger" type="submit" name="cancel" value="1" data-confirm="Zrušiť lekciu <?= e($s['time']) ?> dňa <?= e($d->format('j. n.')) ?>? Rezervácie prihlásených sa zrušia.">Zrušiť lekciu</button>
          </form>
        </details>
        <?php elseif ($s['cancelled'] && !$past): ?>
        <form method="post"><?= csrf_field() ?><input type="hidden" name="slot" value="<?= e($slot) ?>"><button class="btn sm ghost" type="submit" name="restore" value="1">Obnoviť</button></form>
        <?php endif; ?>
      </article>
    <?php endforeach; ?>
    <?php if (!$past): ?>
    <details class="cal-edit cal-add">
      <summary>+ Pridať lekciu</summary>
      <form method="post"><?= csrf_field() ?><input type="hidden" name="date" value="<?= e($date) ?>">
        <label>Cvičenie <?php $select('class', $classOpts, (string)array_key_first($classes)); ?></label>
        <label>Čas <input type="time" name="time" value="18:00" required></label>
        <label>Inštruktorka <?php $select('instructor', $whoOpts, ''); ?></label>
        <button class="btn sm primary" type="submit" name="add" value="1">Pridať</button>
      </form>
    </details>
    <?php endif; ?>
  </section>
<?php endforeach; ?>
</div>
<?php admin_foot();
