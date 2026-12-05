<?php
defined('ADMIN') or exit;
require_once __DIR__ . '/../../includes/booking.php';

$pdo = db();
$days = days_sk();

if ($pdo && $_SERVER['REQUEST_METHOD'] === 'POST') {
    csrf_check();
    if (isset($_POST['add'])) {
        // jednorazová lekcia navyše (mimo týždenného rozvrhu)
        $class = (string)($_POST['class'] ?? ''); $date = (string)($_POST['date'] ?? ''); $time = (string)($_POST['time'] ?? '');
        $capacity = in_int($_POST['capacity'] ?? '', 1, 60, 0);
        $d = DateTimeImmutable::createFromFormat('!Y-m-d', $date);
        if (!isset($classes[$class]) || !$d || $d->format('Y-m-d') !== $date || $date < date('Y-m-d') || !preg_match('/^([01][0-9]|2[0-3]):[0-5][0-9]$/', $time)) {
            flash('Vyberte cvičenie, dátum (nie v minulosti) a čas.', 'err');
        } else {
            $pdo->prepare("INSERT INTO session_overrides (class_id, session_date, session_time, kind, capacity) VALUES (?,?,?,'extra',?)
                ON DUPLICATE KEY UPDATE kind = 'extra', capacity = VALUES(capacity)")->execute([$class, $date, $time, $capacity ?: null]);
            flash('Lekcia ' . $classes[$class]['name'] . ' ' . $d->format('j. n. Y') . ' o ' . $time . ' je pridaná a hneď sa zobrazí na webe.');
        }
    } elseif (isset($_POST['cancel']) || isset($_POST['restore'])) {
        [$class, $date, $time] = array_pad(explode('|', (string)($_POST['slot'] ?? ''), 3), 3, '');
        $info = session_info($class, $date, $time);
        if (isset($_POST['restore'])) {
            $pdo->prepare("DELETE FROM session_overrides WHERE class_id = ? AND session_date = ? AND session_time = ? AND kind = 'cancelled'")->execute([$class, $date, $time]);
            flash('Lekcia je znova v ponuke. Pôvodné rezervácie zostali zrušené, klientky sa môžu prihlásiť nanovo.');
        } elseif ($info) {
            $st = $pdo->prepare("SELECT kind FROM session_overrides WHERE class_id = ? AND session_date = ? AND session_time = ?");
            $st->execute([$class, $date, $time]);
            if ($st->fetchColumn() === 'extra') {
                $pdo->prepare("DELETE FROM session_overrides WHERE class_id = ? AND session_date = ? AND session_time = ?")->execute([$class, $date, $time]);
            } else {
                $pdo->prepare("INSERT INTO session_overrides (class_id, session_date, session_time, kind) VALUES (?,?,?,'cancelled')
                    ON DUPLICATE KEY UPDATE kind = 'cancelled'")->execute([$class, $date, $time]);
            }
            $r = session_cancel_reservations($pdo, $class, $date, $time);
            $msg = 'Lekcia je zrušená a zmizla z webu.';
            if ($r['cancelled']) $msg .= " Zrušených rezervácií: {$r['cancelled']}, e-mail dostalo {$r['mailed']}" . (sms_auto_enabled() ? ", SMS {$r['sms']}" : '') . '.';
            if ($r['cancelled'] > $r['reached']) $msg .= ' Ostatným (bez e-mailu a funkčného čísla) dajte vedieť telefonicky.';
            if ($r['paid_online']) $msg .= " Online zaplatené ({$r['paid_online']}) vráťte v Stripe.";
            flash($msg, $r['cancelled'] > $r['reached'] ? 'warn' : 'ok');
        }
    }
    redirect(admin_url('sessions'));
}

admin_head('Termíny lekcií', 'sessions', 'Pridajte jednorazovú lekciu alebo zrušte konkrétny termín. Pravidelný týždenný rozvrh upravujete v časti Rozvrh.');

if (!$pdo): ?>
<section class="card"><h2>Databáza nie je pripojená</h2><p class="lead">Úpravy termínov fungujú až s databázou (<code>data/config.php</code>).</p></section>
<?php admin_foot(); return; endif;

$counts = [];
foreach ($pdo->query("SELECT class_id, session_date, session_time, status, COUNT(*) n FROM reservations
    WHERE session_date >= CURDATE() AND status IN ('on_site','paid','waitlist') GROUP BY class_id, session_date, session_time, status")->fetchAll() as $c) {
    $k = session_key($c['class_id'], $c['session_date'], $c['session_time']);
    $t = $c['status'] === 'waitlist' ? 'wait' : 'res';
    $counts[$k][$t] = ($counts[$k][$t] ?? 0) + (int)$c['n'];
}
$classOpts = array_map(fn($c) => $c['name'], $classes);
?>
<section class="card">
  <h2>Pridať jednorazovú lekciu</h2>
  <p class="lead">Napríklad lekcia navyše cez víkend alebo v sviatok. Hneď sa zobrazí v rezervácii na webe.</p>
  <form method="post">
    <?= csrf_field() ?>
    <div class="grid">
      <?php f_select('class', 'Cvičenie', $classOpts, (string)array_key_first($classes)); ?>
      <?php f_text('date', 'Dátum', '', ['type' => 'date', 'required' => true, 'attrs' => 'min="' . date('Y-m-d') . '"']); ?>
      <?php f_text('time', 'Čas začiatku', '18:00', ['type' => 'time', 'required' => true]); ?>
      <?php f_text('capacity', 'Počet miest (nepovinné)', '', ['type' => 'number', 'min' => 1, 'max_n' => 60, 'hint' => 'Ak necháte prázdne, použije sa kapacita cvičenia. Na webe sa nezobrazuje.']); ?>
    </div>
    <div class="actions"><button class="btn primary" type="submit" name="add" value="1">Pridať lekciu</button></div>
  </form>
</section>

<section class="card">
  <h2>Najbližšie termíny</h2>
  <p class="lead">Zrušenie lekcie ju skryje z webu, zruší rezervácie aj náhradníkov a pošle im e-mail.</p>
  <table class="tbl">
    <thead><tr><th>Termín</th><th>Lekcia</th><th>Prihlásení</th><th></th></tr></thead>
    <tbody>
    <?php foreach (upcoming_sessions(56) as $s):
        $k = session_key($s['class'], $s['date'], $s['time']);
        $c = $counts[$k] ?? [];
        $ts = strtotime($s['date']);
        $slot = $s['class'] . '|' . $s['date'] . '|' . $s['time']; ?>
      <tr<?= $s['cancelled'] ? ' style="opacity:.55"' : '' ?>>
        <td><?= e($days[(int)date('N', $ts)]) ?> <?= e(date('j. n. Y', $ts)) ?> <b><?= e($s['time']) ?></b></td>
        <td><?= e($classes[$s['class']]['name']) ?>
          <?php if ($s['extra']): ?><span class="tag wood">jednorazová</span><?php endif; ?>
          <?php if ($s['cancelled']): ?><span class="tag">zrušená</span><?php endif; ?></td>
        <td><?= $s['cancelled'] ? '–' : ((int)($c['res'] ?? 0)) . ' / ' . $s['capacity'] . (!empty($c['wait']) ? ' · náhradníci: ' . (int)$c['wait'] : '') ?></td>
        <td>
          <form method="post" style="display:inline"><?= csrf_field() ?><input type="hidden" name="slot" value="<?= e($slot) ?>">
            <?php if ($s['cancelled']): ?>
              <button class="btn sm ghost" name="restore" value="1">Obnoviť lekciu</button>
            <?php else: ?>
              <button class="btn sm ghost danger" name="cancel" value="1"
                data-confirm="Zrušiť túto lekciu? Prihláseným klientkam sa pošle e-mail o zrušení.">Zrušiť lekciu</button>
            <?php endif; ?>
          </form>
        </td>
      </tr>
    <?php endforeach; ?>
    </tbody>
  </table>
</section>
<?php admin_foot();
