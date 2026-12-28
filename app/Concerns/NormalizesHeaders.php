<?php

declare(strict_types=1);

namespace App\Concerns;

/**
 * Shared normalization for custom response headers.
 */
trait NormalizesHeaders
{
    /**
     * Convert mixed header values into the string shape expected by the response.
     *
     * @param array<string, string|int|array<int, string>|null> $headers
     *
     * @return array<string, string|array<int, string>>
     */
    private function normalizeHeaders(array $headers): array
    {
        $normalized = [];

        foreach ($headers as $key => $value) {
            if ($value === null) {
                continue;
            }

            $normalized[$key] = is_array($value)
                ? array_values(array_map(strval(...), $value))
                : (string) $value;
        }

        return $normalized;
    }
}
