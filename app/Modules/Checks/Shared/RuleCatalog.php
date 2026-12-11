<?php

declare(strict_types=1);

namespace App\Modules\Checks\Shared;

use App\Modules\Checks\SEO\SeoChecks;
use App\Modules\Checks\SEO\ExtendedSeoChecks;
use App\Modules\Audit\Enums\AuditCategory;
use App\Modules\Audit\Enums\CheckStatus;
use App\Modules\Audit\Enums\Severity;
use App\Modules\Audit\Data\PageSnapshot;
use App\Modules\Checks\Technical\TechnicalChecks;

final class RuleCatalog
{
    /** @return list<RuleCheck> */
    public function all(): array
    {
        $facts = new HtmlFacts();
        return [...(new TechnicalChecks())->all($facts), ...(new SeoChecks())->all($facts), ...(new ExtendedSeoChecks())->all($facts), ...(new RelationshipChecks())->all($facts), ...(new \App\Modules\Checks\Technical\InfrastructureChecks())->all($facts), ...(new \App\Modules\Checks\SEO\AdditionalSeoChecks())->all($facts), ...(new \App\Modules\Checks\SEO\StructuredChecks())->all($facts),
            new RuleCheck(
                'technical.technologies',
                'Pasivně zjištěné technologie',
                AuditCategory::Technical,
                'Veřejné signatury HTML a hlaviček, nikoli důkaz provozní konfigurace či zranitelnosti. Obecné PHP neprokazuje framework.',
                null,
                static fn (PageSnapshot $p, array $f): array => [count($f['technologies']) > 0 ? CheckStatus::Info : CheckStatus::Unavailable, Severity::Informational, ['count' => count($f['technologies'])]],
                $facts
            ), ...(new \App\Modules\Checks\AEO\AeoChecks())->all($facts), ...(new \App\Modules\Checks\Technical\BrowserChecks())->all($facts)];
    }
}
