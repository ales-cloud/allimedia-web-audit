<?php

declare(strict_types=1);

namespace App\Modules\Audit\Enums;

enum CheckGroup: string
{
    case Technical = 'technical';
    case Security = 'security';
    case SEO = 'seo';
    case AEO = 'aeo';
    case StructuredData = 'structured_data';
}
