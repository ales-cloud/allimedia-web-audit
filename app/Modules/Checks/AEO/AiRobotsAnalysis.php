<?php

declare(strict_types=1);

namespace App\Modules\Checks\AEO;

use App\Modules\Crawling\Data\FetchResult;
use App\Modules\Crawling\Discovery\RobotsPolicy;

final class AiRobotsAnalysis
{
    /** @return array<string, array<string, mixed>> */
    public function extract(FetchResult $result): array
    {
        $policies = [];
        foreach (config('aeo_crawlers.agents') as $key => $agent) {
            $policies[$key] = (new RobotsPolicy())->parse($result, $agent['token']);
        }
        return $policies;
    }

    /** @param array<string, array<string, mixed>> $policies
     * @return array<string, array<string, bool|int>>
     */
    public function page(array $policies, string $url): array
    {
        $facts = [];
        foreach ($policies as $key => $policy) {
            $facts[$key] = ['observed' => in_array($policy['state'], ['available', 'unavailable'], true),
                'file_present' => $policy['state'] === 'available', 'allowed' => (new RobotsPolicy())->decide($policy, $url)['allowed']];
        }
        return $facts;
    }
}
