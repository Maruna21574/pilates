<?php
$pageTitle = 'Cenník';
$pageDesc  = 'Cenník lekcií v Organic Pilates Studio Žilina: reformer, barre, podložky, Ladder Barrel, Tehuľky, Vital Pilates a individuálne lekcie.';
require __DIR__ . '/includes/header.php';
require __DIR__ . '/includes/partials.php';
page_hero('Cenník', 'Jasné ceny, <span class="script" style="font-size:1.15em">bez prekvapení</span>', T('price_lead'), true);

/** Cena z data.php (kľúč 'price'); kým nie je vyplnená, ukáže sa zástupná hodnota. */
function price_html(array $item): string {
    return !empty($item['price']) ? e($item['price']) : '<span class="placeholder">00 €</span>';
}
function svc_thumb(array $item): string {
    if (!empty($item['images'][0])) return media($item['images'][0]);
    if (!empty($item['video'])) return media(video_poster_path($item['video']));
    return media('studio-02.jpg');
}

/** Jedna služba v zozname. */
function service_card(string $id, array $item, string $href, string $btn): void { ?>
  <article class="svc reveal">
    <img class="svc-thumb" src="<?= e(svc_thumb($item)) ?>" alt="" loading="lazy"<?= !empty($item['pos']) ? ' style="object-position:' . e($item['pos']) . '"' : '' ?>>
    <div class="svc-body">
      <h3><?= e($item['name']) ?></h3>
      <?php if (!empty($item['variants'])): ?>
        <?php foreach ($item['variants'] as $v): if ($v['price'] === '') continue; ?><p class="svc-price"><?= e($v['label']) ?>: <b><?= e($v['price']) ?></b></p><?php endforeach; ?>
      <?php else: ?><p class="svc-price">Cena: <b><?= price_html($item) ?></b></p><?php endif; ?>
      <p class="svc-lead"><?= e($item['lead']) ?></p>
      <details class="svc-more">
        <summary><span class="more">Zobraziť viac</span><span class="less">Zobraziť menej</span></summary>
        <p><?= e($item['text']) ?></p>
        <ul class="plain svc-facts">
          <?php if (!empty($item['capacity'])): ?>
            <li><?= (int)$item['capacity'] === 1 ? 'Individuálne' : 'Malá skupina' ?></li>
            <li><?= (int)$item['duration'] ?> min</li>
          <?php else: ?>
            <li><?= e($item['tag']) ?></li>
            <li><?= (int)$item['duration'] ?> min</li>
          <?php endif; ?>
        </ul>
        <a class="btn btn-primary btn-sm" href="<?= e($href) ?>"><?= e($btn) ?></a>
      </details>
    </div>
  </article>
<?php }
?>

<?php require_once __DIR__ . '/includes/pricing.php'; $pricing = pricing_get(); ?>
<section class="section" style="padding-top:3rem">
  <div class="wrap">
    <?php if ($pricing['valid'] !== ''): ?><p class="pl-valid reveal"><?= e($pricing['valid']) ?></p><?php endif; ?>
    <?php if ($pricing['cards']): ?>
    <div class="pl-members reveal">
      <?php if ($pricing['cards_title'] !== ''): ?><h2><?= e($pricing['cards_title']) ?></h2><?php endif; ?>
      <div class="pl-members-grid">
        <?php foreach ($pricing['cards'] as $c): ?>
        <div class="pl-member<?= $c['highlight'] ? ' hi' : '' ?>">
          <h3><?= e($c['name']) ?></h3>
          <p class="pl-what"><?= e($c['freq']) ?><?= $c['freq'] !== '' && $c['count'] !== '' ? '<br>' : '' ?><?= e($c['count']) ?></p>
          <p class="pl-mvalid"><?= e($c['valid']) ?></p>
          <b class="pl-mprice"><?= e($c['price']) ?></b>
          <p class="pl-per"><?= e($c['per']) ?></p>
        </div>
        <?php endforeach; ?>
      </div>
    </div>
    <?php endif; ?>
    <?php if ($pricing['groups']): ?>
    <div class="pl-groups">
      <?php foreach ($pricing['groups'] as $g): ?>
      <div class="pl-card reveal<?= $g['half'] ? ' half' : '' ?>">
        <h3><?= e($g['title']) ?></h3>
        <?php if ($g['sub'] !== ''): ?><p class="pl-sub"><?= e($g['sub']) ?></p><?php endif; ?>
        <?php foreach ($g['rows'] as $r): ?>
        <div class="pl-row">
          <div class="pl-name"><strong><?= e($r['name']) ?></strong><?php if ($r['note'] !== '' || $r['old'] !== ''): ?><small><?= e($r['note']) ?><?php if ($r['old'] !== ''): ?><?= $r['note'] !== '' ? ' · ' : '' ?>bežne <s><?= e($r['old']) ?></s><?php endif; ?></small><?php endif; ?></div>
          <span class="pl-valid-col"><?= e($r['valid']) ?></span>
          <b class="pl-price"><?= e($r['price']) ?></b>
        </div>
        <?php endforeach; ?>
      </div>
      <?php endforeach; ?>
    </div>
    <?php endif; ?>

    <div class="svc-head reveal pl-services">
      <h2>Vyberte si službu</h2>
      <a class="btn btn-ghost-dark btn-sm" href="rezervacia.php">Rezervácia lekcií</a>
    </div>

    <div class="svc-grid">
      <?php foreach ($classes as $id => $c) service_card($id, $c, 'rezervacia.php?class=' . $id, 'Rezervovať'); ?>
      <?php service_card('individualne', $individual, 'kontakt.php', 'Dohodnúť lekciu'); ?>
    </div>

    <div class="pass pass-gift reveal">
      <div>
        <h3>Súkromná lekcia pre vašu skupinu</h3>
        <p>Pre firmu, partiu kamarátov aj rodinu pripravíme lekciu na mieru, v termíne, ktorý vám vyhovuje.</p>
      </div>
      <a class="btn btn-primary btn-sm" href="kontakt.php">Rezervovať</a>
    </div>

    <?php $offers = offers_get(); if ($offers): ?>
    <div class="offers reveal">
      <div class="offers-head">
        <h2><?= e($offers['title']) ?></h2>
        <?php if ($offers['note'] !== ''): ?><span class="offers-note"><?= e($offers['note']) ?></span><?php endif; ?>
      </div>
      <div class="offers-grid">
        <?php foreach ($offers['items'] as $it): ?>
        <div class="offer">
          <h3><?= e($it['name']) ?></h3>
          <?php if ($it['text'] !== ''): ?><p><?= e($it['text']) ?></p><?php endif; ?>
          <?php if ($it['price'] !== ''): ?><div class="offer-price"><b><?= e($it['price']) ?></b><?php if ($it['old'] !== ''): ?> <s><?= e($it['old']) ?></s><?php endif; ?></div><?php endif; ?>
        </div>
        <?php endforeach; ?>
      </div>
      <?php if ($offers['button_text'] !== '' && $offers['button_url'] !== ''): ?><a class="btn btn-sm offers-btn" href="<?= e($offers['button_url']) ?>"><?= e($offers['button_text']) ?></a><?php endif; ?>
    </div>
    <?php endif; ?>

    <?php if ($pricing['terms']): ?>
    <div class="pl-card pl-terms reveal">
      <?php if ($pricing['terms_title'] !== ''): ?><h3><?= e($pricing['terms_title']) ?></h3><?php endif; ?>
      <?php foreach ($pricing['terms'] as $t): ?><p><?= e($t) ?></p><?php endforeach; ?>
    </div>
    <?php endif; ?>

    <div class="pass pass-gift reveal">
      <div>
        <h3>Darčekové poukážky</h3>
        <p>Darujte lekcie pilatesu na sumu alebo na konkrétne cvičenie.</p>
      </div>
      <a class="btn btn-primary btn-sm" href="poukazky.php">Objednať poukážku</a>
    </div>
  </div>
</section>

<section class="section soft compact">
  <div class="wrap">
    <div class="section-head center reveal"><span class="eyebrow">Otázky</span><h2>Platby a rezervácie</h2></div>
    <div class="faq">
      <?php foreach ($faq as $q): ?><details class="reveal"><summary><?= e($q[0]) ?></summary><p><?= e($q[1]) ?></p></details><?php endforeach; ?>
    </div>
  </div>
</section>

<?php reserve_banner(); ?>

<?php require __DIR__ . '/includes/footer.php'; ?>
