<?php

declare(strict_types=1);

return [
    'version' => '2026-10-09.1',
    'verified_at' => '2026-10-09',
    'agents' => [
        'gptbot' => ['token' => 'GPTBot', 'purpose' => 'training', 'http_crawler' => true, 'meaning' => 'Pravidla se týkají sběru podkladů pro trénování, nikoli vyhledávání.', 'source' => 'https://developers.openai.com/api/docs/bots'],
        'oai_searchbot' => ['token' => 'OAI-SearchBot', 'purpose' => 'search', 'http_crawler' => true, 'meaning' => 'Pravidla řídí automatické vyhledávací procházení pro ChatGPT.', 'source' => 'https://developers.openai.com/api/docs/bots'],
        'chatgpt_user' => ['token' => 'ChatGPT-User', 'purpose' => 'user', 'http_crawler' => true, 'meaning' => 'Přístup iniciuje uživatel; podle OpenAI se robots.txt nemusí uplatnit. Jde jen o deklarovanou politiku.', 'source' => 'https://developers.openai.com/api/docs/bots'],
        'claudebot' => ['token' => 'ClaudeBot', 'purpose' => 'training', 'http_crawler' => true, 'meaning' => 'Pravidla vyjadřují volbu pro sběr trénovacích dat Anthropic.', 'source' => 'https://support.claude.com/en/articles/8896518-does-anthropic-crawl-data-from-the-web-and-how-can-site-owners-block-the-crawler'],
        'claude_searchbot' => ['token' => 'Claude-SearchBot', 'purpose' => 'search', 'http_crawler' => true, 'meaning' => 'Pravidla se týkají vyhledávacího procházení Anthropic.', 'source' => 'https://support.claude.com/en/articles/8896518-does-anthropic-crawl-data-from-the-web-and-how-can-site-owners-block-the-crawler'],
        'claude_user' => ['token' => 'Claude-User', 'purpose' => 'user', 'http_crawler' => true, 'meaning' => 'Pravidla se týkají načítání obsahu na požadavek uživatele Claude.', 'source' => 'https://support.claude.com/en/articles/8896518-does-anthropic-crawl-data-from-the-web-and-how-can-site-owners-block-the-crawler'],
        'perplexitybot' => ['token' => 'PerplexityBot', 'purpose' => 'search', 'http_crawler' => true, 'meaning' => 'Pravidla se týkají vyhledávací indexace Perplexity, nikoli trénování základních modelů.', 'source' => 'https://docs.perplexity.ai/docs/resources/perplexity-crawlers'],
        'googlebot' => ['token' => 'Googlebot', 'purpose' => 'search', 'http_crawler' => true, 'meaning' => 'Pravidla se týkají procházení pro Google Search, nikoli záruky indexace.', 'source' => 'https://developers.google.com/crawling/docs/crawlers-fetchers/google-common-crawlers'],
        'bingbot' => ['token' => 'Bingbot', 'purpose' => 'search', 'http_crawler' => true, 'meaning' => 'Pravidla se týkají procházení vyhledávače Bing, nikoli záruky indexace.', 'source' => 'https://www.bing.com/webmasters/help/which-crawlers-does-bing-use-8c184ec0'],
        'google_extended' => ['token' => 'Google-Extended', 'purpose' => 'training_grounding', 'http_crawler' => false, 'meaning' => 'Řídicí token pro trénování a vybrané grounding použití Gemini; nemá vlastní HTTP user-agent a neřídí Google Search.', 'source' => 'https://developers.google.com/crawling/docs/crawlers-fetchers/google-common-crawlers'],
    ],
];
