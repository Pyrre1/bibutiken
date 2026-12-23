<?php require __DIR__ . '/_header.php'; ?>

<main class="main-content">
    <div class="avregistrerad-wrap">
        <h1>Du är nu avregistrerad</h1>
        <p>Du får inte längre den här typen av mejl från Strängnäs Biredskap, till exempel när beställningen av vinterfoder öppnar. Om du är med på andra mejllistor kommer dessa fortfarande att skickas, och du kan avregistrera dig från dem på samma sätt.</p>
        <p>Mejl om dina beställningar får du ändå, både de du redan har gjort och nya: orderbekräftelse, när varorna har kommit och påminnelse om att hämta dem.</p>
        <br>
        <p>Ångrade du dig? Klicka på knappen så får du mejlen igen.</p>
        <form method="post" action="/prenumerera">
            <input type="hidden" name="csrf_token" value="<?= Security::e(Security::csrfToken()) ?>">
            <input type="hidden" name="id" value="<?= Security::e((string) $customerId) ?>">
            <input type="hidden" name="roll" value="<?= Security::e($role) ?>">
            <input type="hidden" name="token" value="<?= Security::e($subscribeToken) ?>">
            <button type="submit">Ja, jag vill ha mejlen igen</button>
        </form>
        <p><a href="/">Gå till startsidan</a></p>
    </div>
</main>

<?php require __DIR__ . '/_footer.php'; ?>
