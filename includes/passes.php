<?php
declare(strict_types=1);
/**
 * Klienti a permanentky.
 *
 * Dva druhy permanentiek (podľa cenníka platného od 1. 5. 2026):
 *  - credit:  skupinové cvičenia. Klientka zaplatí napr. 38 € a dostane kredit 38 €. Z neho sa za lekciu odpočíta
 *             sadzba podľa cvičenia (podložky/barre 9,50 €, reformer 19 €; pri dlhších permanentkách menej).
 *  - entries: Vital Pilates a individuálne lekcie. Permanentka má pevný počet vstupov, jedna lekcia = jeden vstup.
 *
 * Permanentka sa strháva v admine až keď klientka príde (tlačidlo „Zaplatené“ → Permanentka), nie pri rezervácii.
 * Každá zmena zostatku sa zapíše do pass_log, takže vždy vidno, odkiaľ sa kredit vzal a kam išiel.
 * Permanentky sú neprenosné a časovo obmedzené (valid_until).
 */

/**
 * Do ktorej skupiny sadzieb kreditovej permanentky patrí cvičenie. null = kredit sa naň nedá použiť.
 * Nastavuje sa v admine pri cvičení; bez nastavenia: reformer → reformer, Vital a Ladder Barrel nie, ostatné ako podložky.
 */
function class_rate_group(string $classId): ?string {
    global $classes;
    $set = $classes[$classId]['pass_credit'] ?? '';
    if ($set !== '') return $set === 'none' ? null : $set;
    return match ($classId) {
        'reformer' => 'reformer',
        'vital', 'ladder' => null,
        default => 'mat',
    };
}

/** Ktoré vstupové permanentky platia na cvičenie: 'vital' (Vital Pilates) a/alebo 'individual'. */
function class_entry_groups(string $classId): array {
    global $classes;
    $set = $classes[$classId]['pass_entries'] ?? null;
    if (is_array($set)) return $set;
    return match ($classId) { 'vital' => ['vital'], 'ladder' => ['individual'], default => [] };
}

/** Suma v eurách pre zobrazenie: 38 → „38 €“, 9,5 → „9,50 €“. */
function euro(int $cents): string {
    return ($cents % 100 === 0 ? (string)intdiv($cents, 100) : number_format($cents / 100, 2, ',', '')) . ' €';
}
/** Suma bez značky, v štýle cenníka: 19 → „19,–“, 9,5 → „9,50“. */
function euro_cell(int $cents): string {
    return $cents % 100 === 0 ? intdiv($cents, 100) . ',–' : number_format($cents / 100, 2, ',', '');
}
function plural_months(int $m): string { return $m === 1 ? '1 mesiac' : "$m " . ($m < 5 ? 'mesiace' : 'mesiacov'); }
function plural_entries(int $n): string { return $n . ($n >= 2 && $n <= 4 ? ' vstupy' : ($n === 1 ? ' vstup' : ' vstupov')); }

/**
 * Základný katalóg permanentiek podľa cenníka platného od 1. 5. 2026. Ceny sa v admine (Permanentky a ceny)
 * prepisujú cez content.json (kľúč 'passes'), viď pass_catalog().
 */
function pass_catalog_defaults(): array {
    $c = [];
    foreach ([[38, 44, 1, 9.5, 19], [76, 88, 1, 9.5, 19], [90, 110, 2, 9, 18], [144, 176, 2, 9, 18], [272, 352, 3, 8.5, 17]] as [$price, $regular, $months, $mat, $ref]) {
        $c["k$price"] = ['id' => "k$price", 'group' => 'Skupinové cvičenia – kredit', 'kind' => 'credit', 'price' => $price * 100, 'regular' => $regular * 100,
            'months' => $months, 'rates' => ['mat' => (int)round($mat * 100), 'reformer' => (int)round($ref * 100)]];
    }
    $c['vital8'] = ['id' => 'vital8', 'group' => 'Vital Pilates', 'kind' => 'entries', 'label' => 'Vital Pilates', 'price' => 6000, 'regular' => null,
        'months' => 2, 'entries' => 8, 'classes' => ['vital']];
    foreach ([['i1', '1 osoba', [13200, 25600, 49600], [14000, 28000, 56000]],
              ['i23', '2 – 3 osoby (cena za osobu)', [8800, 16800, 32000], [9600, 19200, 38400]],
              ['i4', '4 osoby (cena za osobu)', [8000, 15200, 28800], [9200, 18400, 36800]]] as [$p, $lbl, $prices, $regs]) {
        foreach ([[4, 1], [8, 2], [16, 3]] as $i => [$n, $m]) {
            $c["{$p}_$n"] = ['id' => "{$p}_$n", 'group' => "Individuálne cvičenie: $lbl", 'kind' => 'entries', 'label' => "Individuálne $lbl",
                'price' => $prices[$i], 'regular' => $regs[$i], 'months' => $m, 'entries' => $n, 'classes' => ['ladder']];
        }
    }
    return $c;
}

/**
 * Katalóg permanentiek s cenami z admina. Už vydané permanentky sa pri zmene cien nemenia (majú vlastnú kópiu sadzieb).
 * @return array<string,array{id:string,group:string,name:string,kind:string,price:int,regular:?int,months:int,credit?:int,rates?:array,entries?:int,classes?:array,hint:string}>
 */
function pass_catalog(): array {
    $c = pass_catalog_defaults();
    $ov = (array)(content_load()['passes'] ?? []);
    foreach ($c as $id => &$t) {
        $o = is_array($ov[$id] ?? null) ? $ov[$id] : [];
        if (isset($o['price']) && (int)$o['price'] > 0) $t['price'] = (int)$o['price'];
        if (array_key_exists('regular', $o) && $t['regular'] !== null) $t['regular'] = (int)$o['regular'] > 0 ? (int)$o['regular'] : null;
        if (isset($o['months']) && (int)$o['months'] >= 1 && (int)$o['months'] <= 24) $t['months'] = (int)$o['months'];
        if ($t['kind'] === 'credit') {
            foreach (['mat', 'reformer'] as $g) if (isset($o[$g]) && (int)$o[$g] > 0) $t['rates'][$g] = (int)$o[$g];
            $t['credit'] = $t['price'];
            $t['name'] = 'Kredit ' . euro($t['price']) . ' / ' . plural_months($t['months']);
            $t['hint'] = 'odpočet ' . euro($t['rates']['mat']) . ' podložky/barre, ' . euro($t['rates']['reformer']) . ' reformer';
        } else {
            if (isset($o['entries']) && (int)$o['entries'] >= 1 && (int)$o['entries'] <= 100) $t['entries'] = (int)$o['entries'];
            $t['name'] = $t['label'] . ', ' . plural_entries($t['entries']) . ' / ' . plural_months($t['months']);
            $t['hint'] = plural_entries($t['entries']);
        }
    }
    return $c;
}

/**
 * Prepíše riadky s permanentkami v tabuľkách cenníka na webe podľa katalógu. Riadky „Jednorazový…“ ostanú, ako sú.
 * Tabuľka sa rozpozná podľa názvu (Skupinové / Vital / 1 osoba / 2 – 3 osoby / 4 osoby); tabuľky, ktoré sa nenašli, sa nechajú na pokoji.
 * @return bool|string true alebo text chyby
 */
function pass_sync_price_tables(): bool|string {
    global $price_tables;
    $tables = content_load()['price_tables'] ?? $price_tables;
    $cat = pass_catalog();
    $changed = 0;
    foreach ($tables as &$t) {
        $title = mb_strtolower((string)$t['title']);
        $ids = match (true) {
            str_contains($title, 'skupinov') => array_keys(array_filter($cat, fn($p) => $p['kind'] === 'credit')),
            str_contains($title, 'vital') => ['vital8'],
            str_contains($title, '1 osoba') => ['i1_4', 'i1_8', 'i1_16'],
            str_contains($title, '2 – 3') || str_contains($title, '2-3') => ['i23_4', 'i23_8', 'i23_16'],
            str_contains($title, '4 osoby') => ['i4_4', 'i4_8', 'i4_16'],
            default => [],
        };
        if (!$ids) continue;
        $cols = count($t['head']);
        $rows = array_values(array_filter($t['rows'], fn($r) => stripos((string)$r[0], 'jednorazov') !== false));
        foreach ($ids as $id) {
            $p = $cat[$id];
            if ($p['kind'] === 'credit') {
                $rows[] = ['Kredit na ' . plural_months($p['months']), euro($p['regular'] ?? $p['price']),
                    euro($p['price']) . ' (' . euro_cell($p['rates']['mat']) . ' / ' . euro_cell($p['rates']['reformer']) . ' vstup)'];
            } elseif ($id === 'vital8') {
                $rows[] = ['Permanentka ' . plural_entries($p['entries']) . ' / ' . plural_months($p['months']),
                    euro($p['price']) . ' (' . euro_cell((int)round($p['price'] / $p['entries'])) . ' vstup)'];
            } else {
                $rows[] = [plural_entries($p['entries']) . ' / ' . plural_months($p['months']), euro($p['regular'] ?? $p['price']),
                    euro($p['price']) . ' (' . euro_cell((int)round($p['price'] / $p['entries'])) . ' vstup)'];
            }
        }
        $t['rows'] = array_map(fn($r) => array_slice(array_pad($r, $cols, ''), 0, $cols), $rows);
        $changed++;
    }
    unset($t);
    return $changed ? content_set('price_tables', $tables) : true;
}

const PAY_VIA = ['cash' => 'Hotovosť', 'transfer' => 'Prevod', 'qr' => 'QR kód'];

/* ---------- klienti ---------- */

/** Nájde klientku podľa e-mailu (alebo mena a telefónu, ak e-mail chýba); ak neexistuje, založí ju. @return int id klientky */
function client_for(PDO $pdo, string $name, string $email, string $phone): int {
    $email = trim($email); $name = trim($name); $phone = trim($phone);
    if ($email !== '') {
        $st = $pdo->prepare('SELECT id FROM clients WHERE email = ? LIMIT 1');
        $st->execute([$email]);
    } else {
        $st = $pdo->prepare("SELECT id FROM clients WHERE (email IS NULL OR email = '') AND name = ? AND phone = ? LIMIT 1");
        $st->execute([$name, $phone]);
    }
    if ($id = $st->fetchColumn()) {
        // existujúcej klientke len doplníme, čo jej chýba (telefón, meno); nič neprepisujeme
        if ($phone !== '') $pdo->prepare("UPDATE clients SET phone = ? WHERE id = ? AND (phone IS NULL OR phone = '')")->execute([$phone, $id]);
        return (int)$id;
    }
    if ($email !== '') {
        // klientka z importu bez e-mailu: nájdeme ju podľa telefónu (alebo mena, ak nemá telefón) a doplníme e-mail namiesto duplicity
        $digits = preg_replace('/\D/', '', $phone) ?? '';
        $st = $pdo->query("SELECT id, name, phone FROM clients WHERE email IS NULL OR email = ''");
        foreach ($st->fetchAll() as $c) {
            $cd = preg_replace('/\D/', '', (string)$c['phone']) ?? '';
            $same = $digits !== '' && $cd !== '' ? substr($cd, -9) === substr($digits, -9)
                : ($cd === '' && mb_strtolower((string)$c['name']) === mb_strtolower($name));
            if ($same) {
                $pdo->prepare("UPDATE clients SET email = ?, phone = IF(phone IS NULL OR phone = '', ?, phone) WHERE id = ?")->execute([$email, $phone, $c['id']]);
                return (int)$c['id'];
            }
        }
    }
    $pdo->prepare('INSERT INTO clients (name, email, phone, created_at) VALUES (?,?,?,NOW())')->execute([$name, $email ?: null, $phone]);
    return (int)$pdo->lastInsertId();
}

/* ---------- permanentky ---------- */

/** Vydá klientke permanentku z katalógu. $start = prvý deň platnosti (Y-m-d). @return int id permanentky */
function pass_issue(PDO $pdo, int $clientId, string $typeId, ?string $paidVia, string $start): int {
    $t = pass_catalog()[$typeId] ?? throw new InvalidArgumentException('Neznáma permanentka.');
    $until = (new DateTimeImmutable($start))->modify('+' . $t['months'] . ' month')->format('Y-m-d');
    $pdo->prepare('INSERT INTO passes (client_id, type_id, name, kind, rates, classes, price_cents, paid_via, balance_cents, entries_left, valid_until, created_at)
        VALUES (?,?,?,?,?,?,?,?,?,?,?,NOW())')
        ->execute([$clientId, $typeId, $t['name'], $t['kind'], isset($t['rates']) ? json_encode($t['rates']) : null,
            isset($t['classes']) ? json_encode($t['classes']) : null, $t['price'], $paidVia, $t['credit'] ?? 0, $t['entries'] ?? 0, $until]);
    $id = (int)$pdo->lastInsertId();
    pass_log($pdo, $id, null, $t['credit'] ?? 0, $t['entries'] ?? 0, 'purchase', $t['name'] . ($paidVia ? ' – ' . (PAY_VIA[$paidVia] ?? $paidVia) : ' – zatiaľ nezaplatené'));
    return $id;
}

function pass_log(PDO $pdo, int $passId, ?int $reservationId, int $cents, int $entries, string $reason, string $note = ''): void {
    $pdo->prepare('INSERT INTO pass_log (pass_id, reservation_id, delta_cents, delta_entries, reason, note, created_at) VALUES (?,?,?,?,?,?,NOW())')
        ->execute([$passId, $reservationId, $cents, $entries, $reason, mb_substr($note, 0, 200)]);
}

/** Čo by lekcia $classId stála z tejto permanentky: ['cents' => n, 'entries' => n] alebo null, ak sa naň nedá použiť. */
function pass_cost(array $pass, string $classId): ?array {
    if ($pass['kind'] === 'credit') {
        $g = class_rate_group($classId);
        $rates = json_decode((string)$pass['rates'], true) ?: [];
        return $g !== null && !empty($rates[$g]) ? ['cents' => (int)$rates[$g], 'entries' => 0] : null;
    }
    if ($pass['type_id'] === 'custom') return ['cents' => 0, 'entries' => 1];   // vlastná permanentka platí na všetky lekcie, aj neskôr pridané
    $group = str_starts_with((string)$pass['type_id'], 'vital') ? 'vital' : 'individual';
    return in_array($group, class_entry_groups($classId), true) ? ['cents' => 0, 'entries' => 1] : null;
}

/**
 * Permanentka, ktorou sa dá zaplatiť lekcia v daný deň (platná, s dostatkom kreditu/vstupov, najskôr vyprší ako prvá).
 * @return array{pass:array,cost:array}|null
 */
function pass_find(PDO $pdo, int $clientId, string $classId, string $sessionDate): ?array {
    $st = $pdo->prepare('SELECT * FROM passes WHERE client_id = ? AND valid_until >= ? AND (balance_cents > 0 OR entries_left > 0) ORDER BY valid_until, id');
    $st->execute([$clientId, $sessionDate]);
    foreach ($st->fetchAll() as $p) {
        $cost = pass_cost($p, $classId);
        if (!$cost) continue;
        if ($p['kind'] === 'credit' ? (int)$p['balance_cents'] >= $cost['cents'] : (int)$p['entries_left'] >= $cost['entries']) return ['pass' => $p, 'cost' => $cost];
    }
    return null;
}

/** Strhne lekciu z permanentky a označí rezerváciu ako zaplatenú. @return string|null text chyby */
function pass_charge_reservation(PDO $pdo, array $res): ?string {
    if (!$res['client_id']) return 'Rezervácia nie je priradená ku klientke.';
    $pdo->beginTransaction();
    try {
        $f = pass_find($pdo, (int)$res['client_id'], $res['class_id'], $res['session_date']);
        if (!$f) { $pdo->rollBack(); return 'Klientka nemá platnú permanentku s dostatkom kreditu pre túto lekciu.'; }
        ['pass' => $p, 'cost' => $c] = $f;
        $ok = $pdo->prepare('UPDATE passes SET balance_cents = balance_cents - ?, entries_left = entries_left - ? WHERE id = ? AND balance_cents >= ? AND entries_left >= ?');
        $ok->execute([$c['cents'], $c['entries'], $p['id'], $c['cents'], $c['entries']]);
        if ($ok->rowCount() !== 1) { $pdo->rollBack(); return 'Permanentku sa nepodarilo použiť, skúste to znova.'; }
        $pdo->prepare("UPDATE reservations SET paid_via = 'pass', paid_at = COALESCE(paid_at, NOW()), pass_id = ?, charged_cents = ?, charged_entries = ? WHERE id = ?")
            ->execute([$p['id'], $c['cents'], $c['entries'], $res['id']]);
        pass_log($pdo, (int)$p['id'], (int)$res['id'], -$c['cents'], -$c['entries'], 'use', $res['class_id'] . ' ' . $res['session_date'] . ' ' . $res['session_time']);
        $pdo->commit();
        return null;
    } catch (Throwable $e) {
        if ($pdo->inTransaction()) $pdo->rollBack();
        error_log($e->getMessage());
        return 'Chyba pri odpočítaní z permanentky.';
    }
}

/** Vráti kredit/vstup, ak bola rezervácia zaplatená permanentkou (pri zrušení rezervácie alebo zrušení označenia platby). @return bool vrátilo sa */
function pass_refund_reservation(PDO $pdo, array $res): bool {
    if (empty($res['pass_id']) || ((int)$res['charged_cents'] === 0 && (int)$res['charged_entries'] === 0)) return false;
    $pdo->prepare('UPDATE passes SET balance_cents = balance_cents + ?, entries_left = entries_left + ? WHERE id = ?')
        ->execute([$res['charged_cents'], $res['charged_entries'], $res['pass_id']]);
    pass_log($pdo, (int)$res['pass_id'], (int)$res['id'], (int)$res['charged_cents'], (int)$res['charged_entries'], 'refund', 'vrátené: ' . $res['class_id'] . ' ' . $res['session_date']);
    $pdo->prepare("UPDATE reservations SET pass_id = NULL, charged_cents = 0, charged_entries = 0, paid_via = NULL, paid_at = NULL WHERE id = ?")->execute([$res['id']]);
    return true;
}

/** Súhrn zostatku klientky z platných permanentiek: ['cents' => kredit, 'entries' => vstupy, 'until' => najbližšie vypršanie]. */
function client_balance(PDO $pdo, int $clientId): array {
    $st = $pdo->prepare("SELECT kind, balance_cents, entries_left, valid_until FROM passes WHERE client_id = ? AND valid_until >= CURDATE() AND (balance_cents > 0 OR entries_left > 0)");
    $st->execute([$clientId]);
    $b = ['cents' => 0, 'entries' => 0, 'until' => null];
    foreach ($st->fetchAll() as $p) {
        $b['cents'] += (int)$p['balance_cents']; $b['entries'] += (int)$p['entries_left'];
        if ($b['until'] === null || $p['valid_until'] < $b['until']) $b['until'] = $p['valid_until'];
    }
    return $b;
}

/* ---------- čítanie údajov zadaných ručne ---------- */

/** „28,50“, „28.50 €“, „28“, „-9,5“ → centy; null, ak to nie je číslo. */
function parse_cents(string $s): ?int {
    $s = trim(str_replace(['€', ' ', "\xc2\xa0"], '', $s));
    if ($s === '' || !preg_match('/^-?\d+([.,]\d{1,2})?$/', $s)) return null;
    return (int)round((float)str_replace(',', '.', $s) * 100);
}

/** „31.12.2026“, „31. 12. 2026“ alebo „2026-12-31“ → Y-m-d; null, ak sa nedá prečítať. */
function parse_date_sk(string $s): ?string {
    $s = trim(str_replace(' ', '', $s));
    if (preg_match('/^(\d{4})-(\d{2})-(\d{2})$/', $s, $m) || preg_match('/^(\d{1,2})\.(\d{1,2})\.(\d{4})$/', $s, $m)) {
        [$y, $mo, $d] = strlen($m[1]) === 4 ? [$m[1], $m[2], $m[3]] : [$m[3], $m[2], $m[1]];
        return checkdate((int)$mo, (int)$d, (int)$y) ? sprintf('%04d-%02d-%02d', (int)$y, (int)$mo, (int)$d) : null;
    }
    return null;
}

/**
 * Vlastná vstupová permanentka mimo katalógu (napr. „10 vstupov“, ktoré sa škrtajú po jednom a platia na všetky lekcie).
 * @return int id permanentky
 */
function pass_issue_custom(PDO $pdo, int $clientId, int $entries, int $months, ?int $priceCents, ?string $paidVia, string $start): int {
    global $classes;
    $until = (new DateTimeImmutable($start))->modify("+$months month")->format('Y-m-d');
    $name = 'Permanentka ' . plural_entries($entries) . ' / ' . plural_months($months);
    $pdo->prepare('INSERT INTO passes (client_id, type_id, name, kind, rates, classes, price_cents, paid_via, balance_cents, entries_left, valid_until, created_at)
        VALUES (?,?,?,?,NULL,?,?,?,0,?,?,NOW())')
        ->execute([$clientId, 'custom', $name, 'entries', json_encode(array_keys($classes)), $priceCents, $paidVia, $entries, $until]);
    $id = (int)$pdo->lastInsertId();
    pass_log($pdo, $id, null, 0, $entries, 'purchase', $name . ($paidVia ? ' – ' . (PAY_VIA[$paidVia] ?? $paidVia) : ' – zatiaľ nezaplatené'));
    return $id;
}
