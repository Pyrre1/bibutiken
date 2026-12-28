<?php require __DIR__ . '/_header.php'; ?>

<main class="main-content">
    <div class="avregistrerad-wrap">
        <h1>Få mejl när beställningen öppnar</h1>
        <p>Vill du få mejl från Strängnäs Biredskap när beställningen av vinterfoder öppnar? Bekräfta med knappen nedan.</p>
        <?php if ($email !== null): ?>
            <p>Mejlen skickas till <strong><?= Security::e($email) ?></strong>.</p>
        <?php endif; ?>
        <form method="post" action="<?= Security::e($formAction) ?>">
            <input type="hidden" name="csrf_token" value="<?= Security::e(Security::csrfToken()) ?>">
            <?php foreach ($hiddenFields as $fieldName => $fieldValue): ?>
                <input type="hidden" name="<?= Security::e($fieldName) ?>" value="<?= Security::e($fieldValue) ?>">
            <?php endforeach; ?>
            <button type="submit">Ja, jag vill ha mejl</button>
        </form>
        <p><a href="/">Nej, gå till startsidan</a></p>
    </div>
</main>

<?php require __DIR__ . '/_footer.php'; ?>
