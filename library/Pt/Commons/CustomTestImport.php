<?php

/**
 * Reads and checks a custom test export file before it is imported or shown.
 *
 * Both custom test import pages use it: the one that imports a whole file and
 * the one that shows a file's first test in the edit form. A file is refused
 * when it is too large, is not JSON, is not an ePT custom test export, or has
 * more tests, result rows or test names than a real export does. The limits
 * keep the decoded file and the form built from it well inside the smallest
 * memory_limit the server scripts set, 256M.
 *
 * Usage:
 *
 *   $payload = Pt_Commons_CustomTestImport::read($tmpFile, $error);
 *   if ($payload === null) { ...show the translated $error... }
 *   $view->result = Pt_Commons_CustomTestImport::formData($payload);
 */
final class Pt_Commons_CustomTestImport
{
    /** An export holds test settings only, a few KB. Decoding takes up to sixty times the size. */
    public const MAX_BYTES = 1024 * 1024;

    /** Tests in one file. */
    public const MAX_TESTS = 200;

    /** Result rows in one test. */
    public const MAX_RESULTS = 500;

    /** Test names (sub_scheme) in one test. The edit form draws a table for each. */
    public const MAX_TEST_NAMES = 20;

    public const ERROR_TOO_LARGE = 'The selected file is too large to be a custom test export.';
    public const ERROR_NOT_JSON = 'The selected file is not valid JSON.';
    public const ERROR_NOT_EXPORT = 'The selected file is not a custom test export.';
    public const ERROR_TOO_MANY = 'The selected file has more tests or results than a custom test export can have.';

    /** The fields of one result row, as exportGenericTests() writes them. */
    private const RESULT_FIELDS = [
        'scheme_sub_group',
        'sub_scheme',
        'result_type',
        'response',
        'result_code',
        'display_context',
        'high_range',
        'threshold_range',
        'low_range',
        'sd_scaling_factor',
        'uncertainy_scaling_factor',
        'uncertainy_threshold',
        'minimum_number_of_responses',
        'sort_order',
    ];

    /**
     * The decoded export in $file, or null with $error set to one of the
     * ERROR_ messages, untranslated. The size is checked before the file is read.
     */
    public static function read(string $file, ?string &$error = null): ?array
    {
        $error = null;
        $size = @filesize($file);
        if ($size === false || $size > self::MAX_BYTES) {
            $error = self::ERROR_TOO_LARGE;
            return null;
        }

        $payload = json_decode((string) file_get_contents($file), true);
        if (json_last_error() !== JSON_ERROR_NONE || !is_array($payload)) {
            $error = self::ERROR_NOT_JSON;
            return null;
        }

        $error = self::problem($payload);
        return $error === null ? $payload : null;
    }

    /** Why $payload is not an export that can be imported or shown, or null when it is. */
    public static function problem(array $payload): ?string
    {
        if (($payload['format'] ?? null) !== 'ept-custom-test'
            || !is_array($payload['tests'] ?? null)
            || $payload['tests'] === []
            || !array_is_list($payload['tests'])) {
            return self::ERROR_NOT_EXPORT;
        }
        if (count($payload['tests']) > self::MAX_TESTS) {
            return self::ERROR_TOO_MANY;
        }

        foreach ($payload['tests'] as $test) {
            $problem = self::testProblem($test);
            if ($problem !== null) {
                return $problem;
            }
        }
        return null;
    }

    /**
     * The first test of a checked export, in the shape the edit form uses:
     * schemeResult mirrors a scheme_list row and possibleResult its
     * r_possibleresult rows.
     */
    public static function formData(array $payload): array
    {
        $test = $payload['tests'][0];
        return [
            'schemeResult' => [
                'scheme_id'        => $test['scheme']['scheme_id'],
                'scheme_name'      => $test['scheme']['scheme_name'],
                'status'           => $test['scheme']['status'] ?? null,
                'user_test_config' => json_encode($test['scheme']['user_test_config'] ?? null),
            ],
            'possibleResult' => $test['possibleResults'] ?? [],
        ];
    }

    private static function testProblem(mixed $test): ?string
    {
        if (!is_array($test) || !is_array($test['scheme'] ?? null)) {
            return self::ERROR_NOT_EXPORT;
        }

        $scheme = $test['scheme'];
        foreach (['scheme_id', 'scheme_name'] as $field) {
            if (!is_scalar($scheme[$field] ?? null) || trim((string) $scheme[$field]) === '') {
                return self::ERROR_NOT_EXPORT;
            }
        }
        foreach (['test_format', 'status'] as $field) {
            if (!self::isScalarOrNull($scheme[$field] ?? null)) {
                return self::ERROR_NOT_EXPORT;
            }
        }
        if (!self::isArrayOrNull($scheme['user_test_config'] ?? null) || !self::isArrayOrNull($test['config'] ?? null)) {
            return self::ERROR_NOT_EXPORT;
        }
        // The edit form shows each setting in a field, so each is one value.
        // config is stored as it is and not shown, so only its container is checked.
        foreach (($scheme['user_test_config'] ?? []) as $setting) {
            if (!self::isScalarOrNull($setting)) {
                return self::ERROR_NOT_EXPORT;
            }
        }

        $kits = $test['recommendedTestkits'] ?? [];
        if (!is_array($kits) || !array_is_list($kits)) {
            return self::ERROR_NOT_EXPORT;
        }
        foreach ($kits as $kit) {
            if (!is_scalar($kit)) {
                return self::ERROR_NOT_EXPORT;
            }
        }

        $results = $test['possibleResults'] ?? [];
        if (!is_array($results) || !array_is_list($results)) {
            return self::ERROR_NOT_EXPORT;
        }
        if (count($results) > self::MAX_RESULTS) {
            return self::ERROR_TOO_MANY;
        }

        $names = [];
        foreach ($results as $row) {
            if (!is_array($row)) {
                return self::ERROR_NOT_EXPORT;
            }
            foreach (self::RESULT_FIELDS as $field) {
                if (!self::isScalarOrNull($row[$field] ?? null)) {
                    return self::ERROR_NOT_EXPORT;
                }
            }
            // The edit form groups rows by these two and sorts them by sort_order.
            foreach (['sub_scheme', 'scheme_sub_group'] as $field) {
                $value = $row[$field] ?? null;
                if ($value !== null && !is_string($value) && !is_int($value)) {
                    return self::ERROR_NOT_EXPORT;
                }
            }
            $order = $row['sort_order'] ?? null;
            if ($order !== null && !is_int($order) && !is_float($order) && !(is_string($order) && is_numeric($order))) {
                return self::ERROR_NOT_EXPORT;
            }
            $names[(string) ($row['sub_scheme'] ?? '')] = true;
        }
        if (count($names) > self::MAX_TEST_NAMES) {
            return self::ERROR_TOO_MANY;
        }
        return null;
    }

    private static function isScalarOrNull(mixed $value): bool
    {
        return $value === null || is_scalar($value);
    }

    private static function isArrayOrNull(mixed $value): bool
    {
        return $value === null || is_array($value);
    }
}
