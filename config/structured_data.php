<?php

declare(strict_types=1);

// Redakční doporučení aplikace, nikoli povinné vlastnosti Schema.org ani pravidla Googlu.
return ['profiles' => [
    'Organization' => ['name', 'url'], 'Person' => ['name'], 'LocalBusiness' => ['name', 'address'],
    'WebSite' => ['name', 'url'], 'WebPage' => ['name', 'url'],
    'Article' => ['headline', 'author', 'datePublished'], 'BlogPosting' => ['headline', 'author', 'datePublished'],
    'Product' => ['name'], 'Offer' => ['price', 'priceCurrency'], 'Service' => ['name', 'provider'],
    'BreadcrumbList' => ['itemListElement'], 'FAQPage' => ['mainEntity'],
]];
