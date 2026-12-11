<?php

declare(strict_types=1);

/** Regrese oprávnění pouze na izolovaném WordPressu s lokální databází. */
use Allimedia\Leads\Plugin;

if (wp_get_environment_type() !== 'local' || DB_NAME !== 'manual_fixture') {
    throw new RuntimeException('Nepovolená testovací databáze.');
}
$owner = get_user_by('login', 'manual');
wp_set_current_user($owner->ID);
$count = 0;
$check = static function (bool $ok, string $label) use (&$count): void {
    if (!$ok) {
        throw new RuntimeException('FAIL: '.$label);
    }
    echo 'PASS: '.$label."\n";
    $count++;
};
$stage = $args[0] ?? 'activation';
$role = get_role('administrator');
if ($stage === 'upgrade-pending') {
    foreach (Plugin::CAPS as $cap) {
        $role->remove_cap($cap);
        $owner->remove_cap($cap);
    }
    delete_option('allimedia_leads_capabilities_version');
    $check(!user_can(new WP_User($owner->ID), 'allimedia_leads_read'), 'Simulace aktivní starší instalace bez menu před skutečným HTTP upgradem');
} elseif ($stage === 'upgrade-verified') {
    $check(get_option('allimedia_leads_capabilities_version') === '1', 'Skutečný HTTP požadavek provedl jednorázovou migraci');
    foreach (Plugin::CAPS as $cap) {
        $check(current_user_can($cap), 'Po HTTP aktualizaci administrátor získal '.$cap);
    }
    $check(get_user_by('login', 'permission-editor')->caps === ['editor' => true], 'Redaktor nezískal individuální oprávnění');
} else {
    $options = get_option('allimedia_leads_options', []);
    foreach (Plugin::CAPS as $cap) {
        $check($role->has_cap($cap) && current_user_can($cap), 'Čerstvá aktivace zpřístupnila administrátorovi '.$cap);
        $check(!array_key_exists($cap, $owner->caps), 'Přístup dědí roli bez zásahu do jednotlivého účtu '.$cap);
    }
    foreach (['editor', 'author', 'contributor', 'subscriber'] as $name) {
        foreach (Plugin::CAPS as $cap) {
            $check(!get_role($name)->has_cap($cap), 'Role '.$name.' nezískala '.$cap);
        }
    }
    $editorId = wp_insert_user(['user_login' => 'permission-editor', 'user_pass' => 'Fixture-Only-Editor-10D!', 'role' => 'editor']);
    $check(!is_wp_error($editorId), 'Lokální účet redaktora vytvořený bez e-mailu');
    wp_set_current_user(0);
    $check(!current_user_can('allimedia_leads_read'), 'Anonymní návštěvník nemá přístup');
    foreach (Plugin::CAPS as $cap) {
        $role->remove_cap($cap);
    }
    delete_option('allimedia_leads_capabilities_version');
    Plugin::upgrade_capabilities();
    $check(!get_option('allimedia_leads_capabilities_version'), 'Anonymní uživatel nespustí migraci');
    wp_set_current_user($editorId);
    Plugin::upgrade_capabilities();
    $check(!get_option('allimedia_leads_capabilities_version') && !current_user_can('allimedia_leads_read'), 'Redaktor migraci ani přístup nezíská');
    $owner->add_cap('allimedia_leads_export', false);
    $role->add_cap('allimedia_fixture_unrelated');
    wp_set_current_user($owner->ID);
    $check(!current_user_can('allimedia_leads_read'), 'Aktivní starší instalace nemá přístup před migrací');
    Plugin::upgrade_capabilities();
    $check(current_user_can('allimedia_leads_read') && current_user_can('allimedia_leads_settings'), 'Migrace obnoví menu a nastavení již v aktuálním požadavku');
    $check(!current_user_can('allimedia_leads_export'), 'Individuální zákaz exportu má přednost před rolí');
    $check($role->has_cap('allimedia_fixture_unrelated'), 'Cizí oprávnění role zůstává beze změny');
    $check(get_option('allimedia_leads_options', []) === $options, 'Migrace nemění režim, formulář ani synchronizaci');
    $check(get_option('allimedia_leads_capabilities_version') === '1', 'Migrace eviduje samostatnou verzi');
    $role->remove_cap('allimedia_leads_diagnostics');
    Plugin::upgrade_capabilities();
    $check(!$role->has_cap('allimedia_leads_diagnostics'), 'Jednorázová migrace nevrací pozdější omezení role');
    Plugin::deactivate();
    $check(!wp_next_scheduled('allimedia_leads_tick'), 'Deaktivace zastaví údržbu');
    Plugin::activate();
    $check($role->has_cap('allimedia_leads_diagnostics'), 'Nová aktivace připraví úplný přístup administrátora');
    $check(!current_user_can('allimedia_leads_export'), 'Reaktivace zachová individuální zákaz');
    $check(get_option('allimedia_leads_options', []) === $options, 'Reaktivace nemění data nastavení');
    $owner->remove_cap('allimedia_leads_export');
    $role->remove_cap('allimedia_fixture_unrelated');
    wp_set_current_user(0);
    wp_set_current_user($owner->ID);
    $check(current_user_can('allimedia_leads_export'), 'Odstranění individuálního zákazu obnoví děděný přístup');
    $check(has_action('admin_menu', [Plugin::class, 'upgrade_capabilities']) === 1, 'Migrace je registrovaná před vytvářením menu');
}
echo 'Oprávnění: '.$count." kontrol PASS.\n";
