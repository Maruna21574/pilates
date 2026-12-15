<?php
declare(strict_types=1);
/**
 * Rezervácie: databáza (MySQL cez PDO), Stripe Checkout a e-maily.
 * Nastavenie je v data/config.php (vzor: data/config.sample.php). Bez neho web funguje po starom (len e-mail).
 */

function booking_config(): array {
    static $cfg = null;
    if ($cfg === null) {
        $f = __DIR__ . '/../data/config.php';
        $cfg = is_file($f) ? (array)(include $f) : [];
    }
    return $cfg;
}

/** PDO spojenie alebo null, ak databáza nie je nastavená / dostupná. Tabuľky sa vytvoria pri prvom použití. */
function db(): ?PDO {
    static $pdo = false;
    if ($pdo !== false) return $pdo;
    $c = booking_config()['db'] ?? null;
    if (!$c || empty($c['name'])) return $pdo = null;
    try {
        $port = !empty($c['port']) ? ';port=' . (int)$c['port'] : '';
        $pdo = new PDO("mysql:host={$c['host']}{$port};dbname={$c['name']};charset=utf8mb4", $c['user'], $c['pass'] ?? '', [
            PDO::ATTR_ERRMODE => PDO::ERRMODE_EXCEPTION,
            PDO::ATTR_DEFAULT_FETCH_MODE => PDO::FETCH_ASSOC,
            PDO::ATTR_EMULATE_PREPARES => false,
        ]);
        $pdo->exec("SET time_zone = '" . (new DateTime())->format('P') . "'");
        try { $pdo->query('SELECT 1 FROM reservations LIMIT 0'); } catch (PDOException) { db_install($pdo); }
        db_migrate($pdo);
    } catch (Throwable $e) {
        error_log('DB: ' . $e->getMessage());
        $pdo = null;
    }
    return $pdo;
}

function db_install(PDO $pdo): void {
    $pdo->exec("CREATE TABLE IF NOT EXISTS reservations (
        id INT UNSIGNED AUTO_INCREMENT PRIMARY KEY,
        public_id CHAR(32) NOT NULL UNIQUE,
        class_id VARCHAR(40) NOT NULL,
        session_date DATE NOT NULL,
        session_time CHAR(5) NOT NULL,
        name VARCHAR(120) NOT NULL,
        email VARCHAR(190) NOT NULL,
        phone VARCHAR(30) NOT NULL,
        status ENUM('pending','paid','on_site','waitlist','cancelled','expired','refunded') NOT NULL,
        pay_method ENUM('online','on_site') NULL,
        amount_cents INT UNSIGNED NULL,
        stripe_session_id VARCHAR(120) NULL UNIQUE,
        stripe_payment_intent VARCHAR(120) NULL,
        expires_at DATETIME NULL,
        created_at DATETIME NOT NULL,
        paid_at DATETIME NULL,
        KEY slot (class_id, session_date, session_time, status),
        KEY by_date (session_date, session_time),
        attended TINYINT(1) NOT NULL DEFAULT 0,
        paid_via VARCHAR(10) NULL
    ) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4");
    db_migrate($pdo);
}

/**
 * Doplní novšie stĺpce a tabuľky do už existujúcej databázy (bezpečné volať pri každom pripojení).
 *  attended = klientka prišla; paid_via = ako zaplatila (cash / transfer / qr), nastavuje sa v admine.
 *  session_overrides = jednorazové lekcie navyše (extra) a zrušené termíny pravidelného rozvrhu (cancelled).
 */
function db_migrate(PDO $pdo): void {
    if (!$pdo->query("SHOW COLUMNS FROM reservations LIKE 'attended'")->fetch()) {
        $pdo->exec("ALTER TABLE reservations ADD COLUMN attended TINYINT(1) NOT NULL DEFAULT 0, ADD COLUMN paid_via VARCHAR(10) NULL");
    }
    $pdo->exec("CREATE TABLE IF NOT EXISTS session_overrides (
        id INT UNSIGNED AUTO_INCREMENT PRIMARY KEY,
        class_id VARCHAR(40) NOT NULL,
        session_date DATE NOT NULL,
        session_time CHAR(5) NOT NULL,
        kind ENUM('extra','cancelled') NOT NULL,
        capacity SMALLINT UNSIGNED NULL,
        UNIQUE KEY slot (class_id, session_date, session_time)
    ) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4");

    // klienti a permanentky (viď includes/passes.php)
    $pdo->exec("CREATE TABLE IF NOT EXISTS clients (
        id INT UNSIGNED AUTO_INCREMENT PRIMARY KEY,
        name VARCHAR(120) NOT NULL,
        email VARCHAR(190) NULL,
        phone VARCHAR(30) NOT NULL DEFAULT '',
        note VARCHAR(500) NOT NULL DEFAULT '',
        created_at DATETIME NOT NULL,
        KEY by_email (email),
        KEY by_name (name)
    ) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4");
    $pdo->exec("CREATE TABLE IF NOT EXISTS passes (
        id INT UNSIGNED AUTO_INCREMENT PRIMARY KEY,
        client_id INT UNSIGNED NOT NULL,
        type_id VARCHAR(20) NOT NULL,
        name VARCHAR(140) NOT NULL,
        kind ENUM('credit','entries') NOT NULL,
        rates VARCHAR(200) NULL,
        classes VARCHAR(200) NULL,
        price_cents INT UNSIGNED NULL,
        paid_via VARCHAR(10) NULL,
        balance_cents INT NOT NULL DEFAULT 0,
        entries_left SMALLINT NOT NULL DEFAULT 0,
        valid_until DATE NOT NULL,
        created_at DATETIME NOT NULL,
        KEY by_client (client_id, valid_until)
    ) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4");
    $pdo->exec("CREATE TABLE IF NOT EXISTS pass_log (
        id INT UNSIGNED AUTO_INCREMENT PRIMARY KEY,
        pass_id INT UNSIGNED NOT NULL,
        reservation_id INT UNSIGNED NULL,
        delta_cents INT NOT NULL DEFAULT 0,
        delta_entries SMALLINT NOT NULL DEFAULT 0,
        reason VARCHAR(12) NOT NULL,
        note VARCHAR(200) NOT NULL DEFAULT '',
        created_at DATETIME NOT NULL,
        KEY by_pass (pass_id, id)
    ) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4");
    if (!$pdo->query("SHOW COLUMNS FROM reservations LIKE 'client_id'")->fetch()) {
        $pdo->exec("ALTER TABLE reservations ADD COLUMN client_id INT UNSIGNED NULL, ADD COLUMN pass_id INT UNSIGNED NULL,
            ADD COLUMN charged_cents INT NOT NULL DEFAULT 0, ADD COLUMN charged_entries SMALLINT NOT NULL DEFAULT 0, ADD KEY by_client (client_id)");
        // jednorazovo: z doterajších rezervácií vzniknú klientky podľa e-mailu
        $pdo->exec("INSERT INTO clients (name, email, phone, created_at)
            SELECT MAX(name), MIN(email), MAX(phone), MIN(created_at) FROM reservations WHERE email <> '' GROUP BY LOWER(email)");
        $pdo->exec("UPDATE reservations r JOIN clients c ON c.email = r.email SET r.client_id = c.id WHERE r.email <> ''");
    }
    $pdo->exec("CREATE TABLE IF NOT EXISTS sms_log (
        id INT UNSIGNED AUTO_INCREMENT PRIMARY KEY,
        to_phone VARCHAR(20) NOT NULL,
        kind VARCHAR(10) NOT NULL,
        body VARCHAR(480) NOT NULL,
        ok TINYINT(1) NOT NULL,
        created_at DATETIME NOT NULL,
        KEY by_phone (to_phone, id)
    ) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4");
    // ručne posielané e-maily klientkam
    if (!$pdo->query("SHOW COLUMNS FROM clients LIKE 'no_mail'")->fetch()) {
        $pdo->exec("ALTER TABLE clients ADD COLUMN no_mail TINYINT(1) NOT NULL DEFAULT 0");   // odhlásila sa z noviniek
    }
    $pdo->exec("CREATE TABLE IF NOT EXISTS mailings (
        id INT UNSIGNED AUTO_INCREMENT PRIMARY KEY,
        subject VARCHAR(160) NOT NULL,
        body MEDIUMTEXT NOT NULL,
        created_at DATETIME NOT NULL
    ) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4");
    $pdo->exec("CREATE TABLE IF NOT EXISTS mailing_recipients (
        id INT UNSIGNED AUTO_INCREMENT PRIMARY KEY,
        mailing_id INT UNSIGNED NOT NULL,
        client_id INT UNSIGNED NULL,
        name VARCHAR(140) NOT NULL,
        email VARCHAR(190) NOT NULL,
        status VARCHAR(10) NOT NULL,
        sent_at DATETIME NULL,
        KEY by_mailing (mailing_id, status)
    ) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4");
    $pdo->exec("CREATE TABLE IF NOT EXISTS lesson_requests (
        id INT UNSIGNED AUTO_INCREMENT PRIMARY KEY,
        instructor VARCHAR(80) NOT NULL,
        name VARCHAR(140) NOT NULL,
        email VARCHAR(190) NOT NULL,
        phone VARCHAR(30) NULL,
        message TEXT NOT NULL,
        status VARCHAR(10) NOT NULL DEFAULT 'new',
        created_at DATETIME NOT NULL,
        handled_at DATETIME NULL,
        KEY by_status (status, created_at)
    ) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4");
    if (!$pdo->query("SHOW COLUMNS FROM session_overrides LIKE 'instructor'")->fetch()) {
        $pdo->exec("ALTER TABLE session_overrides ADD COLUMN instructor VARCHAR(40) NULL");
    }
    if (!$pdo->query("SHOW COLUMNS FROM reservations LIKE 'offered_at'")->fetch()) {
        $pdo->exec("ALTER TABLE reservations ADD COLUMN offered_at DATETIME NULL");   // náhradníkovi sme ponúkli uvoľnené miesto
    }
}

/* ---------- ceny a kapacita ---------- */

/** „12 €“ / „12,50 €“ → centy; null, ak cena nie je vyplnená alebo sa nedá prečítať. */
function price_to_cents(?string $price): ?int {
    if ($price === null || !preg_match('/^\s*(\d{1,4})(?:[.,](\d{1,2}))?\s*(?:€|eur)?\s*$/iu', $price, $m)) return null;
    $c = (int)$m[1] * 100 + (isset($m[2]) ? (int)str_pad($m[2], 2, '0') : 0);
    return $c > 0 ? $c : null;
}

/** Počet obsadených miest: zaplatené, platba na mieste a nezaplatené s ešte platným podržaním. */
function seats_taken(PDO $pdo, string $class, string $date, string $time): int {
    $s = $pdo->prepare("SELECT COUNT(*) FROM reservations WHERE class_id = ? AND session_date = ? AND session_time = ?
        AND (status IN ('paid','on_site') OR (status = 'pending' AND expires_at > NOW()))");
    $s->execute([$class, $date, $time]);
    return (int)$s->fetchColumn();
}

/** Obsadenosť všetkých termínov od dnes: ['2026-11-03|09:00|reformer' => 2, …] (pre kalendár na webe). */
function seats_overview(): array {
    $pdo = db();
    if (!$pdo) return [];
    try {
        $r = $pdo->query("SELECT class_id, session_date, session_time, COUNT(*) n FROM reservations
            WHERE session_date >= CURDATE() AND (status IN ('paid','on_site') OR (status = 'pending' AND expires_at > NOW()))
            GROUP BY class_id, session_date, session_time")->fetchAll();
    } catch (Throwable) { return []; }
    $out = [];
    foreach ($r as $x) $out["{$x['session_date']}|{$x['session_time']}|{$x['class_id']}"] = (int)$x['n'];
    return $out;
}

/* ---------- termíny: pravidelný rozvrh + jednorazové lekcie + zrušené termíny ---------- */

/** Kľúč termínu rovnaký ako v prehliadači: „2026-11-03|09:00|reformer“. */
function session_key(string $class, string $date, string $time): string { return "$date|$time|$class"; }

/** Zmeny rozvrhu od dnes: jednorazové lekcie (extra), zrušené termíny (cancelled) a vlastné kapacity (caps). */
function session_overrides(): array {
    $o = ['extra' => [], 'cancelled' => [], 'caps' => []];
    $pdo = db();
    if (!$pdo) return $o;
    try {
        $r = $pdo->query("SELECT class_id, session_date, session_time, kind, capacity, instructor FROM session_overrides
            WHERE session_date >= CURDATE() ORDER BY session_date, session_time")->fetchAll();
    } catch (Throwable) { return $o; }
    foreach ($r as $x) {
        $k = session_key($x['class_id'], $x['session_date'], $x['session_time']);
        if ($x['kind'] === 'cancelled') { $o['cancelled'][] = $k; continue; }
        $o['extra'][] = ['class' => $x['class_id'], 'date' => $x['session_date'], 'time' => $x['session_time'], 'who' => instructor_name($x['instructor'])];
        if ($x['capacity']) $o['caps'][$k] = (int)$x['capacity'];
    }
    return $o;
}

/** Meno inštruktorky konkrétneho termínu (jednorazová lekcia má vlastnú, inak podľa rozvrhu). */
function session_instructor(string $class, string $date, string $time): string {
    global $schedule;
    if ($pdo = db()) {
        $st = $pdo->prepare("SELECT instructor FROM session_overrides WHERE class_id = ? AND session_date = ? AND session_time = ? AND kind = 'extra'");
        $st->execute([$class, $date, $time]);
        if (($x = $st->fetchColumn()) !== false) return instructor_name((string)$x);
    }
    $wd = (int)date('N', strtotime($date));
    foreach ($schedule as $s) if ($s['class'] === $class && $s['day'] === $wd && $s['time'] === $time) return instructor_name($s['instructor'] ?? '');
    return '';
}

/** Existuje takýto termín (v rozvrhu alebo ako jednorazová lekcia) a nie je zrušený? Vráti ['capacity' => n] alebo null. */
function session_info(string $class, string $date, string $time): ?array {
    global $classes, $schedule;
    if (!isset($classes[$class])) return null;
    $d = DateTimeImmutable::createFromFormat('!Y-m-d', $date);
    if (!$d || $d->format('Y-m-d') !== $date) return null;
    $weekday = (int)$d->format('N');
    $regular = false;
    foreach ($schedule as $s) {
        if ($s['class'] === $class && $s['day'] === $weekday && $s['time'] === $time) { $regular = true; break; }
    }
    $cap = (int)$classes[$class]['capacity'];
    $extra = false;
    if ($pdo = db()) {
        $st = $pdo->prepare('SELECT kind, capacity FROM session_overrides WHERE class_id = ? AND session_date = ? AND session_time = ?');
        $st->execute([$class, $date, $time]);
        if ($row = $st->fetch()) {
            if ($row['kind'] === 'cancelled') return null;
            $extra = true;
            if ($row['capacity']) $cap = (int)$row['capacity'];
        }
    }
    return ($regular || $extra) ? ['capacity' => $cap] : null;
}

/**
 * Termíny na najbližších $days dní (pre admin): [['class','date','time','extra','cancelled','capacity'], …] zoradené podľa času.
 */
function upcoming_sessions(int $days = 56): array {
    global $classes, $schedule;
    $pdo = db();
    $over = [];
    if ($pdo) {
        foreach ($pdo->query("SELECT class_id, session_date, session_time, kind, capacity, instructor FROM session_overrides WHERE session_date >= CURDATE()")->fetchAll() as $x) {
            $over[session_key($x['class_id'], $x['session_date'], $x['session_time'])] = $x;
        }
    }
    $out = [];
    $today = new DateTimeImmutable('today');
    for ($i = 0; $i < $days; $i++) {
        $d = $today->modify("+$i day");
        $date = $d->format('Y-m-d');
        $wd = (int)$d->format('N');
        foreach ($schedule as $s) {
            if ($s['day'] !== $wd || !isset($classes[$s['class']])) continue;
            $k = session_key($s['class'], $date, $s['time']);
            $o = $over[$k] ?? null;
            $out[$k] = ['class' => $s['class'], 'date' => $date, 'time' => $s['time'], 'extra' => false,
                'cancelled' => $o && $o['kind'] === 'cancelled', 'capacity' => (int)$classes[$s['class']]['capacity'], 'instructor' => $s['instructor'] ?? ''];
        }
    }
    foreach ($over as $k => $o) {
        if ($o['kind'] !== 'extra' || !isset($classes[$o['class_id']]) || $o['session_date'] > $today->modify("+$days day")->format('Y-m-d')) continue;
        $out[$k] = ['class' => $o['class_id'], 'date' => $o['session_date'], 'time' => $o['session_time'], 'extra' => !isset($out[$k]),
            'cancelled' => false, 'capacity' => (int)($o['capacity'] ?: $classes[$o['class_id']]['capacity']), 'instructor' => (string)$o['instructor']];
    }
    uasort($out, fn($a, $b) => [$a['date'], $a['time']] <=> [$b['date'], $b['time']]);
    return array_values($out);
}

/* ---------- úpravy jedného termínu (admin) ---------- */

/** Je termín v pravidelnom týždennom rozvrhu? */
function session_in_schedule(string $class, string $date, string $time): bool {
    global $schedule;
    $wd = (int)date('N', strtotime($date));
    foreach ($schedule as $s) if ($s['class'] === $class && $s['day'] === $wd && $s['time'] === $time) return true;
    return false;
}

/** Skryje termín z ponuky (rezervácie nerieši): pravidelný označí ako zrušený, lekciu navyše zmaže. */
function session_hide(PDO $pdo, string $class, string $date, string $time): void {
    if (session_in_schedule($class, $date, $time)) {
        $pdo->prepare("INSERT INTO session_overrides (class_id, session_date, session_time, kind) VALUES (?,?,?,'cancelled')
            ON DUPLICATE KEY UPDATE kind = 'cancelled'")->execute([$class, $date, $time]);
    } else {
        $pdo->prepare("DELETE FROM session_overrides WHERE class_id = ? AND session_date = ? AND session_time = ?")->execute([$class, $date, $time]);
    }
}

/** Zruší lekciu aj s rezerváciami (klientkam dá vedieť, permanentku vráti). */
function session_cancel_slot(PDO $pdo, string $class, string $date, string $time): array {
    session_hide($pdo, $class, $date, $time);
    return session_cancel_reservations($pdo, $class, $date, $time);
}

/** Uloží lekciu navyše alebo vlastnú inštruktorku / kapacitu pre jeden termín z rozvrhu. */
function session_save_extra(PDO $pdo, string $class, string $date, string $time, ?int $capacity, string $instructor): void {
    $pdo->prepare("INSERT INTO session_overrides (class_id, session_date, session_time, kind, capacity, instructor) VALUES (?,?,?,'extra',?,?)
        ON DUPLICATE KEY UPDATE kind = 'extra', capacity = VALUES(capacity), instructor = VALUES(instructor)")
        ->execute([$class, $date, $time, $capacity ?: null, instructor_name($instructor) !== '' ? $instructor : null]);
}

/* ---------- Stripe ---------- */

/**
 * Online platba kartou je predvolene VYPNUTÁ. Zapne sa až keď sú v configu kľúče a 'enabled' => true
 * (štúdio ju teraz nechce používať: platba sa odklikáva v admine).
 */
function stripe_enabled(): bool {
    $s = booking_config()['stripe'] ?? [];
    return !empty($s['enabled']) && !empty($s['secret_key']) && !empty($s['publishable_key']) && db() !== null;
}

/** Volanie Stripe API (form-encoded, bez knižnice). Pri chybe vyhodí výnimku. */
function stripe_call(string $method, string $path, array $params = []): array {
    $key = (string)(booking_config()['stripe']['secret_key'] ?? '');
    $ch = curl_init('https://api.stripe.com/v1/' . $path);
    curl_setopt_array($ch, [
        CURLOPT_CUSTOMREQUEST => $method,
        CURLOPT_RETURNTRANSFER => true,
        CURLOPT_TIMEOUT => 20,
        CURLOPT_USERPWD => $key . ':',
        CURLOPT_HTTPHEADER => ['Stripe-Version: 2025-04-30.basil'],   // pevná verzia API, aby sa správanie nezmenilo samo
        CURLOPT_POSTFIELDS => $method === 'POST' ? http_build_query($params) : null,
    ]);
    $body = curl_exec($ch);
    $code = (int)curl_getinfo($ch, CURLINFO_RESPONSE_CODE);
    $err = curl_error($ch);
    $j = is_string($body) ? json_decode($body, true) : null;
    if (!is_array($j) || $code >= 400) throw new RuntimeException('Stripe: ' . ($j['error']['message'] ?? $err ?: "HTTP $code"));
    return $j;
}

/** Overí podpis webhooku (hlavička Stripe-Signature) – tolerancia 5 minút. */
function stripe_verify_signature(string $payload, string $header, string $secret): bool {
    $t = null; $sigs = [];
    foreach (explode(',', $header) as $part) {
        [$k, $v] = array_pad(explode('=', trim($part), 2), 2, '');
        if ($k === 't') $t = $v; elseif ($k === 'v1') $sigs[] = $v;
    }
    if ($t === null || !ctype_digit($t) || abs(time() - (int)$t) > 300 || $secret === '') return false;
    $expected = hash_hmac('sha256', $t . '.' . $payload, $secret);
    foreach ($sigs as $s) if (hash_equals($expected, $s)) return true;
    return false;
}

function base_url(): string {
    $c = (string)(booking_config()['base_url'] ?? '');
    if ($c !== '') return rtrim($c, '/');
    $https = !empty($_SERVER['HTTPS']) && $_SERVER['HTTPS'] !== 'off';
    $dir = rtrim(str_replace('\\', '/', dirname(dirname($_SERVER['SCRIPT_NAME'] ?? '/api/x'))), '/');
    return ($https ? 'https' : 'http') . '://' . ($_SERVER['HTTP_HOST'] ?? 'localhost') . $dir;
}

/**
 * Označí rezerváciu ako zaplatenú (volá webhook aj návrat zákazníka – bezpečné volať viackrát).
 * E-maily sa pošlú iba pri prvom prechode do stavu „zaplatené“.
 */
function reservation_mark_paid(string $stripeSessionId, ?string $paymentIntent): void {
    $pdo = db();
    if (!$pdo) return;
    $u = $pdo->prepare("UPDATE reservations SET status = 'paid', paid_at = NOW(), stripe_payment_intent = ?
        WHERE stripe_session_id = ? AND status IN ('pending','expired')");
    $u->execute([$paymentIntent, $stripeSessionId]);
    if ($u->rowCount() !== 1) return;
    $s = $pdo->prepare('SELECT * FROM reservations WHERE stripe_session_id = ?');
    $s->execute([$stripeSessionId]);
    if ($row = $s->fetch()) reservation_notify($row, true);
}

/** Skontroluje platbu priamo u Stripe (použije sa pri návrate zákazníka, ak webhook ešte nedorazil). */
function reservation_sync_from_stripe(array $row): void {
    if ($row['status'] !== 'pending' || !$row['stripe_session_id'] || !stripe_enabled()) return;
    try {
        $s = stripe_call('GET', 'checkout/sessions/' . rawurlencode($row['stripe_session_id']));
        if (($s['payment_status'] ?? '') === 'paid') reservation_mark_paid($row['stripe_session_id'], $s['payment_intent'] ?? null);
    } catch (Throwable $e) { error_log($e->getMessage()); }
}

/* ---------- e-maily ---------- */

function mail_enc(string $t): string { return '=?UTF-8?B?' . base64_encode($t) . '?='; }

/** Popis termínu pre e-maily: „Reformer, pondelok 3. 11. 2026 o 09:00“. */
function reservation_when(array $row): array {
    global $classes;
    $days = ['pondelok', 'utorok', 'streda', 'štvrtok', 'piatok', 'sobota', 'nedeľa'];
    $d = new DateTimeImmutable($row['session_date']);
    $cls = $classes[$row['class_id']] ?? ['name' => $row['class_id'], 'duration' => 55];
    $when = $days[(int)$d->format('N') - 1] . ' ' . $d->format('j. n. Y') . ' o ' . $row['session_time'];
    return [$cls, $when, $cls['name'] . ', ' . $when];
}

function reservation_money(?int $cents): string {
    return $cents === null ? '' : euro($cents);   // 38 € / 9,50 €
}

/** Pošle štúdiu aj klientke správu podľa stavu rezervácie. $paidNow = platba práve prišla. */
function reservation_notify(array $row, bool $paidNow = false): bool {
    global $site;
    [$cls, $when, $what] = reservation_when($row);
    $status = $row['status'];
    $overbooked = false;
    if ($paidNow && ($pdo = db())) {
        $overbooked = seats_taken($pdo, $row['class_id'], $row['session_date'], $row['session_time']) > (int)($cls['capacity'] ?? 0);
    }
    $kind = ['paid' => 'Rezervácia (zaplatená online)', 'on_site' => 'Rezervácia (platba na mieste)', 'waitlist' => 'Náhradník'][$status] ?? 'Rezervácia';
    $studio = "$kind\n\n"
        . "Služba: {$cls['name']}\nTermín: $when ({$cls['duration']} min)\n"
        . ($status === 'paid' ? 'Zaplatené online: ' . reservation_money((int)$row['amount_cents']) . "\n" : '')
        . ($status === 'on_site' ? 'Platba: na mieste' . ($row['amount_cents'] ? ' (' . reservation_money((int)$row['amount_cents']) . ')' : '') . "\n" : '')
        . "\nMeno: {$row['name']}\nE-mail: {$row['email']}\nTelefón: {$row['phone']}\n"
        . "Súhlas so spracovaním údajov: áno ({$row['created_at']})\n";
    if ($overbooked) $studio .= "\nPOZOR: lekcia je po tejto platbe preplnená (platba prišla po vypršaní podržaného miesta). Dohodnite s klientkou iný termín alebo jej platbu vráťte v Stripe.\n";
    $ok = app_mail($site['email'], mail_enc("$kind – $what – {$row['name']}"), $studio, [
        'From' => $site['email'], 'Reply-To' => $row['email'], 'Content-Type' => 'text/plain; charset=UTF-8',
    ]);

    $intro = match ($status) {
        'paid'     => "vašu rezerváciu a platbu (" . reservation_money((int)$row['amount_cents']) . ") sme prijali. Miesto na lekcii je potvrdené:",
        'on_site'  => "vaše miesto na lekcii je rezervované. Lekciu zaplatíte na mieste v štúdiu:",
        'waitlist' => "lekcia je momentálne obsadená, zapísali sme vás ako náhradníka. Ak sa miesto uvoľní, ozveme sa vám:",
        default    => "prijali sme vašu rezerváciu:",
    };
    // zostatok permanentky klientky (podľa e-mailu), ak nejakú platnú má
    $balanceTxt = '';
    if (($pdo = db()) && !empty($row['email']) && function_exists('client_balance')) {
        try {
            $cid = $pdo->prepare('SELECT id FROM clients WHERE LOWER(email) = LOWER(?) LIMIT 1');
            $cid->execute([$row['email']]);
            if ($cid = $cid->fetchColumn()) {
                $b = client_balance($pdo, (int)$cid);
                $parts = array_filter([$b['cents'] > 0 ? 'kredit ' . reservation_money($b['cents']) : '', $b['entries'] > 0 ? plural_entries($b['entries']) : '']);
                if ($parts) $balanceTxt = 'Váš zostatok na permanentke: ' . implode(' a ', $parts) . ' (platnosť do ' . date('j. n. Y', strtotime($b['until'])) . ").\n\n";
            }
        } catch (Throwable) {}
    }
    $client = "Dobrý deň,\n\n$intro\n\n  $what\n\n" . $balanceTxt
        . "Ak potrebujete niečo zmeniť alebo rezerváciu zrušiť, napíšte nám na {$site['email']} alebo zavolajte na {$site['phone']}.\n\n"
        . "{$site['name']}\n{$site['address']}\n";
    app_mail($row['email'], mail_enc("Rezervácia – {$site['name']}"), $client, [
        'From' => $site['email'], 'Content-Type' => 'text/plain; charset=UTF-8',
    ]);
    return $ok;
}

/**
 * Klientke príde e-mail, že lekciu museli zrušiť. Ak platila online, upozorní sa štúdio, že treba vrátiť platbu.
 * Okrem e-mailu pošle aj SMS, ak sú zapnuté (viď includes/sms.php).
 * @return array{mail:bool,sms:bool} čo odišlo
 */
function reservation_cancel_notify(array $row): array {
    global $site;
    [, , $what] = reservation_when($row);
    $mail = false;
    if (filter_var($row['email'], FILTER_VALIDATE_EMAIL)) {   // ručne pridaná rezervácia môže byť bez e-mailu
        $body = "Dobrý deň,\n\nbohužiaľ sme museli zrušiť lekciu, na ktorú ste boli prihlásená:\n\n  $what\n\n"
            . "Ospravedlňujeme sa za nepríjemnosť. Nový termín si môžete vybrať na " . base_url() . "/rezervacia.php\n"
            . "alebo nám napíšte na {$site['email']} či zavolajte na {$site['phone']}.\n\n"
            . "{$site['name']}\n{$site['address']}\n";
        $mail = app_mail($row['email'], mail_enc("Zrušená lekcia – {$site['name']}"), $body, [
            'From' => $site['email'], 'Content-Type' => 'text/plain; charset=UTF-8',
        ]);
    }
    $sms = sms_to_client((string)$row['phone'], sms_text('cancel', $row));
    return ['mail' => $mail, 'sms' => $sms];
}

/**
 * Zruší všetky aktívne rezervácie jedného termínu (aj čakaciu listinu) a pošle e-maily.
 * @return array{cancelled:int,mailed:int,sms:int,reached:int,paid_online:int} mailed = e-maily, sms = SMS, reached = komu prišlo aspoň jedno
 */
function session_cancel_reservations(PDO $pdo, string $class, string $date, string $time): array {
    $st = $pdo->prepare("SELECT * FROM reservations WHERE class_id = ? AND session_date = ? AND session_time = ?
        AND status IN ('paid','on_site','waitlist','pending')");
    $st->execute([$class, $date, $time]);
    $rows = $st->fetchAll();
    $res = ['cancelled' => 0, 'mailed' => 0, 'sms' => 0, 'reached' => 0, 'paid_online' => 0];
    foreach ($rows as $r) {
        $pdo->prepare("UPDATE reservations SET status = 'cancelled' WHERE id = ?")->execute([$r['id']]);
        pass_refund_reservation($pdo, $r);   // ak už bola zaplatená z permanentky, kredit sa vráti
        $res['cancelled']++;
        if ($r['status'] === 'paid') $res['paid_online']++;
        $n = reservation_cancel_notify($r);
        if ($n['mail']) $res['mailed']++;
        if ($n['sms']) $res['sms']++;
        if ($n['mail'] || $n['sms']) $res['reached']++;
    }
    return $res;
}

/**
 * Po uvoľnení miesta ho ponúkne prvému náhradníkovi (SMS + e-mail). Miesto mu potvrdí štúdio v admine.
 * Ponúkne len vtedy, keď je naozaj voľné miesto, ktoré ešte nikto z náhradníkov nedostal ponúknuté.
 * @return array{name:string,mail:bool,sms:bool}|null
 */
function waitlist_offer(PDO $pdo, string $class, string $date, string $time): ?array {
    global $site;
    $info = session_info($class, $date, $time);
    if (!$info || new DateTimeImmutable("$date $time") < new DateTimeImmutable('now')) return null;
    $st = $pdo->prepare("SELECT * FROM reservations WHERE class_id = ? AND session_date = ? AND session_time = ? AND status = 'waitlist' ORDER BY id");
    $st->execute([$class, $date, $time]);
    $wait = $st->fetchAll();
    $pending = count(array_filter($wait, fn($w) => $w['offered_at'] !== null));
    if ((int)$info['capacity'] - seats_taken($pdo, $class, $date, $time) <= $pending) return null;
    foreach ($wait as $r) {
        if ($r['offered_at'] !== null) continue;
        $pdo->prepare('UPDATE reservations SET offered_at = NOW() WHERE id = ?')->execute([$r['id']]);
        [, , $what] = reservation_when($r);
        $mail = false;
        if (filter_var($r['email'], FILTER_VALIDATE_EMAIL)) {
            $body = "Dobrý deň,\n\nuvoľnilo sa miesto na lekcii, na ktorú ste sa zapísali ako náhradník:\n\n  $what\n\n"
                . "Ak ho chcete, dajte nám čím skôr vedieť na {$site['email']} alebo na {$site['phone']} a miesto vám potvrdíme.\n\n"
                . "{$site['name']}\n{$site['address']}\n";
            $mail = app_mail($r['email'], mail_enc("Uvoľnilo sa miesto – {$site['name']}"), $body, ['From' => $site['email'], 'Content-Type' => 'text/plain; charset=UTF-8']);
        }
        $sms = sms_to_client((string)$r['phone'], sms_text('offer', $r));
        return ['name' => (string)$r['name'], 'mail' => $mail, 'sms' => $sms];
    }
    return null;
}

require_once __DIR__ . '/passes.php';
require_once __DIR__ . '/sms.php';
