<?php

declare(strict_types=1);

namespace App\Modules\Audit;

use App\Modules\Checks\Shared\RuleCatalog;
use App\Modules\Checks\Shared\RuleCheck;

final class PackageCatalog
{
    /** @return list<string> */
    public function forRule(RuleCheck $rule): array
    {
        $packages = [$rule->category()->value];
        foreach (config('audit_packages.additional', []) as $package => $patterns) {
            foreach ($patterns as $pattern) {
                if ($pattern === $rule->id() || (str_ends_with($pattern, '*') && str_starts_with($rule->id(), substr($pattern, 0, -1)))) {
                    $packages[] = $package;
                }
            }
        }
        return array_values(array_unique($packages));
    }

    /** @param list<string> $packages
     * @return list<RuleCheck>
     */
    public function rules(array $packages): array
    {
        return array_values(array_filter((new RuleCatalog())->all(), fn (RuleCheck $rule): bool => array_intersect($packages, $this->forRule($rule)) !== []));
    }

    /** @param list<string> $packages
     * @return list<string>
     */
    public function ids(array $packages): array
    {
        return array_map(static fn (RuleCheck $rule): string => $rule->id(), $this->rules($packages));
    }
}
