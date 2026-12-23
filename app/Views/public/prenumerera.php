<?php require __DIR__ . '/_header.php'; ?>

<main class="main-content">
    <div class="avregistrerad-wrap">
        <h1>Få mejl igen</h1>
        <p>Vill du få mejl från Strängnäs Biredskap när beställningen av vinterfoder öppnar? Bekräfta med knappen nedan.</p>
        <form method="post" action="/prenumerera">
            <input type="hidden" name="csrf_token" value="<?= Security::e(Security::csrfToken()) ?>">
            <input type="hidden" name="id" value="<?= Security::e((string) $customerId) ?>">
            <input type="hidden" name="roll" value="<?= Security::e($role) ?>">
            <input type="hidden" name="token" value="<?= Security::e($token) ?>">
            <button type="submit">Ja, jag vill ha mejl</button>
        </form>
        <p><a href="/">Nej, gå till startsidan</a></p>
    </div>
</main>

<?php require __DIR__ . '/_footer.php'; ?>
