<?php

declare(strict_types=1);
/** Skutečné lokální WordPress testy nad vlastní databází Docker projektu. */
use Allimedia\Leads\Admin;
use Allimedia\Leads\Plugin;
use Allimedia\Leads\Privacy;
use Allimedia\Leads\Repository;
use Allimedia\Leads\Sync;
use Allimedia\Leads\Transport;
use Allimedia\Leads\Workflow;

if (wp_get_environment_type() !== 'local' || DB_NAME !== 'leads_fixture') {
    throw new RuntimeException('Nepovolená testovací databáze.');
}
global $wpdb;
$mode = $args[0] ?? 'setup';
$data = json_decode(file_get_contents('/tests/credentials.json'), true);
$id = $data['lead'];
$count = 0;
$check = static function (bool $ok, string $label) use (&$count): void {
    if (!$ok) {
        throw new RuntimeException('FAIL: '.$label);
    }
    echo 'PASS: '.$label."\n";
    $count++;
};
$owner = get_user_by('login', 'phase9');
wp_set_current_user($owner->ID);
if ($mode === 'setup') {
    update_option('allimedia_leads_options', ['mode' => 'automated', 'enabled' => false, 'interval_hours' => 1]);
    foreach (Plugin::CAPS as $cap) {
        $check(get_role('administrator')->has_cap($cap) && current_user_can($cap), 'Automatický přístup administrátora '.$cap);
    }
    $check(is_wp_error(Transport::endpoint()) === false, 'Pevný testovací HTTPS endpoint');
} elseif ($mode === 'verify') {
    $row = $wpdb->get_row($wpdb->prepare('SELECT * FROM '.Repository::table().' WHERE id = %s', $id));
    $check($row !== null && $row->email === 'pilot@example.test', 'Skutečný podepsaný HTTPS pull z Laravelu');
    $check(true === Workflow::save($id, ['notes' => '<script>alert(1)</script> Poznámka', 'status' => 'negotiation', 'next_contact' => gmdate('Y-m-d', time() + DAY_IN_SECONDS)]), 'Lokální obchodní metadata');
    $check($wpdb->get_var($wpdb->prepare('SELECT COUNT(*) FROM '.Repository::table('history').' WHERE lead_id = %s', $id)) === '1', 'Auditovatelná historie');
    $owner->add_cap('allimedia_leads_notes', false);
    wp_set_current_user(0);
    wp_set_current_user($owner->ID);
    $check(is_wp_error(Workflow::save($id, ['notes' => 'Zakázaná změna'])), 'Oddělená capability poznámek');
    $owner->add_cap('allimedia_leads_notes');
    wp_set_current_user(0);
    wp_set_current_user($owner->ID);
} elseif ($mode === 'preserved') {
    $row = $wpdb->get_row($wpdb->prepare('SELECT * FROM '.Repository::table().' WHERE id = %s', $id));
    $check($row->status === 'negotiation' && str_contains($row->notes, 'Poznámka') && !str_contains($row->notes, '<script>'), 'Pull zachoval stav a poznámky bez HTML');
    $check($wpdb->get_var('SELECT COUNT(*) FROM '.Repository::table()) === '1', 'Duplicitní pull bez duplicit kontaktů');
    $check(true === Workflow::save($id, ['status' => 'do_not_contact']), 'Neoslovovat lze bezpečně nastavit');
    $check(is_wp_error(Workflow::save($id, ['status' => 'new'])), 'Neoslovovat má přednost před běžnou změnou');
    $check(true === Workflow::save($id, ['status' => 'negotiation', 'restore_contact' => '1']), 'Obnovení vyžaduje explicitní potvrzení a capability');
    $check(is_wp_error(Workflow::save($id, ['next_contact' => '2026-02-31'])), 'Neplatný kalendářní den se odmítne');
    $last = Repository::state()->last_success;
    $wpdb->update(Repository::table('state'), ['last_success' => gmdate('Y-m-d H:i:s', time() - 2 * DAY_IN_SECONDS)], ['id' => 1]);
    $check(is_wp_error(Workflow::save($id, ['status' => 'new'])), 'Zastaralý souhlas nelze obejít přímým zápisem');
    $wpdb->update(Repository::table('state'), ['last_success' => $last], ['id' => 1]);
    $source = json_decode($row->source, true);
    $source['audit']['issues'] = [['rule' => 'seo.title', 'severity' => 'high', 'secret' => 'nedovolené']];
    $state = Repository::state();
    $check(is_wp_error(Sync::apply(['schema' => '1.0.0', 'generation' => $state->generation, 'cursor' => (int) $state->cursor + 1,
        'has_more' => false, 'events' => [['id' => $id, 'revision' => (int) $state->cursor + 1, 'type' => 'lead.snapshot', 'data' => $source]]])), 'Vnořený whitelist odmítne nepovolené důkazy');
    $check(Repository::state()->cursor === $state->cursor, 'Odmítnutí vnořených dat neposunulo kurzor');
    $other = new wpdb(DB_USER, DB_PASSWORD, DB_NAME, DB_HOST);
    $lock = 'allimedia_leads_'.md5($wpdb->prefix);
    $other->get_var($other->prepare('SELECT GET_LOCK(%s, 0)', $lock));
    $busy = Sync::run();
    $check(is_wp_error($busy) && $busy->get_error_code() === 'sync_busy', 'Skutečný druhý DB konzument nemůže získat stejný zámek');
    $other->get_var($other->prepare('SELECT RELEASE_LOCK(%s)', $lock));
    $other->close();
} elseif ($mode === 'deleted') {
    $check($wpdb->get_var('SELECT COUNT(*) FROM '.Repository::table()) === '0', 'Odvolání souhlasu odstranilo místní PII');
    $check($wpdb->get_var('SELECT COUNT(*) FROM '.Repository::table('history')) === '0', 'Výmaz odstranil i obchodní historii');
} elseif ($mode === 'lost-cursor') {
    $wpdb->update(Repository::table('state'), ['cursor' => 2147483647], ['id' => 1]);
    $check(true === Sync::run(), 'Neplatný kurzor vyvolal skutečnou plnou HTTPS resynchronizaci');
    $row = $wpdb->get_row($wpdb->prepare('SELECT * FROM '.Repository::table().' WHERE id = %s', $id));
    $check($row !== null && $row->status === 'negotiation' && str_contains($row->notes, 'Poznámka'), 'Plná obnova zachovala oprávněné místní poznámky a stav');
    $check(true === Sync::run(), 'Opakování po obnově je idempotentní');
} elseif ($mode === 'recovery-failure') {
    $row = $wpdb->get_row($wpdb->prepare('SELECT * FROM '.Repository::table().' WHERE id = %s', $id));
    $state = Repository::state();
    $wpdb->update(Repository::table('state'), ['generation' => wp_generate_uuid4()], ['id' => 1]);
    $broken = static fn (string $query): string => str_starts_with($query, 'UPDATE `'.Repository::table().'`')
        ? str_replace('`revision`', '`missing_revision`', $query) : $query;
    add_filter('query', $broken);
    $check(is_wp_error(Sync::run()), 'Přerušení zápisu úplného snímku se nepotvrdilo');
    remove_filter('query', $broken);
    $check(Repository::state()->cursor === $state->cursor, 'Neúspěšný úplný zápis neposunul kurzor');
    $check($wpdb->get_var($wpdb->prepare('SELECT notes FROM '.Repository::table().' WHERE id = %s', $id)) === $row->notes, 'Rollback zachoval dosavadní oprávněná metadata');
    $check(true === Sync::run(), 'Obnova pokračovala po odstranění SQL závady');
} elseif ($mode === 'lost-local-data') {
    Repository::erase($id);
    $wpdb->update(Repository::table('state'), ['generation' => '', 'cursor' => 0, 'ledger_id' => '', 'checkpoint' => ''], ['id' => 1]);
    $check(true === Sync::run(), 'Ztracená místní synchronizační data obnovena úplným snímkem');
    $row = $wpdb->get_row($wpdb->prepare('SELECT * FROM '.Repository::table().' WHERE id = %s', $id));
    $check($row !== null && $row->notes === '' && $row->status === 'new', 'Ztracené obchodní poznámky se nevymýšlejí');
} elseif ($mode === 'restored-erased') {
    $check(!Allimedia\Leads\Ledger::fresh(), 'Starší WP SQL záloha neodpovídá aktuálnímu registru výmazů');
    $check(Privacy::export('pilot@example.test')['data'] === [], 'Vymazané údaje se z obnovené DB neexportují');
    $_GET = ['page' => 'allimedia-leads-contacts'];
    ob_start();
    (new Admin())->render();
    $html = ob_get_clean();
    $check(!str_contains($html, 'pilot@example.test'), 'Obnovené vymazané kontakty zůstaly skryté v administraci');
    $check(is_wp_error(Workflow::save($id, ['notes' => 'Zakázaná obnova'])), 'Obnovené vymazané kontakty nelze upravit');
} elseif ($mode === 'after-restore') {
    $check($wpdb->get_var('SELECT COUNT(*) FROM '.Repository::table()) === '0', 'SQL obnova nevrátila vymazaný kontakt po resynchronizaci');
    $check(Allimedia\Leads\Ledger::fresh(), 'Po ověřené obnově odpovídají oba checkpointy');
} elseif ($mode === 'privacy') {
    $export = Privacy::export('pilot@example.test');
    $check(count($export['data']) === 1, 'WordPress Privacy export');
    $erased = Privacy::erase('pilot@example.test');
    $check($erased['items_removed'] && !$erased['items_retained'], 'WordPress Privacy místní výmaz');
    $check($wpdb->get_var('SELECT COUNT(*) FROM '.Repository::table('erasures')) === '1', 'Trvalá UUID fronta bez e-mailu');
} elseif ($mode === 'security') {
    foreach (['127.0.0.1', '10.0.0.1', '172.17.0.1', '192.168.1.1', '169.254.169.254', '100.64.1.1', '0.0.0.0', '224.0.0.1', '198.18.0.1', '192.0.2.1', '::1', '::ffff:127.0.0.1', 'fc00::1', 'fe80::1', '2001:db8::1', '2002:7f00:1::1'] as $ip) {
        $check(!Transport::public_ip($ip), 'SSRF blokace '.$ip);
    }
    $check(Transport::public_ip('31.22.9.10'), 'Izolovaný veřejně vypadající IPv4 fixture cíl');
    $check(Transport::public_ip('2606:4700:4700::1111'), 'Validace globálního IPv6 bez spojení');
    $check(is_wp_error((new Transport())->request('GET', '/../../secret')), 'Pevný whitelist cest');
    $check($wpdb->get_var('SELECT COUNT(*) FROM '.Repository::table()) === '0', 'Povinný výmaz nezachoval kontakt');
    $check($wpdb->get_var('SELECT COUNT(*) FROM '.Repository::table('erasures')) === '0', 'Potvrzený zdrojový výmaz uvolnil UUID outbox');
    $check(isset(apply_filters('wp_privacy_personal_data_exporters', [])['allimedia-leads']), 'Privacy hook');
    ob_start();
    $_GET = ['page' => 'allimedia-leads-diagnostics'];
    (new Admin())->render();
    $html = ob_get_clean();
    $check(!str_contains($html, $data['secret']) && !str_contains($html, $data['identity']), 'Diagnostika bez tajemství a identity');
    $check(!str_contains($html, 'pilot@example.test'), 'Výmaz bez PII v HTML');
    $check(false === wp_verify_nonce('invalid', 'allimedia_leads_save'), 'Neplatné CSRF nonce');
    $old = Repository::state()->cursor;
    $check(is_wp_error(Sync::apply(['schema' => 'wrong'])), 'Neplatný payload fail-closed');
    $check(Repository::state()->cursor === $old, 'Chyba neposunula kurzor');
    $_GET = ['page' => 'allimedia-leads-contacts', 'q' => "%' OR 1=1 --", 'order' => 'id; DROP TABLE x', 'direction' => 'desc'];
    ob_start();
    (new Admin())->render();
    ob_end_clean();
    $check($wpdb->get_var('SELECT COUNT(*) FROM '.Repository::table('state')) === '1', 'SQL injection v hledání a řazení neovlivnila tabulky');
    $fixture = '00000000-0000-4000-8000-000000000009';
    $wpdb->insert(Repository::table(), ['id' => $fixture, 'revision' => 1, 'email' => 'retention@example.test', 'domain' => 'example.test', 'source' => '{}',
        'notes' => 'Pouze lokální fixture', 'outcome' => '', 'created_at' => gmdate('Y-m-d H:i:s'), 'verified_at' => gmdate('Y-m-d H:i:s'),
        'retention_until' => gmdate('Y-m-d H:i:s', time() + DAY_IN_SECONDS), 'business_until' => gmdate('Y-m-d H:i:s', time() + DAY_IN_SECONDS)]);
    Repository::install();
    $check($wpdb->get_var($wpdb->prepare('SELECT notes FROM '.Repository::table().' WHERE id = %s', $fixture)) === 'Pouze lokální fixture', 'Idempotentní upgrade zachová existující poznámky');
    $oldErrors = $wpdb->suppress_errors;
    $breakWrite = static function (string $query): string {
        return str_contains($query, 'Sensitive-SQL-Fixture') ? str_replace('`notes`', '`missing_field`', $query) : $query;
    };
    add_filter('query', $breakWrite);
    $failed = Workflow::save($fixture, ['notes' => 'Sensitive-SQL-Fixture']);
    remove_filter('query', $breakWrite);
    $check(is_wp_error($failed) && $failed->get_error_code() === 'storage_failed', 'Skutečná SQL chyba vrátí bezpečný kód a rollback');
    $check($wpdb->suppress_errors === $oldErrors, 'Ochrana PII obnovila původní DB diagnostiku');
    $debug = WP_CONTENT_DIR.'/debug.log';
    $check(!is_file($debug) || !str_contains(file_get_contents($debug), 'Sensitive-SQL-Fixture'), 'SQL chyba neuložila obsah poznámek do logu');
    define('WP_UNINSTALL_PLUGIN', true);
    require ALLIMEDIA_LEADS_DIR.'uninstall.php';
    $check($wpdb->get_var($wpdb->prepare('SELECT id FROM '.Repository::table().' WHERE id = %s', $fixture)) === $fixture, 'Odinstalace nemaže obchodní data bez potvrzení');
    $wpdb->update(Repository::table(), ['business_until' => gmdate('Y-m-d H:i:s', time() - DAY_IN_SECONDS)], ['id' => $fixture]);
    Repository::prune();
    $check(!$wpdb->get_var($wpdb->prepare('SELECT id FROM '.Repository::table().' WHERE id = %s', $fixture)), 'Místní retence odstranila jen expirovanou fixture');
} elseif ($mode === 'final') {
    $check(get_option('allimedia_leads_schema') === '3', 'Schéma po deaktivaci a reaktivaci');
    $check($wpdb->get_var('SELECT COUNT(*) FROM '.Repository::table()) === '0', 'Reaktivace neobnovila vymazané osobní údaje');
    $log = WP_CONTENT_DIR.'/debug.log';
    if (is_file($log)) {
        preg_match_all('/PHP (?:Fatal error|Warning|Notice|Deprecated):[^\n]+/', file_get_contents($log), $messages);
        foreach (array_unique($messages[0]) as $message) {
            echo preg_replace('/[a-f0-9]{32,}|[A-Z0-9._%+-]+@[A-Z0-9.-]+\.[A-Z]{2,}/i', '[redigováno]', $message)."\n";
        }
    }
    $check(!is_file($log) || !preg_match('/PHP (?:Fatal|Warning|Notice|Deprecated)/', file_get_contents($log)), 'WP_DEBUG bez PHP chyb');
} else {
    throw new RuntimeException('Neplatný testovací režim.');
}
echo $count." kontrol prošlo.\n";
