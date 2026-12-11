<?php

declare(strict_types=1);

namespace App\Modules\Audit;

use App\Modules\Security\ProtectedDomainPolicy;
use App\Modules\Security\UrlNormalizer;
use Illuminate\Contracts\View\View;
use Illuminate\Support\Facades\RateLimiter;
use InvalidArgumentException;
use Livewire\Attributes\Locked;
use Livewire\Component;

final class AuditSetup extends Component
{
    public string $url = '';

    /** @var list<string> */
    public array $categories = ['technical', 'seo'];

    #[Locked]
    public ?string $normalizedUrl = null;

    public function updated(): void
    {
        $this->normalizedUrl = null;
        $this->resetValidation();
    }

    public function prepare(UrlNormalizer $normalizer, ProtectedDomainPolicy $policy): void
    {
        $this->normalizedUrl = null;
        $key = 'audit-prepare:'.hash('sha256', session()->getId());
        if (RateLimiter::tooManyAttempts($key, 15)) {
            $this->addError('url', 'Příliš mnoho pokusů. Zkuste to za minutu.');
            return;
        }
        RateLimiter::hit($key, 60);
        $this->validate([
            'url' => ['required', 'string', 'max:2048'],
            'categories' => PublicAuditInput::CATEGORIES,
        ], [
            'url.required' => 'Zadejte adresu webu.',
            'url.max' => 'Adresa je příliš dlouhá.',
            'categories.required' => 'Vyberte alespoň jednu oblast.',
            'categories.min' => 'Vyberte alespoň jednu oblast.',
            'categories.max' => 'Bez ověřeného e-mailu lze vybrat nejvýše dvě oblasti.',
            'categories.list' => 'Oblasti musí být vybrané ze seznamu.',
        ]);
        $this->validate(['categories.*' => PublicAuditInput::items(app(CategoryRegistry::class)->available())], [
            'categories.*.in' => 'Vyberte platnou oblast auditu.',
            'categories.*.distinct' => 'Oblasti se nesmějí opakovat.',
        ]);

        try {
            $url = $normalizer->normalize($this->url);
            $policy->assertPublicAllowed($url);
            $this->normalizedUrl = $url->value;
        } catch (InvalidArgumentException $exception) {
            $this->addError('url', $exception->getMessage());
        }
    }

    public function render(): View
    {
        return view('audit-setup', ['areas' => app(CategoryRegistry::class)->all()]);
    }
}
