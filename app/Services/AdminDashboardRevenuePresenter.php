<?php

namespace App\Services;

/** Owner-facing projection only. The shared report service remains authoritative. */
class AdminDashboardRevenuePresenter
{
    public function present(array $analytics): array
    {
        $groups = [
            'medicine' => ['key' => 'medicine', 'name' => 'Obat', 'amount' => 0, 'color' => '#1d4ed8'],
            'services' => ['key' => 'services', 'name' => 'Layanan Medis', 'amount' => 0, 'color' => '#0f766e'],
            'other' => ['key' => 'other', 'name' => 'Lainnya', 'amount' => 0, 'color' => '#64748b'],
        ];
        foreach ($analytics['categories'] as $category) {
            // Use booked revenue, never infer a clinical parent from a fee/material.
            $key = match ((string) $category['code']) {
                '411' => 'medicine',
                '412', '413', '418' => 'services',
                default => 'other',
            };
            $groups[$key]['amount'] += $category['amount'];
        }

        $trend = [];
        foreach ($analytics['dates'] as $index => $date) {
            // The existing series includes signed discounts exactly once and excludes honor liabilities.
            $amount = array_sum(array_map(fn ($series) => $series['values'][$index], $analytics['series']));
            $trend[] = ['date' => $date, 'amount' => $amount];
        }

        return [
            'trend' => $trend,
            'categories' => array_values(array_filter($groups, fn ($group) => $group['amount'] !== 0)),
            'total' => $analytics['net'],
            // No evidence links a global discount to a particular business category.
            'adjustment' => -$analytics['discount'],
            'incomplete' => $analytics['coverage']['flagged_count'] > 0,
        ];
    }
}
