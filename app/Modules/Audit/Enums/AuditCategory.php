<?php

declare(strict_types=1);

namespace App\Modules\Audit\Enums;

enum AuditCategory: string
{
    case Technical = 'technical';
    case SEO = 'seo';
    case AEO = 'aeo';

    public function label(): string
    {
        return match ($this) {
            self::Technical => 'Zdraví webu',
            self::SEO => 'SEO',
            self::AEO => 'AEO / GEO / LLMO',
        };
    }
}
