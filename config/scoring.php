<?php

declare(strict_types=1);

return [
    'version' => '8.0.0',
    'minimum_coverage' => 600,
    'minimum_rules' => 4,
    'minimum_confidence' => 900,
    'severity' => ['critical' => 1000, 'high' => 800, 'medium' => 500, 'low' => 200, 'informational' => 0],
    'status' => ['pass' => 0, 'warning' => 500, 'fail' => 1000, 'info' => 0],
    'families' => [
        'technical' => [
            'availability' => ['technical.http_status' => 10, 'links.target_status' => 8, 'links.known_broken' => 8],
            'transport' => ['technical.https' => 8, 'transport.tls' => 8],
            'redirects' => ['technical.redirect_chain' => 2, 'links.chains' => 2],
            'document' => ['http.content_type' => 3],
            'resources' => ['images.broken' => 4],
        ],
        'seo' => [
            'title' => ['seo.title' => 8, 'metadata.title_duplicates' => 6],
            'heading' => ['seo.h1' => 4],
            'canonical' => ['technical.canonical' => 4],
            'language' => ['seo.language' => 2],
            'availability' => ['links.target_status' => 8, 'links.known_broken' => 8],
            'resources' => ['images.broken' => 3],
            'schema' => ['structured.jsonld_syntax' => 3, 'structured.ids' => 2, 'structured.references' => 2, 'structured.same_as' => 2, 'structured.urls' => 2],
            'indexability' => ['seo.indexability' => 6],
        ],
        'aeo' => [
            'indexability' => ['seo.indexability' => 8],
            'language' => ['seo.language' => 3],
            'canonical' => ['technical.canonical' => 3],
            'schema' => ['structured.jsonld_syntax' => 6, 'structured.ids' => 4, 'structured.references' => 4, 'structured.same_as' => 3, 'structured.urls' => 3, 'structured.html_consistency' => 3],
        ],
    ],
    'positive_info' => [
        'links.target_status' => ['count' => 0, 'unverified_targets' => 0],
        'links.known_broken' => ['known_broken_links' => 0, 'unverified_targets' => 0],
        'links.chains' => ['count' => 0, 'unverified_targets' => 0],
        'images.broken' => ['count' => 0, 'unverified_targets' => 0],
        'metadata.title_duplicates' => ['count' => 0],
        'seo.indexability' => ['noindex' => false],
        'structured.jsonld_syntax' => ['invalid' => 0, 'limited' => false],
        'structured.ids' => ['invalid_ids' => 0, 'limited' => false],
        'structured.references' => ['invalid_references' => 0, 'limited' => false],
        'structured.same_as' => ['invalid_same_as' => 0, 'limited' => false],
        'structured.urls' => ['invalid_urls' => 0, 'limited' => false],
        'structured.html_consistency' => ['html_conflicts' => 0, 'limited' => false],
    ],
];
