<?php
defined('ADMIN') or exit;

if ($_SERVER['REQUEST_METHOD'] === 'POST') {
    csrf_check();
    if (isset($_POST['save_instructors'])) {
        $list = []; $used = [];
        foreach (array_slice(is_array($_POST['i'] ?? null) ? $_POST['i'] : [], 0, 30) as $r) {
            if (!is_array($r) || ($name = in_line($r['name'] ?? '', 40)) === '') continue;
            $id = preg_match('/^[a-z0-9-]{1,40}$/', (string)($r['id'] ?? '')) ? (string)$r['id'] : '';
            // nová inštruktorka dostane vlastné id, premenovaná si ho nechá (hodiny v rozvrhu ostanú priradené)
            if ($id === '' || isset($used[$id])) $id = substr(slugify($name), 0, 30) . '-' . bin2hex(random_bytes(3));
            $used[$id] = true; $list[] = ['id' => $id, 'name' => $name];
        }
        save_content('instructors', $list, 'Zoznam inštruktoriek je uložený.');
        redirect(admin_url('schedule'));
    }
    if (isset($_POST['reset'])) { reset_content('schedule', 'Rozvrh je vrátený na ukážkový.'); redirect(admin_url('schedule')); }
    $rows = is_array($_POST['s'] ?? null) ? array_values($_POST['s']) : [];
    $list = []; $seen = []; $bad = 0;
    foreach ($rows as $r) {
        if (!is_array($r)) continue;
        $cls = (string)($r['class'] ?? ''); $day = (int)($r['day'] ?? 0); $time = (string)($r['time'] ?? '');
        if (!isset($classes[$cls]) || $day < 1 || $day > 7 || !preg_match('/^([01][0-9]|2[0-3]):[0-5][0-9]$/', $time)) { if ($time !== '' || $cls !== '') $bad++; continue; }
        $k = "$cls|$day|$time"; if (isset($seen[$k])) continue; $seen[$k] = true;
        $who = (string)($r['instructor'] ?? '');
        $list[] = ['class' => $cls, 'day' => $day, 'time' => $time, 'instructor' => instructor_name($who) !== '' ? $who : ''];
    }
    usort($list, fn($a, $b) => [$a['day'], $a['time']] <=> [$b['day'], $b['time']]);
    if ($bad) flash("$bad riadkov s neplatným časom alebo cvičením bolo preskočených.", 'warn');
    save_content('schedule', $list, 'Rozvrh je uložený. Rezervácia a termíny na webe sa podľa neho prepočítali.');
    redirect(admin_url('schedule'));
}

$classOpts = array_map(fn($c) => $c['name'], $classes);
$whoOpts = ['' => '— neurčená —'] + array_column($instructors, 'name', 'id');
function sched_item(string $n, array $s, array $classOpts, array $whoOpts): void { ?>
  <article class="item" data-del-msg="Odstrániť túto lekciu z rozvrhu?">
    <div class="item-h"><span class="num">1</span><strong><?= e(days_sk()[(int)($s['day'] ?? 1)] ?? '') ?></strong>
      <button type="button" class="iconbtn del" data-del aria-label="Odstrániť" title="Odstrániť">×</button></div>
    <div class="grid four">
      <?php f_select("s[$n][class]", 'Cvičenie', $classOpts, (string)($s['class'] ?? '')); ?>
      <?php f_select("s[$n][day]", 'Deň', days_sk(), (string)($s['day'] ?? 1)); ?>
      <?php f_text("s[$n][time]", 'Čas začiatku', (string)($s['time'] ?? '18:00'), ['type' => 'time', 'required' => true]); ?>
      <?php f_select("s[$n][instructor]", 'Inštruktorka', $whoOpts, (string)($s['instructor'] ?? '')); ?>
    </div>
  </article>
<?php }

$sorted = $schedule;
usort($sorted, fn($a, $b) => [$a['day'], $a['time']] <=> [$b['day'], $b['time']]);
admin_head('Rozvrh', 'schedule', 'Týždenný rozvrh lekcií. Opakuje sa každý týždeň a podľa neho sa vytvárajú termíny v rezervácii.');
$isDemo = !isset(content_load()['schedule']);
?>
<form method="post">
  <?= csrf_field() ?>
  <section class="card">
    <details>
      <summary class="sum-h plus">Inštruktorky <span class="tag"><?= count($instructors) ?></span></summary>
      <p class="lead" style="margin-top:1rem">Premenujete prepísaním mena (hodiny ostanú priradené), odstránite vymazaním mena. Do prázdneho poľa napíšte novú.</p>
      <div class="grid three">
        <?php $rows = $instructors; $rows[] = ['id' => '', 'name' => ''];
        foreach ($rows as $k => $m): ?>
          <div><input type="hidden" name="i[<?= (int)$k ?>][id]" value="<?= e($m['id']) ?>">
            <?php f_text("i[$k][name]", $m['id'] === '' ? 'Nová inštruktorka' : 'Meno', $m['name'], ['max' => 40]); ?></div>
        <?php endforeach; ?>
      </div>
      <div class="actions"><button class="btn primary" type="submit" name="save_instructors" value="1">Uložiť inštruktorky</button></div>
    </details>
  </section>
</form>
<form method="post" class="track">
  <?= csrf_field() ?>
  <?php if ($isDemo): ?><div class="flash warn">Zobrazený rozvrh je ukážkový. Upravte ho podľa skutočných lekcií a uložte.</div><?php endif; ?>
  <div class="note" style="margin-bottom:1rem">Kapacitu lekcie určuje cvičenie (v časti Cvičenia). Po uložení sa riadky zoradia podľa dňa a času.</div>
  <div data-repeater>
    <div class="items">
      <?php foreach ($sorted as $i => $s) sched_item((string)$i, $s, $classOpts, $whoOpts); ?>
    </div>
    <template><?php sched_item('__N__', ['class' => array_key_first($classes), 'day' => 1, 'time' => '18:00'], $classOpts, $whoOpts); ?></template>
    <button type="button" class="btn add-row" data-add>+ Pridať lekciu</button>
  </div>
  <?php f_actions('Vrátiť rozvrh na ukážkový?'); ?>
</form>
<?php admin_foot();
