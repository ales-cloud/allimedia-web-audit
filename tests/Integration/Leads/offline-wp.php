<?php

declare(strict_types=1);
/** Pouze izolovaný test: WordPress update služby mají lokální prázdné fixtures. */
defined('ABSPATH') || exit;
if (wp_get_environment_type() !== 'local' || DB_NAME !== 'leads_fixture') {
    return;
}
add_filter('pre_http_request', static function ($response, $args, $url) {
    if (wp_parse_url($url, PHP_URL_HOST) === 'api.wordpress.org') {
        $body = str_contains((string) wp_parse_url($url, PHP_URL_PATH), 'browse-happy')
            ? 'false' : '{"offers":[],"plugins":{},"themes":{},"no_update":{},"translations":[]}';
        return ['headers' => [], 'body' => $body,
            'response' => ['code' => 200, 'message' => 'Lokální fixture'], 'cookies' => []];
    }
    return new WP_Error('phase9_offline_http', 'Test nepovoluje externí WordPress HTTP volání.');
}, 10, 3);
