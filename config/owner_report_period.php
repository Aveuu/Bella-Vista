<?php

function getOwnerReportPeriod(array $input): array
{
    $timezone = new DateTimeZone('Asia/Manila');
    $today = new DateTimeImmutable('today', $timezone);
    $currentYear = (int)$today->format('Y');
    $period = $input['period'] ?? 'year';
    if (!is_string($period) || !in_array($period, ['year', 'month', 'week', 'all'], true)) {
        $period = 'year';
    }

    $yearInput = $input['year'] ?? (string)$currentYear;
    $year = is_string($yearInput) && preg_match('/^\d{4}$/', $yearInput) ? (int)$yearInput : $currentYear;
    if ($year < 2000 || $year > $currentYear) {
        $year = $currentYear;
    }

    $monthValue = $input['month'] ?? $today->format('Y-m');
    if (!is_string($monthValue) || !preg_match('/^(\d{4})-(\d{2})$/', $monthValue, $monthParts)) {
        $monthValue = $today->format('Y-m');
        $monthParts = [(string)$monthValue, $today->format('Y'), $today->format('m')];
    }
    $monthYear = (int)$monthParts[1];
    $monthNumber = (int)$monthParts[2];
    if ($monthYear < 2000 || $monthYear > $currentYear || $monthNumber < 1 || $monthNumber > 12) {
        $monthValue = $today->format('Y-m');
        $monthParts = [(string)$monthValue, $today->format('Y'), $today->format('m')];
        $monthYear = (int)$monthParts[1];
        $monthNumber = (int)$monthParts[2];
    }

    $weekValue = $input['week'] ?? $today->format('o-\WW');
    if (!is_string($weekValue) || !preg_match('/^(\d{4})-W(\d{2})$/', $weekValue, $weekParts)) {
        $weekValue = $today->format('o-\WW');
        $weekParts = [(string)$weekValue, $today->format('o'), $today->format('W')];
    }
    $weekYear = (int)$weekParts[1];
    $weekNumber = (int)$weekParts[2];
    $weekStart = (new DateTimeImmutable('now', $timezone))->setISODate($weekYear, $weekNumber, 1)->setTime(0, 0);
    if ($weekYear < 2000 || $weekYear > $currentYear || $weekNumber < 1 || $weekNumber > 53 || $weekStart->format('o-\WW') !== $weekValue) {
        $weekValue = $today->format('o-\WW');
        $weekParts = [(string)$weekValue, $today->format('o'), $today->format('W')];
        $weekYear = (int)$weekParts[1];
        $weekNumber = (int)$weekParts[2];
        $weekStart = (new DateTimeImmutable())->setISODate($weekYear, $weekNumber, 1)->setTime(0, 0);
    }

    if ($period === 'year') {
        $start = new DateTimeImmutable(sprintf('%04d-01-01', $year), $timezone);
        $end = $start->modify('+1 year');
        $label = "Year {$year}";
    } elseif ($period === 'month') {
        $start = new DateTimeImmutable(sprintf('%04d-%02d-01', $monthYear, $monthNumber), $timezone);
        $end = $start->modify('+1 month');
        $label = $start->format('F Y');
    } elseif ($period === 'week') {
        $start = $weekStart;
        $end = $start->modify('+7 days');
        $label = 'Week ' . $start->format('W, o') . ' (' . $start->format('M j') . '–' . $end->modify('-1 day')->format('M j') . ')';
    } else {
        $start = null;
        $end = null;
        $label = 'All Time';
    }

    return [
        'period' => $period,
        'year' => $year,
        'month' => sprintf('%04d-%02d', $monthYear, $monthNumber),
        'week' => $weekValue,
        'start' => $start,
        'end' => $end,
        'label' => $label,
    ];
}
