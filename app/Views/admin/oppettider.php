<div class="hours-admin-layout">
    <div class="col-left">
        <div class="actions">
            <a href="/admin/oppettider?mode=default" class="button">Redigera standard</a>
            <?php if (count($longTermOptions) < 3): ?>
                <a href="/admin/oppettider?mode=long&id=new" class="button">Lägg till periodplan</a>
            <?php endif; ?>
            <a href="/admin/oppettider?mode=week&id=new" class="button">Lägg till veckoplan</a>
        </div>

        <?php if ($message): ?><p class="success"><?= Security::e($message) ?></p><?php endif; ?>
        <?php if ($error): ?><p class="error"><?= Security::e($error) ?></p><?php endif; ?>

        <?php if ($mode === 'view' && $activePlan): ?>
            <div class="active-plan-preview">
                <?php
                $sourceLabels = [
                    'default'       => 'Standardöppettider',
                    'long_term'     => 'Periodplan',
                    'week_specific' => 'Veckoplan',
                ];
                $modeParam = $displayPlan['type'] === 'week_specific' ? 'week' : ($displayPlan['type'] === 'long_term' ? 'long' : 'default');
                $editHref = "/admin/oppettider?mode={$modeParam}&id={$displayPlan['id']}";
                ?>
                <div class="preview-heading-row">
                    <p class="preview-heading">
                        <?= $previewNext ? 'Öppettider som publiceras nästa vecka:' : 'Öppettider publicerade på hemsidan nu:' ?>
                    </p>
                </div>
                <p class="source-label">
                    Källa: <?= Security::e($sourceLabels[$displayPlan['type']] ?? '') ?>
                    <?php if ($nextDiffers): ?>
                        <?php
                        $nextLabel = $sourceLabels[$nextWeekPlan['type']] ?? '';
                        $nextId = $nextWeekPlan['id'] ?? null;
                        $nextModeParam = $nextWeekPlan['type'] === 'week_specific' ? 'week' : ($nextWeekPlan['type'] === 'long_term' ? 'long' : 'default');
                        $nextShort = $nextWeekPlan['type'] === 'week_specific' ? 'Veckoplan' : $nextLabel;
                        ?>
                        <?php if ($previewNext): ?>
                            , liveplanen nu: <a href="/admin/oppettider"><?= Security::e($sourceLabels[$activePlan['type']] ?? '') ?></a>
                        <?php else: ?>
                            , nästa vecka: <a href="/admin/oppettider?preview=next"><?= Security::e($nextShort) ?></a>
                        <?php endif; ?>
                    <?php endif; ?>
                </p>
                <?php if ($displayPlan['header_text']): ?><h3><?= Security::e($displayPlan['header_text']) ?></h3><?php endif; ?>
                <?php if ($displayPlan['free_text_1']): ?><p><?= nl2br(Security::e($displayPlan['free_text_1'])) ?></p><?php endif; ?>
                <?php
                $anyOpenDay = false;
                foreach ($displayPlan['days'] as $day) { if (!$day['closed']) { $anyOpenDay = true; break; } }
                ?>
                <?php if ($anyOpenDay): ?>
                    <ul class="hours-preview-list">
                        <?php foreach ($displayPlan['days'] as $day): $d = $day['day_of_week']; ?>
                            <li>
                                <?= $dayNames[$d] ?>:
                                <?php if ($day['closed']): ?>Stängt<?php else: ?>
                                    <?= Security::e(substr($day['open_time'], 0, 5)) ?>-<?= Security::e(substr($day['close_time'], 0, 5)) ?>
                                <?php endif; ?>
                            </li>
                        <?php endforeach; ?>
                    </ul>
                <?php endif; ?>
                <?php if ($displayPlan['free_text_2']): ?><p><?= nl2br(Security::e($displayPlan['free_text_2'])) ?></p><?php endif; ?>
                <div class="preview-edit-btn"><a class="btn-icon" href="<?= Security::e($editHref) ?>" title="Redigera">✎</a></div>
            </div>
        <?php endif; ?>

        <?php if ($plan): ?>
            <form method="post" id="hours-form" class="plan-edit-form">
                <input type="hidden" name="csrf_token" value="<?= Security::e(Security::csrfToken()) ?>">
                <input type="hidden" name="action" value="save_plan">
                <input type="hidden" name="mode" value="<?= Security::e($mode) ?>">
                <input type="hidden" name="plan_id" value="<?= Security::e((string) ($plan['id'] ?? '')) ?>">

                <p class="form-mode-indicator">
                    <?php if ($mode === 'default'): ?>
                        Redigerar: Standardöppettider
                    <?php elseif ($mode === 'long' && $plan['id'] === null): ?>
                        Ny periodplan
                    <?php elseif ($mode === 'long'): ?>
                        Redigerar: <?= Security::e($plan['header_text'] ?: 'Periodplan') ?>
                    <?php elseif ($mode === 'week' && $plan['id'] === null): ?>
                        Ny veckoplan
                    <?php elseif ($mode === 'week'): ?>
                        Redigerar: Vecka <?= (int) $plan['week_number'] ?>, <?= (int) $plan['year'] ?>
                    <?php endif; ?>
                </p>

                <?php if ($mode === 'week'): ?>
                    <div class="week-year-row">
                    <label>Vecka
                        <input type="number" name="week_number" min="1" max="53" value="<?= (int) ($plan['week_number'] ?? $currentWeek) ?>">
                    </label>
                    <label>År
                        <input type="number" name="week_year" min="2024" value="<?= (int) ($plan['year'] ?? $currentYear) ?>">
                    </label>
                    </div>
                <?php endif; ?>

                <label>Namn / Rubrik
                    <input type="text" name="header_text" maxlength="<?= HoursPlan::HEADER_TEXT_MAX_LENGTH ?>" value="<?= Security::e($plan['header_text'] ?? '') ?>">
                </label>
                <br>
                <label>Fritext 1
                    <textarea name="free_text_1" maxlength="<?= HoursPlan::FREE_TEXT_MAX_LENGTH ?>"><?= Security::e($plan['free_text_1'] ?? '') ?></textarea>
                </label>

                <table class="hours-days-table">
                    <thead>
                        <tr>
                            <th>Dag</th>
                            <th>Öppet?</th>
                            <th>Öppnar</th>
                            <th>Stänger</th>
                        </tr>
                    </thead>
                    <tbody>
                    <?php foreach ($plan['days'] as $day):
                        $d = $day['day_of_week'];
                        $isOpen = !$day['closed'];
                        $openHour = $day['open_time']  ? substr($day['open_time'],  0, 2) : '16';
                        $openMinute = $day['open_time']  ? substr($day['open_time'],  3, 2) : '00';
                        $closeHour  = $day['close_time'] ? substr($day['close_time'], 0, 2) : '18';
                        $closeMinute= $day['close_time'] ? substr($day['close_time'], 3, 2) : '00';
                    ?>
                        <tr>
                            <td><?= $dayNames[$d] ?></td>
                            <td><input type="checkbox" name="open_<?= $d ?>" <?= $isOpen ? 'checked' : '' ?>></td>
                            <td>
                                <span class="time-pair">
                                    <select name="open_hour_<?= $d ?>">
                                        <?php foreach (HoursPlan::HOUR_OPTIONS as $hh): ?>
                                            <option value="<?= $hh ?>" <?= $openHour === $hh ? 'selected' : '' ?>><?= $hh ?></option>
                                        <?php endforeach; ?>
                                    </select>
                                    <span class="time-sep">:</span>
                                    <select name="open_minute_<?= $d ?>">
                                        <?php foreach (HoursPlan::MINUTE_OPTIONS as $mm): ?>
                                            <option value="<?= $mm ?>" <?= $openMinute === $mm ? 'selected' : '' ?>><?= $mm ?></option>
                                        <?php endforeach; ?>
                                    </select>
                                </span>
                            </td>
                            <td>
                                <span class="time-pair">
                                    <select name="close_hour_<?= $d ?>">
                                        <?php foreach (HoursPlan::HOUR_OPTIONS as $hh): ?>
                                            <option value="<?= $hh ?>" <?= $closeHour === $hh ? 'selected' : '' ?>><?= $hh ?></option>
                                        <?php endforeach; ?>
                                    </select>
                                    <span class="time-sep">:</span>
                                    <select name="close_minute_<?= $d ?>">
                                        <?php foreach (HoursPlan::MINUTE_OPTIONS as $mm): ?>
                                            <option value="<?= $mm ?>" <?= $closeMinute === $mm ? 'selected' : '' ?>><?= $mm ?></option>
                                        <?php endforeach; ?>
                                    </select>
                                </span>
                            </td>
                        </tr>
                    <?php endforeach; ?>
                    </tbody>
                </table>

                <p class="hint"><em>Lämna alla dagar omarkerade för en plan utan fasta tider (t.ex. "ring oss") — fritext 2 nedan kan förklara det på den publika sidan.</em></p>

                <label>Fritext 2
                    <textarea name="free_text_2" maxlength="<?= HoursPlan::FREE_TEXT_MAX_LENGTH ?>"><?= Security::e($plan['free_text_2'] ?? '') ?></textarea>
                </label>

                <div class="form-submit-row">
                <?php if (($plan['id'] ?? null) !== null): ?>
                    <a href="/admin/oppettider" class="btn-secondary-link">Avbryt</a>
                <?php endif; ?>
                <button type="submit">
                    <?= ($plan['id'] ?? null) !== null ? 'Uppdatera' : 'Spara' ?>
                </button>
                </div>
            </form>
        <?php endif; ?>

        <section class="long-term-list">
            <h2>Längre periodplaner</h2>
            <?php if (empty($longTermOptions)): ?>
                <p><em>Inga skapade ännu.</em></p>
            <?php else: ?>
                <ul>
                <?php foreach ($longTermOptions as $opt): ?>
                    <li>
                        <div class="plan-item">
                            <span class="plan-name"><?= Security::e($opt['header_text'] ?: '(namnlös)') ?></span>
                            <div class="plan-actions">
                            <?php if ($opt['is_active']): ?>
                                <span class="badge-active">Aktiv</span>
                                <form method="post" style="display:inline">
                                <input type="hidden" name="csrf_token" value=<?= Security::e(Security::csrfToken()) ?>>
                                <input type="hidden" name="action" value="deactivate_long">
                                <button type="submit" class="btn-toggle btn-toggle--active">Inaktivera</button>
                                </form>
                            <?php else: ?>
                                <span class="badge-inactive">Inaktiv</span>
                                <form method="post" style="display:inline">
                                <input type="hidden" name="csrf_token" value=<?= Security::e(Security::csrfToken()) ?>>
                                <input type="hidden" name="action" value="activate_long">
                                <input type="hidden" name="id" value="<?= (int) $opt['id'] ?>">
                                <button type="submit" class="btn-toggle">Aktivera</button>
                                </form>
                            <?php endif; ?>
                            <a class="btn-icon" href="/admin/oppettider?mode=long&id=<?= (int) $opt['id'] ?>" title="Redigera">✎</a>
                            <form method="post" style="display:inline" onsubmit="return confirm('Ta bort denna periodplan?');">
                                <input type="hidden" name="csrf_token" value=<?= Security::e(Security::csrfToken()) ?>>
                                <input type="hidden" name="action" value="delete_long">
                                <input type="hidden" name="id" value="<?= (int) $opt['id'] ?>">
                                <button type="submit" class="btn-icon btn-icon--danger" title="Ta bort">✕</button>
                            </form>
                            </div>
                        </div>
                    </li>
                <?php endforeach; ?>
                </ul>
            <?php endif; ?>
        </section>
    </div>

    <div class="col-right">
        <p class="current-week-indicator">Nuvarande vecka: <?= (int) $currentWeek ?>, <?= (int) $currentYear ?></p>
        <section class="week-specific-list">
            <h2>Veckospecifika planer</h2>
            <?php if (empty($weekSpecificPlans)): ?>
                <p><em>Inga kommande veckoplaner.</em></p>
            <?php else: ?>
                <ul>
                <?php foreach ($weekSpecificPlans as $wp): ?>
                    <li>
                        <div class="plan-item">
                            <span class="plan-name">
                                Vecka <?= (int) $wp['week_number'] ?>, <?= (int) $wp['year'] ?>
                                <?php if ($wp['header_text']): ?> - <?= Security::e($wp['header_text']) ?><?php endif; ?>
                            </span>
                            <div class="plan-actions">
                                <a class="btn-icon" href="/admin/oppettider?mode=week&id=<?= (int) $wp['id'] ?>" title="Redigera">✎</a>
                                <form method="post" style="display:inline" onsubmit="return confirm('Ta bort denna veckoplan?');">
                                    <input type="hidden" name="csrf_token" value="<?= Security::e(Security::csrfToken()) ?>">
                                    <input type="hidden" name="action" value="delete_week">
                                    <input type="hidden" name="id" value="<?= (int) $wp['id'] ?>">
                                    <button type="submit" class="btn-icon btn-icon--danger" title="Ta bort">✕</button>
                                </form>
                            </div>
                        </div>
                    </li>
                <?php endforeach; ?>
                </ul>
            <?php endif; ?>
        </section>
    </div>
</div>