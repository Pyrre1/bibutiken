<?php if ($message): ?>
    <div class="form-success"><p><?= Security::e($message) ?></p></div>
<?php endif; ?>
<?php if ($error): ?>
    <div class="form-error"><p><?= Security::e($error) ?></p></div>
<?php endif; ?>

<?php if ($detailOrder): ?>
    <!-- DETAIL VIEW -->
    <h1>Order <?= Security::e($detailOrder['order_number']) ?></h1>
    <p><?= Security::e($detailOrder['customer_name']) ?> — <?= Security::e($detailOrder['customer_email']) ?></p>
    <div style="display:flex; justify-content:space-between; align-items:center; margin-bottom:var(--space-4)">
        <span>Lagd: <?= date('Y-m-d H:i', strtotime($detailOrder['created_at'])) ?></span>
        <?php
        $from = $_GET['from'] ?? 'orders';
        if ($from === 'customers') {
            $customerId = (int)($_GET['customer_id'] ?? 0);
            $backHref   = '/admin/kunder' . ($customerId > 0 ? '?id=' . $customerId : '');
            $backLabel  = '← Tillbaka till kund';
        } else {
            $backHref  = '/admin/ordrar?filter=' . Security::e($_GET['filter'] ?? 'all');
            $backLabel = '← Tillbaka till alla beställningar';
        }
        ?>
        <a href="<?= $backHref ?>" class="btn-secondary-link"><?= $backLabel ?></a>
    </div>

    <table class="admin-table" id="orders-table">
        <thead>
            <tr>
                <th>Produkt</th>
                <th>Antal</th>
                <th>Estimat/st</th>
                <th>Hantering</th>
                <th></th>
                <th></th>
            </tr>
        </thead>
        <tbody>
        <?php foreach ($detailOrder['items'] as $item): ?>
        <tr data-item-id="<?= $item['id'] ?>">
            <td>
                <span class="item-display"><?= Security::e($item['product_name']) ?></span>
                <select name="product_id" class="item-edit" style="display:none">
                    <?php foreach ($allProducts as $p): 
                        $isCurrentItem = $p['id'] === $item['product_id'];
                        $alreadyInOrder = in_array($p['id'], array_column($detailOrder['items'], 'product_id'));
                    ?>
                        <option value="<?= $p['id'] ?>" 
                            <?= $isCurrentItem ? 'selected' : '' ?>
                            <?= (!$isCurrentItem && $alreadyInOrder) ? 'disabled' : '' ?>>
                            <?= Security::e($p['name']) ?><?= (!$isCurrentItem && $alreadyInOrder) ? ' (redan i order)' : '' ?>
                        </option>
                    <?php endforeach; ?>
                </select>
            </td>
            <td>
                <span class="item-display"><?= $item['quantity'] ?></span>
                <input type="number" class="item-edit" style="display:none;width:70px" 
                    value="<?= $item['quantity'] ?>" min="1" max="9999">
            </td>
            <td><?= number_format($item['unit_price_ore'] / 100, 2, ',', ' ') ?> kr</td>
            <td>
                <?php if ($item['needs_manual_work']): ?>
                    <form method="post">
                        <input type="hidden" name="csrf_token" value="<?= Security::e(Security::csrfToken()) ?>">
                        <input type="hidden" name="action" value="set_manual_status">
                        <input type="hidden" name="item_id" value="<?= $item['id'] ?>">
                        <select name="status" onchange="this.form.submit()">
                            <option value="ej_behandlad" <?= $item['manual_work_status']==='ej_behandlad'?'selected':'' ?>>Ej behandlad</option>
                            <option value="fardig" <?= $item['manual_work_status']==='fardig'?'selected':'' ?>>Färdig</option>
                        </select>
                    </form>
                <?php else: ?>
                    <span class="muted">-</span>
                <?php endif; ?>
            </td>
            <td>
                <!-- Edit/Save/Cancel -->
                <button type="button" class="btn-edit-row">Redigera</button>
                <form method="post" class="item-edit" style="display:none">
                    <input type="hidden" name="csrf_token" value="<?= Security::e(Security::csrfToken()) ?>">
                    <input type="hidden" name="action" value="update_order_item">
                    <input type="hidden" name="item_id" value="<?= $item['id'] ?>">
                    <input type="hidden" name="product_id" class="save-product-id" value="<?= $item['product_id'] ?>">
                    <input type="hidden" name="quantity" class="save-quantity" value="<?= $item['quantity'] ?>">
                    <button type="submit">Spara</button>
                    <button type="button" class="btn-cancel-row">Avbryt</button>
                </form>
            </td>
            <td>
                <form method="post">
                    <input type="hidden" name="csrf_token" value="<?= Security::e(Security::csrfToken()) ?>">
                    <input type="hidden" name="action" value="delete_order_item">
                    <input type="hidden" name="item_id" value="<?= $item['id'] ?>">
                    <button type="submit" class="btn-icon btn-icon--danger"
                        onclick="return confirm('Ta bort <?= Security::e(addslashes($item['product_name'])) ?> från ordern?')">✕</button>
                </form>
            </td>
        </tr>
        <?php endforeach; ?>

        <!-- Add item row -->
        <tr>
            <td colspan="6">
                <form method="post" class="add-item-form">
                    <input type="hidden" name="csrf_token" value="<?= Security::e(Security::csrfToken()) ?>">
                    <input type="hidden" name="action" value="add_order_item">
                    <input type="hidden" name="order_id" value="<?= $detailOrder['id'] ?>">
                    <select name="product_id" required>
                        <option value="">Välj produkt att lägga till...</option>
                        <?php foreach ($allProducts as $p): 
                            $alreadyInOrder = in_array($p['id'], array_column($detailOrder['items'], 'product_id'));
                        ?>
                            <option value="<?= $p['id'] ?>" <?= $alreadyInOrder ? 'disabled' : '' ?>>
                                <?= Security::e($p['name']) ?><?= $alreadyInOrder ? ' (redan i order)' : '' ?>
                            </option>
                        <?php endforeach; ?>
                    </select>
                    <input type="number" name="quantity" value="1" min="1" max="9999" style="width:70px">
                    <button type="submit">+ Lägg till rad</button>
                </form>
            </td>
        </tr>
        </tbody>
    </table>

    <!-- Delivered toggle -->
    <form method="post" style="margin-top:1rem">
        <input type="hidden" name="csrf_token" value="<?= Security::e(Security::csrfToken()) ?>">
        <input type="hidden" name="action" value="set_delivered">
        <input type="hidden" name="order_id" value="<?= $detailOrder['id'] ?>">
        <input type="hidden" name="delivered" value="<?= $detailOrder['is_delivered'] ? '0' : '1' ?>">
        <button type="submit" class="btn-<?= $detailOrder['is_delivered'] ? 'warning' : 'success' ?>">
            <?= $detailOrder['is_delivered'] ? 'Markera som ej levererad' : 'Markera som levererad' ?>
        </button>
    </form>

    <!-- Delete order -->
    <details style="margin-top:2rem">
        <summary class="btn-danger-text">Ta bort order</summary>
        <form method="post" style="margin-top:.75rem">
            <input type="hidden" name="csrf_token" value="<?= Security::e(Security::csrfToken()) ?>">
            <input type="hidden" name="action" value="delete_order">
            <input type="hidden" name="order_id" value="<?= $detailOrder['id'] ?>">
            <label>Bekräfta ordernummer: <input type="text" name="confirm_order_number" required></label><br><br>
            <label>Bekräfta kundnamn: <input type="text" name="confirm_customer_name" required></label><br><br>
            <button type="submit" class="btn-danger">Ta bort order permanent</button>
        </form>
    </details>

<?php else: ?>
    <!-- LIST VIEW -->
    <h1>Beställningar</h1>

    <!-- Summary + preorder toggle -->
    <div class="admin-orders-header">
        <div class="admin-stats-row">
            <span>Totalt: <?= $stats['total_orders'] ?></span>
            <span>Levererade: <?= $stats['delivered'] ?></span>
            <span>Manuell hantering väntar: <?= $stats['manual_pending'] ?></span>
            <button type="button" id="stats-reload-btn" class="btn-icon" style="display:none"
                title="Uppdatera statistik" onclick="location.reload()">🔄</button>
        </div>
        <form method="post" class="admin-preorder-toggle">
            <input type="hidden" name="csrf_token" value="<?= Security::e(Security::csrfToken()) ?>">
            <input type="hidden" name="action" value="toggle_preorder">
            <button type="submit"
                class="<?= $preorderEnabled ? 'btn-toggle-active' : 'btn-toggle-inactive' ?>">
                <?= $preorderEnabled ? '🟢 Förbeställning aktiv' : '🔴 Förbeställning dold' ?>
            </button>
        </form>
    </div>

    <!-- Product summary -->
    <div class="admin-summary-row">
        <table class="admin-summary-table">
            <thead><tr><th>Produkt</th><th>Totalt beställt</th></tr></thead>
            <tbody>
            <?php foreach ($summary as $row): ?>
                <tr>
                    <td><?= Security::e($row['name']) ?></td>
                    <td><?= $row['total_qty'] ?></td>
                </tr>
            <?php endforeach; ?>
            </tbody>
        </table>

        <aside class="admin-legend">
            <p><strong>Knappar/Symboler:</strong></p>
            <ul>
                <li>📤: Utleverera</li>
                <li>🔧: Manuell hantering</li>
                <li>✅: Status klar</li>
                <li>❌: Status ej klar</li>
            </ul>
            <p><strong>I tabellen:</strong></p>
            <ul>
                <li>"Öppna": öppnar upp ordern i detaljvy</li>
            </ul>
            <p><strong>Exportering av filer:</strong></p>
            <ul>
                <li>Alla: Exporterar alla ordrar, hämtade eller ej med status.</li>
                <li>Separerad: En fil uppdelad på vad kunder beställt, för personligare mejl.</li>
                <li>Ej hämtat: Alla ordrar med status "Ej hämtat"</li>
            </ul>
        </aside>
    </div>

    <!-- Filters -->
    <nav class="admin-filters">
        <a href="?filter=all"        class="<?= $filter==='all'        ?'active':'' ?>">Alla</a>
        <a href="?filter=pending"    class="<?= $filter==='pending'    ?'active':'' ?>">📤:❌</a>
        <a href="?filter=delivered"  class="<?= $filter==='delivered'  ?'active':'' ?>">📤:✅</a>
        <a href="?filter=manual"     class="<?= $filter==='manual'     ?'active':'' ?>">🔧:❌</a>
        <a href="?filter=manual_any" class="<?= $filter==='manual_any' ?'active':'' ?>">🔧:✅+❌</a>
    </nav>

    <!-- Open mail batches: sent in parts, resumable at any time -->
    <?php foreach ($openMailBatches as $openBatch): ?>
        <?php $openBatchDone = (int) $openBatch['sent_count'] + (int) $openBatch['skipped_count']; ?>
        <div class="admin-mail-batch" data-mail-type="<?= Security::e($openBatch['type']) ?>">
            <p>
                <strong>Utskick pågår (<?= $openBatch['type'] === MailBatch::TYPE_ARRIVAL ? 'varumail' : 'påminnelse' ?>):</strong>
                <?= Security::e((string) $openBatchDone) ?> av <?= Security::e((string) $openBatch['total_count']) ?> klara,
                <?= Security::e((string) $openBatch['unclaimed_count']) ?> kvar.
                Ämne: "<?= Security::e($openBatch['subject']) ?>"
            </p>
            <form method="post" style="display:inline">
                <input type="hidden" name="csrf_token" value="<?= Security::e(Security::csrfToken()) ?>">
                <input type="hidden" name="action" value="continue_mail_batch" class="js-continue-mail-batch">
                <input type="hidden" name="batch_id" value="<?= Security::e((string) $openBatch['id']) ?>">
                <button type="submit" class="btn-primary">Fortsätt utskick</button>
            </form>
            <form method="post" style="display:inline">
                <input type="hidden" name="csrf_token" value="<?= Security::e(Security::csrfToken()) ?>">
                <input type="hidden" name="action" value="cancel_mail_batch">
                <input type="hidden" name="batch_id" value="<?= Security::e((string) $openBatch['id']) ?>">
                <button type="submit" class="btn-secondary">Avbryt resten</button>
            </form>
        </div>
    <?php endforeach; ?>

    <!-- Mail send buttons -->
    <div class="admin-mail-row" style="margin:var(--space-4) 0;display:flex;gap:var(--space-3)">
        <button type="button" class="btn-primary" id="btn-open-info-mail">
            📧 Skicka info
        </button>
        <button type="button" class="btn-secondary" id="btn-open-reminder-mail">
            🔔 Skicka påminnelse
        </button>
    </div>

    <!-- Info mail modal -->
    <dialog id="modal-info-mail">
        <h2>Skicka info</h2>
        <form method="post" id="form-info-mail">
            <input type="hidden" name="csrf_token" value="<?= Security::e(Security::csrfToken()) ?>">
            <input type="hidden" name="action" value="send_info_mail">

            <div class="modal-filter-row">
                <input type="checkbox" name="exclude_sent" value="1" checked id="info-exclude-sent">
                <label for="info-exclude-sent" style="margin:0;font-weight:400">Skicka ej till kunder som redan fått varumail</label>
            </div>

            <div class="modal-recipient-bar">
                <strong>Mottagare: <span id="info-recipient-count">-</span> kunder</strong>
                <button type="button" id="btn-info-preview" class="btn-secondary-link">
                    Förhandsgranska för första kunden →
                </button>
                <button type="button" id="btn-info-send" style="display:none">Skicka nu</button>
            </div>

            <div id="info-preview-box" class="modal-preview-box"></div>

            <label class="modal-label" for="info-subject">Ämne</label>
            <input type="text" name="mail_subject" id="info-subject" required
                class="modal-subject-input"
                value="<?= Security::e($mailTemplates['Varor anlända']['amne'] ?? '') ?>">

            <label class="modal-label">
                Brödtext
                <span class="modal-hint">— använd <code>{namn}</code> <code>{varor}</code></span>
            </label>

            <div class="modal-var-btns">
                <button type="button" class="btn-secondary-link insert-var-btn" data-target="info-body" data-var="{namn}">+ namn</button>
                <button type="button" class="btn-secondary-link insert-var-btn" data-target="info-body" data-var="{varor}">+ varor</button>
                <button type="button" class="btn-secondary-link insert-var-btn" data-target="info-body" data-var="{ordernr}">+ ordernr</button>
            </div>

            <textarea name="mail_body" id="info-body" rows="10" required
                class="modal-textarea"><?= Security::e($mailTemplates['Varor anlända']['brodtext'] ?? '') ?></textarea>

            <div class="modal-actions">
                <button type="button" id="btn-info-cancel" class="btn-secondary">Avbryt</button>
            </div>
        </form>
    </dialog>

    <!-- Reminder mail modal -->
    <dialog id="modal-reminder-mail">
        <h2>Skicka påminnelse</h2>
        <form method="post" id="form-reminder-mail">
            <input type="hidden" name="csrf_token" value="<?= Security::e(Security::csrfToken()) ?>">
            <input type="hidden" name="action" value="send_reminder_mail">

            <div class="modal-filter-row">
                <label style="margin:0;font-weight:400">
                    Skicka ej till kunder som fått varumail eller påminnelse för mindre än
                </label>
                <input type="number" name="min_days" id="reminder-min-days"
                    value="<?= PreOrder::DEFAULT_DAYS_BETWEEN_MAILS ?>" min="<?= PreOrder::MIN_DAYS_BETWEEN_MAILS ?>" max="365">
                <span>dagar sedan</span>
            </div>

            <div class="modal-recipient-bar">
                <strong>Mottagare: <span id="reminder-recipient-count">-</span> kunder</strong>
                <button type="button" id="btn-reminder-preview" class="btn-secondary-link">
                    Förhandsgranska för första kunden →
                </button>
                <button type="button" id="btn-reminder-send" style="display:none">Skicka nu</button>
            </div>

            <div id="reminder-preview-box" class="modal-preview-box"></div>

            <label class="modal-label" for="reminder-subject">Ämne</label>
            <input type="text" name="mail_subject" id="reminder-subject" required
                class="modal-subject-input"
                value="<?= Security::e($mailTemplates['Påminnelse']['amne'] ?? '') ?>">

            <label class="modal-label">
                Brödtext
                <span class="modal-hint">- använd <code>{namn}</code> <code>{varor}</code></span>
            </label>

            <div class="modal-var-btns">
                <button type="button" class="btn-secondary-link insert-var-btn" data-target="reminder-body" data-var="{namn}">+ namn</button>
                <button type="button" class="btn-secondary-link insert-var-btn" data-target="reminder-body" data-var="{varor}">+ varor</button>
                <button type="button" class="btn-secondary-link insert-var-btn" data-target="reminder-body" data-var="{ordernr}">+ ordernr</button>
            </div>

            <textarea name="mail_body" id="reminder-body" rows="10" required
                class="modal-textarea"><?= Security::e($mailTemplates['Påminnelse']['brodtext'] ?? '') ?></textarea>

            <div class="modal-actions">
                <button type="button" id="btn-reminder-cancel" class="btn-secondary">Avbryt</button>
            </div>
        </form>
    </dialog>

    <!-- Send progress: replaces the compose modal once a send is confirmed -->
    <dialog id="modal-mail-progress" class="mail-progress-dialog">
        <h2 id="mail-progress-title">Skickar</h2>
        <progress id="mail-progress-bar" max="1" value="0"></progress>
        <p class="mail-send-status" id="mail-progress-text" aria-live="polite"></p>
        <div class="modal-actions">
            <button type="button" id="btn-mail-progress-cancel" class="btn-secondary">Avbryt utskicket</button>
            <button type="button" id="btn-mail-progress-close" hidden>Stäng</button>
        </div>
    </dialog>

    <!-- CSV export -->
    <div class="admin-export-row">
        <span>Exportera ordrar:</span>
        <a href="/admin/exportera/ordrar?type=all">Alla</a>
        <a href="/admin/exportera/ordrar?type=unpicked">Ej hämtade</a>
    </div>

    <!-- Orders table -->
    <table class="admin-table">
        <thead>
            <tr>
                <th>Ordernr</th>
                <th>Namn</th>
                <th>E-post</th>
                <th>Datum</th>
                <th>Status</th>
                <th>📧</th>
                <th></th>
            </tr>
        </thead>
        <tbody>
        <?php foreach ($orders as $order): ?>
            <tr>
                <td><?= Security::e($order['order_number']) ?></td>
                <td><?= Security::e($order['customer_name']) ?></td>
                <td><?= Security::e($order['customer_email']) ?></td>
                <td><?= date('Y-m-d', strtotime($order['created_at'])) ?></td>
                <td class="center">
                    <?php if ($order['has_manual_work']): ?>
                        <a href="?order=<?= $order['id'] ?>&filter=<?= Security::e($filter) ?>"
                        class="badge-manual" title="Öppna för manuell hantering">🔧</a>
                    <?php elseif (!$order['is_delivered']): ?>
                        <button type="button" class="btn-icon status-deliver-btn"
                            data-order-id="<?= $order['id'] ?>"
                            data-csrf="<?= Security::e(Security::csrfToken()) ?>">📤</button>
                    <?php else: ?>
                        <button type="button" class="btn-icon status-undeliver-btn"
                            data-order-id="<?= $order['id'] ?>"
                            data-csrf="<?= Security::e(Security::csrfToken()) ?>">✅</button>
                    <?php endif; ?>
                </td>
                <td class="center muted" style="font-size:.85em">
                    <?php if ($order['info_sent_at']): ?>
                        ✉ <?= date('d/m', strtotime($order['info_sent_at'])) ?>
                        <?php if ($order['reminders_count'] > 0): ?>
                            <br><span title="Antal påminnelser">🔔×<?= $order['reminders_count'] ?></span>
                        <?php endif; ?>
                    <?php else: ?>
                        <span class="muted">-</span>
                    <?php endif; ?>
                </td>
                <td><a href="?order=<?= $order['id'] ?>&filter=<?= Security::e($filter) ?>&from=orders">Öppna</a></td>
            </tr>
        <?php endforeach; ?>
        <?php if (empty($orders)): ?>
            <tr><td colspan="6"><em>Inga beställningar.</em></td></tr>
        <?php endif; ?>
        </tbody>
    </table>
    <div id="orders-pagination" class="admin-pagination"></div>
<?php endif; ?>