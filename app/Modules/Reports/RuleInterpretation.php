<?php

declare(strict_types=1);

namespace App\Modules\Reports;

use App\Modules\Checks\Shared\RuleCatalog;

final class RuleInterpretation
{
    /** @var array<string, array{explanation: string, recommendation: ?string}>|null */
    private ?array $templates = null;

    /** @return array{explanation: string, recommendation: ?string} */
    public function forRule(string $id): array
    {
        if ($this->templates === null) {
            $this->templates = [];
            foreach ((new RuleCatalog())->all() as $rule) {
                $this->templates[$rule->id()] = $rule->interpretation();
            }
        }
        return $this->templates[$id] ?? ['explanation' => 'Historická kontrola; podrobná metodika není v aktuálním katalogu.', 'recommendation' => null];
    }
}
