<?php
defined('ADMIN') or exit;

if ($_SERVER['REQUEST_METHOD'] === 'POST') {
    csrf_check();
    $p = is_array($_POST['price'] ?? null) ? $_POST['price'] : [];
    $ov = content_load();
    $list = classes_as_list($classes);
    foreach ($list as &$row) $row['price'] = in_line($p[$row['id']] ?? '', 40);
    unset($row);
    $ov['classes'] = $list;
    $ind = $ov['individual'] ?? [];
    $ind += ['name' => $individual['name'], 'tag' => $individual['tag'], 'lead' => $individual['lead'], 'text' => $individual['text'], 'for' => $individual['for'], 'images' => $individual['images'], 'pos' => $individual['pos'] ?? ''];
    $vars = $individual['variants'];
    foreach ($vars as $k => &$v) $v['price'] = in_line($p['_ind'][$k] ?? '', 40);
    unset($v);
    $ind['variants'] = $vars;
    $ind['price'] = $vars[0]['price'] ?? '';
    $ov['individual'] = $ind;
    $r = content_save($ov);
    $r === true ? flash('Ceny sú uložené a zobrazia sa v cenníku.') : flash((string)$r, 'err');
    redirect(admin_url('prices'));
}

admin_head('Ceny', 'prices', 'Zmeňte ceny na jednom mieste. Zobrazia sa v cenníku. Píšte ich tak, ako sa majú zobraziť (napr. „12 €“).');
?>
<form method="post" class="track">
  <?= csrf_field() ?>
  <section class="card">
    <h2>Služby</h2>
    <table class="tbl">
      <thead><tr><th>Služba</th><th>Cena</th></tr></thead>
      <tbody>
        <?php foreach ($classes as $id => $c): ?>
          <tr>
            <td><?php if (!empty($c['images'][0])): ?><img class="thumb" src="../<?= e(media($c['images'][0])) ?>" alt=""><?php endif; ?><strong><?= e($c['name']) ?></strong> <span class="tag"><?= (int)$c['capacity'] === 1 ? '1 osoba' : 'max. ' . (int)$c['capacity'] . ' osôb' ?></span></td>
            <td style="width:220px"><input type="text" name="price[<?= e($id) ?>]" value="<?= e((string)($c['price'] ?? '')) ?>" maxlength="40" placeholder="napr. 12 €" aria-label="Cena – <?= e($c['name']) ?>"></td>
          </tr>
        <?php endforeach; ?>
        <?php foreach ($individual['variants'] as $k => $v): ?>
        <tr>
          <td><?php if (!empty($individual['images'][0])): ?><img class="thumb" src="../<?= e(media($individual['images'][0])) ?>" alt=""><?php endif; ?><strong><?= e($individual['name']) ?></strong> <span class="tag"><?= e($v['label']) ?></span></td>
          <td><input type="text" name="price[_ind][<?= (int)$k ?>]" value="<?= e($v['price']) ?>" maxlength="40" placeholder="napr. 35 €" aria-label="Cena – individuálne, <?= e($v['label']) ?>"></td>
        </tr>
        <?php endforeach; ?>
      </tbody>
    </table>
  </section>
  <p class="note" style="margin:1rem 0">Boxy členstva, kredity a tabuľky na stránke Cenník upravíte v časti <a href="<?= e(admin_url('pricelist')) ?>">Cenník na webe</a>.</p>
  <?php f_actions(); ?>
</form>
<?php admin_foot();
