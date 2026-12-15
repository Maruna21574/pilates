<?php
defined('ADMIN') or exit;
require_once __DIR__ . '/../../includes/booking.php';

$pdo = db();
if (!$pdo) {
    admin_head('Žiadosti o individuálnu hodinu', 'requests', '');
    echo '<section class="card"><h2>Databáza nie je pripojená</h2></section>';
    admin_foot();
    return;
}

$who = trim((string)($_GET['who'] ?? ''));
$show = ($_GET['show'] ?? 'new') === 'all' ? 'all' : 'new';

if ($_SERVER['REQUEST_METHOD'] === 'POST') {
    csrf_check();
    $id = (int)($_POST['id'] ?? 0);
    if (isset($_POST['done'])) {
        $pdo->prepare("UPDATE lesson_requests SET status = 'done', handled_at = NOW() WHERE id = ?")->execute([$id]);
        flash('Žiadosť je označená ako vybavená.');
    } elseif (isset($_POST['reopen'])) {
        $pdo->prepare("UPDATE lesson_requests SET status = 'new', handled_at = NULL WHERE id = ?")->execute([$id]);
        flash('Žiadosť je znova medzi novými.');
    } elseif (isset($_POST['delete'])) {
        $pdo->prepare('DELETE FROM lesson_requests WHERE id = ?')->execute([$id]);
        flash('Žiadosť je zmazaná.');
    }
    redirect(admin_url('requests', array_filter(['who' => $who, 'show' => $show === 'all' ? 'all' : null])));
}

$counts = $pdo->query("SELECT instructor, SUM(status = 'new') AS n, COUNT(*) AS total FROM lesson_requests GROUP BY instructor ORDER BY instructor")->fetchAll();
$newTotal = array_sum(array_map(fn($c) => (int)$c['n'], $counts));

$sql = 'SELECT * FROM lesson_requests WHERE 1=1';
$args = [];
if ($who !== '') { $sql .= ' AND instructor = ?'; $args[] = $who; }
if ($show === 'new') $sql .= " AND status = 'new'";
$st = $pdo->prepare($sql . ' ORDER BY created_at DESC LIMIT 300');
$st->execute($args);
$rows = $st->fetchAll();

admin_head('Žiadosti o individuálnu hodinu', 'requests', 'Správy z okien inštruktoriek na stránke O nás. Vidíte, ku ktorej inštruktorke žiadosť patrí. Rovnaká správa chodí aj e-mailom do štúdia.');
?>
<section class="card">
  <h2>Podľa inštruktorky</h2>
  <p>
    <a class="tag <?= $who === '' ? 'wood' : '' ?>" href="<?= e(admin_url('requests', ['show' => $show])) ?>">Všetky (nové: <?= $newTotal ?>)</a>
    <?php foreach ($counts as $c): ?>
      <a class="tag <?= $who === $c['instructor'] ? 'wood' : '' ?>" href="<?= e(admin_url('requests', ['who' => $c['instructor'], 'show' => $show])) ?>"><?= e($c['instructor']) ?> (nové: <?= (int)$c['n'] ?>)</a>
    <?php endforeach; ?>
  </p>
  <p>
    <a class="tag <?= $show === 'new' ? 'wood' : '' ?>" href="<?= e(admin_url('requests', array_filter(['who' => $who]))) ?>">Len nevybavené</a>
    <a class="tag <?= $show === 'all' ? 'wood' : '' ?>" href="<?= e(admin_url('requests', array_filter(['who' => $who, 'show' => 'all']))) ?>">Aj vybavené</a>
  </p>
</section>

<section class="card">
  <?php if (!$rows): ?><p>Žiadne žiadosti.</p><?php else: ?>
  <div style="overflow-x:auto"><table class="tbl">
    <thead><tr><th>Dátum</th><th>Inštruktorka</th><th>Kto píše</th><th>Správa</th><th></th></tr></thead>
    <tbody>
    <?php foreach ($rows as $r): ?>
      <tr>
        <td><?= e(date('j. n. Y H:i', strtotime($r['created_at']))) ?><br>
          <span class="tag <?= $r['status'] === 'new' ? 'warn' : 'ok' ?>"><?= $r['status'] === 'new' ? 'nové' : 'vybavené' ?></span></td>
        <td><b><?= e($r['instructor']) ?></b></td>
        <td><b><?= e($r['name']) ?></b><br>
          <a href="mailto:<?= e($r['email']) ?>"><?= e($r['email']) ?></a><?php if ($r['phone']): ?><br><a href="tel:<?= e(preg_replace('/\s+/', '', $r['phone'])) ?>"><?= e($r['phone']) ?></a><?php endif; ?></td>
        <td style="max-width:30rem;white-space:pre-wrap"><?= e($r['message']) ?></td>
        <td>
          <form method="post" style="display:flex;gap:.4rem;flex-wrap:wrap">
            <?= csrf_field() ?><input type="hidden" name="id" value="<?= (int)$r['id'] ?>">
            <?php if ($r['status'] === 'new'): ?><button class="btn btn-sm" name="done" value="1">Vybavené</button>
            <?php else: ?><button class="btn btn-sm" name="reopen" value="1">Vrátiť</button><?php endif; ?>
            <button class="btn btn-sm" name="delete" value="1" data-confirm="Zmazať túto žiadosť navždy?">Zmazať</button>
          </form>
        </td>
      </tr>
    <?php endforeach; ?>
    </tbody>
  </table></div>
  <?php endif; ?>
</section>
<?php admin_foot();
