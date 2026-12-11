<?php

declare(strict_types=1);

namespace Tests;

use App\Modules\Security\RegistrableDomain;
use Illuminate\Foundation\Testing\TestCase as BaseTestCase;
use Symfony\Component\Clock\MockClock;

abstract class TestCase extends BaseTestCase
{
    /** @return array<string, mixed> */
    protected function mfaSession(\App\Models\User $user): array
    {
        return ['admin.mfa_verified' => true, 'admin.mfa_identity' => hash('sha256', $user->id.'|'.$user->two_factor_secret)];
    }
    public function createApplication()
    {
        $app = parent::createApplication();
        if (!$app->environment('testing') || config('database.connections.pgsql.database') !== 'allimedia_audit_test') {
            throw new \RuntimeException('Testy vyžadují prostředí testing a databázi allimedia_audit_test.');
        }
        $app->bind(RegistrableDomain::class, fn () => new RegistrableDomain($this->pslClock()));

        return $app;
    }
    protected function pslClock(): MockClock
    {
        $metadata = json_decode(file_get_contents(resource_path('data/psl.json')), true, 8, JSON_THROW_ON_ERROR);

        return new MockClock($metadata['downloaded_at']);
    }
}
