<?php
declare(strict_types=1);
/**
 * Cenník na webe: boxy členstva, skupiny cien a storno podmienky. Upravuje sa v admine (Cenník na webe),
 * ukladá sa do content.json pod kľúč 'pricing'. Kým nič neuložíte, platia hodnoty nižšie.
 */

function pricing_default(): array {
    $card = fn($name, $freq, $count, $valid, $price, $per, $hi = false) => compact('name', 'freq', 'count', 'valid', 'price', 'per') + ['highlight' => $hi];
    $row  = fn($name, $price, $valid = '', $note = '', $old = '') => compact('name', 'note', 'old', 'valid', 'price');
    return [
        'valid' => 'Ceny sú platné od 1. 1. 2027',
        'cards_title' => 'Členstvo Organic',
        'cards' => [
            $card('Podložka',        '1× týždenne',         '4 lekcie',  'platnosť 1 mesiac',   '36 €',  '9 € za lekciu'),
            $card('Podložka plus',   '2 – 3× týždenne',     '10 lekcií', 'platnosť 7 týždňov',  '80 €',  '8 € za lekciu'),
            $card('Reformer',        '1× týždenne',         '4 lekcie',  'platnosť 1 mesiac',   '74 €',  '18,50 € za lekciu'),
            $card('Reformer plus',   '2× týždenne',         '8 lekcií',  'platnosť 7 týždňov',  '144 €', '18 € za lekciu', true),
            $card('Aktívne tehuľky', 'cvičenie pre tehotné','10 lekcií', 'platnosť 3 mesiace',  '80 €',  '8 € za lekciu'),
        ],
        'groups' => [
            ['title' => 'Vstupy a kredity', 'sub' => '', 'half' => false, 'rows' => [
                $row('Podložka', '11 €', '', 'jednorazovo'),
                $row('Reformer', '23 €', '', 'jednorazovo'),
                $row('Individuál', '39 €', '', 'jednorazovo'),
                $row('Tehuľky', '11 €', '', 'jednorazovo'),
                $row('Kredit 4', '40 €', '4 týždne', '4× podložka alebo 2× reformer alebo 1× reformer + 2× podložka · 10 € / 20 €'),
                $row('Kredit 6', '57 €', '5 týždňov', '6× podložka alebo 3× reformer alebo 2× reformer + 2× podložka · 9,50 € / 19 €'),
                $row('Vital Pilates', '10 €', '', 'jednorazovo'),
                $row('Vital Pilates 8 lekcií', '60 €', '2 mesiace', '7,50 € za lekciu'),
            ]],
            ['title' => 'Individuál 1 osoba', 'sub' => 'Len vy a lektor, na reformeri a všetkých strojoch.', 'half' => true, 'rows' => [
                $row('4 lekcie',  '136 €', '1 mesiac',  '34 € za lekciu', '156 €'),
                $row('8 lekcií',  '264 €', '2 mesiace', '33 € za lekciu', '312 €'),
                $row('16 lekcií', '512 €', '3 mesiace', '32 € za lekciu', '624 €'),
            ]],
            ['title' => 'Individuál 2 osoby', 'sub' => 'Vy a partner, kamarátka alebo kolega. Cena za osobu.', 'half' => true, 'rows' => [
                $row('1 lekcia', '25 €',  '',          'jednorazovo'),
                $row('4 lekcie', '88 €',  '1 mesiac',  '22 € za lekciu', '100 €'),
                $row('8 lekcií', '168 €', '2 mesiace', '21 € za lekciu', '200 €'),
            ]],
        ],
        'terms_title' => 'Storno podmienky',
        'terms' => ['Skupinové lekcie zrušte najneskôr 6 hodín vopred.', 'Individuálne lekcie zrušte najneskôr 24 hodín vopred.'],
    ];
}

/** Vyčistí údaje (z admina aj z content.json) do jednotného tvaru; prázdne karty, riadky a skupiny vynechá. */
function pricing_clean(array $in): array {
    $s = fn($v, int $max = 200): string => is_scalar($v) ? mb_substr(trim(preg_replace('/\s+/u', ' ', (string)$v) ?? ''), 0, $max) : '';
    $list = fn($v): array => is_array($v) ? array_values(array_filter($v, 'is_array')) : [];
    $out = ['valid' => $s($in['valid'] ?? '', 120), 'cards_title' => $s($in['cards_title'] ?? '', 80), 'cards' => [], 'groups' => [],
            'terms_title' => $s($in['terms_title'] ?? '', 80), 'terms' => []];
    foreach (array_slice($list($in['cards'] ?? []), 0, 12) as $c) {
        if ($s($c['name'] ?? '') === '') continue;
        $out['cards'][] = ['name' => $s($c['name'], 60), 'freq' => $s($c['freq'] ?? '', 60), 'count' => $s($c['count'] ?? '', 60), 'valid' => $s($c['valid'] ?? '', 60),
            'price' => $s($c['price'] ?? '', 30), 'per' => $s($c['per'] ?? '', 60), 'highlight' => !empty($c['highlight'])];
    }
    foreach (array_slice($list($in['groups'] ?? []), 0, 12) as $g) {
        if ($s($g['title'] ?? '') === '') continue;
        $rows = [];
        foreach (array_slice($list($g['rows'] ?? []), 0, 40) as $r) {
            if ($s($r['name'] ?? '') === '') continue;
            $rows[] = ['name' => $s($r['name'], 100), 'note' => $s($r['note'] ?? '', 200), 'old' => $s($r['old'] ?? '', 30), 'valid' => $s($r['valid'] ?? '', 40), 'price' => $s($r['price'] ?? '', 30)];
        }
        $out['groups'][] = ['title' => $s($g['title'], 80), 'sub' => $s($g['sub'] ?? '', 200), 'half' => !empty($g['half']), 'rows' => $rows];
    }
    foreach (is_array($in['terms'] ?? null) ? array_slice($in['terms'], 0, 12) : [] as $t) if ($s($t) !== '') $out['terms'][] = $s($t, 300);
    return $out;
}

function pricing_get(): array {
    $o = content_load()['pricing'] ?? null;
    return pricing_clean(is_array($o) ? $o : pricing_default());
}
