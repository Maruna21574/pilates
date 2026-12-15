<?php
defined('ADMIN') or exit;

if ($_SERVER['REQUEST_METHOD'] === 'POST') {
    csrf_check();
    if (isset($_POST['reset'])) { reset_content('offers', 'Vrátená pôvodná (vianočná) ponuka.'); redirect(admin_url('offers')); }
    $items = [];
    foreach (is_array($_POST['o'] ?? null) ? array_values($_POST['o']) : [] as $r) {
        if (!is_array($r)) continue;
        $name = in_line($r['name'] ?? '', 80);
        if ($name === '') continue;
        $items[] = ['name' => $name, 'text' => in_str($r['text'] ?? '', 300), 'price' => in_line($r['price'] ?? '', 30), 'old' => in_line($r['old'] ?? '', 30)];
    }
    $until = trim((string)($_POST['until'] ?? ''));
    if (!preg_match('/^\d{4}-\d{2}-\d{2}$/', $until)) $until = '';
    $url = in_line($_POST['button_url'] ?? '', 200);
    if ($url !== '' && !preg_match('#^(https://|[a-z0-9\-/_.]+(\?[\w=&%-]*)?$)#i', $url)) $url = '';
    save_content('offers', [
        'title' => in_line($_POST['title'] ?? '', 80), 'note' => in_line($_POST['note'] ?? '', 140), 'until' => $until,
        'button_text' => in_line($_POST['button_text'] ?? '', 30), 'button_url' => $url, 'items' => $items,
    ], $items ? 'Balíky sú uložené.' : 'Balíky sú prázdne – sekcia sa na webe nezobrazí.');
    redirect(admin_url('offers'));
}

function offer_item(string $n, array $o): void {
    $name = trim((string)($o['name'] ?? '')); ?>
  <article class="item" data-del-msg="Odstrániť balík „<?= e($name ?: 'nový balík') ?>“?">
    <div class="item-h"><span class="num">1</span><strong data-empty="Nový balík"><?= e($name ?: 'Nový balík') ?></strong>
      <button type="button" class="iconbtn" data-up aria-label="Vyššie">↑</button>
      <button type="button" class="iconbtn" data-down aria-label="Nižšie">↓</button>
      <button type="button" class="iconbtn del" data-del aria-label="Odstrániť">×</button></div>
    <div class="grid">
      <?php f_text("o[$n][name]", 'Názov balíka', $name, ['max' => 80, 'class' => 'full', 'required' => true, 'attrs' => 'data-title']); ?>
      <?php f_area("o[$n][text]", 'Čo balík obsahuje', (string)($o['text'] ?? ''), ['max' => 300, 'rows' => 3, 'class' => 'full']); ?>
      <?php f_text("o[$n][price]", 'Cena', (string)($o['price'] ?? ''), ['max' => 30, 'placeholder' => 'napr. 54 €']); ?>
      <?php f_text("o[$n][old]", 'Pôvodná cena (preškrtnutá, nepovinné)', (string)($o['old'] ?? ''), ['max' => 30, 'placeholder' => 'napr. 85 €']); ?>
    </div>
  </article>
<?php }

$o = offers_get(true);
$expired = $o['until'] !== '' && $o['until'] < date('Y-m-d');
admin_head('Špeciálne balíky', 'offers', 'Sezónne ponuky (Vianoce, Nový rok, …). Zobrazia sa v cenníku pod bežnými cenami.');
?>
<form method="post" class="track">
  <?= csrf_field() ?>
  <section class="card">
    <?php if ($expired): ?><div class="note" style="margin-bottom:1rem">Dátum „Zobrazovať do“ už uplynul, preto sa sekcia na webe <b>nezobrazuje</b>. Zmeňte dátum alebo ho vymažte.</div><?php endif; ?>
    <div class="grid">
      <?php f_text('title', 'Nadpis sekcie', $o['title'], ['max' => 80, 'placeholder' => 'napr. Vianoce v Organic']); ?>
      <?php f_text('note', 'Poznámka vpravo hore (nepovinné)', $o['note'], ['max' => 140, 'placeholder' => 'napr. predaj do 24. 12. 2026']); ?>
      <?php f_text('until', 'Zobrazovať do (vrátane)', $o['until'], ['type' => 'date', 'hint' => 'Po tomto dni sa sekcia z webu sama skryje. Nechajte prázdne, ak má byť stále vidieť.']); ?>
      <?php f_text('button_text', 'Text tlačidla (nepovinné)', $o['button_text'], ['max' => 30, 'placeholder' => 'napr. Objednať']); ?>
      <?php f_text('button_url', 'Kam vedie tlačidlo', $o['button_url'], ['max' => 200, 'class' => 'full', 'hint' => 'Napr. poukazky.php alebo kontakt.php. Bez textu tlačidla sa tlačidlo nezobrazí.']); ?>
    </div>
  </section>
  <h2 style="margin:1.4rem 0 .6rem">Balíky</h2>
  <div data-repeater>
    <div class="items">
      <?php foreach ($o['items'] as $i => $it) offer_item((string)$i, $it); ?>
    </div>
    <template><?php offer_item('__N__', ['name' => '', 'text' => '', 'price' => '', 'old' => '']); ?></template>
    <button type="button" class="btn add-row" data-add>+ Pridať balík</button>
  </div>
  <?php f_actions('Vrátiť pôvodnú (vianočnú) ponuku?'); ?>
</form>
<?php admin_foot();
