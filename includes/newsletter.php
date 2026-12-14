<?php
declare(strict_types=1);
/**
 * Ručne písané e-maily klientkam (admin → E-maily klientom): očistenie textu z editora, vzhľad správy a odhlásenie.
 * Nič sa neposiela automaticky.
 */

/** Z editora prejdú len jednoduché značky; všetky atribúty sa vyrábajú nanovo, obrázky iba z nahraných na webe. */
function nl_clean(string $html, string $base): string {
    $html = preg_replace('#<(script|style)\b.*?</\1>#is', '', $html) ?? '';
    $html = strip_tags($html, '<p><br><div><b><strong><i><em><u><h2><h3><ul><ol><li><a><img>');
    $styles = [
        'p' => 'margin:0 0 14px', 'div' => 'margin:0 0 14px', 'h2' => 'margin:22px 0 12px;font-size:22px;font-weight:600;color:#2b504b',
        'h3' => 'margin:18px 0 10px;font-size:18px;font-weight:600;color:#2b504b', 'ul' => 'margin:0 0 14px;padding-left:22px',
        'ol' => 'margin:0 0 14px;padding-left:22px', 'li' => 'margin:0 0 6px',
    ];
    return preg_replace_callback('#<(/?)([a-zA-Z0-9]+)((?:[^>"\']|"[^"]*"|\'[^\']*\')*)>#', function (array $m) use ($styles, $base): string {
        $tag = strtolower($m[2]);
        if ($m[1] === '/') return in_array($tag, ['br', 'img'], true) ? '' : "</$tag>";
        $attr = function (string $name) use ($m): string {
            return preg_match('#\b' . $name . '\s*=\s*(?:"([^"]*)"|\'([^\']*)\')#i', $m[3], $a) ? html_entity_decode($a[1] !== '' ? $a[1] : ($a[2] ?? ''), ENT_QUOTES, 'UTF-8') : '';
        };
        $q = fn(string $v): string => htmlspecialchars($v, ENT_QUOTES, 'UTF-8');
        if ($tag === 'br') return '<br>';
        if ($tag === 'a') {
            $href = trim($attr('href'));
            if (!preg_match('#^(https?://|mailto:|tel:)#i', $href)) return '<a>';
            return $attr('data-btn') !== ''
                ? '<a href="' . $q($href) . '" data-btn="1" style="display:inline-block;padding:12px 28px;border-radius:40px;background:#3f6f6a;color:#ffffff;text-decoration:none;font-weight:600">'
                : '<a href="' . $q($href) . '" style="color:#3f6f6a">';
        }
        if ($tag === 'img') {
            $src = $attr('src');
            if (!str_starts_with($src, $base . '/assets/media/') || str_contains($src, '..')) return '';
            return '<img src="' . $q($src) . '" alt="" width="536" style="display:block;width:100%;max-width:536px;height:auto;border-radius:12px;margin:6px 0 16px">';
        }
        return isset($styles[$tag]) ? "<$tag style=\"{$styles[$tag]}\">" : "<$tag>";
    }, $html) ?? '';
}

/** Hotový e-mail: hlavička štúdia, text a pätička s odhlásením. */
function nl_render(string $content, string $base, string $unsubscribe): string {
    $q = fn(string $v): string => htmlspecialchars($v, ENT_QUOTES, 'UTF-8');
    return mail_layout($content, $base, 'Správu ste dostali, pretože ste klientom nášho štúdia. <a href="' . $q($unsubscribe) . '" style="color:#3f6f6a">Odhlásiť sa z noviniek</a>');
}

/** Podpis odkazu na odhlásenie, aby nikto neodhlásil cudziu adresu. */
function nl_token(int $clientId, string $email): string {
    return substr(hash_hmac('sha256', $clientId . '|' . mb_strtolower($email), 'newsletter|' . (booking_config()['db']['pass'] ?? '')), 0, 32);
}

/** Pošle jeden e-mail (textová aj HTML podoba). */
function nl_send(string $to, string $subject, string $content, string $base, string $unsubscribe): bool {
    global $site;
    $html = nl_render($content, $base, $unsubscribe);
    $text = preg_replace('#<a [^>]*href="([^"]+)"[^>]*>(.*?)</a>#is', '$2 ($1)', $content) ?? $content;
    $text = preg_replace('#<(br|/p|/div|/h2|/h3|/li)[^>]*>#i', "\n", $text) ?? $text;
    $text = trim(html_entity_decode(strip_tags($text), ENT_QUOTES, 'UTF-8')) . "\n\n--\n{$site['name']}\nOdhlásiť sa z noviniek: $unsubscribe\n";

    $b = 'op-' . bin2hex(random_bytes(12));
    $part = fn(string $type, string $body): string => "--$b\r\nContent-Type: $type; charset=UTF-8\r\nContent-Transfer-Encoding: base64\r\n\r\n" . chunk_split(base64_encode($body));
    return app_mail($to, mail_enc($subject), $part('text/plain', $text) . $part('text/html', $html) . "--$b--\r\n", [
        'From' => mail_enc($site['name']) . ' <' . $site['email'] . '>',
        'Reply-To' => $site['email'],
        'Content-Type' => "multipart/alternative; boundary=\"$b\"",
        'List-Unsubscribe' => "<$unsubscribe>",
        'List-Unsubscribe-Post' => 'List-Unsubscribe=One-Click',
    ]);
}
