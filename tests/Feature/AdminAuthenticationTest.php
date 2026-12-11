<?php

declare(strict_types=1);

namespace Tests\Feature;

use App\Models\User;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Laravel\Fortify\Contracts\TwoFactorAuthenticationProvider;
use PragmaRX\Google2FA\Google2FA;
use Tests\TestCase;

final class AdminAuthenticationTest extends TestCase
{
    use RefreshDatabase;

    protected function setUp(): void
    {
        parent::setUp();
        $this->withoutVite();
    }

    public function test_host_a_bezny_uzivatel_nemaji_pristup(): void
    {
        $this->get('/admin')->assertRedirect('/login');
        $this->actingAs(User::factory()->create())->get('/admin')->assertForbidden();
        $this->get('/admin/horizon')->assertNotFound();
        $this->get('/register')->assertNotFound();
    }

    public function test_vlastnik_bez_mfa_musi_nastavit_druhy_faktor(): void
    {
        $user = User::factory()->create(['role' => 'owner']);
        $this->post('/login', ['email' => $user->email, 'password' => 'password'])->assertRedirect('/admin');
        $this->get('/admin')->assertRedirect('/admin/security');
        $this->assertDatabaseHas('admin_audit_logs', ['user_id' => $user->id, 'action' => 'login']);
    }

    public function test_mfa_vyzva_predchazi_prihlaseni_a_pusti_az_platny_kod(): void
    {
        $secret = app(TwoFactorAuthenticationProvider::class)->generateSecretKey();
        $user = User::factory()->create([
            'role' => 'owner', 'two_factor_secret' => encrypt($secret),
            'two_factor_recovery_codes' => encrypt(json_encode(['recovery-code'])),
            'two_factor_confirmed_at' => now(),
        ]);
        $this->post('/login', ['email' => $user->email, 'password' => 'password'])->assertRedirect('/two-factor-challenge');
        $this->assertGuest();
        $this->post('/two-factor-challenge', ['code' => 'invalid'])->assertSessionHasErrors();
        $this->assertGuest();
        $code = (new Google2FA())->getCurrentOtp($secret);
        $this->post('/two-factor-challenge', ['code' => $code])->assertRedirect('/admin');
        $this->assertAuthenticatedAs($user);
        $this->get('/admin')->assertOk();
        $this->post('/logout')->assertRedirect('/');
        $this->assertGuest();
    }

    public function test_potvrzeni_noveho_mfa_a_obnovovaci_kod(): void
    {
        $user = User::factory()->create(['role' => 'owner']);
        $this->actingAs($user)->withSession(['auth.password_confirmed_at' => time()]);
        $this->post('/user/two-factor-authentication')->assertRedirect();
        $user->refresh();
        $this->assertNull($user->two_factor_confirmed_at);
        $code = (new Google2FA())->getCurrentOtp(decrypt($user->two_factor_secret));
        $this->post('/user/confirmed-two-factor-authentication', ['code' => $code])->assertRedirect();
        $this->get('/admin')->assertOk();
        $recovery = $user->fresh()->recoveryCodes()[0];
        $this->post('/logout');
        $this->post('/login', ['email' => $user->email, 'password' => 'password']);
        $this->post('/two-factor-challenge', ['recovery_code' => $recovery])->assertRedirect('/admin');
        $this->assertAuthenticatedAs($user);
        $this->assertNotContains($recovery, $user->fresh()->recoveryCodes());
    }

    public function test_pouhe_potvrzene_mfa_v_db_nestaci_bez_overene_relace(): void
    {
        $user = User::factory()->create(['role' => 'owner', 'two_factor_secret' => encrypt('secret'), 'two_factor_confirmed_at' => now()]);
        $this->actingAs($user)->get('/admin')->assertRedirect('/admin/security');
        $this->get('/admin/horizon')->assertNotFound();
    }

    public function test_prihlasovani_ma_limit_a_odmita_bezneho_uzivatele(): void
    {
        $user = User::factory()->create();
        for ($attempt = 0; $attempt < 5; $attempt++) {
            $this->post('/login', ['email' => $user->email, 'password' => 'password'])->assertSessionHasErrors('email');
        }
        $this->post('/login', ['email' => $user->email, 'password' => 'password'])->assertStatus(429);
        $this->assertGuest();
    }

    public function test_mfa_relace_je_vazana_na_uzivatele_a_aktualni_tajemstvi(): void
    {
        $first = User::factory()->create(['role' => 'owner', 'two_factor_secret' => encrypt('one'), 'two_factor_confirmed_at' => now()]);
        $second = User::factory()->create(['role' => 'owner', 'two_factor_secret' => encrypt('two'), 'two_factor_confirmed_at' => now()]);
        $this->actingAs($first)->withSession($this->mfaSession($first))->get('/admin')->assertOk();
        $this->actingAs($second)->get('/admin')->assertRedirect('/admin/security');
        $this->actingAs($first);
        $first->forceFill(['two_factor_secret' => encrypt('changed')])->save();
        $this->get('/admin')->assertRedirect('/admin/security');
    }
}
