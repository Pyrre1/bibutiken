<?php if ($message): ?>
    <div class="form-success"><p><?= Security::e($message) ?></p></div>
<?php endif; ?>
<?php if ($error): ?>
    <div class="form-error"><p><?= Security::e($error) ?></p></div>
<?php endif; ?>

<h1>Kunder</h1>

<!-- Role filter pills -->
<nav class="admin-filters" style="margin-bottom:var(--space-3)">
    <a href="?" class="<?= $roleFilter === null ? 'active' : '' ?>">Alla</a>
    <?php foreach ($allRoles as $role): ?>
        <a href="?role=<?= urlencode($role['name']) ?>"
            class="<?= $roleFilter === $role['name'] ? 'active' : '' ?>">
            <?= Security::e($role['name']) ?>
        </a>
    <?php endforeach; ?>
</nav>

<!-- Search -->
<form method="get" class="admin-search-row">
    <input type="text" name="q" value="<?= Security::e($searchTerm) ?>" placeholder="Sök namn eller e-post...">
    <button type="submit">Sök</button>
    <?php if ($viewId): ?>
        <input type="hidden" name="id" value="<?= $viewId ?>">
    <?php endif; ?>
    <?php if ($roleFilter): ?>
        <input type="hidden" name="role" value="<?= Security::e($roleFilter) ?>">
    <?php endif; ?>
</form>

<?php if ($searchTerm !== '' && empty($searchResults) && !$customer): ?>
    <p class="muted">Inga kunder hittades för "<?= Security::e($searchTerm) ?>".</p>
<?php endif; ?>

<?php if (!empty($searchResults)): ?>
    <table class="admin-table admin-table--tight">
        <thead>
            <tr>
                <th>Namn</th>
                <th>E-post</th>
                <th>Antal order</th>
                <th></th>
            </tr>
        </thead>
        <tbody>
        <?php foreach ($searchResults as $row): ?>
            <tr>
                <td><?= Security::e($row['name']) ?></td>
                <td><?= Security::e($row['email']) ?></td>
                <td class="center"><?= $row['order_count'] ?></td>
                <td><a href="?id=<?= $row['id'] ?>&q=<?= urlencode($searchTerm) ?>">Visa</a></td>
            </tr>
        <?php endforeach; ?>
        </tbody>
    </table>
<?php endif; ?>

<?php if (!$customer && $searchTerm === ''): ?>
    <details class="admin-blocked-emails" id="sparrade" <?= $checkedBlock !== null ? 'open' : '' ?>>
        <summary>Spärrade adresser (<?= count($blockedEmails) ?>)</summary>
        <p class="muted">
            För den som bett att aldrig få mejl. En spärrad adress får inga mejl och kan inte anmälas eller beställa.
            Adressen sparas inte, bara orsak och datum. Vill personen tillbaka: kontrollera adressen och ta bort spärren.
        </p>

        <form method="post" class="admin-blocked-emails__form">
            <input type="hidden" name="csrf_token" value="<?= Security::e(Security::csrfToken()) ?>">
            <input type="hidden" name="action" value="block_email">
            <label>E-post <input type="email" name="email" required autocomplete="off"></label>
            <label>Orsak <input type="text" name="reason" required maxlength="<?= BlockedEmail::REASON_MAX_LENGTH ?>"
                placeholder="T.ex. Bad om att slippa mejl, telefon"></label>
            <button type="submit">Spärra</button>
        </form>

        <form method="post" class="admin-blocked-emails__form">
            <input type="hidden" name="csrf_token" value="<?= Security::e(Security::csrfToken()) ?>">
            <input type="hidden" name="action" value="check_blocked">
            <label>E-post <input type="email" name="email" required autocomplete="off"></label>
            <button type="submit">Kontrollera</button>
        </form>

        <?php if ($checkedBlock === false): ?>
            <p><strong>Adressen är inte spärrad.</strong></p>
        <?php elseif ($checkedBlock !== null): ?>
            <p>
                <strong>Spärrad sedan <?= Security::e(substr($checkedBlock['created_at'], 0, 10)) ?>:</strong>
                <?= Security::e($checkedBlock['reason']) ?>
            </p>
            <button type="button" class="js-unblock"
                    data-block-id="<?= $checkedBlock['id'] ?>"
                    data-date="<?= Security::e(substr($checkedBlock['created_at'], 0, 10)) ?>"
                    data-reason="<?= Security::e($checkedBlock['reason']) ?>">Ta bort spärren</button>
        <?php endif; ?>

        <?php if ($blockedEmails !== []): ?>
            <table class="admin-table admin-table--tight">
                <thead><tr><th>Datum</th><th>Orsak</th><th></th></tr></thead>
                <tbody>
                <?php foreach ($blockedEmails as $block): ?>
                    <tr>
                        <td><?= Security::e(substr($block['created_at'], 0, 10)) ?></td>
                        <td><?= Security::e($block['reason']) ?></td>
                        <td>
                            <button type="button" class="js-unblock"
                    data-block-id="<?= $block['id'] ?>"
                    data-date="<?= Security::e(substr($block['created_at'], 0, 10)) ?>"
                    data-reason="<?= Security::e($block['reason']) ?>">Ta bort</button>
                        </td>
                    </tr>
                <?php endforeach; ?>
                </tbody>
            </table>
        <?php endif; ?>
    </details>

    <!-- One dialog for every Ta bort: the address must be typed again, so the wrong row can't be lifted -->
    <dialog id="modal-unblock">
        <h2>Ta bort spärr</h2>
        <form method="post">
            <input type="hidden" name="csrf_token" value="<?= Security::e(Security::csrfToken()) ?>">
            <input type="hidden" name="action" value="unblock_email">
            <input type="hidden" name="block_id" id="unblock-block-id" value="">
            <p>Spärrad <strong id="unblock-date"></strong>: <span id="unblock-reason"></span></p>
            <label for="unblock-email">Skriv adressen igen för att ta bort spärren</label>
            <input type="email" name="email" id="unblock-email" required autocomplete="off">
            <p class="muted">Fel adress: ingenting ändras. Efter borttagningen kan adressen få mejl och anmälas igen.</p>
            <div class="modal-actions">
                <button type="button" id="btn-unblock-cancel" class="btn-secondary">Avbryt</button>
                <button type="submit" class="btn-danger">Ta bort spärren</button>
            </div>
        </form>
    </dialog>
<?php endif; ?>

<?php if (!empty($allCustomers) && !$customer): ?>
    <?php if ($inactiveCount > 0): ?>
        <?php $lastInactiveYear = (int) substr($retentionCutoff, 0, 4) - 1; ?>
        <form method="post" id="gallra" style="margin-bottom:var(--space-4)">
            <input type="hidden" name="csrf_token" value="<?= Security::e(Security::csrfToken()) ?>">
            <input type="hidden" name="action" value="prune_inactive">
            <p>
                <?= $inactiveCount ?> kunder har inte beställt, anmält sig eller fått en ny roll sedan <?= $lastInactiveYear ?> eller tidigare.
                Gallring raderar kunden och mejlloggen, och beställningar från före senaste säsongsstängningen. Nyare beställningar finns kvar utan namn, så lagersaldot påverkas inte.
            </p>
            <button type="submit" class="btn-danger"
                onclick="return confirm('Radera <?= $inactiveCount ?> kunder permanent? Det går inte att ångra.')">
                Gallra gamla kunder
            </button>
        </form>
    <?php endif; ?>

    <div style="display:flex; justify-content:space-between; align-items:center; margin-bottom:var(--space-3)">
        <span class="muted"><?= count($allCustomers) ?> kunder</span>
        <a href="/admin/exportera/kunder<?= $roleFilter ? '?role='.urlencode($roleFilter) : '' ?>">
            Exportera som CSV
        </a>
    </div>
    <table class="admin-table admin-table--tight" id="customers-table">
        <thead>
            <tr>
                <th>Namn</th>
                <th>E-post</th>
                <th>Roller</th>
                <th>Order</th>
                <th></th>
            </tr>
        </thead>
        <tbody>
        <?php foreach ($allCustomers as $row): ?>
            <tr<?= $row['has_ingen_mejl'] ? ' class="row--no-mail"' : '' ?>>
                <td><?= Security::e($row['name']) ?></td>
                <td><?= Security::e($row['email']) ?></td>
                <td class="muted"><?= Security::e($row['role_names'] ?? '') ?></td>
                <td class="center"><?= $row['order_count'] ?></td>
                <td><a href="?id=<?= $row['id'] ?><?= $roleFilter ? '&role='.urlencode($roleFilter) : '' ?>">Visa</a></td>
            </tr>
        <?php endforeach; ?>
        </tbody>
    </table>
    <div id="customers-pagination" class="admin-pagination"></div>

<?php endif; ?>

<?php if ($customer): ?>
    <div class="admin-customer-card">
        <div style="display:flex; justify-content:space-between; align-items:center; margin-bottom:var(--space-4)">
            <h2 style="margin:0"><?= Security::e($customer['name']) ?></h2>
            <span class="muted"><?= Security::e($customer['email']) ?></span>
        </div>

        <!-- Edit info -->
        <details>
            <summary>Redigera kundinformation</summary>
            <form method="post" style="margin-top:var(--space-3)">
                <input type="hidden" name="csrf_token" value="<?= Security::e(Security::csrfToken()) ?>">
                <input type="hidden" name="action" value="edit_customer">
                <input type="hidden" name="customer_id" value="<?= $customer['id'] ?>">
                <label>Namn <input type="text" name="name" value="<?= Security::e($customer['name']) ?>" required></label>
                <label>E-post <input type="email" name="email" value="<?= Security::e($customer['email']) ?>" required></label>
                <div class="form-submit-row">
                    <button type="submit">Spara</button>
                </div>
            </form>
        </details>

        <!-- Roles -->
        <details style="margin-top:var(--space-3)">
            <summary>Roller</summary>
            <form method="post" style="margin-top:var(--space-3)">
                <input type="hidden" name="csrf_token" value="<?= Security::e(Security::csrfToken()) ?>">
                <input type="hidden" name="action" value="set_roles">
                <input type="hidden" name="customer_id" value="<?= $customer['id'] ?>">
                <?php $assignedRoleIds = array_column($customer['roles'], 'id'); ?>
                <?php foreach ($allRoles as $role): ?>
                    <label style="display:flex; gap:var(--space-2); align-items:center; margin-top:var(--space-2)">
                        <input type="checkbox" name="roles[]" value="<?= $role['id'] ?>"
                            <?= in_array($role['id'], $assignedRoleIds) ? 'checked' : '' ?>>
                        <?= Security::e($role['name']) ?>
                    </label>
                <?php endforeach; ?>
                <div class="form-submit-row">
                    <button type="submit">Uppdatera roller</button>
                </div>
            </form>
        </details>

        <!-- Orders -->
        <?php if (!empty($customer['orders'])): ?>
        <h3 style="margin-top:var(--space-5)">Beställningar</h3>
        <table class="admin-table">
            <thead>
                <tr>
                    <th>Ordernr</th>
                    <th>Datum</th>
                    <th>Status</th>
                    <th>Hantering</th>
                </tr>
            </thead>
            <tbody>
            <?php foreach ($customer['orders'] as $order): ?>
                <tr>
                    <td><?= Security::e($order['order_number']) ?></td>
                    <td><?= date('Y-m-d', strtotime($order['created_at'])) ?></td>
                    <td><?= $order['is_delivered'] ? '✅' : ($order['has_manual_work'] ? '🔧' : '📤') ?></td>
                    <td><a href="/admin/ordrar?order=<?= $order['id'] ?>&from=customers&customer_id=<?= $customer['id'] ?>">Öppna</a></td>
                </tr>
            <?php endforeach; ?>
            </tbody>
        </table>
        <?php else: ?>
            <p class="muted" style="margin-top:var(--space-4)">Inga beställningar.</p>
        <?php endif; ?>

        <!-- GDPR / anonymize -->
        <details style="margin-top:var(--space-6)">
            <summary class="btn-danger-text">E-post och radering (GDPR)</summary>
            <div class="admin-customer-actions">

                <!-- Address replaced, name and order history kept. Not an erase. -->
                <form method="post" class="admin-customer-action">
                    <input type="hidden" name="csrf_token" value="<?= Security::e(Security::csrfToken()) ?>">
                    <input type="hidden" name="action" value="anonymize_email">
                    <input type="hidden" name="customer_id" value="<?= $customer['id'] ?>">
                    <h3>Stoppa mejlutskick</h3>
                    <p>Kunden får inga fler mejl. Namn och orderhistorik behålls.</p>
                    <p class="muted">Kunden kan fortfarande beställa eller anmäla sig med samma adress.
                        Ska det inte gå: spärra adressen under
                        <a href="/admin/kunder#sparrade">Spärrade adresser</a> på kundlistan.</p>
                    <div class="form-submit-row">
                        <button type="submit"
                            onclick="return confirm('Stoppa mejlutskick till <?= Security::e(addslashes($customer['name'])) ?>?')">
                            Stoppa mejlutskick
                        </button>
                    </div>
                </form>

                <!-- Full anonymize: the GDPR erase -->
                <form method="post" class="admin-customer-action">
                    <input type="hidden" name="csrf_token" value="<?= Security::e(Security::csrfToken()) ?>">
                    <input type="hidden" name="action" value="anonymize_full">
                    <input type="hidden" name="customer_id" value="<?= $customer['id'] ?>">
                    <h3>Radera enligt GDPR</h3>
                    <p>När kunden begär radering. Namn och e-post tas bort. Ordrarna finns kvar utan personuppgifter.
                        Går inte att ångra.</p>
                    <p class="muted">Efteråt: radera gamla CSV-exporter med kunden på din dator, radera kunden i
                        bokföringsprogrammet utom kvitton och fakturor (sparas 7 år enligt bokföringslagen) och
                        anteckna datum för begäran och åtgärd. Svara kunden inom en månad.</p>
                    <label>Bekräfta namn: <input type="text" name="confirm_name" required></label>
                    <label>Bekräfta e-post: <input type="email" name="confirm_email" required></label>
                    <div class="form-submit-row">
                        <button type="submit" class="btn-danger"
                            onclick="return confirm('Radera kunden enligt GDPR? Det går inte att ångra.')">
                            Radera enligt GDPR
                        </button>
                    </div>
                </form>
            </div>
        </details>
    </div>
<?php endif; ?>
