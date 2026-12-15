<?php
defined('ADMIN') or exit;

if ($_SERVER['REQUEST_METHOD'] === 'POST') {
    csrf_check();
    if (isset($_POST['reset'])) { reset_content('individual'); redirect(admin_url('individual')); }
    $px = in_int($_POST['px'] ?? 50, 0, 100, 50); $py = in_int($_POST['py'] ?? 50, 0, 100, 50);
    $img = in_media($_POST['image'] ?? '');
    $video = in_line($_POST['video'] ?? '', 80);
    if (in_line($_POST['name'] ?? '') === '') { flash('Názov nesmie byť prázdny.', 'err'); redirect(admin_url('individual')); }
    $variants = [];
    foreach (array_slice(is_array($_POST['v'] ?? null) ? $_POST['v'] : [], 0, 6) as $v) {
        if (is_array($v) && in_line($v['label'] ?? '', 60) !== '') $variants[] = ['label' => in_line($v['label'], 60), 'price' => in_line($v['price'] ?? '', 40)];
    }
    save_content('individual', [
        'duration' => in_int($_POST['duration'] ?? 55, 5, 240, 55), 'variants' => $variants,
        'name' => in_line($_POST['name'], 60), 'tag' => in_line($_POST['tag'] ?? '', 60), 'lead' => in_str($_POST['lead'] ?? '', 260),
        'text' => in_str($_POST['text'] ?? '', 900), 'for' => in_lines($_POST['for'] ?? '', 8, 140), 'images' => $img !== '' ? [$img] : [], 'video' => ($video !== '' && video_exists($video)) ? $video : null,
        'pos' => ($px === 50 && $py === 50) ? '' : "{$px}% {$py}%", 'price' => $variants[0]['price'] ?? '',
    ]);
    redirect(admin_url('individual'));
}

$i = $individual; $pos = ['50', '50'];
if (!empty($i['pos']) && preg_match('/^(\d{1,3})%\s+(\d{1,3})%$/', $i['pos'], $m)) $pos = [$m[1], $m[2]];
admin_head('Individuálne lekcie', 'individual', 'Lekcie pre jednu alebo dve osoby – objednávajú sa dohodou, nie podľa rozvrhu.');
?>
<form method="post" class="track">
  <?= csrf_field() ?>
  <section class="card">
    <div class="grid">
      <?php f_text('name', 'Názov', (string)$i['name'], ['max' => 60, 'required' => true]); ?>
      <?php f_text('tag', 'Štítok', (string)$i['tag'], ['max' => 60, 'hint' => 'Napr. „1 alebo 2 osoby“']); ?>
      <?php f_area('lead', 'Úvodná veta', (string)$i['lead'], ['max' => 260, 'rows' => 2, 'class' => 'full']); ?>
      <?php f_area('text', 'Popis', (string)$i['text'], ['max' => 900, 'rows' => 5, 'class' => 'full']); ?>
      <?php f_area('for', 'Pre koho je určené (každý bod na nový riadok)', implode("\n", $i['for'] ?? []), ['max' => 1200, 'rows' => 4]); ?>
      <?php f_text('duration', 'Dĺžka lekcie (minúty)', (string)$i['duration'], ['type' => 'number', 'min' => 5, 'max_n' => 240]); ?>
      <?php f_video('video', 'Video na stránke cvičení', (string)($i['video'] ?? ''), ['class' => 'full', 'hint' => 'Ak je video, zobrazí sa namiesto fotky. Nové video nahráte v časti Videá.']); ?>
      <?php f_image('image', 'Fotka', (string)($i['images'][0] ?? ''), ['class' => 'full']); ?>
      <div class="fld"><span class="lbl">Výrez fotky</span>
        <div class="row2"><div class="suffix" data-s="% zľava"><input type="number" name="px" value="<?= e($pos[0]) ?>" min="0" max="100" aria-label="Vodorovne"></div><div class="suffix" data-s="% zhora"><input type="number" name="py" value="<?= e($pos[1]) ?>" min="0" max="100" aria-label="Zvisle"></div></div></div>
    </div>
  </section>
  <section class="card">
    <h2>Varianty a ceny</h2>
    <p class="lead">Ceny podľa počtu osôb, zobrazia sa na webe. Variant odstránite tak, že vymažete jeho názov. Posledný prázdny riadok je na pridanie.</p>
    <?php $vars = array_slice($i['variants'], 0, 6); if (count($vars) < 6) $vars[] = ['label' => '', 'price' => ''];
    foreach ($vars as $k => $v): ?>
      <div class="grid">
        <?php f_text("v[$k][label]", 'Počet osôb', $v['label'], ['max' => 60, 'placeholder' => 'napr. 2 – 3 osoby']); ?>
        <?php f_text("v[$k][price]", 'Cena', $v['price'], ['max' => 40, 'placeholder' => 'napr. 24 € / osoba']); ?>
      </div>
    <?php endforeach; ?>
  </section>
  <?php f_actions('Vrátiť individuálne lekcie na pôvodné?'); ?>
</form>
<?php admin_foot();
