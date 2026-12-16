<?php require_once __DIR__ . '/_header.php'; ?>

<main class="main-content">
    <div class="avregistrerad-wrap">
        <h1>Avregistrera dig</h1>
        <p>Vill du sluta få den här typen av mejl från Strängnäs Biredskap? Bekräfta med knappen nedan.</p>
        <form method="post" action="/avregistrera">
            <input type="hidden" name="csrf_token" value="<?= Security::e(Security::csrfToken()) ?>">
            <input type="hidden" name="id" value="<?= Security::e((string) $customerId) ?>">
            <input type="hidden" name="roll" value="<?= Security::e($role) ?>">
            <input type="hidden" name="token" value="<?= Security::e($token) ?>">
            <button type="submit">Ja, avregistrera mig</button>
        </form>
        <p><a href="/">Nej, gå till startsidan</a></p>
    </div>
</main>

<?php require_once __DIR__ . '/_footer.php'; ?>
