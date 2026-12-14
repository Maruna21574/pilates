<?php
declare(strict_types=1);
/**
 * Odosielanie e-mailov. Keď je v data/config.php (nikdy nie v gite) vyplnená schránka, posiela sa cez SMTP s prihlásením:
 *   'smtp' => ['host' => '127.0.0.1', 'port' => 25, 'user' => 'studio@…', 'pass' => '…'],
 * Inak sa použije funkcia mail() (na hostingoch, kde funguje).
 */

/**
 * Rovnaké parametre ako mail(); predmet má byť už zakódovaný.
 * @param array<string,string>|string $headers
 */
function app_mail(string $to, string $subject, string $body, array|string $headers = []): bool {
    $config = is_file(__DIR__ . '/../data/config.php') ? require __DIR__ . '/../data/config.php' : [];
    $smtp = (array)($config['smtp'] ?? []);
    if (empty($smtp['user']) || empty($smtp['pass'])) return @mail($to, $subject, $body, $headers);
    [$body, $headers] = mail_branded($body, $headers);
    try {
        smtp_send($smtp, $to, $subject, $body, $headers);
        return true;
    } catch (Throwable $e) {
        error_log('E-mail: ' . $e->getMessage());
        return false;
    }
}

/** Vzhľad všetkých e-mailov: logo v hlavičke, obsah, kontakty v pätičke. */
function mail_layout(string $content, string $base, string $extra = ''): string {
    global $site;
    $q = fn(string $v): string => htmlspecialchars($v, ENT_QUOTES, 'UTF-8');
    return '<!doctype html><html lang="sk"><head><meta charset="utf-8"><meta name="viewport" content="width=device-width, initial-scale=1"></head>'
        . '<body style="margin:0;padding:0;background:#f3f7f6">'
        . '<table role="presentation" width="100%" cellpadding="0" cellspacing="0" style="background:#f3f7f6"><tr><td align="center" style="padding:24px 12px">'
        . '<table role="presentation" width="600" cellpadding="0" cellspacing="0" style="width:100%;max-width:600px;background:#ffffff;border-radius:18px;overflow:hidden;font-family:Arial,Helvetica,sans-serif;color:#1d3330;font-size:16px;line-height:1.6">'
        . '<tr><td align="center" style="background:#3f6f6a;padding:22px 20px;color:#ffffff"><img src="' . $q($base) . '/assets/img/logo-white.png" width="190" alt="' . $q($site['name']) . '" style="display:block;width:190px;max-width:60%;height:auto;margin:0 auto;border:0;color:#ffffff;font-size:20px"></td></tr>'
        . '<tr><td style="padding:30px 32px">' . $content . '</td></tr>'
        . '<tr><td style="padding:20px 32px;background:#e3ecea;font-size:13px;color:#5f7774">'
        . $q($site['name']) . ', ' . $q($site['address']) . '<br>' . $q($site['phone']) . ' · <a href="mailto:' . $q($site['email']) . '" style="color:#3f6f6a">' . $q($site['email']) . '</a>'
        . ' · <a href="' . $q($base) . '" style="color:#3f6f6a">web</a>' . ($extra !== '' ? '<br><br>' . $extra : '')
        . '</td></tr></table></td></tr></table></body></html>';
}

/** Obyčajný text správy prevedený na HTML: odseky, odkazy a odsadené riadky (termín lekcie) vo zvýraznenom rámčeku. */
function mail_text_to_html(string $text): string {
    $out = '';
    foreach (preg_split('/\n\s*\n/', trim(str_replace("\r\n", "\n", $text), "\n")) ?: [] as $block) {
        $box = str_starts_with($block, '  ');
        $h = nl2br(htmlspecialchars(trim($block), ENT_QUOTES, 'UTF-8'), false);
        $h = preg_replace('#https?://[^\s<]+[^\s<.,)]#u', '<a href="$0" style="color:#3f6f6a">$0</a>', $h) ?? $h;
        $out .= $box
            ? '<p style="margin:0 0 16px;padding:14px 18px;border-left:4px solid #3f6f6a;border-radius:8px;background:#f3f7f6;font-weight:600">' . $h . '</p>'
            : '<p style="margin:0 0 14px">' . $h . '</p>';
    }
    return $out;
}

/**
 * Textové správy z webu (rezervácia, formulár, poukážka…) doplní o HTML podobu s logom. Iné správy nechá tak.
 * @param array<string,string>|string $headers
 * @return array{0:string,1:array<string,string>|string}
 */
function mail_branded(string $body, array|string $headers): array {
    global $site;
    $type = is_array($headers) ? (string)($headers['Content-Type'] ?? '') : (preg_match('/^Content-Type:\s*(.+)$/mi', $headers, $m) ? $m[1] : '');
    if (empty($site['url']) || ($type !== '' && stripos($type, 'text/plain') === false)) return [$body, $headers];

    if (is_string($headers)) {
        $list = [];
        foreach (preg_split('/\r?\n/', $headers) ?: [] as $line) if (str_contains($line, ':')) { [$k, $v] = explode(':', $line, 2); $list[trim($k)] = trim($v); }
        $headers = $list;
    }
    $b = 'op-' . bin2hex(random_bytes(12));
    $part = fn(string $mime, string $data): string => "--$b\r\nContent-Type: $mime; charset=UTF-8\r\nContent-Transfer-Encoding: base64\r\n\r\n" . chunk_split(base64_encode($data));
    $headers['Content-Type'] = "multipart/alternative; boundary=\"$b\"";
    return [$part('text/plain', $body) . $part('text/html', mail_layout(mail_text_to_html(str_replace("{$site['name']}\n{$site['address']}", '', $body)), $site['url'])) . "--$b--\r\n", $headers];
}

/** @param array<string,string>|string $headers */
function smtp_send(array $smtp, string $to, string $subject, string $body, array|string $headers): void {
    $clean = fn(string $v): string => trim(str_replace(["\r", "\n"], ' ', $v));   // nič z formulára nesmie pridať ďalšiu hlavičku
    $to = $clean($to);
    if (!filter_var($to, FILTER_VALIDATE_EMAIL)) throw new RuntimeException('neplatný príjemca');

    $h = [];
    if (is_string($headers)) {
        foreach (preg_split('/\r?\n/', $headers) ?: [] as $line) if (str_contains($line, ':')) { [$k, $v] = explode(':', $line, 2); $h[trim($k)] = $clean($v); }
    } else {
        foreach ($headers as $k => $v) $h[$clean((string)$k)] = $clean((string)$v);
    }
    unset($h['To'], $h['Subject'], $h['Content-Transfer-Encoding'], $h['MIME-Version']);
    $from = (string)$smtp['user'];
    $h += ['From' => $from, 'Content-Type' => 'text/plain; charset=UTF-8'];

    $domain = substr((string)strrchr($from, '@'), 1) ?: 'localhost';
    $data = 'Date: ' . date(DATE_RFC2822) . "\r\n"
        . 'Message-ID: <' . bin2hex(random_bytes(16)) . "@$domain>\r\n"
        . "To: $to\r\nSubject: " . $clean($subject) . "\r\nMIME-Version: 1.0\r\n";
    foreach ($h as $k => $v) $data .= "$k: $v\r\n";
    $data .= str_starts_with((string)$h['Content-Type'], 'multipart/')
        ? "\r\n" . $body                                                              // časti sú už zakódované
        : "Content-Transfer-Encoding: base64\r\n\r\n" . chunk_split(base64_encode($body));   // base64: bez problémov s diakritikou a bodkami

    $host = (string)($smtp['host'] ?? '127.0.0.1');
    $port = (int)($smtp['port'] ?? 25);
    $s = @fsockopen(($port === 465 ? 'ssl://' : '') . $host, $port, $errno, $error, 10);
    if (!$s) throw new RuntimeException("server $host:$port neodpovedá ($error)");
    stream_set_timeout($s, 10);

    $talk = function (?string $cmd, int $expect, string $what) use ($s): string {
        if ($cmd !== null) fwrite($s, $cmd . "\r\n");
        $reply = '';
        while (($line = fgets($s, 1024)) !== false) { $reply .= $line; if (substr($line, 3, 1) !== '-') break; }
        if ((int)substr($reply, 0, 3) !== $expect) throw new RuntimeException("$what: " . trim($reply));
        return $reply;
    };

    try {
        $talk(null, 220, 'pozdrav');
        $ehlo = $talk("EHLO $domain", 250, 'EHLO');
        // cez sieť sa heslo posiela len šifrovane; spojenie v rámci toho istého servera šifrovanie nepotrebuje
        if ($port !== 465 && !in_array($host, ['127.0.0.1', 'localhost'], true)) {
            if (!str_contains($ehlo, 'STARTTLS')) throw new RuntimeException('server neponúka šifrovanie');
            $talk('STARTTLS', 220, 'STARTTLS');
            if (!stream_socket_enable_crypto($s, true, STREAM_CRYPTO_METHOD_TLSv1_2_CLIENT | STREAM_CRYPTO_METHOD_TLSv1_3_CLIENT)) throw new RuntimeException('šifrovanie zlyhalo');
            $talk("EHLO $domain", 250, 'EHLO');
        }
        $talk('AUTH LOGIN', 334, 'prihlásenie');
        $talk(base64_encode($from), 334, 'prihlásenie');
        $talk(base64_encode((string)$smtp['pass']), 235, 'nesprávne meno alebo heslo');
        $talk("MAIL FROM:<$from>", 250, 'odosielateľ');
        $talk("RCPT TO:<$to>", 250, 'príjemca');
        $talk('DATA', 354, 'DATA');
        $talk(rtrim($data) . "\r\n.", 250, 'správa');
        fwrite($s, "QUIT\r\n");
    } finally {
        fclose($s);
    }
}
