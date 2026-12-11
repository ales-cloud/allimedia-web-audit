<?php

declare(strict_types=1);

namespace App\Modules\Audit;

use App\Modules\Checks\Shared\RuleCatalog;

final class CategoryRegistry
{
    /** @return array<string, array{label: string, description: string, icon: string, available: bool, count: int}> */
    public function all(): array
    {
        $counts = [];
        foreach ((new RuleCatalog())->all() as $rule) {
            foreach ((new PackageCatalog())->forRule($rule) as $key) {
                $counts[$key] = ($counts[$key] ?? 0) + 1;
            }
        }
        $areas = config('public_reports.categories');
        foreach ($areas as $key => &$area) {
            $area['count'] = $counts[$key] ?? 0;
            $area['available'] = $area['available'] && $area['count'] > 0;
        }
        return $areas;
    }

    /** @return list<string> */
    public function available(): array
    {
        return array_keys(array_filter($this->all(), static fn (array $area): bool => $area['available']));
    }
}
