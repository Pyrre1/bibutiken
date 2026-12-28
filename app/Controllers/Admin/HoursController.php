<?php

class HoursController
{
    private const PLAN_MODES = ['default', 'long', 'week'];
    private const PLAN_ID_PATTERN = '/^(?:new|\d{1,18})?$/';

    public static function index(): void
    {
        require_once __DIR__ . '/../../Models/HoursPlan.php';
        require_once __DIR__ . '/../../Core/HoursResolver.php';
        require_once __DIR__ . '/../../Core/DateHelper.php';
        require_once __DIR__ . '/../../Core/RequestInput.php';

        Auth::requireLogin();

        HoursPlan::pruneExpiredWeekSpecific();

        $dayNames = [1=>'Måndag',2=>'Tisdag',3=>'Onsdag',4=>'Torsdag',5=>'Fredag',6=>'Lördag',7=>'Söndag'];

        [[$currentYear, $currentWeek], [$nextYear, $nextWeek]] = DateHelper::thisAndNextWeek(new DateTime());

        $mode      = RequestInput::string($_GET, 'mode', 'view');
        $editId    = self::planIdOrNew(RequestInput::string($_GET, 'id'), 'id');
        $message   = null;
        $error     = null;
        $plan      = null;
        $activePlan = null;
        $skipReload = false;

        if ($_SERVER['REQUEST_METHOD'] === 'POST') {
            if (!Security::validateCsrf($_POST['csrf_token'] ?? null)) {
                $error = 'Ogiltig begäran, försök igen.';
            } else {
                $action = RequestInput::string($_POST, 'action', 'save_plan');

                if ($action === 'activate_long') {
                    $id        = RequestInput::int($_POST, 'id');
                    $activated = HoursPlan::getById($id);
                    // Deleted in another tab is a real case, not tampering: say so instead of a 400.
                    if ($activated === null || $activated['type'] !== 'long_term') {
                        $error = 'Periodplanen finns inte längre.';
                    } else {
                        HoursPlan::setActiveLongTerm($id);
                        $name    = $activated['header_text'] !== '' ? $activated['header_text'] : 'periodplan';
                        $message = "Periodplan \"{$name}\" aktiverad.";
                    }
                    $mode = 'view';

                } elseif ($action === 'deactivate_long') {
                    HoursPlan::deactivateAllLongTerm();
                    $message = 'Periodplan deaktiverad; standardöppettider gäller nu (om inte en veckospecifik plan skriver över).';
                    $mode = 'view';

                } elseif ($action === 'delete_long') {
                    HoursPlan::deleteLongTerm(RequestInput::int($_POST, 'id'));
                    $message = 'Periodplanen togs bort.';
                    $mode = 'view';

                } elseif ($action === 'delete_week') {
                    HoursPlan::deleteWeekSpecific(RequestInput::int($_POST, 'id'));
                    $message = 'Veckoplanen togs bort.';
                    $mode = 'view';

                } elseif ($action === 'save_plan') {
                    $postMode = RequestInput::string($_POST, 'mode', 'default');
                    if (!in_array($postMode, self::PLAN_MODES, true)) {
                        throw new BadRequestException("Unknown mode {$postMode}");
                    }
                    $postId = self::planIdOrNew(trim(RequestInput::string($_POST, 'plan_id')), 'plan_id');
                    // The default plan always exists: the form always sends its id.
                    if ($postMode === 'default' && !ctype_digit($postId)) {
                        throw new BadRequestException('Default plan needs a plan_id');
                    }

                    $fields = [
                        'header_text' => trim(RequestInput::string($_POST, 'header_text')),
                        'free_text_1' => trim(RequestInput::string($_POST, 'free_text_1')),
                        'free_text_2' => trim(RequestInput::string($_POST, 'free_text_2')),
                    ];

                    $days = [];
                    $validationErrors = self::textLengthErrors($fields);
                    for ($d = 1; $d <= 7; $d++) {
                        $isOpen      = isset($_POST["open_{$d}"]);
                        $openHour    = self::timeOption($_POST, "open_hour_{$d}", HoursPlan::HOUR_OPTIONS);
                        $openMinute  = self::timeOption($_POST, "open_minute_{$d}", HoursPlan::MINUTE_OPTIONS);
                        $closeHour   = self::timeOption($_POST, "close_hour_{$d}", HoursPlan::HOUR_OPTIONS);
                        $closeMinute = self::timeOption($_POST, "close_minute_{$d}", HoursPlan::MINUTE_OPTIONS);
                        $openTime    = ($openHour !== '' && $openMinute !== '') ? "{$openHour}:{$openMinute}" : '';
                        $closeTime   = ($closeHour !== '' && $closeMinute !== '') ? "{$closeHour}:{$closeMinute}" : '';

                        if ($isOpen && ($openTime === '' || $closeTime === '')) {
                            $validationErrors[] = "Ange både öppnings- och stängningstid för {$dayNames[$d]}, eller markera dagen som stängd.";
                        } elseif ($isOpen && $openTime >= $closeTime) {
                            // Zero-padded HH:MM, so string order is time order.
                            $validationErrors[] = "Öppningstiden måste vara före stängningstiden för {$dayNames[$d]}.";
                        }

                        $days[] = [
                            'day_of_week' => $d,
                            'closed'      => !$isOpen,
                            'open_time'   => $isOpen ? $openTime : null,
                            'close_time'  => $isOpen ? $closeTime : null,
                        ];
                    }

                    $allDaysClosed = !array_filter($days, fn($d) => !$d['closed']);
                    $hasText = $fields['header_text'] !== '' || $fields['free_text_1'] !== '' || $fields['free_text_2'] !== '';
                    if ($allDaysClosed && !$hasText) {
                        $validationErrors[] = 'Planen är helt tom — ange minst en öppningsdag eller fyll i ett textfält innan du sparar.';
                    }

                    $weekNumber = $postMode === 'week' ? RequestInput::int($_POST, 'week_number') : null;
                    $weekYear   = $postMode === 'week' ? RequestInput::int($_POST, 'week_year') : null;

                    if ($postMode === 'week' && ($weekNumber < 1 || $weekNumber > 53 || $weekYear < 2000)) {
                        $validationErrors[] = 'Ange ett giltigt veckonummer och år.';
                    }

                    if ($validationErrors) {
                        $error    = implode(' ', $validationErrors);
                        $mode     = $postMode;
                        $typeMap  = ['default' => 'default', 'long' => 'long_term', 'week' => 'week_specific'];
                        $plan     = [
                            'id'          => ($postId !== '' && $postId !== 'new') ? (int) $postId : null,
                            'type'        => $typeMap[$postMode] ?? 'default',
                            'header_text' => $fields['header_text'],
                            'free_text_1' => $fields['free_text_1'],
                            'free_text_2' => $fields['free_text_2'],
                            'is_active'   => 0,
                            'week_number' => $weekNumber,
                            'year'        => $weekYear,
                            'days'        => $days,
                        ];
                        $skipReload = true;

                    } elseif ($postMode === 'default') {
                        HoursPlan::savePlanFields((int) $postId, $fields);
                        HoursPlan::saveDays((int) $postId, $days);
                        $message = 'Standardöppettiderna sparades.';
                        $mode    = 'view';

                    } elseif ($postMode === 'long') {
                        if ($postId === '' || $postId === 'new') {
                            $count = count(HoursPlan::getLongTermOptions());
                            if ($count >= 3) {
                                $error = 'Max antal periodplaner (3) är uppnått.';
                                $mode  = 'view';
                            } else {
                                $newId = HoursPlan::createLongTermOption($fields, $count);
                                HoursPlan::saveDays($newId, $days);
                                $message = 'Periodplanen skapades.';
                                $mode    = 'view';
                            }
                        } else {
                            HoursPlan::savePlanFields((int) $postId, $fields);
                            HoursPlan::saveDays((int) $postId, $days);
                            $message = 'Periodplanen sparades.';
                            $mode    = 'view';
                        }

                    } elseif ($postMode === 'week') {
                        if ($postId === '' || $postId === 'new') {
                            try {
                                $newId = HoursPlan::createWeekSpecific($weekNumber, $weekYear, $fields);
                                HoursPlan::saveDays($newId, $days);
                                $message = "Veckoplan för vecka {$weekNumber}, {$weekYear} skapades.";
                                $mode    = 'view';
                            } catch (PDOException $e) {
                                if ($e->getCode() === '23000') {
                                    $error = "En veckoplan för vecka {$weekNumber}, {$weekYear} finns redan.";
                                    $mode  = 'week';
                                    $plan  = HoursPlan::blankPlan('week_specific');
                                    $plan['header_text'] = $fields['header_text'];
                                    $plan['free_text_1'] = $fields['free_text_1'];
                                    $plan['free_text_2'] = $fields['free_text_2'];
                                    $plan['week_number'] = $weekNumber;
                                    $plan['year']        = $weekYear;
                                    $plan['days']        = $days;
                                    $skipReload          = true;
                                } else {
                                    throw $e;
                                }
                            }
                        } else {
                            HoursPlan::savePlanFields((int) $postId, $fields);
                            HoursPlan::saveWeekSpecificMeta((int) $postId, $weekNumber, $weekYear);
                            HoursPlan::saveDays((int) $postId, $days);
                            $message = 'Veckoplanen sparades.';
                            $mode    = 'view';
                        }
                    }
                }
            }
        }

        if (!$skipReload) {
            if ($mode === 'view') {
                $activePlan  = HoursResolver::resolveForWeek($currentWeek, $currentYear);
                $nextWeekPlan = HoursResolver::resolveForWeek($nextWeek, $nextYear);
                $nextDiffers  = $activePlan && $nextWeekPlan && ($nextWeekPlan['id'] !== $activePlan['id'] || $nextWeekPlan['type'] !== $activePlan['type']);
                $previewNext  = RequestInput::string($_GET, 'preview') === 'next';
                $displayPlan  = $previewNext ? $nextWeekPlan : $activePlan;

            } elseif ($mode === 'default') {
                $plan = HoursPlan::getDefault();

            } elseif ($mode === 'long') {
                if ($editId === 'new') {
                    $existingCount = count(HoursPlan::getLongTermOptions());
                    if ($existingCount >= 3) {
                        $error      = $error ?? 'Max antal periodplaner (3) är uppnått. Ta bort en innan du lägger till en ny.';
                        $mode       = 'view';
                        $activePlan = HoursResolver::resolveForWeek($currentWeek, $currentYear);
                        $nextWeekPlan = HoursResolver::resolveForWeek($nextWeek, $nextYear);
                        $nextDiffers  = $activePlan && $nextWeekPlan && ($nextWeekPlan['id'] !== $activePlan['id'] || $nextWeekPlan['type'] !== $activePlan['type']);
                        $previewNext  = RequestInput::string($_GET, 'preview') === 'next';
                        $displayPlan  = $previewNext ? $nextWeekPlan : $activePlan;
                    } else {
                        $plan = HoursPlan::blankPlan('long_term');
                    }
                } elseif ($editId) {
                    $plan = HoursPlan::getById((int) $editId);
                }

            } elseif ($mode === 'week') {
                if ($editId === 'new') {
                    $plan                = HoursPlan::blankPlan('week_specific');
                    $plan['week_number'] = $currentWeek;
                    $plan['year']        = $currentYear;
                } elseif ($editId) {
                    $plan = HoursPlan::getById((int) $editId);
                }
            }
        }

        $longTermOptions   = HoursPlan::getLongTermOptions();
        $weekSpecificPlans = HoursPlan::getAllWeekSpecific();

        $pageTitle    = 'Öppettider';
        $activePage   = 'hours';
        $extraScripts = ['/assets/js/admin-hours.js'];

        require __DIR__ . '/../../Views/admin/_header.php';
        require __DIR__ . '/../../Views/admin/oppettider.php';
        require __DIR__ . '/../../Views/admin/_footer.php';
    }

    /** '' (none), 'new', or a plan id as digits; the forms and links send nothing else. */
    private static function planIdOrNew(string $raw, string $key): string
    {
        if (preg_match(self::PLAN_ID_PATTERN, $raw) !== 1) {
            throw new BadRequestException("Field '{$key}' must be empty, 'new' or a plan id");
        }
        return $raw;
    }

    /**
     * '' when missing (the caller asks for both times), else one of the select's options.
     * @param array<string, mixed> $post
     * @param list<string> $options
     */
    private static function timeOption(array $post, string $key, array $options): string
    {
        $value = RequestInput::string($post, $key);
        if ($value !== '' && !in_array($value, $options, true)) {
            throw new BadRequestException("Field '{$key}' is not a select option");
        }
        return $value;
    }

    /**
     * @param array{header_text: string, free_text_1: string, free_text_2: string} $fields
     * @return list<string>
     */
    private static function textLengthErrors(array $fields): array
    {
        $limits = [
            'header_text' => ['Namn / Rubrik', HoursPlan::HEADER_TEXT_MAX_LENGTH],
            'free_text_1' => ['Fritext 1', HoursPlan::FREE_TEXT_MAX_LENGTH],
            'free_text_2' => ['Fritext 2', HoursPlan::FREE_TEXT_MAX_LENGTH],
        ];
        $errors = [];
        foreach ($limits as $key => [$label, $maxLength]) {
            if (mb_strlen($fields[$key]) > $maxLength) {
                $errors[] = "{$label} får vara högst {$maxLength} tecken.";
            }
        }
        return $errors;
    }
}