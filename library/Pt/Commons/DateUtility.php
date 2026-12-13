<?php

final class Pt_Commons_DateUtility
{
    // MySQL "zero date" sentinel — treated as no value throughout.
    private const EMPTY_DATE = '0000-00-00';

    public static function isDateFormatValid($date, string $format = 'Y-m-d', $strict = true): bool
    {
        $date = trim((string) $date);

        if ($date === '' || $date === '0' || $date === 'undefined' || $date === 'null') {
            return false;
        }

        $parsed = self::parseDate($date, [$format], false);
        if (!$parsed) {
            return false;
        }

        return !$strict || $parsed->format($format) === $date;
    }

    public static function getDateTime(?string $date, string $format = 'Y-m-d H:i:s', ?string $inputFormat = null): ?string
    {
        if ($date === null) {
            return null;
        }

        $trimmedDate = trim($date);
        $normalizedDate = self::normalizeDateString($trimmedDate);

        if (
            ($inputFormat !== null && $inputFormat !== '' && $inputFormat !== '0' && self::isDateFormatValid($normalizedDate, $inputFormat, true) === false)
            || (($inputFormat === null || $inputFormat === '' || $inputFormat === '0') && self::isDateValid($normalizedDate) === false)
        ) {
            return null;
        }

        try {
            $dateTime = null;

            if ($inputFormat === null && ctype_digit($normalizedDate) && strlen($normalizedDate) >= 10) {
                $timestamp = (int) $normalizedDate;
                $dateTime = (new DateTimeImmutable())->setTimestamp($timestamp);
            } elseif ($inputFormat !== null) {
                $dateTime = DateTimeImmutable::createFromFormat($inputFormat, $normalizedDate);
            } else {
                $dateTime = new DateTimeImmutable($normalizedDate);
            }

            if ($dateTime instanceof DateTimeImmutable) {
                return $dateTime->format($format);
            }
        } catch (Throwable $e) {
            Pt_Commons_LoggerUtility::logError('DateUtility::getDateTime error: ' . $e->getMessage(), [
                'line' => $e->getLine(),
                'file' => $e->getFile(),
            ]);
        }

        return null;
    }

    /**
     * The database session's offset from UTC, such as "+00:00" or "+05:30".
     * DATETIME columns filled with now() hold times in this zone, so the
     * browser needs it to read them as the right instant.
     */
    public static function dbUtcOffset(): string
    {
        static $offset = null;
        if ($offset !== null) {
            return $offset;
        }
        try {
            $value = (string) Zend_Db_Table_Abstract::getDefaultAdapter()->fetchOne(
                "SELECT TIME_FORMAT(TIMEDIFF(NOW(), UTC_TIMESTAMP()), '%H:%i')"
            );
        } catch (Throwable $e) {
            $value = '';
        }
        if (!preg_match('/^(-?)(\d{1,2}):(\d{2})$/', $value, $m)) {
            return $offset = '+00:00';
        }
        return $offset = ($m[1] === '-' ? '-' : '+') . str_pad($m[2], 2, '0', STR_PAD_LEFT) . ':' . $m[3];
    }

    public static function getCurrentTimestamp(): int
    {
        return (new DateTimeImmutable())->getTimestamp();
    }

    public static function daysAgo(int $days, string $format = 'Y-m-d'): string
    {
        return (new DateTimeImmutable())->modify("-{$days} days")->format($format);
    }

    public static function isDateValid(mixed $date): bool
    {
        $date = trim((string) $date);

        if (
            $date === '' || $date === '0'
            || in_array($date, ['undefined', 'null', ''], true)
            || preg_match('/[_*]|--/', $date)
        ) {
            return false;
        }

        if (ctype_digit($date)) {
            if (strlen($date) >= 10) {
                $timestamp = (int) $date;
                return $timestamp >= 0 && $timestamp <= 4102444800;
            }
            return false;
        }

        $parsed = self::parseDate($date, null, true);
        if (!$parsed instanceof DateTimeImmutable) {
            return false;
        }
        // Reject year 0 dates (e.g., 0000-11-30 which formats as -0001)
        $year = (int) $parsed->format('Y');
        return $year >= 1000 && $year <= 9999;
    }

    public static function humanReadableDateFormat($date, $includeTime = false, ?string $format = null, $withSeconds = false): mixed
    {
        if (!self::isDateValid($date)) {
            return null;
        }

        $format ??= $_SESSION['phpDateFormat'] ?? 'd-M-Y';
        $hasTimeComponent = preg_match('/[HhGgis]/', (string) $format);
        if ($includeTime && !$hasTimeComponent) {
            $format .= $withSeconds ? ' H:i:s' : ' H:i';
        }

        try {
            return (new DateTimeImmutable(self::normalizeDateString((string) $date)))->format($format);
        } catch (Throwable) {
            return null;
        }
    }

    public static function getCurrentDateTime(string $format = 'Y-m-d H:i:s'): string
    {
        return (new DateTimeImmutable())->format($format);
    }

    public static function isoDateFormat($date, $includeTime = false): mixed
    {
        if (!self::isDateValid($date)) {
            return null;
        }

        $format = $includeTime ? 'Y-m-d H:i:s' : 'Y-m-d';
        return (new DateTimeImmutable(self::normalizeDateString((string) $date)))->format($format);
    }

    public static function ageInYearMonthDays($dateOfBirth): mixed
    {
        if (!self::isDateValid($dateOfBirth)) {
            return null;
        }

        $dob = new DateTimeImmutable(self::normalizeDateString((string) $dateOfBirth));
        $diff = $dob->diff(new DateTimeImmutable());
        return [
            'year' => $diff->y,
            'months' => $diff->m,
            'days' => $diff->d,
        ];
    }

    public static function dateDiff($dateString1, $dateString2, $format = null): ?string
    {
        if (!self::isDateValid($dateString1) || !self::isDateValid($dateString2)) {
            return null;
        }

        $d1 = new DateTimeImmutable(self::normalizeDateString((string) $dateString1));
        $d2 = new DateTimeImmutable(self::normalizeDateString((string) $dateString2));
        $interval = $d1->diff($d2);
        return $format === null ? $interval->format('%a days') : $interval->format($format);
    }

    public static function hasFutureDates($dates, ?array $formats = null): bool
    {
        $now = new DateTimeImmutable();
        $dates = is_array($dates) ? $dates : [$dates];

        foreach ($dates as $dateStr) {
            if (!empty($dateStr)) {
                $date = self::parseDate((string) $dateStr, $formats, true);
                if ($date && $date > $now) {
                    return true;
                }
            }
        }

        return false;
    }

    private static function parseDate(string $dateStr, ?array $formats = null, $ignoreTime = false): ?DateTimeImmutable
    {
        $dateStr = self::normalizeDateString($dateStr);

        if ($ignoreTime === true) {
            $dateStr = explode(' ', $dateStr)[0];
        }

        if ($formats) {
            foreach ($formats as $format) {
                $dt = DateTimeImmutable::createFromFormat($format, $dateStr);
                if ($dt instanceof DateTimeImmutable) {
                    $errors = DateTimeImmutable::getLastErrors();
                    if (empty($errors['warning_count']) && empty($errors['error_count'])) {
                        return $dt;
                    }
                }
            }
        }

        try {
            return new DateTimeImmutable($dateStr);
        } catch (Throwable $e) {
            Pt_Commons_LoggerUtility::logError("Invalid or unparseable date $dateStr : " . $e->getMessage(), [
                'line' => $e->getLine(),
                'file' => $e->getFile(),
                'trace' => $e->getTraceAsString(),
            ]);
        }

        return null;
    }

    private static function normalizeDateString(string $dateStr): string
    {
        $replacements = [
            '/\bjanv\.?\b/iu' => 'jan',
            '/\bfévr\.?\b/iu' => 'feb',
            '/\bfevr\.?\b/iu' => 'feb',
            '/\bmars\b/iu' => 'mar',
            '/\bavr\.?\b/iu' => 'apr',
            '/\bmai\b/iu' => 'may',
            '/\bjuin\b/iu' => 'jun',
            '/\bjuil\.?\b/iu' => 'jul',
            '/\baoût\b/iu' => 'aug',
            '/\baout\b/iu' => 'aug',
            '/\bsept\.?\b/iu' => 'sep',
            '/\boct\.?\b/iu' => 'oct',
            '/\bnov\.?\b/iu' => 'nov',
            '/\bdéc\.?\b/iu' => 'dec',
            '/\bdec\.?\b/iu' => 'dec',
        ];

        $normalized = $dateStr;
        foreach ($replacements as $pattern => $replacement) {
            $normalized = preg_replace($pattern, $replacement, $normalized);
        }

        return $normalized;
    }

    public static function isDateGreaterThan(?string $inputDate, ?string $comparisonDate): bool
    {
        try {
            $parsedInputDate = $inputDate ? new DateTimeImmutable(self::normalizeDateString($inputDate)) : null;
            $parsedComparisonDate = $comparisonDate ? new DateTimeImmutable(self::normalizeDateString($comparisonDate)) : null;

            if (!$parsedInputDate || !$parsedComparisonDate) {
                return false;
            }

            return $parsedInputDate > $parsedComparisonDate;
        } catch (Throwable) {
            return false;
        }
    }

    public static function compareDateWithInterval(string $datetime, string $operator, string $interval): bool
    {
        $base = new DateTimeImmutable(self::normalizeDateString($datetime));
        $isNegative = str_starts_with($interval, '-');
        $intervalValue = ltrim($interval, '-');
        $dateInterval = DateInterval::createFromDateString($intervalValue);
        $modified = $isNegative ? $base->sub($dateInterval) : $base->add($dateInterval);

        return match ($operator) {
            '>' => $base > $modified,
            '<' => $base < $modified,
            default => throw new Exception("Invalid comparison operator: $operator. Use '>' or '<'."),
        };
    }

    public static function convertDateRange(?string $dateRange, $seperator = 'to', bool $includeTime = false): array
    {
        if ($dateRange === null || $dateRange === '' || $dateRange === '0') {
            return ['', ''];
        }

        $dates = explode($seperator, $dateRange ?? '');
        $dates = array_map('trim', $dates);

        $startDate = '';
        $endDate = '';

        if (!empty($dates[0])) {
            try {
                $start = new DateTimeImmutable(self::normalizeDateString($dates[0]));
                if ($includeTime) {
                    $startDate = preg_match('/\d{2}:\d{2}/', $dates[0])
                        ? $start->format('Y-m-d H:i:s')
                        : $start->setTime(0, 0, 0)->format('Y-m-d H:i:s');
                } else {
                    $startDate = $start->format('Y-m-d');
                }
            } catch (Throwable $e) {
                Pt_Commons_LoggerUtility::logError('Failed to parse start date: ' . $dates[0] . ' - ' . $e->getMessage(), [
                    'file' => $e->getFile(),
                    'line' => $e->getLine(),
                    'trace' => $e->getTraceAsString(),
                ]);
            }
        }

        if (!empty($dates[1])) {
            try {
                $end = new DateTimeImmutable(self::normalizeDateString($dates[1]));
                if ($includeTime) {
                    $endDate = preg_match('/\d{2}:\d{2}/', $dates[1])
                        ? $end->format('Y-m-d H:i:s')
                        : $end->setTime(23, 59, 59)->format('Y-m-d H:i:s');
                } else {
                    $endDate = $end->format('Y-m-d');
                }
            } catch (Throwable $e) {
                Pt_Commons_LoggerUtility::logError('Failed to parse end date: ' . $dates[1] . ' - ' . $e->getMessage(), [
                    'file' => $e->getFile(),
                    'line' => $e->getLine(),
                    'trace' => $e->getTraceAsString(),
                ]);
            }
        }

        return [$startDate, $endDate];
    }

    public static function endOfDay(?string $date): ?DateTimeImmutable
    {
        if ($date === null) {
            return null;
        }
        return (new DateTimeImmutable($date))->setTime(23, 59, 59);
    }

    // Resolve the cutoff timezone for shipment due dates.
    // Reads `cutoff_timezone` from global_config; falls back to the PHP default
    // (application.ini `timezone`). International programs can set this to
    // `Etc/GMT+12` (Anywhere on Earth) so participants in any TZ get the full day.
    private static function cutoffTimezone(): DateTimeZone
    {
        $tz = null;
        try {
            $tz = Pt_Commons_General::getConfig('cutoff_timezone');
        } catch (Throwable $e) {
            // global_config table not reachable (CLI bootstrap edge cases); fall through.
        }
        if (empty($tz)) {
            $tz = date_default_timezone_get();
        }
        try {
            return new DateTimeZone($tz);
        } catch (Throwable $e) {
            return new DateTimeZone(date_default_timezone_get());
        }
    }

    // Returns the cutoff moment for a shipment due date as an absolute instant.
    //
    // `response_deadline` is a DATETIME: its time component is the exact close
    // time (e.g. "2026-05-29 23:00:00"). A bare date with no time component
    // defaults to 23:59:59 so the whole due-date day stays open (this also covers
    // any legacy date-only value). The wall-clock value is interpreted in the
    // program's cutoff timezone (global_config.cutoff_timezone, falling back to
    // the server default), then converted to UTC for unambiguous comparison with
    // response timestamps.
    public static function shipmentCutoff(?string $dueDate): ?DateTimeImmutable
    {
        $value = trim((string) ($dueDate ?? ''));
        if (!self::isDateValid($value)) {
            return null;
        }

        // Split into date + optional time; a date-only value closes end-of-day.
        $parts = explode(' ', $value, 2);
        $dateOnly = $parts[0];
        $time = (isset($parts[1]) && trim($parts[1]) !== '') ? trim($parts[1]) : '23:59:59';

        $tz = self::cutoffTimezone();
        try {
            return (new DateTimeImmutable($dateOnly . ' ' . $time, $tz))->setTimezone(new DateTimeZone('UTC'));
        } catch (Throwable $e) {
            return null;
        }
    }

    // SQL for a shipment deadline column expressed on the application clock, so it
    // compares directly with shipment_test_report_date (written on that clock, see
    // responseInstant()). The deadline itself is a wall clock in the cutoff
    // timezone. Comparing the two raw columns treated a UTC submission as if it
    // were Anywhere on Earth time and moved the boundary by up to 12 hours.
    //
    // MySQL's CONVERT_TZ() needs time zone tables that are usually not loaded, so
    // the shift is built here instead. PHP knows every offset change of both zones,
    // so each deadline gets the shift that applied on its own date: a single
    // DATE_ADD for zones without daylight saving, a CASE over the changes otherwise.
    private static function sqlDeadlineOnAppClock(string $column = 's.response_deadline'): string
    {
        $cutoffZone = self::cutoffTimezone();
        $appZone = new DateTimeZone(date_default_timezone_get());
        if ($cutoffZone->getName() === $appZone->getName()) {
            return $column;
        }

        $from = (new DateTimeImmutable('2000-01-01 00:00:00', new DateTimeZone('UTC')))->getTimestamp();
        $to = (new DateTimeImmutable('2050-01-01 00:00:00', new DateTimeZone('UTC')))->getTimestamp();

        // Every moment either zone changes offset, as UTC timestamps.
        $changes = [];
        foreach ([$cutoffZone, $appZone] as $zone) {
            foreach (array_slice($zone->getTransitions($from, $to) ?: [], 1) as $transition) {
                $changes[] = (int) $transition['ts'];
            }
        }
        $changes = array_values(array_unique($changes));
        sort($changes);

        // Seconds to add to a cutoff wall clock to read it on the app clock, at $ts.
        $shiftAt = static function (int $ts) use ($cutoffZone, $appZone): int {
            $moment = (new DateTimeImmutable('@' . $ts));
            return $appZone->getOffset($moment) - $cutoffZone->getOffset($moment);
        };

        // [cutoff wall clock where a shift starts => shift], merged when unchanged.
        $segments = [];
        $current = $shiftAt($from);
        foreach ($changes as $ts) {
            $next = $shiftAt($ts);
            if ($next !== $current) {
                // Where the change falls on the cutoff wall clock. Around a change
                // some wall clock times are repeated (clocks go back) or skipped
                // (clocks go forward). Ask PHP how it reads a time inside that window,
                // so the SQL resolves it exactly as shipmentCutoff() does.
                $before = $cutoffZone->getOffset(new DateTimeImmutable('@' . ($ts - 1)));
                $after = $cutoffZone->getOffset(new DateTimeImmutable('@' . $ts));
                $windowStart = $ts + min($before, $after);
                $windowEnd = $ts + max($before, $after);
                $wallClock = gmdate('Y-m-d H:i:s', $windowEnd);
                if ($windowEnd > $windowStart) {
                    // The offset PHP applied is the wall clock minus the instant it
                    // produced. getOffset() would not do: for a skipped time PHP moves
                    // the clock forward and reports the new offset.
                    $insideWall = intdiv($windowStart + $windowEnd, 2);
                    $instant = (new DateTimeImmutable(gmdate('Y-m-d H:i:s', $insideWall), $cutoffZone))->getTimestamp();
                    if ($insideWall - $instant !== $before) {
                        $wallClock = gmdate('Y-m-d H:i:s', $windowStart);
                    }
                }
                $segments[] = [$wallClock, $current];
                $current = $next;
            }
        }

        $shifted = static fn (int $seconds): string => $seconds === 0
            ? $column
            : "DATE_ADD($column, INTERVAL $seconds SECOND)";

        if ($segments === []) {
            return $shifted($current);
        }

        $sql = 'CASE';
        foreach ($segments as [$until, $seconds]) {
            $sql .= " WHEN $column < '$until' THEN " . $shifted($seconds);
        }

        return $sql . ' ELSE ' . $shifted($current) . ' END';
    }

    // ---- Deadline checks -------------------------------------------------------
    // The one place that decides "has the deadline passed?" and "was this response
    // late?". The deadline is a wall clock in the cutoff timezone, a response time
    // a wall clock on the application clock; call these rather than comparing the
    // raw values or using MySQL NOW(), whose timezone is the database server's.

    // Whether a shipment's response deadline has passed. An empty or invalid
    // deadline has not passed.
    public static function deadlinePassed(?string $dueDate): bool
    {
        $cutoff = self::shipmentCutoff($dueDate);

        return $cutoff !== null && $cutoff < new DateTimeImmutable('now', new DateTimeZone('UTC'));
    }

    // Whether a response was submitted after the deadline. False when either value
    // is empty or invalid.
    public static function submittedAfterDeadline(?string $responseDate, ?string $dueDate): bool
    {
        $respondedAt = self::responseInstant($responseDate);
        $cutoff = self::shipmentCutoff($dueDate);

        return $respondedAt !== null && $cutoff !== null && $respondedAt > $cutoff;
    }

    // SQL condition: the deadline in $deadlineColumn has passed.
    public static function sqlDeadlinePassed(string $deadlineColumn = 's.response_deadline'): string
    {
        return '(' . self::sqlDeadlineOnAppClock($deadlineColumn) . " < '" . self::getCurrentDateTime() . "')";
    }

    // SQL condition: the response in $responseColumn was submitted after the
    // deadline in $deadlineColumn. NULL when the response time is NULL.
    public static function sqlSubmittedAfterDeadline(
        string $responseColumn = 'sp.shipment_test_report_date',
        string $deadlineColumn = 's.response_deadline'
    ): string {
        return "($responseColumn > " . self::sqlDeadlineOnAppClock($deadlineColumn) . ')';
    }

    // Returns the moment a participant's response was submitted, as an absolute
    // instant, so it can be compared against shipmentCutoff().
    //
    // `shipment_test_report_date` is a DATETIME and the response forms now capture
    // a time of day, because a deadline can close part-way through its own day.
    // A legacy date-only value (or one saved before the form carried a time) has
    // no time component; it defaults to 00:00:00 so such a response is read as
    // on time for the whole of that day rather than being back-dated to a moment
    // that could fall the wrong side of an afternoon cut-off.
    //
    // The wall clock is interpreted in the application timezone (application.ini
    // `timezone`), because that is the clock it was written with: the response
    // forms prefill the time with PHP date(), and every save path that fills in a
    // missing time uses getCurrentDateTime(), never MySQL now(), whose timezone
    // can differ from PHP's. It is NOT the cutoff timezone. Reading a UTC-written time as Anywhere on
    // Earth (UTC-12) moved every response 12 hours later, so a lab that submitted
    // in the last 12 hours before the deadline was marked late and excluded.
    // The result is converted to UTC so it compares directly with shipmentCutoff().
    public static function responseInstant(?string $responseDate): ?DateTimeImmutable
    {
        $value = trim((string) ($responseDate ?? ''));
        if (strncmp($value, '0000', 4) === 0 || !self::isDateValid($value)) {
            return null;
        }

        $parts = explode(' ', self::normalizeDateString($value), 2);
        $dateOnly = $parts[0];
        $time = (isset($parts[1]) && trim($parts[1]) !== '') ? trim($parts[1]) : '00:00:00';

        try {
            return (new DateTimeImmutable($dateOnly . ' ' . $time, new DateTimeZone(date_default_timezone_get())))
                ->setTimezone(new DateTimeZone('UTC'));
        } catch (Throwable $e) {
            return null;
        }
    }

    // Human-readable response date for a report, with the time of day appended only
    // when the stored value actually carries one.
    //
    // Response dates have only carried a time since the response forms started
    // capturing it; every value saved before that is date-only, stored as midnight.
    // Printing "00:00" against a decade of historical rounds would be noise (and
    // wrong - nobody submitted at midnight), so the time shows up only when it is
    // real. Pairs with responseInstant(), which does the same job for comparison.
    public static function responseDateForDisplay($responseDate, ?string $format = null): mixed
    {
        if (!self::isDateValid($responseDate)) {
            return null;
        }

        $parts = explode(' ', trim((string) $responseDate), 2);
        $hasTime = isset($parts[1]) && trim($parts[1]) !== '' && strncmp(trim($parts[1]), '00:00', 5) !== 0;

        return self::humanReadableDateFormat($responseDate, $hasTime, $format);
    }

    // Human-readable name for the timezone a response deadline is judged in, for
    // showing next to a due date so an admin in another zone knows what the clock
    // on screen means — e.g. "India Standard Time (IST, UTC+05:30)". Anywhere on
    // Earth is named as the policy it is. The full name comes from ICU (intl); when
    // that is unavailable the abbreviation and offset still carry the meaning.
    // Pass the deadline to get the name and offset that apply to that instant (so
    // DST is honoured); omit it for what is in force right now.
    public static function cutoffTimezoneLabel(?string $dueDate = null): string
    {
        $tz = self::cutoffTimezone();
        if ($tz->getName() === 'Etc/GMT+12') {
            return Pt_Commons_TranslateUtility::safeTranslate('Anywhere on Earth') . ' (UTC-12)';
        }

        $at = self::shipmentCutoff($dueDate) ?? new DateTimeImmutable('now', new DateTimeZone('UTC'));
        $local = $at->setTimezone($tz);
        $offset = 'UTC' . $local->format('P');

        // PHP gives a real abbreviation (IST, EAT, CAT) where the zone has one and
        // a bare "+07" where it does not — the offset alone already says that.
        $abbr = $local->format('T');
        $hasAbbr = (bool) preg_match('/^[A-Za-z]{2,}$/', $abbr);
        // "UTC, UTC+00:00" says the same thing twice.
        $qualifiers = $hasAbbr
            ? (($offset === 'UTC+00:00' && in_array($abbr, ['UTC', 'GMT'], true)) ? [$abbr] : [$abbr, $offset])
            : [$offset];

        $name = self::timezoneDisplayName($tz, $at);
        return $name === null
            ? implode(', ', $qualifiers)
            : $name . ' (' . implode(', ', $qualifiers) . ')';
    }

    // Names the timezone that response dates are stamped in (application.ini
    // `timezone`, UTC when unset), for export column headers. A zone with a fixed
    // offset gets its offset too ("India Standard Time, UTC+05:30"). A zone with
    // daylight saving gets the generic name only ("Eastern Time"), because one
    // offset would be wrong for half the dates in the column.
    public static function appTimezoneLabel(): string
    {
        $tz = new DateTimeZone(date_default_timezone_get());
        $now = new DateTimeImmutable('now', $tz);
        $year = (int) $now->format('Y');
        $observesDst = false;
        foreach ($tz->getTransitions(mktime(0, 0, 0, 1, 1, $year), mktime(0, 0, 0, 12, 31, $year)) as $transition) {
            if (!empty($transition['isdst'])) {
                $observesDst = true;
                break;
            }
        }

        $offset = 'UTC' . $now->format('P');
        $offset = $offset === 'UTC+00:00' ? 'UTC' : $offset;
        $name = self::timezoneDisplayName($tz, $now);
        if ($name === null) {
            return $observesDst ? $tz->getName() : $offset;
        }
        return ($observesDst || $offset === 'UTC') ? $name : $name . ', ' . $offset;
    }

    // ICU's generic long name for a zone ("India Standard Time", "Eastern Time").
    // Null when intl is missing or ICU only offers a GMT offset, which the caller
    // already shows.
    private static function timezoneDisplayName(DateTimeZone $tz, DateTimeImmutable $at): ?string
    {
        if (!class_exists('IntlTimeZone')) {
            return null;
        }
        try {
            $icu = IntlTimeZone::createTimeZone($tz->getName());
            $isDst = (bool) $at->setTimezone($tz)->format('I');
            $locale = self::displayLocale();
            $name = $icu->getDisplayName($isDst, IntlTimeZone::DISPLAY_LONG_GENERIC, $locale);
            // Zones with no generic name (UTC) come back as an offset instead; the
            // non-generic long name is a real name there ("Coordinated Universal Time",
            // "temps universel coordonné").
            if (self::isOffsetShapedName($name)) {
                $name = $icu->getDisplayName($isDst, IntlTimeZone::DISPLAY_LONG, $locale);
            }
        } catch (Throwable $e) {
            return null;
        }
        return self::isOffsetShapedName($name) ? null : $name;
    }

    // True when ICU handed back an offset rather than a name — "GMT+00:00" in
    // English, "UTC+00:00" in French, "ម៉ោង​សកល +00:00" in Khmer. Match on the
    // trailing offset, not the prefix, so this holds in every locale.
    private static function isOffsetShapedName(mixed $name): bool
    {
        if (!is_string($name) || trim($name) === '') {
            return true;
        }
        return (bool) preg_match('/[+\-\x{2212}]\s*\d{1,2}([:.]\d{2})?$/u', trim($name));
    }

    // The locale the request is being translated in (Bootstrap stores it), so the
    // zone name follows the rest of the page. Falls back to en_US off-request.
    private static function displayLocale(): string
    {
        try {
            $locale = Zend_Registry::isRegistered('Zend_Locale') ? Zend_Registry::get('Zend_Locale') : null;
        } catch (Throwable $e) {
            $locale = null;
        }
        return is_string($locale) && $locale !== '' ? $locale : 'en_US';
    }

    // Builds the DATETIME value to store in shipment.response_deadline from the
    // add/edit form. The deadline arrives from a single datetime picker as one
    // value (e.g. "29-May-2026 23:00"); when its time component is present it is
    // used verbatim, otherwise the deadline defaults to 23:59:59 (end of day). A
    // separate $timeInput is still honoured for backward compatibility. Returns
    // "Y-m-d H:i:s", or null when the date itself is empty/invalid.
    public static function shipmentDeadlineValue($dateInput, $timeInput = null): ?string
    {
        $raw = trim((string) ($dateInput ?? ''));
        $hasExplicitTime = !empty($timeInput) && preg_match('/^([01]?\d|2[0-3]):([0-5]\d)(?::([0-5]\d))?$/', trim((string) $timeInput), $m);

        // Single datetime-picker value carrying its own time — keep full date+time.
        if (!$hasExplicitTime && preg_match('/\d{1,2}:\d{2}/', $raw)) {
            return self::isoDateFormat($raw, true) ?: null;
        }

        // Otherwise: date-only, with the explicit time if supplied else end of day.
        $isoDate = self::isoDateFormat($raw);
        $time = $hasExplicitTime
            ? sprintf('%02d:%02d:%02d', (int) $m[1], (int) $m[2], isset($m[3]) ? (int) $m[3] : 0)
            : '23:59:59';
        return (empty($isoDate) || $isoDate === self::EMPTY_DATE) ? null : $isoDate . ' ' . $time;
    }

    // True if the response was submitted strictly after the shipment cutoff.
    // Missing data is treated as "not late" — callers gate the on-time path
    // separately when a response is required at all.
    public static function isResponseLate(?string $responseDate, ?string $dueDate): bool
    {
        $cutoff = self::shipmentCutoff($dueDate);
        if ($cutoff === null || empty($responseDate)) {
            return false;
        }
        $responseDateOnly = explode(' ', trim((string) $responseDate))[0];
        if ($responseDateOnly === '' || $responseDateOnly === self::EMPTY_DATE) {
            return false;
        }
        try {
            // Response date is a calendar date (no time component captured today).
            // Compare it as end-of-day in the same cutoff TZ — a response logged on
            // the due date is on-time regardless of admin TZ.
            $tz = self::cutoffTimezone();
            $response = (new DateTimeImmutable($responseDateOnly . ' 23:59:59', $tz))->setTimezone(new DateTimeZone('UTC'));
        } catch (Throwable $e) {
            return false;
        }
        return $response > $cutoff;
    }

    public static function getDateBeforeMonths(int $months): string
    {
        return (new DateTimeImmutable())->modify("-{$months} months")->format('Y-m-d');
    }

    private static function filterValidDates(array $dates): array
    {
        return array_filter($dates, fn ($date): bool => self::isDateValid($date));
    }

    public static function getLowestDate(...$dates): ?string
    {
        $validDates = self::filterValidDates($dates);
        if ($validDates === []) {
            return null;
        }

        $earliest = null;
        foreach ($validDates as $date) {
            $dt = new DateTimeImmutable(self::normalizeDateString((string) $date));
            if ($earliest === null || $dt < $earliest) {
                $earliest = $dt;
            }
        }

        return $earliest?->format('Y-m-d H:i:s');
    }

    public static function getHighestDate(...$dates): ?string
    {
        $validDates = self::filterValidDates($dates);
        if ($validDates === []) {
            return null;
        }

        $latest = null;
        foreach ($validDates as $date) {
            $dt = new DateTimeImmutable(self::normalizeDateString((string) $date));
            if ($latest === null || $dt > $latest) {
                $latest = $dt;
            }
        }

        return $latest?->format('Y-m-d H:i:s');
    }
}
