<?php
defined('ADMIN') or exit;
require_once __DIR__ . '/../../includes/pricing.php';

if ($_SERVER['REQUEST_METHOD'] === 'POST') {
    csrf_check();
    if (isset($_POST['reset'])) { reset_content('pricing', 'Cenník je vrátený na pôvodný (podľa PDF).'); redirect(admin_url('pricelist')); }
    $in = [
        'valid' => $_POST['valid'] ?? '', 'cards_title' => $_POST['cards_title'] ?? '',
        'cards' => is_array($_POST['c'] ?? null) ? $_POST['c'] : [],
        'groups' => is_array($_POST['g'] ?? null) ? $_POST['g'] : [],
        'terms_title' => $_POST['terms_title'] ?? '',
        'terms' => preg_split('/\r\n|\r|\n/', in_str($_POST['terms'] ?? '', 3000)) ?: [],
    ];
    save_content('pricing', pricing_clean($in), 'Cenník je uložený a zobrazí sa na webe.');
    redirect(admin_url('pricelist'));
}

function price_card_item(string $n, array $c): void {
    $name = trim((string)($c['name'] ?? '')); ?>
  <article class="item" data-del-msg="Odstrániť box „<?= e($name ?: 'nový box') ?>“?">
    <div class="item-h"><span class="num">1</span><strong data-empty="Nový box"><?= e($name ?: 'Nový box') ?></strong>
      <button type="button" class="iconbtn" data-up aria-label="Vyššie">↑</button>
      <button type="button" class="iconbtn" data-down aria-label="Nižšie">↓</button>
      <button type="button" class="iconbtn del" data-del aria-label="Odstrániť">×</button></div>
    <div class="grid three">
      <?php f_text("c[$n][name]", 'Názov', $name, ['max' => 60, 'required' => true, 'attrs' => 'data-title']); ?>
      <?php f_text("c[$n][freq]", 'Ako často', (string)($c['freq'] ?? ''), ['max' => 60, 'placeholder' => '1× týždenne']); ?>
      <?php f_text("c[$n][count]", 'Počet lekcií', (string)($c['count'] ?? ''), ['max' => 60, 'placeholder' => '4 lekcie']); ?>
      <?php f_text("c[$n][valid]", 'Platnosť', (string)($c['valid'] ?? ''), ['max' => 60, 'placeholder' => 'platnosť 1 mesiac']); ?>
      <?php f_text("c[$n][price]", 'Cena', (string)($c['price'] ?? ''), ['max' => 30, 'placeholder' => '36 €']); ?>
      <?php f_text("c[$n][per]", 'Cena za lekciu', (string)($c['per'] ?? ''), ['max' => 60, 'placeholder' => '9 € za lekciu']); ?>
    </div>
    <?php f_check("c[$n][highlight]", 'Zvýrazniť zlatým okrajom', !empty($c['highlight'])); ?>
  </article>
<?php }

$pr = pricing_get();
$groups = $pr['groups'];
$groups[] = ['title' => '', 'sub' => '', 'half' => false, 'rows' => []];   // prázdna skupina na pridanie novej
$cols = ['name' => ['Názov', '8 lekcií', 100], 'note' => ['Drobný text pod názvom', '33 € za lekciu', 200], 'old' => ['Bežne (preškrtnuté)', '312 €', 30], 'valid' => ['Platnosť', '2 mesiace', 40], 'price' => ['Cena', '264 €', 30]];

admin_head('Cenník na webe', 'pricelist', 'Všetko, čo je na stránke Cenník: boxy členstva, vstupy, kredity, individuálne lekcie a storno. Vianočné a iné balíky sú v časti Špeciálne balíky.');
?>
<form method="post" class="track">
  <?= csrf_field() ?>
  <section class="card">
    <div class="grid">
      <?php f_text('valid', 'Odkedy ceny platia', $pr['valid'], ['max' => 120, 'hint' => 'Zobrazí sa hore v cenníku. Ak necháte prázdne, nezobrazí sa nič.']); ?>
      <?php f_text('cards_title', 'Nadpis nad boxmi', $pr['cards_title'], ['max' => 80]); ?>
    </div>
  </section>
  <h2 style="margin:1.4rem 0 .6rem">Boxy hore</h2>
  <div data-repeater>
    <div class="items">
      <?php foreach ($pr['cards'] as $i => $c) price_card_item((string)$i, $c); ?>
    </div>
    <template><?php price_card_item('__N__', []); ?></template>
    <button type="button" class="btn add-row" data-add>+ Pridať box</button>
  </div>

  <h2 style="margin:1.8rem 0 .6rem">Tabuľky cien</h2>
  <p class="note" style="margin-bottom:1rem">Nový riadok pridáte vyplnením prázdneho riadka dole (po uložení pribudne ďalší). Riadok zmažete tak, že vymažete jeho názov. Celú tabuľku zmažete vymazaním jej nadpisu.</p>
  <?php foreach ($groups as $gi => $g): $rows = array_merge($g['rows'], [[], []]); ?>
  <section class="card">
    <div class="grid">
      <?php f_text("g[$gi][title]", $g['title'] === '' ? 'Nová tabuľka: nadpis' : 'Nadpis tabuľky', $g['title'], ['max' => 80]); ?>
      <?php f_text("g[$gi][sub]", 'Text pod nadpisom (nepovinné)', $g['sub'], ['max' => 200]); ?>
    </div>
    <?php f_check("g[$gi][half]", 'Zobraziť na polovicu šírky (dve tabuľky vedľa seba)', $g['half']); ?>
    <div style="overflow-x:auto;margin-top:.8rem"><table class="tbl pl-rows">
      <thead><tr><?php foreach ($cols as [$lbl]): ?><th><?= e($lbl) ?></th><?php endforeach; ?></tr></thead>
      <tbody>
      <?php foreach ($rows as $ri => $r): ?>
        <tr><?php foreach ($cols as $k => [$lbl, $ph, $max]): ?><td><input type="text" name="g[<?= (int)$gi ?>][rows][<?= (int)$ri ?>][<?= e($k) ?>]" value="<?= e((string)($r[$k] ?? '')) ?>" maxlength="<?= $max ?>"<?= $r ? '' : ' placeholder="' . e($ph) . '"' ?> aria-label="<?= e($lbl) ?>" style="min-width:<?= $k === 'note' ? '15rem' : ($k === 'name' ? '10rem' : '6rem') ?>"></td><?php endforeach; ?></tr>
      <?php endforeach; ?>
      </tbody>
    </table></div>
  </section>
  <?php endforeach; ?>

  <section class="card">
    <h2>Storno podmienky</h2>
    <?php f_text('terms_title', 'Nadpis', $pr['terms_title'], ['max' => 80]); ?>
    <?php f_area('terms', 'Text (každá podmienka na nový riadok)', implode("\n", $pr['terms']), ['rows' => 4, 'max' => 3000]); ?>
  </section>
  <?php f_actions('Vrátiť celý cenník na pôvodný (podľa PDF)?'); ?>
</form>
<?php admin_foot();
