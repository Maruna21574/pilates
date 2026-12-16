<?php
declare(strict_types=1);
define('ADMIN', true);
require __DIR__ . '/inc/lib.php';
admin_headers();
admin_session();
require_login();

$pages = ['home', 'reservations', 'sessions', 'calendar', 'clients', 'client', 'mailing', 'requests', 'revenue','passtypes', 'sms', 'site', 'announce', 'texts', 'classes', 'individual', 'prices', 'pricelist', 'offers','schedule', 'team', 'reviews', 'faq', 'slider', 'gallery', 'videos', 'media', 'settings', 'password', 'backups'];
$p = (string)($_GET['p'] ?? 'home');
if (!in_array($p, $pages, true)) $p = 'home';
if (is_staff() && !in_array($p, STAFF_PAGES, true)) redirect(admin_url('calendar'));

// po prvom prihlásení s vygenerovaným heslom treba heslo zmeniť
$creds = creds_load();
if (!is_staff() && !empty($creds['must_change']) && $p !== 'password') {
    flash('Najprv si prosím nastavte vlastné heslo.', 'warn');
    redirect(admin_url('password'));
}
require __DIR__ . '/pages/' . $p . '.php';
