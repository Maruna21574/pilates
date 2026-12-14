<?php
declare(strict_types=1);
/**
 * Ochrana verejných formulárov pred zahltením: počet odoslaní z jednej adresy za 10 minút a za deň.
 * Adresy sa ukladajú len ako odtlačok (nedá sa z neho prečítať IP) a po dni sa mažú. Keď sa nedá zapisovať, formulár funguje ďalej.
 */
function rate_limit_ok(string $form, int $per10min, int $perDay, ?string $ip = null): bool {
    $ip ??= (string)($_SERVER['REMOTE_ADDR'] ?? '');
    $f = @fopen(__DIR__ . '/../data/ratelimit.json', 'c+');
    if (!$f) return true;
    flock($f, LOCK_EX);
    $all = json_decode((string)stream_get_contents($f), true) ?: [];
    $now = time();
    foreach ($all as $k => $times) {
        $all[$k] = array_values(array_filter((array)$times, fn($t) => $t > $now - 86400));
        if (!$all[$k]) unset($all[$k]);
    }
    $key = $form . ':' . substr(hash('sha256', $ip . '|' . __DIR__), 0, 20);
    $mine = $all[$key] ?? [];
    $ok = count(array_filter($mine, fn($t) => $t > $now - 600)) < $per10min && count($mine) < $perDay;
    if ($ok) $all[$key][] = $now;
    ftruncate($f, 0); rewind($f);
    fwrite($f, json_encode($all));
    flock($f, LOCK_UN); fclose($f);
    return $ok;
}
