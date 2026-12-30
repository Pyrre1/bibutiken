<section class="privacy-policy">
    <div class="privacy-policy__inner">
        <h1>Integritetspolicy</h1>
    <p>
        Strängnäs Biredskap AB värnar om din personliga integritet. Här beskriver vi
        på ett enkelt sätt hur vi hanterar de personuppgifter du lämnar när du gör
        en förbokning eller beställning hos oss.
    </p>
    <p>
        Strängnäs Biredskap AB är personuppgiftsansvarig för de personuppgifter
        som samlas in via hemsidan.
    </p>

    <h2>Vilka uppgifter samlar vi in?</h2>
    <ul>
        <li><strong>När du beställer:</strong> ditt namn, din e-postadress och vad du har beställt.</li>
        <li><strong>När du anmäler dig till "Meddela mig när beställningen öppnar":</strong>
            ditt namn och din e-postadress.</li>
        <li><strong>Skydd mot spam:</strong> en skyddad version av din IP-adress. Den är krypterad
            med en hemlig nyckel, så den visar inte din IP-adress direkt. Stoppas ett inskick som
            misstänkt spam sparar vi också den e-postadress som skrevs in.</li>
        <li><strong>Mejllogg:</strong> vilka mejl vi har skickat, till vilken adress och när.</li>
    </ul>

    <h2>Varför använder vi dina uppgifter?</h2>
    <ul>
        <li>För att hantera din beställning och mejla dig om den: bekräftelse, besked när varan har
            kommit och påminnelse om du inte har hämtat den.</li>
        <li>För att mejla dig när nästa förbokning öppnar. Våra förbokningar öppnar normalt bara en
            eller ett par gånger per år, så du behöver inte själv hålla reda på när det är dags.</li>
        <li>För att skydda formulären mot spam och missbruk.</li>
        <li>För att kunna se vilka mejl som har skickats, om något har gått fel.</li>
    </ul>
    <p>
        Vi använder inte dina uppgifter för att skicka reklam eller nyhetsbrev
        som inte har samband med din förbokning.
    </p>

    <h2>Vilken är den rättsliga grunden?</h2>
    <ul>
        <li><strong>Din beställning och mejl om den:</strong> avtal. Uppgifterna behövs för att vi
            ska kunna leverera det du har beställt.</li>
        <li><strong>Mejl när nästa förbokning öppnar, om du har beställt tidigare:</strong>
            berättigat intresse. Du har handlat av oss och vi mejlar bara om samma slags varor.
            Du kan när som helst tacka nej med länken i mejlet.</li>
        <li><strong>"Meddela mig när beställningen öppnar":</strong> samtycke. Du ger det när du
            klickar på länken i bekräftelsemejlet, och du kan ta tillbaka det när som helst med
            länken i mejlen.</li>
        <li><strong>Spamskydd, mejllogg och spärr:</strong> berättigat intresse. Att formulären
            fungerar, att vi kan se vad som har skickats och att vi kan respektera att du inte vill
            ha mejl.</li>
    </ul>

    <h2>Vem får tillgång till dina uppgifter?</h2>
    <p>
        Vi säljer eller lämnar inte ut dina personuppgifter till andra företag
        för deras egna ändamål.
    </p>
    <p>
        Webbplatsen är hostad hos One.com. One.com behandlar personuppgifter
        för vår räkning i samband med drift och hosting av webbplatsen.
        Uppgifterna lagras på servrar inom EU, i Danmark. One.com tar dagliga
        säkerhetskopior och kan spara tekniska loggar, till exempel IP-adresser,
        för driften av sina servrar.
    </p>

    <h2>Hur länge sparar vi uppgifterna?</h2>
    <ul>
        <li><strong>Namn och e-postadress:</strong> tills du inte har beställt eller anmält dig på
            <?= CustomerRetention::INACTIVE_SEASONS ?> säsonger. Då raderas de. Beställningarna
            finns kvar, men utan namn och e-postadress.</li>
        <li><strong>Anmälan som inte har bekräftats:</strong> vi lägger inte in dig förrän du
            klickar på länken i bekräftelsemejlet. För att inte skicka mer än ett bekräftelsemejl
            sparar vi en skyddad version av adressen i <?= ReminderConfirmation::RESEND_AFTER_DAYS ?> dagar.</li>
        <li><strong>Mejllogg:</strong> <?= MailService::MAIL_LOG_RETENTION_YEARS ?> år. Mejl som
            inte hör till en kund, till exempel ett bekräftelsemejl som aldrig bekräftades:
            <?= MailService::UNLINKED_RETENTION_DAYS ?> dagar.</li>
        <li><strong>Skyddad IP-adress:</strong> <?= PreOrder::RATE_LIMIT_RETENTION_HOURS ?> timmar.</li>
        <li><strong>Inskick som stoppats som misstänkt spam</strong> (skyddad IP-adress och
            inskriven e-postadress): <?= PreOrder::REJECTED_LOG_RETENTION_DAYS ?> dagar.</li>
        <li><strong>Spärr:</strong> har du bett oss att aldrig kontakta dig sparar vi bara en
            skyddad version av adressen, så länge spärren gäller. Hör av dig om du vill att vi
            tar bort den.</li>
        <li><strong>Listor vi tar ut:</strong> ibland tar vi ut en lista över kunder eller
            beställningar (exporter) till vår dator, till exempel för att beställa varor.
            Den raderas när den inte längre behövs.</li>
        <li><strong>Säkerhetskopior hos One.com:</strong> sparas i upp till 14 dagar. Uppgifter
            som vi har raderat finns alltså kvar i säkerhetskopiorna högst så länge.</li>
    </ul>
    <p>
        Du kan när som helst be oss att radera dina uppgifter tidigare.
    </p>
    <p>
        Vår bokföring sköts i ett separat program. Finns dina uppgifter där, till exempel
        på ett kvitto eller en faktura, måste vi enligt bokföringslagen spara dem i 7 år
        efter utgången av det år räkenskapsåret avslutades. Dem kan vi inte radera
        förrän dess, inte heller om du ber om det. Allt annat raderar vi.
    </p>

    <h2>Hur skyddar vi dina uppgifter?</h2>
    <p>
        Vi vidtar lämpliga säkerhetsåtgärder för att skydda dina personuppgifter
        mot obehörig åtkomst, förlust eller annan otillåten användning.
    </p>

    <h2>Cookies</h2>
    <p>
        Webbplatsen använder en enda cookie, en så kallad sessionscookie. Den behövs
        för att formulären ska fungera säkert: den skyddar mot falska och automatiska
        formulärinskick (spam).
    </p>
    <p>
        Cookien innehåller bara ett slumpmässigt id, aldrig ditt namn eller din
        e-postadress. Den raderas när du stänger webbläsaren. Vi använder inga
        cookies för statistik, marknadsföring eller spårning.
    </p>
    <p>
        Eftersom cookien är nödvändig för att webbplatsen ska fungera behöver vi
        enligt lagen om elektronisk kommunikation inte be om ditt samtycke till den.
    </p>

    <h2>Dina rättigheter</h2>
    <p>
        Du har rätt att få veta vilka personuppgifter vi har om dig och hur de
        används. Du kan också be oss att rätta felaktiga uppgifter eller radera
        uppgifter som vi inte längre behöver.
    </p>
    <p>
        I vissa situationer har du även rätt att begära att behandlingen av dina
        personuppgifter begränsas, att invända mot behandlingen eller att få ut
        dina personuppgifter i ett användbart format.
    </p>
    <p>
        En begäran till oss gäller alla ställen där vi har dina uppgifter: webbplatsen,
        bokföringen och vår e-post. Du behöver bara kontakta oss en gång.
    </p>
    <p>
        Om du vill använda någon av dina rättigheter är du välkommen att kontakta
        oss på
        <a href="mailto:<?= Security::e(SiteEmails::privacy()) ?>"><?= Security::e(SiteEmails::privacy()) ?></a>.
        Vi hjälper dig så snart som möjligt, senast inom en månad.
    </p>

    <h2>Vill du inte längre bli kontaktad?</h2>
    <p>
        Klicka på "Avregistrera mig från dessa mejl" längst ner i ett mejl om förbokning.
        Då får du inga fler sådana mejl. Har du en pågående beställning får du ändå
        mejl som gäller din beställning, till exempel när varan har kommit, eftersom de
        behövs för köpet.
    </p>
    <p>
        Vill du inte få några mejl alls från oss, eller inte kunna anmälas igen,
        kontakta oss så lägger vi en spärr på din adress. Vill du att vi raderar dina
        uppgifter kan du också kontakta oss. Du behöver inte ange någon anledning.
    </p>

    <h2>Om du har synpunkter på hur vi hanterar dina uppgifter</h2>
    <p>
        Om du tycker att vi inte hanterar dina personuppgifter på rätt sätt kan
        du först kontakta oss så försöker vi hjälpa dig.
    </p>
    <p>
        Du har också rätt att lämna in ett klagomål till
        <a href="https://www.imy.se/" target="_blank" rel="noopener noreferrer">
            Integritetsskyddsmyndigheten (IMY)
        </a>,
        som är Sveriges tillsynsmyndighet för dataskydd.
    </p>

    <h2>Automatiserade beslut</h2>
    <p>
        Vi använder inte dina personuppgifter för automatiserade beslut eller
        profilering.
    </p>

    <h2>Kontakt</h2>
    <p>
        Strängnäs Biredskap AB<br>
        <a href="mailto:<?= Security::e(SiteEmails::privacy()) ?>"><?= Security::e(SiteEmails::privacy()) ?></a>
    </p>
</div>

</section>
