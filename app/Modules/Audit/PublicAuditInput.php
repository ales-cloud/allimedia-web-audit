<?php

declare(strict_types=1);

namespace App\Modules\Audit;

use Illuminate\Validation\Rule;

final class PublicAuditInput
{
    public const CATEGORIES = ['required', 'array', 'list', 'min:1', 'max:2'];

    /**
     * @param list<string> $available
     * @return list<string|\Illuminate\Validation\Rules\In>
     */
    public static function items(array $available): array
    {
        return ['bail', 'required', 'string', 'distinct:strict', Rule::in($available)];
    }
}
