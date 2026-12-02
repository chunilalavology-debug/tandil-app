<?php

namespace App\Support;

final class SupervisorReportRecommendations
{
    /** Labels shown on the Supervisor Report mobile screen (Select Recommendations). */
    public const OPTIONS = [
        'Needs Fertilizer',
        'Needs Vitamins',
        'Needs Watering',
        'Needs New Soil',
        'Needs Pruning',
    ];

    /**
     * @return list<array{value: string, label: string}>
     */
    public static function optionsForApi(): array
    {
        return array_map(
            fn (string $label) => ['value' => $label, 'label' => $label],
            self::OPTIONS
        );
    }

    /**
     * @param  list<mixed>|null  $raw
     * @return list<string>
     */
    public static function normalizeSelected(?array $raw): array
    {
        if ($raw === null) {
            return [];
        }

        return array_values(array_filter(array_map(
            fn ($v) => is_string($v) ? trim($v) : '',
            $raw
        ), fn ($v) => $v !== ''));
    }
}