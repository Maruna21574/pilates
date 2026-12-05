<?php
defined('ADMIN') or exit;
require_once __DIR__ . '/../../includes/booking.php';

if ($_SERVER['REQUEST_METHOD'] === 'POST') {
    csrf_check();
    if (isset($_POST['toggle'])) {
        if (!sms_configured()) {
            flash('Najprv treba do data/config.php doplniť kľúče od SMS brány (návod nižšie).', 'err');
        } else {
            $on = !empty($_POST['enabled']);
            $auto = $on && !empty($_POST['auto']);
            $r = content_set('sms_enabled', $on);
            if ($r === true) $r = content_set('sms_auto', $auto);
            $r === true ? flash(!$on ? 'SMS sú vypnuté. Nič sa neposiela, chodia len e-maily.'
                : ($auto ? 'SMS sú zapnuté, aj automatické (zrušenie lekcie, uvoľnené miesto, potvrdenie náhradníka).'
                          : 'SMS sú zapnuté. Posielate ich len ručne, automatické sú vypnuté.')) : flash((string)$r, 'err');
        }
    } elseif (isset($_POST['test'])) {
        $to = sms_normalize_phone((string)($_POST['to'] ?? ''));
        if (!sms_configured()) flash('SMS brána nie je nastavená.', 'err');
        elseif (!$to) flash('Telefónne číslo sa nedá prečítať. Zadajte napr. 0900 123 456.', 'err');
        else {
            [$ok, $msg] = sms_send($to, 'Organic Pilates: testovacia SMS, všetko funguje.');
            $ok ? flash("Testovacia SMS odišla na $to.") : flash('SMS sa nepodarilo odoslať: ' . $msg, 'err');
        }
    } elseif (isset($_POST['texts']) || isset($_POST['texts_reset'])) {
        if (isset($_POST['texts_reset'])) {
            $r = content_unset('sms_texts');
            $r === true ? flash('Texty SMS sú vrátené na pôvodné.') : flash((string)$r, 'err');
        } else {
            $new = [];
            foreach (SMS_DEFAULTS as $k => $def) {
                $t = trim(preg_replace('/\s+/u', ' ', (string)($_POST['t_' . $k] ?? '')) ?? '');
                $new[$k] = mb_substr($t === '' ? $def : $t, 0, 160);
            }
            $r = content_set('sms_texts', $new);
            $r === true ? flash('Texty SMS sú uložené.') : flash((string)$r, 'err');
        }
    }
    redirect(admin_url('sms'));
}

admin_head('SMS správy', 'sms', 'SMS klientkam: zrušenie lekcie, uvoľnené miesto pre náhradníka, potvrdenie miesta.');
$cfg = sms_configured();
$on = sms_enabled();
?>
<section class="card">
  <h2>Stav</h2>
  <p>
    SMS brána (TopSMS): <span class="tag <?= $cfg ? 'wood' : '' ?>"><?= $cfg ? 'kľúče sú nastavené' : 'nie je nastavená' ?></span>
    &nbsp; Ručné SMS: <span class="tag <?= $on ? 'wood' : '' ?>"><?= $on ? 'zapnuté' : 'vypnuté' ?></span>
    &nbsp; Automatické SMS: <span class="tag <?= sms_auto_enabled() ? 'wood' : '' ?>"><?= sms_auto_enabled() ? 'zapnuté' : 'vypnuté' ?></span>
    <?php if ($cfg && !empty(sms_config()['sender'])): ?>&nbsp; Odosielateľ: <b><?= e((string)sms_config()['sender']) ?></b><?php endif; ?>
  </p>
  <form method="post">
    <?= csrf_field() ?>
    <?php f_check('enabled', 'Povoliť SMS (ručné správy klientkam)', $on, 'Zapne tlačidlá ✉ SMS pri klientkach a lekciách. SMS stojí asi 4 centy (správa do 70 znakov s diakritikou).'); ?>
    <div style="height:.6rem"></div>
    <?php f_check('auto', 'Posielať aj automatické SMS', sms_auto_enabled(), 'Samé odídu pri zrušení lekcie, uvoľnenom mieste pre náhradníka a potvrdení miesta náhradníkovi. Ak je vypnuté, chodia len e-maily a ručné SMS.'); ?>
    <div class="actions"><button class="btn primary" type="submit" name="toggle" value="1">Uložiť</button></div>
  </form>
</section>

<?php
$pdo = db();
$log = $pdo ? $pdo->query('SELECT * FROM sms_log ORDER BY id DESC LIMIT 100')->fetchAll() : [];
$names = [];
if ($log) {   // meno klientky podľa čísla
    foreach ($pdo->query("SELECT id, name, phone FROM clients WHERE phone <> ''")->fetchAll() as $c) {
        if ($n = sms_normalize_phone((string)$c['phone'])) $names[$n] ??= [$c['name'], (int)$c['id']];
    }
}
?>
<section class="card">
  <h2>Odoslané SMS <span class="tag"><?= count($log) ?></span></h2>
  <?php if (!$log): ?>
    <p class="lead">Zatiaľ sa neposlala žiadna SMS. Tu uvidíte posledných 100 správ, komu išli a či odišli.</p>
  <?php else: ?>
  <table class="tbl">
    <thead><tr><th>Kedy</th><th>Komu</th><th>Správa</th><th>Stav</th></tr></thead>
    <tbody>
    <?php foreach ($log as $m): [$nm, $cid] = $names[$m['to_phone']] ?? [null, 0]; ?>
      <tr>
        <td><?= e(date('j. n. H:i', strtotime($m['created_at']))) ?></td>
        <td><?= $cid ? '<a href="' . e(admin_url('client', ['id' => $cid])) . '"><b>' . e($nm) . '</b></a>' : '<b>' . e($m['to_phone']) . '</b>' ?><br><small><?= e($m['to_phone']) ?></small></td>
        <td><?= e($m['body']) ?><br><small><?= $m['kind'] === 'manual' ? 'napísané ručne' : 'automatická' ?></small></td>
        <td><?= $m['ok'] ? '<span class="tag ok">odišla</span>' : '<span class="tag warn">zlyhala</span>' ?></td>
      </tr>
    <?php endforeach; ?>
    </tbody>
  </table>
  <?php endif; ?>
</section>

<?php if ($cfg): ?>
<section class="card">
  <h2>Testovacia SMS</h2>
  <p class="lead">Overí, že brána funguje. Odíde jedna SMS a odpočíta sa z kreditu.</p>
  <form method="post">
    <?= csrf_field() ?>
    <?php f_text('to', 'Telefónne číslo', '', ['type' => 'tel', 'max' => 30, 'placeholder' => '0900 123 456']); ?>
    <div class="actions"><button class="btn" type="submit" name="test" value="1">Poslať testovaciu SMS</button></div>
  </form>
</section>
<?php endif; ?>

<section class="card">
  <h2>Texty SMS</h2>
  <p class="lead">Do textu môžete vložiť <code>{lekcia}</code> (napr. „Reformer 8.12. 9:00“) a <code>{tel}</code> (telefón štúdia). Do 70 znakov s diakritikou je to jedna SMS, dlhšia sa platí po častiach.</p>
  <form method="post">
    <?= csrf_field() ?>
    <?php
    $demo = ['class_id' => array_key_first($classes), 'session_date' => date('Y-m-d', strtotime('+2 days')), 'session_time' => '09:00'];
    foreach (sms_templates() as $k => $tpl):
        $len = mb_strlen(sms_text($k, $demo)); ?>
      <div style="margin-bottom:1.1rem"><?php f_text('t_' . $k, SMS_LABELS[$k][0], $tpl, ['max' => 160, 'hint' => SMS_LABELS[$k][1] . ' Ukážka: ' . sms_text($k, $demo) . ' (' . $len . ' znakov' . ($len > 70 ? ', viac ako 1 SMS' : '') . ')']); ?></div>
    <?php endforeach; ?>
    <div class="actions">
      <button class="btn primary" type="submit" name="texts" value="1">Uložiť texty</button>
      <button class="btn ghost" type="submit" name="texts_reset" value="1" data-confirm="Vrátiť všetky texty SMS na pôvodné?">Obnoviť pôvodné</button>
    </div>
  </form>
</section>

<section class="card">
  <h2>Ako to nastaviť</h2>
  <ol>
    <li>Na <b>topsms.cz</b> si založte účet, overte telefón a dobite kredit (od 5 €). Kredit neprepadá.</li>
    <li>V účte → <b>Odesílatelé</b> požiadajte o meno odosielateľa (napr. <b>OrganicPilates</b>, max. 11 znakov, len Slovensko). Schvaľovanie trvá asi 30 dní, dovtedy SMS odchádzajú pod menom „TopSMS“.</li>
    <li>V účte → <b>API přístup</b> vytvorte kľúč. Secret sa ukáže len raz.</li>
    <li>Do súboru <code>data/config.php</code> na serveri pridajte (kľúče nikomu neposielajte ani nedávajte do gitu):
      <pre style="background:var(--t100);padding:.8rem;border-radius:10px;overflow:auto">'sms' =&gt; [
    'client_id' =&gt; 'vaše Client ID',
    'secret'    =&gt; 'váš Secret',
    'sender'    =&gt; 'OrganicPilates',
],</pre></li>
    <li>Vráťte sa sem, pošlite testovaciu SMS a zapnite posielanie.</li>
  </ol>
  <p class="note">SMS sa posielajú len na čísla, ktoré klientky samy zadali pri rezervácii, a len ako prevádzkové správy k objednanej lekcii (zrušenie, potvrdenie miesta). Telefónne čísla spracúva SMS brána, doplňte to do zásad ochrany osobných údajov.</p>
</section>
<?php admin_foot();
