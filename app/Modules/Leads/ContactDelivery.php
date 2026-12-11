<?php

declare(strict_types=1);

namespace App\Modules\Leads;

use App\Jobs\DeliverContactMessage;
use Carbon\CarbonInterface;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\RateLimiter;

final class ContactDelivery
{
    public function __construct(private LocalMailPolicy $policy)
    {
    }

    public function permitted(string $email, string $ip, string $context): bool
    {
        if (!$this->policy->allowed()) {
            return false;
        }
        $key = 'contact:'.EmailIdentity::hash($email);
        $lock = Cache::lock('contact:delivery-limits', 5);
        if (!$lock->get()) {
            return false;
        }
        try {
            $limits = [[$key, 5, 86400], ['contact:ip:'.EmailIdentity::hash($ip), 10, 3600], ['contact:context:'.EmailIdentity::hash($context), 5, 900]];
            foreach ($limits as [$limit, $maximum]) {
                if (RateLimiter::tooManyAttempts($limit, $maximum)) {
                    return false;
                }
            }
            foreach ($limits as [$limit, $maximum, $seconds]) {
                RateLimiter::hit($limit, $seconds);
            }
            return true;
        } finally {
            $lock->release();
        }
    }

    public function enqueue(string $email, string $url, string $purpose, CarbonInterface $expires, ?string $leadId = null, ?string $privacyId = null): void
    {
        $message = ContactMessage::create(['lead_id' => $leadId, 'privacy_request_id' => $privacyId,
            'payload' => ['email' => $email, 'url' => $url, 'purpose' => $purpose], 'expires_at' => $expires, 'created_at' => now()]);
        DeliverContactMessage::dispatch($message->id)->afterCommit();
    }

    public function url(string $route, string $token): string
    {
        // Základ odkazu je důvěryhodná konfigurace, nikdy klientská hlavička Host.
        return rtrim(config('app.url'), '/').route($route, $token, false);
    }
}
