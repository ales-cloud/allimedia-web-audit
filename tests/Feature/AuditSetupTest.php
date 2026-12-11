<?php

declare(strict_types=1);

namespace Tests\Feature;

use App\Modules\Audit\AuditSetup;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Facades\Queue;
use Livewire\Livewire;
use PHPUnit\Framework\Attributes\DataProvider;
use Tests\TestCase;

final class AuditSetupTest extends TestCase
{
    public function test_priprava_neodesila_http_ani_ulohy(): void
    {
        Http::fake();
        Queue::fake();
        Livewire::test(AuditSetup::class)->set('url', 'https://example.test')
            ->call('prepare')->assertHasNoErrors()->assertSet('normalizedUrl', 'https://example.test/');
        Http::assertNothingSent();
        Queue::assertNothingPushed();
    }

    public function test_server_vynucuje_limit_dvou_oblasti(): void
    {
        Livewire::test(AuditSetup::class)->set('url', 'https://example.test')
            ->set('categories', ['technical', 'seo', 'aeo'])->call('prepare')->assertHasErrors(['categories' => 'max']);
    }

    public function test_neprijima_cizi_oblast_nebo_chranenou_domenu(): void
    {
        Livewire::test(AuditSetup::class)->set('url', 'https://allimedia.cz')->call('prepare')->assertHasErrors('url');
        Livewire::test(AuditSetup::class)->set('url', 'https://example.test')
            ->set('categories', ['unknown'])->call('prepare')->assertHasErrors('categories.0');
    }

    public function test_sitovy_endpoint_zustava_vypnuty_i_pri_zmene_konfigurace(): void
    {
        Http::fake();
        Queue::fake();
        config(['audit.public_enabled' => true, 'audit.browser_enabled' => true]);
        $this->postJson('/audits', ['url' => 'https://example.test', 'categories' => ['seo']])->assertStatus(503);
        Http::assertNothingSent();
        Queue::assertNothingPushed();
    }

    #[DataProvider('invalidPublicInput')]
    public function test_verejna_validace_odmitne_neplatna_data(array $input, string $field): void
    {
        Http::fake();
        Queue::fake();
        $this->postJson('/audits', [...['url' => 'https://example.test/', 'categories' => ['seo']], ...$input])
            ->assertUnprocessable()->assertJsonValidationErrors($field);
        Http::assertNothingSent();
        Queue::assertNothingPushed();
    }

    public static function invalidPublicInput(): array
    {
        return [
            'příliš dlouhá URL' => [['url' => 'https://example.test/'.str_repeat('a', 2048)], 'url'],
            'URL jiného typu' => [['url' => ['https://example.test/']], 'url'],
            'neplatné schéma' => [['url' => 'ftp://example.test/'], 'url'],
            'chráněný hostitel' => [['url' => 'https://WWW.ALLIMEDIA.CZ./'], 'url'],
            'chybějící oblasti' => [['categories' => null], 'categories'],
            'nadlimitní počet' => [['categories' => array_fill(0, 100, 'seo')], 'categories'],
            'pojmenované klíče' => [['categories' => ['oblast' => 'seo']], 'categories'],
            'vnořené hodnoty' => [['categories' => [['seo']]], 'categories.0'],
            'opakované oblasti' => [['categories' => ['seo', 'seo']], 'categories.0'],
            'neznámá oblast' => [['categories' => ['other']], 'categories.0'],
            'neplatný honeypot' => [['website' => ['vyplněno']], 'website'],
        ];
    }

    public function test_livewire_odmitne_neplatny_tvar_pred_validaci_jednotlivych_oblasti(): void
    {
        Livewire::test(AuditSetup::class)->set('url', 'https://example.test/')
            ->set('categories', ['oblast' => 'seo'])->call('prepare')->assertHasErrors(['categories' => 'list']);
        Livewire::test(AuditSetup::class)->set('url', 'https://example.test/')
            ->set('categories', [['seo']])->call('prepare')->assertHasErrors(['categories.0' => 'string']);
    }

    public function test_domovska_stranka_a_prihlaseni_maji_bezpecne_hlavicky(): void
    {
        $this->withoutVite();
        foreach (['/', '/login'] as $path) {
            $this->get($path)->assertOk()->assertHeader('Referrer-Policy', 'no-referrer')
                ->assertHeader('X-Frame-Options', 'DENY')->assertHeader('X-Robots-Tag', 'noindex, nofollow, noarchive');
        }
    }
}
