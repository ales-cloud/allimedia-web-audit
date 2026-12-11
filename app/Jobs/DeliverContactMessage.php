<?php

declare(strict_types=1);

namespace App\Jobs;

use App\Modules\Leads\ContactMail;
use App\Modules\Leads\ContactMessage;
use App\Modules\Leads\LocalMailPolicy;
use Illuminate\Contracts\Queue\ShouldQueue;
use Illuminate\Foundation\Queue\Queueable;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Mail;

final class DeliverContactMessage implements ShouldQueue
{
    use Queueable;

    public int $tries = 1;
    public int $timeout = 20;

    public function __construct(public string $messageId)
    {
        $this->onQueue('default');
    }

    public function handle(LocalMailPolicy $policy): void
    {
        // Fronta obsahuje jen UUID; adresát i jednorázový odkaz jsou v šifrovaném outboxu.
        $payload = DB::transaction(function () use ($policy): ?array {
            $message = ContactMessage::whereKey($this->messageId)->lockForUpdate()->first();
            if ($message === null || $message->status !== 'pending') {
                return null;
            }
            if (!$policy->allowed() || $message->expires_at->isPast()) {
                $message->update(['status' => 'discarded', 'payload' => null]);
                return null;
            }
            $payload = $message->payload;
            $message->update(['status' => 'sending', 'payload' => null]);
            return $payload;
        });
        if ($payload === null) {
            return;
        }
        try {
            Mail::to($payload['email'])->send(new ContactMail($payload['url'], $payload['purpose']));
            $status = 'sent';
        } catch (\Throwable) {
            // Výjimky transportu mohou obsahovat adresáta nebo URL; nesmějí do protokolu úloh.
            $status = 'failed';
        }
        ContactMessage::whereKey($this->messageId)->update(['status' => $status]);
    }
}
