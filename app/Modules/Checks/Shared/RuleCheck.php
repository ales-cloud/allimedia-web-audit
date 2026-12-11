<?php

declare(strict_types=1);

namespace App\Modules\Checks\Shared;

use App\Modules\Audit\Contracts\AuditCheck;
use App\Modules\Audit\Data\CheckResult;
use App\Modules\Audit\Data\PageSnapshot;
use App\Modules\Audit\Enums\AuditCategory;
use App\Modules\Audit\Enums\CheckStatus;
use App\Modules\Audit\Enums\Severity;
use Closure;

final class RuleCheck implements AuditCheck
{
    /** @param Closure(PageSnapshot, array<string, mixed>): array{CheckStatus, Severity, array<string, mixed>} $evaluate */
    public function __construct(private string $key, public string $name, private AuditCategory $category, private string $explanation, private ?string $recommendation, private Closure $evaluate, private HtmlFacts $facts)
    {
    }

    public function id(): string
    {
        return $this->key;
    }

    /** @return array{explanation: string, recommendation: ?string} */
    public function interpretation(): array
    {
        return ['explanation' => $this->explanation, 'recommendation' => $this->recommendation];
    }

    public function category(): AuditCategory
    {
        return $this->category;
    }

    public function group(): \App\Modules\Audit\Enums\CheckGroup
    {
        return match (explode('.', $this->key)[0]) {
            'security' => \App\Modules\Audit\Enums\CheckGroup::Security,
            'structured' => \App\Modules\Audit\Enums\CheckGroup::StructuredData,
            'aeo' => \App\Modules\Audit\Enums\CheckGroup::AEO,
            default => $this->category === AuditCategory::SEO ? \App\Modules\Audit\Enums\CheckGroup::SEO : \App\Modules\Audit\Enums\CheckGroup::Technical,
        };
    }

    public function evaluate(PageSnapshot $page): CheckResult
    {
        [$status, $severity, $evidence] = ($this->evaluate)($page, $this->facts->get($page));
        if (in_array($this->category, [AuditCategory::SEO, AuditCategory::AEO], true) && $page->httpStatus >= 400) {
            $status = CheckStatus::NotApplicable;
        }
        $confidence = in_array($status, [CheckStatus::Unavailable, CheckStatus::NotApplicable], true) ? null : ($evidence['heuristic'] ?? false ? 0.65 : 1.0);
        return new CheckResult($this->key, $this->category, $status, $severity, $page->url, $confidence, $evidence, $this->explanation, in_array($status, [CheckStatus::Warning, CheckStatus::Fail], true) ? $this->recommendation : null, config('audit_pipeline.rules_version'), $this->name);
    }
}
