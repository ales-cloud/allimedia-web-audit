<?php

declare(strict_types=1);

namespace App\Modules\Reports\AI;

final class PromptCatalog
{
    /** @return array{version: string, instructions: string, label: string, packages: list<string>} */
    public function get(string $template): array
    {
        $definition = config('ai_prompts.templates.'.$template);
        if (!is_array($definition)) {
            throw new \InvalidArgumentException('Neznámá šablona promptu.');
        }
        return ['version' => config('ai_prompts.version'), 'instructions' => config('ai_prompts.system').' '.$definition['instruction'],
            'label' => $definition['label'], 'packages' => $definition['packages']];
    }
}
