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
    try {
        smtp_send($smtp, $to, $subject, $body, $headers);
        return true;
    } catch (Throwable $e) {
        error_log('E-mail: ' . $e->getMessage());
        return false;
    }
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
    $data .= "Content-Transfer-Encoding: base64\r\n\r\n" . chunk_split(base64_encode($body));   // base64: bez problémov s diakritikou a bodkami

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
