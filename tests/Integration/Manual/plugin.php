<?php

declare(strict_types=1);

/** Pouze skutečný izolovaný WordPress s vlastní testovací DB. */
use Allimedia\Leads\Admin;
use Allimedia\Leads\ManualForm;
use Allimedia\Leads\ManualPdf;
use Allimedia\Leads\ManualPrivacy;
use Allimedia\Leads\ManualRequests;
use Allimedia\Leads\ManualSecurity;
use Allimedia\Leads\ManualStore;
use Allimedia\Leads\ManualTransfer;
use Allimedia\Leads\ManualVault;
use Allimedia\Leads\ManualWorkflow;
use Allimedia\Leads\Mode;
use Allimedia\Leads\Plugin;
use Allimedia\Leads\Sync;

if (wp_get_environment_type() !== 'local' || DB_NAME !== 'manual_fixture') {
    throw new RuntimeException('Nepovolená testovací DB.');
}
global $wpdb;
$count = 0;
$check = static function (bool $ok, string $label) use (&$count): void {
    if (!$ok) {
        throw new RuntimeException('FAIL: '.$label);
    }
    echo 'PASS: '.$label."\n";
    $count++;
};
$reject = static function (callable $callback, string $label) use ($check): void {
    try {
        $callback();
    } catch (Throwable) {
        $check(true, $label);
        return;
    }
    $check(false, $label);
};
$owner = get_user_by('login', 'manual');
wp_set_current_user($owner->ID);
$stage = $args[0] ?? '';
if ($stage === 'setup') {
    $check(Mode::manual(), 'Nová instalace výchozí manual');
    foreach (Plugin::CAPS as $cap) {
        $check(get_role('administrator')->has_cap($cap) && current_user_can($cap), 'Automatický přístup administrátora '.$cap);
    }
    $page = wp_insert_post(['post_type' => 'page', 'post_status' => 'publish', 'post_title' => 'Bezplatný audit', 'post_name' => 'audit', 'post_content' => '<!-- wp:shortcode -->[allimedia_web_audit]<!-- /wp:shortcode -->']);
    $privacy = wp_insert_post(['post_type' => 'page', 'post_status' => 'publish', 'post_title' => 'Soukromí', 'post_name' => 'soukromi', 'post_content' => 'Lokální testovací zásady, nejde o schválený právní text.']);
    update_option('wp_page_for_privacy_policy', $privacy);
    update_option('allimedia_leads_options', ['mode' => 'manual', 'form_enabled' => true, 'form_page' => $page, 'enabled' => false]);
    $check(!defined('ALLIMEDIA_LEADS_API_URL') && !defined('ALLIMEDIA_LEADS_SECRET'), 'Žádný Laravel endpoint ani API klíč');
    $check(ManualVault::fresh(), 'Privátní registr nezávislý na SQL');
    $check(is_wp_error(Sync::run()) && Sync::run()->get_error_code() === 'manual_mode', 'Sync neotevírá spojení v ručním režimu');
    Sync::tick();
    file_put_contents('/transfer/wp-public.json', wp_json_encode(['source_id' => ManualVault::read()['id'], 'public_key' => ManualVault::public_key(), 'page' => $page]));
    chmod('/transfer/wp-public.json', 0644);
} elseif ($stage === 'contracts') {
    $check(ManualSecurity::domain('Example.com.') === 'example.com', 'Normalizace domény');
    $check(ManualSecurity::domain('https://example.com/slozka') === 'example.com', 'HTTPS cesta nepřekročí doménový scope');
    foreach (['http://example.com', 'https://u:p@example.com', 'https://example.com:444', 'https://127.0.0.1', 'https://[::1]', 'https://allimedia.cz', 'https://WWW.ALLIMEDIA.CZ.', 'localhost', 'example.local', 'https://example.com/?token=secret', 'x.test<script>', 'x.test\\private'] as $value) {
        $reject(static fn () => ManualSecurity::domain($value), 'Odmítnutí nebezpečné URL '.$value);
    }
    $check(count(ManualSecurity::packages(['technical', 'seo', 'aeo'])) === 3, 'Všechny tři oblasti bez falešného gate');
    foreach ([[], ['seo', 'seo'], ['seo', ['aeo']], ['unknown']] as $packages) {
        $reject(static fn () => ManualSecurity::packages($packages), 'Whitelist oblastí');
    }
    $check(ManualStore::decrypt(ManualStore::encrypt('private@example.test')) === 'private@example.test', 'Šifrování a autentizované dešifrování kontaktu');
    $reject(static fn () => ManualStore::decrypt('wrong'), 'Vadný ciphertext odmítnutý');
    $check(ManualStore::limit('single-fixture', 1, 60), 'První požadavek v limitu');
    $check(!ManualStore::limit('single-fixture', 1, 60), 'Další požadavek překročil atomický limit');
    $wpdb->query('DELETE FROM '.ManualStore::table('limits'));
    $mail = '';
    $capture = static function ($args) use (&$mail) {
        $mail = $args['message'];
        return $args;
    };
    add_filter('wp_mail', $capture);
    ManualRequests::receive(['url' => 'ukazka.example.com', 'email' => 'fixture@example.test', 'packages' => ['technical', 'seo', 'aeo'], 'marketing' => true]);
    preg_match('/#allimedia-verify=([a-f0-9]{64})/', $mail, $matches);
    $token = $matches[1];
    $row = $wpdb->get_row($wpdb->prepare('SELECT * FROM %i WHERE email_hash=%s', ManualStore::table(), ManualStore::identity('fixture@example.test')));
    $check($row && $row->email !== 'fixture@example.test' && $row->token_hash === hash('sha256', $token), 'Uložený kontakt je šifrovaný a uložený pouze hash tokenu');
    ManualRequests::receive(['url' => 'ukazka.example.com', 'email' => 'fixture@example.test', 'packages' => ['technical', 'seo', 'aeo']]);
    $check($wpdb->get_var('SELECT COUNT(*) FROM '.ManualStore::table()) === '1', 'Duplicitní žádost nevytváří další kontakt');
    ManualRequests::receive(['url' => 'ukazka.example.com', 'email' => 'fixture@example.test', 'packages' => ['technical', 'seo', 'aeo']], true);
    preg_match('/#allimedia-verify=([a-f0-9]{64})/', $mail, $matches);
    $check(!ManualRequests::verify($token, true), 'Resend zneplatnil starý token');
    $check(ManualRequests::verify($matches[1], false), 'Jednorázové ověření nového tokenu');
    $check(!ManualRequests::verify($matches[1], true), 'Opakované ověření neobnovuje souhlas ani retenci');
    $row = ManualStore::request($row->id);
    $check((int) $row->marketing_consent === 0 && $row->audit_state === 'ready', 'Ověření není marketingový souhlas');
    $wpdb->query('DELETE FROM '.ManualStore::table('limits'));
    $reject(static fn () => ManualTransfer::export(['00000000-0000-4000-8000-000000000000']), 'Neexistující a neověřená žádost není exportovaná');
    $export = ManualTransfer::export([$row->id]);
    $check(!str_contains(wp_json_encode($export), 'fixture@example.test') && !str_contains(wp_json_encode($export), 'token'), 'Export bez kontaktu a tokenu');
    file_put_contents('/transfer/requests.json', wp_json_encode($export));
    chmod('/transfer/requests.json', 0644);
    $owner->add_cap('allimedia_leads_export', false);
    wp_set_current_user(0);
    wp_set_current_user($owner->ID);
    $reject(static fn () => ManualTransfer::export([$row->id]), 'Export vyžaduje zvláštní capability');
    $owner->add_cap('allimedia_leads_export');
    wp_set_current_user(0);
    wp_set_current_user($owner->ID);
    ManualWorkflow::save($row->id, ['notes' => '<script>alert(1)</script> Poznámka', 'business_state' => 'do_not_contact', 'audit_state' => 'auditing']);
    $reject(static fn () => ManualWorkflow::save($row->id, ['business_state' => 'new']), 'Neoslovovat nelze tiše obnovit');
    ManualWorkflow::save($row->id, ['business_state' => 'new', 'restore_contact' => true]);
    $reject(static fn () => ManualWorkflow::save($row->id, ['audit_state' => 'sent']), 'Bez výsledku není dovoleno tvrdit předání');
    $_GET = ['page' => 'allimedia-leads-contact', 'id' => $row->id];
    ob_start();
    (new Admin())->render();
    $html = ob_get_clean();
    $check(!str_contains($html, '<script>alert(1)</script>'), 'Stored XSS nevykonává HTML');
    $check(str_contains($html, 'Poznámka'), 'Interní poznámka dostupná vlastníkovi');
    $_GET = ['page' => 'allimedia-leads-contacts', 'q' => "%' OR 1=1 --", 'order' => 'id; DROP TABLE x'];
    ob_start();
    (new Admin())->render();
    ob_end_clean();
    $check($wpdb->get_var('SELECT COUNT(*) FROM '.ManualStore::table('manualstate')) === '1', 'SQL injection nerozbila vlastní tabulku');
    $check(isset(apply_filters('wp_privacy_personal_data_exporters', [])['allimedia-manual']), 'Oddělený Privacy exporter platí i po přepnutí režimu');
    $check(count(ManualPrivacy::export('fixture@example.test')['data']) === 1, 'GDPR export přes WordPress Privacy API');
    $privacyData = ManualPrivacy::export('fixture@example.test');
    $privacyJson = wp_json_encode($privacyData);
    $check(count($privacyData['data'][0]['data']) >= 15 && str_contains($privacyJson, '2026-10-14.1'), 'Privacy export obsahuje vlastní stavy, souhlasovou verzi a termíny');
    $check(!str_contains($privacyJson, 'token_hash') && !str_contains($privacyJson, 'keypair') && !str_contains($privacyJson, 'acknowledged_erasures'), 'Privacy export neobsahuje tokeny, klíče ani výmazy jiných osob');
    $request = new WP_REST_Request('POST', '/allimedia-leads/v1/form/request');
    $request->set_header('X-Allimedia-Form', '1');
    $request->set_header('content-type', 'application/json');
    $request->set_body('{}');
    $check(ManualForm::handle($request, 'request')->get_error_data()['status'] === 403, 'CSRF bez cookie/challenge odmítnutý');
    $request->set_header('origin', 'https://attacker.test');
    $check(ManualForm::handle($request, 'challenge')->get_error_data()['status'] === 403, 'Cizí origin odmítnutý');
    $reject(static fn () => ManualRequests::receive(['url' => 'safe.example.com', 'email' => 'not-an-email', 'packages' => ['seo']]), 'Standardní WordPress e-mailová validace');
    $wpdb->query('DELETE FROM '.ManualStore::table('limits'));
    ManualRequests::receive(['url' => 'consent.example.com', 'email' => 'consent@example.test', 'packages' => ['aeo'], 'marketing' => true]);
    preg_match('/#allimedia-verify=([a-f0-9]{64})/', $mail, $matches);
    $check(ManualRequests::verify($matches[1], true), 'Výslovné potvrzení souhlasu příjemcem');
    $consent = $wpdb->get_row($wpdb->prepare('SELECT * FROM %i WHERE email_hash=%s', ManualStore::table(), ManualStore::identity('consent@example.test')));
    $check((int) $consent->marketing_consent === 1 && $consent->consent_version === '2026-10-14.1', 'Verze a okamžik potvrzeného souhlasu jsou evidované');
    ManualRequests::receive(['url' => 'pending.example.com', 'email' => 'pending@example.test', 'packages' => ['seo']]);
    preg_match('/#allimedia-verify=([a-f0-9]{64})/', $mail, $matches);
    $pending = $wpdb->get_row($wpdb->prepare('SELECT * FROM %i WHERE email_hash=%s', ManualStore::table(), ManualStore::identity('pending@example.test')));
    $wpdb->update(ManualStore::table(), ['token_expires' => gmdate('Y-m-d H:i:s', time() - 1)], ['id' => $pending->id]);
    $check(!ManualRequests::verify($matches[1], false), 'Expirovaný token neověří e-mail');
    $wpdb->update(ManualStore::table(), ['token_expires' => gmdate('Y-m-d H:i:s', time() + 300)], ['id' => $pending->id]);
    ManualWorkflow::save($pending->id, ['audit_state' => 'cancelled']);
    $check(!ManualRequests::verify($matches[1], false), 'Zrušená žádost se neobnoví pozdním tokenem');
    $owner->add_cap('allimedia_leads_notes', false);
    wp_set_current_user(0);
    wp_set_current_user($owner->ID);
    $reject(static fn () => ManualWorkflow::save($row->id, ['notes' => 'Zakázaná změna']), 'Poznámky mají samostatné oprávnění');
    $owner->add_cap('allimedia_leads_notes');
    wp_set_current_user(0);
    wp_set_current_user($owner->ID);
    $check(!ManualPrivacy::erase('absent@example.test')['items_retained'], 'Výmaz neexistujícího kontaktu je bezpečný no-op');
    $wrong = static fn (string $query): string => str_starts_with($query, 'SELECT hits FROM ') ? str_replace('SELECT hits', 'SELECT missing_hits', $query) : $query;
    $previous = $wpdb->suppress_errors(true);
    add_filter('query', $wrong);
    $reject(static fn () => ManualStore::limit('failing-read', 1, 60), 'Skutečné selhání čtení kvóty nepovolí provoz');
    remove_filter('query', $wrong);
    $wpdb->suppress_errors($previous);
    $wpdb->query('DELETE FROM '.ManualStore::table('limits'));
    ManualRequests::receive(['url' => 'race.example.com', 'email' => 'race@example.test', 'packages' => ['seo']]);
    preg_match('/#allimedia-verify=([a-f0-9]{64})/', $mail, $matches);
    ManualRequests::verify($matches[1], false);
    $raceId = $wpdb->get_var($wpdb->prepare('SELECT id FROM %i WHERE email_hash=%s', ManualStore::table(), ManualStore::identity('race@example.test')));
    $erasedDuringRead = false;
    $race = static function (string $query) use (&$erasedDuringRead, $raceId): string {
        if (!$erasedDuringRead && str_starts_with($query, 'SELECT action,created_at FROM ')) {
            $erasedDuringRead = true;
            ManualPrivacy::remove([$raceId]);
        }
        return $query;
    };
    add_filter('query', $race);
    $raceExport = ManualPrivacy::export('race@example.test');
    remove_filter('query', $race);
    $check($erasedDuringRead && $raceExport['data'] === [] && !$raceExport['done'], 'Výmaz během Privacy čtení nepředá dříve načtené osobní údaje');
    remove_filter('wp_mail', $capture);
} elseif ($stage === 'live-export') {
    $row = $wpdb->get_row($wpdb->prepare('SELECT * FROM %i WHERE email_hash=%s AND domain=%s', ManualStore::table(), ManualStore::identity('ui@example.test'), 'live.example.com'));
    $check($row !== null && $row->verified_at !== null, 'E2E používá právě žádost z veřejného formuláře a Mailpitu');
    file_put_contents('/transfer/requests.json', wp_json_encode(ManualTransfer::export([$row->id])));
    chmod('/transfer/requests.json', 0644);
} elseif ($stage === 'result') {
    $local = json_decode(file_get_contents('/transfer/local-public.json'), true);
    $options = get_option('allimedia_leads_options');
    $options['local_public_key'] = $local['public_key'];
    update_option('allimedia_leads_options', $options);
    $json = file_get_contents('/transfer/result.json');
    $id = ManualWorkflow::import($json);
    $check(ManualWorkflow::import($json) === $id, 'Import reálného Laravel manifestu je idempotentní');
    $row = ManualStore::request($id);
    $check($row->audit_state === 'review', 'Import výsledků čeká na ruční kontrolu');
    $manifest = json_decode($row->result, true);
    $check($manifest['pdf_sha256'] === hash_file('sha256', '/transfer/report.pdf'), 'Manifest svazuje skutečné PDF hashem');
    $check(count($manifest['scores']) === (getenv('MANUAL_LIVE_TEST') === '1' ? 3 : 2) && $manifest['scores']['technical']['version'] === '8.0.0', 'Skutečné skórovací snapshoty, nedostatečné pokrytí zůstává null');
    $check($manifest['schema'] === 'allimedia.manual.results.2' && $manifest['owner_approval']['status'] === 'approved' && count($manifest['coverage']) === count($manifest['packages']), 'Nový manifest obsahuje pokrytí a schválení vlastníka');
    foreach (json_decode(file_get_contents('/transfer/invalid-results.json'), true) as $case => $envelope) {
        $reject(static fn () => ManualWorkflow::import(wp_json_encode($envelope)), 'Podepsaný, ale neplatný manifest odmítnutý: '.$case);
    }
    $check(ManualTransfer::result(file_get_contents('/transfer/legacy-result.json'))['schema'] === 'allimedia.manual.results.1', 'Starší manifest v1 zůstává čitelný bez přepsání výsledku v2');
    $bad = json_decode($json, true);
    $bad['payload'] = str_replace(getenv('MANUAL_LIVE_TEST') === '1' ? 'live.example.com' : 'ukazka.example.com', 'attacker.com', $bad['payload']);
    $reject(static fn () => ManualWorkflow::import(wp_json_encode($bad)), 'Podvržený výsledek neprojde podpisem');
    $reject(static fn () => ManualPdf::download($id), 'PDF před samostatným přiložením není dostupné');
    file_put_contents('/transfer/result-id.txt', $id);
    chmod('/transfer/result-id.txt', 0644);
} elseif ($stage === 'erase') {
    $id = trim(file_get_contents('/transfer/result-id.txt'));
    $check(ManualWorkflow::import(file_get_contents('/transfer/result.json')) === $id, 'Stejný platný manifest nevrátí dokončenou žádost do zpracování');
    $check(is_file(ManualPdf::download($id)), 'Privátní PDF dostupné vlastníkovi po skutečném uploadu');
    $result = ManualPrivacy::erase(getenv('MANUAL_LIVE_TEST') === '1' ? 'ui@example.test' : 'fixture@example.test');
    $check($result['items_removed'] && !$result['items_retained'], 'GDPR místní výmaz potvrzený');
    $check(!ManualStore::request($id), 'Kontakt už není dostupný');
    $check(!is_file(ManualVault::directory().'/'.$id.'.pdf'), 'Výmaz odstranil soukromé PDF');
    $check(isset(ManualVault::read()['deleted'][$id]), 'Nezávislý registr obsahuje pouze UUID');
    file_put_contents('/transfer/erasures.json', wp_json_encode(ManualTransfer::export([])));
    chmod('/transfer/erasures.json', 0644);
} elseif ($stage === 'restored') {
    $check(!ManualVault::fresh(), 'Skutečná SQL obnova ponechala nové výmazy mimo SQL');
    $check(ManualPrivacy::export(getenv('MANUAL_LIVE_TEST') === '1' ? 'ui@example.test' : 'fixture@example.test')['data'] === [], 'Obnovené smazané PII zůstávají skryté');
    $reject(static fn () => ManualVault::initialize(), 'Inicializace nesmí přeskočit ochranu obnovené DB');
    $reject(static fn () => ManualPrivacy::recover(gmdate('c', time() - 8 * DAY_IN_SECONDS)), 'Záloha starší sedmi dní není povolená');
    ManualPrivacy::recover(gmdate('c', time() - 60));
    $check(ManualVault::fresh(), 'Explicitní recovery s aktuálním nezávislým registrem');
    $check(count(ManualPrivacy::export(getenv('MANUAL_LIVE_TEST') === '1' ? 'ui@example.test' : 'fixture@example.test')['data']) === 0, 'Recovery nevrátilo smazaný kontakt');
    file_put_contents('/transfer/erasures.json', wp_json_encode(ManualTransfer::export([])));
    chmod('/transfer/erasures.json', 0644);
} elseif ($stage === 'retention') {
    $wpdb->query('DELETE FROM '.ManualStore::table('limits'));
    ManualRequests::receive(['url' => 'expiry.example.com', 'email' => 'expiry@example.test', 'packages' => ['seo']]);
    $row = $wpdb->get_row($wpdb->prepare('SELECT * FROM %i WHERE email_hash=%s', ManualStore::table(), ManualStore::identity('expiry@example.test')));
    $wpdb->update(ManualStore::table(), ['retention_until' => gmdate('Y-m-d H:i:s', time() - 1)], ['id' => $row->id]);
    ManualPrivacy::prune();
    $orphan = ManualVault::directory().'/'.wp_generate_uuid4().'.pdf';
    file_put_contents($orphan, '%PDF-Pouze lokální osiřelá fixture');
    touch($orphan, time() - 400);
    ManualPrivacy::prune();
    $check(!is_file($orphan), 'Nedokončené osiřelé PDF podléhá bezpečnému úklidu');
    $check(!$wpdb->get_var($wpdb->prepare('SELECT id FROM %i WHERE id=%s', ManualStore::table(), $row->id)), 'Scheduler odstranil expirovanou neověřenou žádost');
    $check(!defined('ALLIMEDIA_LEADS_API_URL'), 'Celý veřejný test proběhl bez konfigurace Laravel API');
    $log = WP_CONTENT_DIR.'/debug.log';
    if (is_file($log)) {
        preg_match_all('/PHP (?:Fatal error|Warning|Notice|Deprecated):[^\n]+/', file_get_contents($log), $messages);
        foreach (array_unique($messages[0]) as $message) {
            echo preg_replace('/[a-f0-9]{32,}|[A-Z0-9._%+-]+@[A-Z0-9.-]+\.[A-Z]{2,}/i', '[redigováno]', $message)."\n";
        }
    }
    $check(!is_file($log) || !preg_match('/PHP (?:Fatal|Warning|Notice|Deprecated)/', file_get_contents($log)), 'WP_DEBUG bez PHP chyb');
} else {
    throw new RuntimeException('Neplatný testovací krok.');
}
echo $count." kontrol prošlo.\n";
