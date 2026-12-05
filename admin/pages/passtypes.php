<?php
defined('ADMIN') or exit;
require_once __DIR__ . '/../../includes/booking.php';

if ($_SERVER['REQUEST_METHOD'] === 'POST') {
    csrf_check();
    if (isset($_POST['reset'])) {
        $r = content_unset('passes');
        if ($r === true) { pass_sync_price_tables(); flash('Ceny permanentiek sú vrátené na cenník z 1. 5. 2026.'); } else flash((string)$r, 'err');
        redirect(admin_url('passtypes'));
    }
    $defaults = pass_catalog_defaults();
    $in = is_array($_POST['p'] ?? null) ? $_POST['p'] : [];
    $out = []; $bad = [];
    foreach ($defaults as $id => $d) {
        $r = is_array($in[$id] ?? null) ? $in[$id] : [];
        $price = parse_cents((string)($r['price'] ?? ''));
        $months = in_int($r['months'] ?? '', 1, 24, 0);
        if (!$price || $price <= 0 || !$months) { $bad[] = $d['label'] ?? ('Kredit ' . intdiv($d['price'], 100) . ' €'); continue; }
        $o = ['price' => $price, 'months' => $months];
        if ($d['regular'] !== null) $o['regular'] = parse_cents((string)($r['regular'] ?? '')) ?: 0;
        if ($d['kind'] === 'credit') {
            $mat = parse_cents((string)($r['mat'] ?? '')); $ref = parse_cents((string)($r['reformer'] ?? ''));
            if (!$mat || !$ref || $mat <= 0 || $ref <= 0) { $bad[] = 'Kredit ' . intdiv($d['price'], 100) . ' € (sadzby)'; continue; }
            $o['mat'] = $mat; $o['reformer'] = $ref;
        } else {
            $n = in_int($r['entries'] ?? '', 1, 100, 0);
            if (!$n) { $bad[] = $d['label'] . ' (vstupy)'; continue; }
            $o['entries'] = $n;
        }
        $out[$id] = $o;
    }
    if ($bad) {
        flash('Niektoré riadky majú neplatné hodnoty a neuložili sa: ' . implode(', ', array_slice($bad, 0, 6)) . '. Ceny píšte ako 38 alebo 9,50.', 'err');
    }
    if ($out) {
        $ov = content_load();
        $ov['passes'] = $out + (array)($ov['passes'] ?? []);
        $r = content_save($ov);
        if ($r !== true) { flash((string)$r, 'err'); redirect(admin_url('passtypes')); }
        $msg = 'Ceny permanentiek sú uložené. Už vydané permanentky klientok sa nemenia.';
        if (!empty($_POST['sync'])) {
            $s = pass_sync_price_tables();
            $msg .= $s === true ? ' Tabuľky cenníka na webe sú aktualizované.' : ' Tabuľky cenníka sa nepodarilo aktualizovať: ' . $s;
        }
        flash($msg, $bad ? 'warn' : 'ok');
    }
    redirect(admin_url('passtypes'));
}

admin_head('Permanentky a ceny', 'passtypes', 'Ceny, platnosť a odpočty všetkých permanentiek na jednom mieste. Zmena sa prejaví pri novo predaných permanentkách a v cenníku na webe.');
$cat = pass_catalog();
$groups = [];
foreach ($cat as $t) $groups[$t['group']][] = $t;
$inp = fn(string $id, string $k, string $v, int $size = 7) => '<input type="text" name="p[' . e($id) . '][' . $k . ']" value="' . e($v) . '" size="' . $size . '" inputmode="decimal" aria-label="' . e($k) . '">';
$num = fn(int $cents): string => $cents % 100 === 0 ? (string)intdiv($cents, 100) : number_format($cents / 100, 2, ',', '');
?>
<form method="post" class="track">
  <?= csrf_field() ?>
  <div class="note" style="margin-bottom:1rem">
    <b>Kredit</b> (skupinové cvičenia): klientka zaplatí cenu a dostane rovnako vysoký kredit, z ktorého sa za lekciu odpočíta sadzba (podložky/barre a reformer).
    <b>Vstupy</b> (Vital Pilates, individuálne): pevný počet vstupov, jedna lekcia = jeden vstup.
    Ceny „Jednorazový“ vstup sa menia v časti <a href="<?= e(admin_url('prices')) ?>">Ceny</a>.
  </div>

  <?php foreach ($groups as $g => $list): $credit = $list[0]['kind'] === 'credit'; ?>
  <section class="card">
    <h2><?= e($g) ?></h2>
    <table class="tbl ptbl">
      <thead><tr>
        <th>Permanentka</th><th>Cena €</th><?php if ($list[0]['regular'] !== null): ?><th>Bežná cena €</th><?php endif; ?><th>Platnosť (mes.)</th>
        <?php if ($credit): ?><th>Odpočet podložky/barre €</th><th>Odpočet reformer €</th><?php else: ?><th>Počet vstupov</th><th>Cena za vstup</th><?php endif; ?>
      </tr></thead>
      <tbody>
      <?php foreach ($list as $t): ?>
        <tr>
          <td><b><?= e($t['name']) ?></b></td>
          <td><?= $inp($t['id'], 'price', $num($t['price'])) ?></td>
          <?php if ($list[0]['regular'] !== null): ?><td><?= $inp($t['id'], 'regular', $num((int)$t['regular'])) ?></td><?php endif; ?>
          <td><?= $inp($t['id'], 'months', (string)$t['months'], 4) ?></td>
          <?php if ($credit): ?>
            <td><?= $inp($t['id'], 'mat', $num($t['rates']['mat'])) ?></td>
            <td><?= $inp($t['id'], 'reformer', $num($t['rates']['reformer'])) ?></td>
          <?php else: ?>
            <td><?= $inp($t['id'], 'entries', (string)$t['entries'], 4) ?></td>
            <td><?= e(euro((int)round($t['price'] / $t['entries']))) ?></td>
          <?php endif; ?>
        </tr>
      <?php endforeach; ?>
      </tbody>
    </table>
  </section>
  <?php endforeach; ?>

  <section class="card">
    <?php f_check('sync', 'Aktualizovať aj tabuľky cenníka na webe', true, 'Prepíše riadky s permanentkami v cenníku podľa týchto hodnôt. Riadky „Jednorazový“ ostanú nezmenené.'); ?>
  </section>
  <?php f_actions('Vrátiť všetky ceny permanentiek na cenník z 1. 5. 2026?'); ?>
</form>
<?php admin_foot();
