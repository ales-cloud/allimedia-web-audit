<?php

declare(strict_types=1);

namespace App\Modules\Leads;

final class LocalMailPolicy
{
    public function allowed(): bool
    {
        if (!app()->environment(['local', 'testing'])) {
            return false;
        }
        $mailer = config('mail.default');
        if (app()->environment('testing') && $mailer === 'array') {
            return true;
        }
        $hosts = app()->environment('testing') ? ['mailpit', 'reports-mailpit'] : ['mailpit'];
        return $mailer === 'smtp' && in_array(config('mail.mailers.smtp.host'), $hosts, true)
            && (int) config('mail.mailers.smtp.port') === 1025 && !config('mail.mailers.smtp.url')
            && !config('mail.mailers.smtp.username') && !config('mail.mailers.smtp.password');
    }
}
