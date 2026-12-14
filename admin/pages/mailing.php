<?php
defined('ADMIN') or exit;
require_once __DIR__ . '/../../includes/booking.php';
require_once __DIR__ . '/../../includes/newsletter.php';

$pdo = db();
$base = base_url();

if ($pdo && $_SERVER['REQUEST_METHOD'] === 'POST') {
    csrf_check();
    $json = function (array $data): never { header('Content-Type: application/json; charset=utf-8'); echo json_encode($data, JSON_UNESCAPED_UNICODE); exit; };
    $action = (string)($_POST['action'] ?? '');
    $subject = in_line($_POST['subject'] ?? '', 150);
    $content = nl_clean(in_str($_POST['html'] ?? '', 60000), $base);
    $empty = trim(strip_tags($content, '<img>')) === '';

    if ($action === 'upload') {        // fotka do správy: zmenší sa, aby e-mail nebol ťažký
        $f = $_FILES['photo'] ?? null;
        $info = $f && $f['error'] === UPLOAD_ERR_OK ? @getimagesize($f['tmp_name']) : false;
        $src = $info ? match ($info[2]) { IMAGETYPE_JPEG => @imagecreatefromjpeg($f['tmp_name']), IMAGETYPE_PNG => @imagecreatefrompng($f['tmp_name']), IMAGETYPE_WEBP => @imagecreatefromwebp($f['tmp_name']), default => false } : false;
        if (!$src) $json(['error' => 'Fotku sa nepodarilo načítať. Použite JPG, PNG alebo WEBP (najviac 60 MB).']);
        if ($info[2] === IMAGETYPE_JPEG && function_exists('exif_read_data')) {   // fotky z mobilu bývajú otočené
            $turn = [3 => 180, 6 => -90, 8 => 90][(int)(@exif_read_data($f['tmp_name'])['Orientation'] ?? 0)] ?? 0;
            if ($turn) $src = imagerotate($src, $turn, 0);
        }
        $w = imagesx($src); $h = imagesy($src);
        $nw = min($w, 1100); $nh = (int)round($h * $nw / $w);
        $dst = imagecreatetruecolor($nw, $nh);
        imagefill($dst, 0, 0, imagecolorallocate($dst, 255, 255, 255));
        imagecopyresampled($dst, $src, 0, 0, 0, 0, $nw, $nh, $w, $h);
        $name = 'mail-' . date('Ymd') . '-' . bin2hex(random_bytes(5)) . '.jpg';
        if (!imagejpeg($dst, __DIR__ . '/../../assets/media/uploads/' . $name, 82)) $json(['error' => 'Fotku sa nepodarilo uložiť.']);
        $json(['url' => $base . '/assets/media/uploads/' . $name]);
    }
    if ($action === 'preview') $json(['html' => nl_render($content, $base, '#')]);
    if ($action === 'test') {
        $to = trim((string)($_POST['to'] ?? ''));
        if ($subject === '' || $empty) $json(['error' => 'Vyplňte predmet a text správy.']);
        if (!filter_var($to, FILTER_VALIDATE_EMAIL)) $json(['error' => 'Zadajte platnú adresu pre skúšku.']);
        nl_send($to, '[Skúška] ' . $subject, $content, $base, $base . '/odhlasit.php')
            ? $json(['ok' => "Skúšobná správa odišla na $to."]) : $json(['error' => 'Správu sa nepodarilo odoslať.']);
    }
    if ($action === 'batch') {         // prehliadač posiela po malých dávkach, aby server správy neodmietal
        set_time_limit(120);
        $id = (int)($_POST['id'] ?? 0);
        $m = $pdo->prepare('SELECT * FROM mailings WHERE id = ?'); $m->execute([$id]); $m = $m->fetch();
        if (!$m) $json(['error' => 'Správa sa nenašla.']);
        $st = $pdo->prepare("SELECT r.id, r.email, r.client_id, c.no_mail FROM mailing_recipients r LEFT JOIN clients c ON c.id = r.client_id
            WHERE r.mailing_id = ? AND r.status = 'queued' ORDER BY r.id LIMIT 5");
        $st->execute([$id]);
        $mark = $pdo->prepare('UPDATE mailing_recipients SET status = ?, sent_at = NOW() WHERE id = ?');
        $claim = $pdo->prepare("UPDATE mailing_recipients SET status = 'sending' WHERE id = ? AND status = 'queued'");
        $sent = 0; $failed = 0;
        foreach ($st->fetchAll() as $r) {
            $claim->execute([$r['id']]);
            if (!$claim->rowCount()) continue;                      // už ju posiela iné okno
            if ($r['no_mail']) { $mark->execute(['skipped', $r['id']]); continue; }
            $unsub = $base . '/odhlasit.php?c=' . (int)$r['client_id'] . '&t=' . nl_token((int)$r['client_id'], $r['email']);
            $ok = nl_send($r['email'], $m['subject'], $m['body'], $base, $unsub);
            $mark->execute([$ok ? 'sent' : 'failed', $r['id']]);
            $ok ? $sent++ : $failed++;
        }
        $c = $pdo->prepare("SELECT SUM(status = 'sent') sent, SUM(status = 'failed') failed, SUM(status = 'queued') left_n, COUNT(*) total FROM mailing_recipients WHERE mailing_id = ?");
        $c->execute([$id]); $c = $c->fetch();
        $json(['sent' => (int)$c['sent'], 'failed' => (int)$c['failed'], 'left' => (int)$c['left_n'], 'total' => (int)$c['total'],
            'stop' => $failed >= 3 && $sent === 0 ? 'Server správy odmieta (možno je prekročený limit). Skúste pokračovať neskôr.' : '']);
    }
    if ($action === 'create') {
        $ids = array_slice(array_values(array_unique(array_filter(array_map('intval', explode(',', (string)($_POST['ids'] ?? '')))))), 0, 5000);
        if ($subject === '' || $empty || !$ids) { flash('Vyplňte predmet, text a vyberte aspoň jedného príjemcu.', 'err'); redirect(admin_url('mailing')); }
        $st = $pdo->prepare('SELECT id, name, email FROM clients WHERE no_mail = 0 AND id IN (' . implode(',', array_fill(0, count($ids), '?')) . ')');
        $st->execute($ids);
        $list = [];
        foreach ($st->fetchAll() as $c) if (filter_var($c['email'], FILTER_VALIDATE_EMAIL)) $list[mb_strtolower($c['email'])] = $c;
        if (!$list) { flash('Vybrané osoby nemajú platný e-mail.', 'err'); redirect(admin_url('mailing')); }
        $pdo->prepare('INSERT INTO mailings (subject, body, created_at) VALUES (?,?,NOW())')->execute([$subject, $content]);
        $id = (int)$pdo->lastInsertId();
        $add = $pdo->prepare("INSERT INTO mailing_recipients (mailing_id, client_id, name, email, status) VALUES (?,?,?,?,'queued')");
        foreach ($list as $c) $add->execute([$id, $c['id'], $c['name'], $c['email']]);
        redirect(admin_url('mailing', ['id' => $id, 'go' => 1]));
    }
    redirect(admin_url('mailing'));
}

admin_head('E-maily klientom', 'mailing', 'Napíšte správu, vyberte komu a odošlite. Nič sa neposiela samo.');

if (!$pdo): ?>
<section class="card"><h2>Databáza nie je pripojená</h2></section>
<?php admin_foot(); return; endif;

$counts = "SUM(r.status = 'sent') sent, SUM(r.status = 'failed') failed, SUM(r.status = 'queued') left_n, COUNT(r.id) total";

/* ---------- jedna správa: priebeh odosielania ---------- */
if (!empty($_GET['id'])):
    $st = $pdo->prepare("SELECT m.*, $counts FROM mailings m LEFT JOIN mailing_recipients r ON r.mailing_id = m.id WHERE m.id = ? GROUP BY m.id");
    $st->execute([(int)$_GET['id']]);
    $m = $st->fetch();
    if (!$m): ?><section class="card"><p>Správa sa nenašla. <a href="<?= e(admin_url('mailing')) ?>">Späť</a></p></section>
    <?php admin_foot(); return; endif;
    $bad = $pdo->prepare("SELECT name, email, status FROM mailing_recipients WHERE mailing_id = ? AND status IN ('failed','skipped','sending') ORDER BY name");
    $bad->execute([$m['id']]); $bad = $bad->fetchAll();
?>
<p><a href="<?= e(admin_url('mailing')) ?>">← Nová správa a história</a></p>
<section class="card" data-send="<?= (int)$m['id'] ?>" data-go="<?= !empty($_GET['go']) && $m['left_n'] ? 1 : 0 ?>">
  <h2><?= e($m['subject']) ?></h2>
  <p class="lead" data-progress>Odoslané: <?= (int)$m['sent'] ?> z <?= (int)$m['total'] ?><?= $m['failed'] ? ', nepodarilo sa: ' . (int)$m['failed'] : '' ?><?= $m['left_n'] ? ', čaká: ' . (int)$m['left_n'] : '' ?></p>
  <progress class="ml-bar" max="<?= max(1, (int)$m['total']) ?>" value="<?= (int)$m['total'] - (int)$m['left_n'] ?>"></progress>
  <?php if ($m['left_n']): ?>
  <p class="note">Nechajte túto stránku otvorenú, kým sa neodošle všetko. Posiela sa po piatich správach každých 15 sekúnd.</p>
  <div class="actions"><button type="button" class="btn primary" data-start>Pokračovať v odosielaní</button><button type="button" class="btn ghost" data-stop hidden>Zastaviť</button></div>
  <?php endif; ?>
</section>
<?php if ($bad): ?>
<section class="card"><h2>Komu neodišla</h2>
  <ul><?php foreach ($bad as $r): ?><li><?= e($r['name']) ?> – <?= e($r['email']) ?> <small>(<?= ['failed' => 'chyba', 'skipped' => 'odhlásená', 'sending' => 'neisté, prerušené'][$r['status']] ?>)</small></li><?php endforeach; ?></ul>
</section>
<?php endif; ?>
<script src="mailing.js?v=1" defer></script>
<?php admin_foot(); return; endif;

/* ---------- písanie správy ---------- */
$clients = $pdo->query("SELECT c.id, c.name, c.email, c.no_mail,
    EXISTS(SELECT 1 FROM passes p WHERE p.client_id = c.id AND p.valid_until >= CURDATE() AND (p.balance_cents > 0 OR p.entries_left > 0)) active
    FROM clients c WHERE c.email <> '' ORDER BY c.name")->fetchAll();
$clients = array_values(array_filter($clients, fn($c) => filter_var($c['email'], FILTER_VALIDATE_EMAIL)));
$pre = (int)($_GET['to'] ?? 0);
$history = $pdo->query("SELECT m.id, m.subject, m.created_at, $counts FROM mailings m LEFT JOIN mailing_recipients r ON r.mailing_id = m.id GROUP BY m.id ORDER BY m.id DESC LIMIT 20")->fetchAll();
?>
<form method="post" class="ml" data-ml>
  <?= csrf_field() ?>
  <input type="hidden" name="action" value="create">
  <input type="hidden" name="html" data-html>
  <input type="hidden" name="ids" data-ids>

  <section class="card">
    <h2>1. Správa</h2>
    <div class="field"><label for="ml-subject">Predmet</label><input id="ml-subject" name="subject" maxlength="150" required placeholder="napr. Vianočné otváracie hodiny"></div>
    <div class="ml-tools" role="toolbar" aria-label="Formátovanie">
      <button type="button" class="btn sm ghost" data-cmd="bold"><b>Tučné</b></button>
      <button type="button" class="btn sm ghost" data-cmd="italic"><i>Kurzíva</i></button>
      <button type="button" class="btn sm ghost" data-cmd="underline"><u>Podčiarknuté</u></button>
      <button type="button" class="btn sm ghost" data-block="h2">Nadpis</button>
      <button type="button" class="btn sm ghost" data-block="p">Text</button>
      <button type="button" class="btn sm ghost" data-cmd="insertUnorderedList">• Zoznam</button>
      <button type="button" class="btn sm ghost" data-link>Odkaz</button>
      <button type="button" class="btn sm ghost" data-button>Tlačidlo</button>
      <label class="btn sm ghost">📷 Fotka<input type="file" accept="image/jpeg,image/png,image/webp" data-photo hidden></label>
    </div>
    <div class="ml-editor" contenteditable="true" data-editor role="textbox" aria-multiline="true" aria-label="Text správy"><p>Dobrý deň,</p><p><br></p></div>
    <div class="actions">
      <button type="button" class="btn ghost" data-preview>Náhľad</button>
      <input type="email" data-test-to value="<?= e($site['email']) ?>" aria-label="Adresa pre skúšku">
      <button type="button" class="btn ghost" data-test>Poslať skúšku</button>
      <span data-msg role="status"></span>
    </div>
  </section>

  <section class="card">
    <h2>2. Komu</h2>
    <div class="ml-filter">
      <input type="search" data-search placeholder="Hľadať meno alebo e-mail" aria-label="Hľadať príjemcu">
      <label><input type="checkbox" data-active-only> len s platnou permanentkou</label>
    </div>
    <p class="ml-filter"><button type="button" class="btn sm ghost" data-all>Označiť všetkých zobrazených</button>
      <button type="button" class="btn sm ghost" data-none>Zrušiť označenie</button>
      <strong>Vybraných: <span data-count>0</span></strong></p>
    <div class="ml-list">
      <?php foreach ($clients as $c): ?>
      <label data-active="<?= (int)$c['active'] ?>"<?= $c['no_mail'] ? ' class="off"' : '' ?>><input type="checkbox" value="<?= (int)$c['id'] ?>"<?= $c['no_mail'] ? ' disabled' : ((int)$c['id'] === $pre ? ' checked' : '') ?>>
        <span><?= e($c['name']) ?> <small><?= e($c['email']) ?><?= $c['no_mail'] ? ' · odhlásená z noviniek' : '' ?></small></span></label>
      <?php endforeach; ?>
    </div>
    <div class="actions"><button type="submit" class="btn primary" data-submit>Odoslať vybraným</button></div>
  </section>
</form>

<dialog data-dialog class="ml-dialog"><button type="button" class="btn sm ghost" data-close>Zavrieť náhľad</button><div data-preview-box></div></dialog>

<?php if ($history): ?>
<section class="card">
  <h2>Odoslané správy</h2>
  <table class="tbl"><thead><tr><th>Dátum</th><th>Predmet</th><th>Odoslané</th><th></th></tr></thead><tbody>
  <?php foreach ($history as $h): ?>
    <tr><td><?= e(date('j. n. Y H:i', strtotime($h['created_at']))) ?></td><td><?= e($h['subject']) ?></td>
      <td><?= (int)$h['sent'] ?> / <?= (int)$h['total'] ?><?= $h['left_n'] ? ' (nedokončené)' : '' ?></td>
      <td><a href="<?= e(admin_url('mailing', ['id' => (int)$h['id']])) ?>">Otvoriť</a></td></tr>
  <?php endforeach; ?>
  </tbody></table>
</section>
<?php endif; ?>
<script src="mailing.js?v=1" defer></script>
<?php admin_foot();
