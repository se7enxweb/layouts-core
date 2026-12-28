<?php

declare(strict_types=1);

namespace Netgen\Layouts\Persistence\Exponential;

use DateTimeImmutable;
use Exception;

use function array_map;
use function array_values;
use function checkdate;
use function in_array;
use function is_array;
use function is_numeric;
use function is_scalar;
use function json_decode;
use function mb_ltrim;
use function mb_trim;
use function preg_match;
use function sprintf;
use function str_contains;
use function str_starts_with;

/**
 * Matches the targets of Exponential Layouts rules and converts the values of targets and conditions to the format
 * used by the platform.
 *
 * @internal
 */
final class RuleMatcher
{
    /**
     * Returns if the target matches the value which the platform found for the request.
     */
    public function matches(string $type, string $value, mixed $requestValue): bool
    {
        switch ($type) {
            case 'node':
                return is_numeric($value) && is_numeric($requestValue) && (int) $value === (int) $requestValue;

            case 'subtree':
                return is_numeric($value) && in_array((int) $value, array_map('intval', (array) $requestValue), true);
        }

        if ($value === '' || !is_scalar($requestValue)) {
            return false;
        }

        $path = '/' . mb_ltrim((string) $requestValue, '/');

        switch ($type) {
            case 'path':
                return $path === $this->normalizePath($value);

            case 'path_prefix':
            case 'path_info_prefix':
                return str_starts_with($path, $this->normalizePath($value));

            case 'path_regex':
                return $this->matchesExpression($value, mb_ltrim($path, '/'));
        }

        return false;
    }

    public function normalizeTargetValue(string $type, string $value): int|string
    {
        if (in_array($type, ['node', 'subtree'], true) && is_numeric($value)) {
            return (int) $value;
        }

        return in_array($type, ['path', 'path_prefix', 'path_info_prefix'], true) ? $this->normalizePath($value) : $value;
    }

    public function normalizeConditionValue(string $type, string $value): mixed
    {
        $decodedValue = json_decode($value, true);

        switch ($type) {
            case 'siteaccess':
            case 'class':
            case 'content_type':
            case 'ibexa_content_type':
                return is_array($decodedValue) ? array_map('strval', array_values($decodedValue)) : [$value];

            case 'query_parameter':
            case 'route_parameter':
                $parameter = is_array($decodedValue) ? $decodedValue : ['parameter_name' => $value];

                return [
                    'parameter_name' => mb_trim((string) ($parameter['parameter_name'] ?? '')),
                    'parameter_values' => array_map(
                        static fn ($parameterValue): string => mb_trim((string) $parameterValue),
                        array_values((array) ($parameter['parameter_values'] ?? [])),
                    ),
                ];

            case 'time':
                return is_array($decodedValue) ?
                    [
                        'from' => $this->normalizeTime($decodedValue['from'] ?? null),
                        'to' => $this->normalizeTime($decodedValue['to'] ?? null),
                    ] :
                    null;
        }

        return $decodedValue ?? $value;
    }

    private function normalizePath(string $path): string
    {
        $path = mb_ltrim($path, '/');

        return $path === 'home' ? '/' : '/' . $path;
    }

    /**
     * Expressions are stored without delimiters. An invalid one matches nothing.
     */
    private function matchesExpression(string $expression, string $path): bool
    {
        foreach (['#', '~', '%', '@', '!', ';', '`'] as $delimiter) {
            if (!str_contains($expression, $delimiter)) {
                return @preg_match($delimiter . $expression . $delimiter, $path) === 1;
            }
        }

        return false;
    }

    /**
     * Converts the time stored as a text or as an array of its parts, in the time zone of the site.
     *
     * @return array{datetime: string, timezone: string}|null
     */
    private function normalizeTime(mixed $time): ?array
    {
        if (is_array($time)) {
            [$year, $month, $day] = [(int) ($time['year'] ?? 0), (int) ($time['month'] ?? 0), (int) ($time['day'] ?? 0)];
            if (!checkdate($month, $day, $year)) {
                return null;
            }

            $time = sprintf(
                '%04d-%02d-%02d %02d:%02d:%02d',
                $year,
                $month,
                $day,
                (int) ($time['hour'] ?? 0),
                (int) ($time['minute'] ?? 0),
                (int) ($time['second'] ?? 0),
            );
        }

        if (!is_scalar($time) || mb_trim((string) $time) === '') {
            return null;
        }

        try {
            $dateTime = new DateTimeImmutable((string) $time);
        } catch (Exception) {
            return null;
        }

        return [
            'datetime' => $dateTime->format('Y-m-d H:i:s'),
            'timezone' => $dateTime->getTimezone()->getName(),
        ];
    }
}
