<?php

declare(strict_types=1);

/** Izolovaný WordPress: žádný Laravel endpoint, pošta jen lokální Mailpit. */
defined('ABSPATH') || exit;
if (wp_get_environment_type() !== 'local' || DB_NAME !== 'manual_fixture') {
    return;
}
add_filter('pre_http_request', static function ($response, $args, $url) {
    if (wp_parse_url($url, PHP_URL_HOST) === 'wordpress') {
        return new WP_Error('manual_offline_loopback', 'Instalační loopback je v testu vypnutý.');
    }
    if (wp_parse_url($url, PHP_URL_HOST) === 'api.wordpress.org') {
        $body = str_contains($url, 'browse-happy') ? 'false' : '{"offers":[],"plugins":{},"themes":{},"no_update":{},"translations":[]}';
        return ['headers' => [], 'body' => $body, 'response' => ['code' => 200, 'message' => 'Lokální fixture'], 'cookies' => []];
    }
    throw new RuntimeException('Test ručního režimu nesmí otevírat HTTP spojení.');
}, 10, 3);
add_action('phpmailer_init', static function ($mail): void {
    $mail->isSMTP();
    $mail->Host = 'mailpit';
    $mail->Port = 1025;
    $mail->SMTPAuth = false;
    $mail->SMTPAutoTLS = false;
    $mail->From = 'audit@example.test';
});
add_filter('wp_mail_from', static fn (): string => 'audit@example.test');
