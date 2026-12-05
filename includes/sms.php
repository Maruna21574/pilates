<?php
declare(strict_types=1);
/**
 * SMS cez TopSMS (https://www.topsms.cz, REST API). Posielajú sa len prevádzkové správy k už objednanej lekcii
 * (zrušenie lekcie, potvrdenie náhradníka).
 *
 * Nastavenie: v data/config.php (nikdy nie v gite):
 *   'sms' => ['client_id' => '…', 'secret' => '…', 'sender' => 'OrganicPilates'],
 * Zapnutie a vypnutie je v admine (Nastavenia → SMS). Bez kľúčov alebo pri vypnutí sa nič neodošle a web funguje len s e-mailami.
 * Text správy s diakritikou: 70 znakov = 1 SMS, dlhší sa účtuje po častiach (67 znakov).
 */

function sms_config(): array { return (array)(booking_config()['sms'] ?? []); }

/** Má web kľúče k SMS bráne? */
function sms_configured(): bool {
    $c = sms_config();
    return !empty($c['client_id']) && !empty($c['secret']);
}

/** SMS sa posielajú, keď sú kľúče a admin ich nechal zapnuté (predvolene vypnuté). */
function sms_enabled(): bool {
    return sms_configured() && !empty(content_load()['sms_enabled']);
}

/** Automatické SMS (zrušenie lekcie, ponuka miesta, potvrdenie náhradníka): potrebujú aj vlastný vypínač, predvolene vypnuté. */
function sms_auto_enabled(): bool {
    return sms_enabled() && !empty(content_load()['sms_auto']);
}

/**
 * Telefónne číslo v tvare +421900123456 alebo null, ak sa nedá prečítať.
 * Berie „0900 123 456“, „+421 900 123 456“, „00421900123456“, „900123456“.
 */
function sms_normalize_phone(string $phone): ?string {
    $p = preg_replace('/[\s().\/-]+/', '', trim($phone)) ?? '';
    if (str_starts_with($p, '00')) $p = '+' . substr($p, 2);
    if (!str_starts_with($p, '+')) {
        if (preg_match('/^0\d{9}$/', $p)) $p = '+421' . substr($p, 1);       // 0900123456
        elseif (preg_match('/^9\d{8}$/', $p)) $p = '+421' . $p;               // 900123456
        elseif (preg_match('/^421\d{9}$/', $p)) $p = '+' . $p;
        else return null;
    }
    return preg_match('/^\+\d{9,14}$/', $p) ? $p : null;
}

/** Pošle jednu SMS. @return array{0:bool,1:string} [úspech, správa o chybe alebo id správy] */
function sms_send(string $to, string $text): array {
    if (!sms_configured()) return [false, 'SMS brána nie je nastavená.'];
    $c = sms_config();
    $body = ['to' => $to, 'text' => $text];
    if (!empty($c['sender'])) $body['from'] = (string)$c['sender'];
    $ch = curl_init('https://www.topsms.cz/api/sms/send');
    curl_setopt_array($ch, [
        CURLOPT_POST => true,
        CURLOPT_RETURNTRANSFER => true,
        CURLOPT_TIMEOUT => 15,
        CURLOPT_HTTPHEADER => ['Content-Type: application/json', 'Authorization: Bearer ' . $c['client_id'] . ':' . $c['secret']],
        CURLOPT_POSTFIELDS => json_encode($body, JSON_UNESCAPED_UNICODE),
    ]);
    $out = curl_exec($ch);
    $code = (int)curl_getinfo($ch, CURLINFO_RESPONSE_CODE);
    $err = curl_error($ch);
    $j = is_string($out) ? json_decode($out, true) : null;
    if ($code >= 200 && $code < 300 && is_array($j)) return [true, (string)($j['id'] ?? '')];
    $msg = is_array($j) && !empty($j['error']) ? (is_string($j['error']) ? $j['error'] : json_encode($j['error'], JSON_UNESCAPED_UNICODE)) : ($err ?: "HTTP $code");
    error_log('SMS: ' . $msg);
    return [false, $msg];
}

/** Pošle SMS klientke (číslo sa prevedie do medzinárodného tvaru). Ak sú SMS vypnuté alebo číslo nesedí, nič sa neodošle. */
function sms_to_client(string $phone, string $text): bool {
    if (!sms_auto_enabled()) return false;
    $to = sms_normalize_phone($phone);
    if ($to === null) return false;
    $ok = sms_send($to, $text)[0];
    sms_log($to, $text, $ok, 'auto');
    return $ok;
}

/** Zapíše odoslanú SMS do histórie (zobrazuje sa na karte klientky). Chyba zápisu nič nerozbije. */
function sms_log(string $to, string $text, bool $ok, string $kind): void {
    try {
        if ($pdo = db()) $pdo->prepare('INSERT INTO sms_log (to_phone, kind, body, ok, created_at) VALUES (?,?,?,?,NOW())')
            ->execute([$to, $kind, mb_substr($text, 0, 480), $ok ? 1 : 0]);
    } catch (Throwable) {}
}

/** Počet SMS, na ktoré sa text rozdelí (s diakritikou 70 / 67 znakov, bez nej 160 / 153). */
function sms_parts(string $text): int {
    $len = mb_strlen($text);
    if ($len === 0) return 0;
    $uni = preg_match('/[^ -~]/', $text) === 1;
    return $len <= ($uni ? 70 : 160) ? 1 : (int)ceil($len / ($uni ? 67 : 153));
}

/**
 * Ručne napísaná SMS klientke.
 * @return array{0:bool,1:string} [úspech, číslo (pri úspechu) alebo dôvod chyby]
 */
function sms_manual(string $phone, string $text): array {
    $text = trim(preg_replace('/\s+/u', ' ', $text) ?? '');
    if ($text === '') return [false, 'Napíšte text správy.'];
    if (!sms_configured()) return [false, 'SMS brána nie je nastavená.'];
    if (!sms_enabled()) return [false, 'SMS sú vypnuté, zapnete ich v časti SMS správy.'];
    $to = sms_normalize_phone($phone);
    if ($to === null) return [false, 'Telefónne číslo klientky sa nedá prečítať.'];
    [$ok, $msg] = sms_send($to, mb_substr($text, 0, 300));
    sms_log($to, $text, $ok, 'manual');
    return [$ok, $ok ? $to : $msg];
}

/** Krátky popis termínu do SMS: „Reformer 8.12. 9:00“. */
function sms_when(array $row): string {
    global $classes;
    $d = new DateTimeImmutable($row['session_date']);
    $name = $classes[$row['class_id']]['name'] ?? $row['class_id'];
    return $name . ' ' . $d->format('j.n.') . ' ' . ltrim($row['session_time'], '0');
}

/** Predvolené texty SMS. {lekcia} = „Reformer 8.12. 9:00“, {tel} = telefón štúdia. Admin ich môže prepísať (SMS správy). */
const SMS_DEFAULTS = [
    'cancel'  => 'Organic Pilates: {lekcia} sa ruší. Tel. {tel}',
    'confirm' => 'Organic Pilates: máte miesto, {lekcia}. Tel. {tel}',
    'offer'   => 'Organic Pilates: voľné miesto {lekcia}. Tel. {tel}',
];

/** Názvy a popisy textov pre admin. */
const SMS_LABELS = [
    'cancel'  => ['Zrušenie lekcie', 'Odíde všetkým prihláseným aj náhradníkom, keď zrušíte lekciu.'],
    'offer'   => ['Uvoľnilo sa miesto', 'Odíde prvému náhradníkovi, keď niekto zruší rezerváciu.'],
    'confirm' => ['Miesto potvrdené', 'Odíde náhradníkovi, keď mu v admine potvrdíte miesto.'],
];

function sms_templates(): array {
    $saved = (array)(content_load()['sms_texts'] ?? []);
    $out = [];
    foreach (SMS_DEFAULTS as $k => $def) {
        $t = isset($saved[$k]) && is_string($saved[$k]) && trim($saved[$k]) !== '' ? trim($saved[$k]) : $def;
        $out[$k] = $t;
    }
    return $out;
}

/** Hotový text SMS pre rezerváciu $row. */
function sms_text(string $key, array $row): string {
    global $site;
    $tpl = sms_templates()[$key] ?? SMS_DEFAULTS[$key];
    return strtr($tpl, ['{lekcia}' => sms_when($row), '{tel}' => preg_replace('/\s+/', '', (string)($site['phone'] ?? ''))]);
}
