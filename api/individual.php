<?php
declare(strict_types=1);
require_once __DIR__ . '/../includes/data.php';
require_once __DIR__ . '/../includes/booking.php';
header('Content-Type: application/json; charset=utf-8');

function out(bool $ok, string $message, int $code = 200): never {
    http_response_code($code);
    echo json_encode(['ok' => $ok, 'message' => $message], JSON_UNESCAPED_UNICODE);
    exit;
}

const IND_OK = 'Ďakujeme, žiadosť bola odoslaná. Ozveme sa vám.';

if ($_SERVER['REQUEST_METHOD'] !== 'POST') out(false, 'Neplatná požiadavka.', 405);
if (!empty($_POST['website'])) out(true, IND_OK);   // honeypot – bot

$instructor = trim((string)($_POST['instructor'] ?? ''));
$name    = trim((string)($_POST['name'] ?? ''));
$email   = trim((string)($_POST['email'] ?? ''));
$phone   = trim((string)($_POST['phone'] ?? ''));
$message = trim((string)($_POST['message'] ?? ''));

if (($_POST['gdpr'] ?? '') !== '1') out(false, 'Na odoslanie žiadosti je potrebný súhlas so spracovaním osobných údajov.', 422);
if ($name === '' || $message === '' || !filter_var($email, FILTER_VALIDATE_EMAIL)) out(false, 'Vyplňte prosím meno, platný e-mail a správu.', 422);
if ($phone !== '' && !preg_match('/^[0-9+()\/\-\s]{6,30}$/', $phone)) out(false, 'Telefónne číslo má neplatný formát.', 422);
if (mb_strlen($name) > 120 || mb_strlen($message) > 3000) out(false, 'Správa je príliš dlhá.', 422);
if (preg_match('/[\r\n]/', $name . $email . $phone . $instructor)) out(false, 'Neplatné údaje.', 422);
// inštruktorka musí byť v tíme na webe (nedá sa podvrhnúť ľubovoľný text)
$known = array_map(fn($m) => (string)$m['name'], $team);
if (!in_array($instructor, $known, true)) out(false, 'Vybraná osoba sa nenašla. Obnovte stránku a skúste to znova.', 422);
if (preg_match_all('#https?://|www\.#i', $message) > 2) out(false, 'Správa obsahuje priveľa odkazov. Upravte ju prosím.', 422);
if (!rate_limit_ok('individual', 3, 15)) out(false, 'Poslali ste viac žiadostí za sebou. Skúste to o chvíľu alebo nám zavolajte.', 429);

$saved = false;
if ($pdo = db()) {
    try {
        $pdo->prepare('INSERT INTO lesson_requests (instructor, name, email, phone, message, created_at) VALUES (?,?,?,?,?,NOW())')
            ->execute([$instructor, $name, $email, $phone !== '' ? $phone : null, $message]);
        $saved = true;
    } catch (Throwable) {}
}

$subject = '=?UTF-8?B?' . base64_encode("Individuálna hodina – $instructor – $name") . '?=';
$body = "Žiadosť o individuálnu hodinu\nInštruktorka: $instructor\n\nMeno: $name\nE-mail: $email\nTelefón: " . ($phone !== '' ? $phone : '–')
      . "\nSúhlas so spracovaním údajov: áno (" . date('j. n. Y H:i') . ")\n\n$message\n";
$mailed = app_mail($site['email'], $subject, $body, ['From' => $site['email'], 'Reply-To' => $email, 'Content-Type' => 'text/plain; charset=UTF-8']);

($saved || $mailed) ? out(true, IND_OK)
    : out(false, 'Žiadosť sa nepodarilo odoslať. Skúste to prosím neskôr alebo nám zavolajte.', 500);
