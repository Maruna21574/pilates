<?php
$pageTitle = 'Cookies';
$pageDesc  = 'Aké cookies a podobné úložiská používa web Organic Pilates Studio Žilina.';
require __DIR__ . '/includes/header.php';
require __DIR__ . '/includes/partials.php';
page_hero('Súkromie', 'Zásady <span class="script" style="font-size:1.15em">cookies</span>', 'Čo web ukladá vo vašom prehliadači a prečo.');
?>

<section class="section">
  <div class="wrap">
    <article class="prose">
      <p class="lead">Tu nájdete, čo web <?= e($site['name']) ?> ukladá vo vašom prehliadači, na čo to slúži a ako to môžete ovplyvniť. V skratke: <strong>nepoužívame analytické, reklamné ani sledovacie cookies</strong> a návštevníkom webu neukladáme žiadne cookies.</p>

      <h2>1. Prevádzkovateľ webu</h2>
      <p><strong>Eva Ďurišová – ORGANIC PILATES</strong>, sídlo Rosina 643, 013 22 Rosina, IČO: 46095756<br>
      Prevádzka: <?= e($site['address']) ?><br>
      E-mail: <a href="mailto:<?= e($site['email']) ?>"><?= e($site['email']) ?></a>, telefón: <a href="tel:<?= e($site['phone_href']) ?>"><?= e($site['phone']) ?></a></p>

      <h2>2. Čo sú cookies a podobné technológie</h2>
      <p>Cookie je malý textový súbor, ktorý webová stránka uloží do vášho počítača alebo telefónu. Pri ďalšej návšteve ho prehliadač pošle späť a stránka si tak niečo „zapamätá“. Podobne funguje úložisko prehliadača (session storage a local storage), ktoré sa však serveru samo neodosiela.</p>
      <p>Cookies sa zvyčajne delia na:</p>
      <ul>
        <li><strong>nevyhnutné</strong> – bez nich by niektorá funkcia webu nefungovala,</li>
        <li><strong>preferenčné</strong> – pamätajú si vaše nastavenia,</li>
        <li><strong>analytické</strong> – merajú návštevnosť a správanie návštevníkov,</li>
        <li><strong>marketingové</strong> – slúžia na zobrazovanie cielenej reklamy.</li>
      </ul>
      <p>Podľa doby platnosti sú buď dočasné (vymažú sa po zatvorení prehliadača), alebo trvalé (ostávajú do uplynutia platnosti alebo vymazania). Môže ich ukladať priamo navštívený web (vlastné) alebo iná služba (cookies tretích strán).</p>

      <h2>3. Čo tento web ukladá</h2>
      <h3>Pre všetkých návštevníkov</h3>
      <ul>
        <li><strong>op-announce-closed</strong><br>
          Druh: session storage (nie je to cookie), vlastné.<br>
          Účel: zapamätá si, že ste zatvorili oznam v hornej časti stránky, aby sa hneď nezobrazoval znova.<br>
          Kedy vznikne: až keď oznam zatvoríte.<br>
          Platnosť: do zatvorenia karty prehliadača. Neobsahuje osobné údaje.</li>
      </ul>
      <h3>Len pre pracovníčky štúdia</h3>
      <ul>
        <li><strong>opadmin</strong><br>
          Druh: nevyhnutné cookie, vlastné.<br>
          Účel: udržiava prihlásenie do administrácie webu a chráni ho pred zneužitím.<br>
          Kedy vznikne: po otvorení prihlasovacej stránky administrácie.<br>
          Platnosť: do zatvorenia prehliadača, pri nečinnosti sa prihlásenie ukončí skôr. Návštevníkov webu sa netýka.</li>
      </ul>

      <h2>4. Čo nepoužívame</h2>
      <ul>
        <li>analytické nástroje, ktoré by sledovali vaše správanie (napríklad Google Analytics),</li>
        <li>reklamné a remarketingové cookies ani pixely sociálnych sietí,</li>
        <li>vložené mapy, videá ani tlačidlá od tretích strán, ktoré by ukladali vlastné cookies – videá a písma sú uložené priamo na našom webe.</li>
      </ul>

      <h2>5. Potrebujeme váš súhlas?</h2>
      <p>Nie. Súhlas sa podľa § 109 ods. 8 zákona č. 452/2021 Z. z. o elektronických komunikáciách nevyžaduje pri ukladaní, ktoré je nevyhnutné na poskytnutie služby, o ktorú používateľ sám požiadal. Iné cookies neukladáme, preto na webe nenájdete vyskakovacie okno so súhlasom.</p>

      <h2>6. Rezervácia, formuláre a záznamy servera</h2>
      <p>Rezervácia ani kontaktný formulár nepotrebujú cookies. Údaje, ktoré do nich zadáte, odošlete nám len potvrdením formulára. Server, na ktorom web beží, môže pri návšteve zaznamenať technické údaje (napríklad IP adresu, čas a typ prehliadača) na zabezpečenie prevádzky a ochranu pred zneužitím. Podrobnosti sú v zásadách <a href="ochrana-udajov.php">ochrany osobných údajov</a>.</p>

      <h2>7. Odkazy na iné služby</h2>
      <p>Na webe sú odkazy na Instagram, Facebook a Google Mapy. Sú to obyčajné odkazy, takže kým na ne nekliknete, tieto služby o vašej návšteve nič nedostanú. Po kliknutí ste na ich stránkach a platia ich pravidlá:</p>
      <ul>
        <li><a href="https://privacycenter.instagram.com/policies/cookies/" target="_blank" rel="noopener">Instagram</a></li>
        <li><a href="https://www.facebook.com/privacy/policies/cookies/" target="_blank" rel="noopener">Facebook</a></li>
        <li><a href="https://policies.google.com/technologies/cookies?hl=sk" target="_blank" rel="noopener">Google</a></li>
      </ul>

      <h2>8. Ako cookies vymazať alebo zablokovať</h2>
      <p>Cookies a údaje stránok môžete kedykoľvek vymazať alebo zakázať v nastaveniach prehliadača:</p>
      <ul>
        <li><a href="https://support.google.com/chrome/answer/95647?hl=sk" target="_blank" rel="noopener">Google Chrome</a></li>
        <li><a href="https://support.mozilla.org/sk/kb/vymazanie-cookies-a-udajov-stranok-vo-firefoxe" target="_blank" rel="noopener">Mozilla Firefox</a></li>
        <li><a href="https://support.apple.com/sk-sk/guide/safari/sfri11471/mac" target="_blank" rel="noopener">Safari</a></li>
        <li><a href="https://support.microsoft.com/sk-sk/microsoft-edge" target="_blank" rel="noopener">Microsoft Edge</a></li>
      </ul>
      <p>Prezeranie webu ani rezervácia tým nebudú obmedzené. Zablokovanie cookies by znemožnilo iba prihlásenie do administrácie.</p>

      <h2>9. Vaše práva a kontakt</h2>
      <p>V súvislosti s osobnými údajmi máte právo na prístup, opravu, vymazanie, obmedzenie spracúvania, prenosnosť a právo namietať. Sťažnosť môžete podať na <a href="https://dataprotection.gov.sk" target="_blank" rel="noopener">Úrad na ochranu osobných údajov SR</a>. S otázkami nás kontaktujte na <a href="mailto:<?= e($site['email']) ?>"><?= e($site['email']) ?></a>.</p>

      <h2>10. Zmeny týchto zásad</h2>
      <p>Ak pridáme nástroje, ktoré budú cookies používať (napríklad analytiku alebo vloženú mapu), zásady aktualizujeme a vopred vás požiadame o súhlas.<br><span class="muted">Posledná aktualizácia: 13. 12. 2026</span></p>
    </article>
  </div>
</section>

<?php require __DIR__ . '/includes/footer.php'; ?>
