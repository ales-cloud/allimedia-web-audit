<?php

declare(strict_types=1);

namespace App\Console\Commands;

use App\Models\User;
use Illuminate\Console\Command;
use Illuminate\Support\Facades\Validator;

final class CreateOwner extends Command
{
    protected $signature = 'app:create-owner';

    protected $description = 'Vytvoří vlastníka administrace; heslo se zadává skrytě.';

    public function handle(): int
    {
        $values = [
            'name' => $this->ask('Jméno vlastníka'),
            'email' => strtolower((string) $this->ask('E-mail vlastníka')),
            'password' => $this->secret('Heslo (alespoň 16 znaků)'),
            'password_confirmation' => $this->secret('Zopakujte heslo'),
        ];
        $validator = Validator::make($values, [
            'name' => ['required', 'string', 'max:255'],
            'email' => ['required', 'email', 'max:255', 'unique:users,email'],
            'password' => ['required', 'string', 'min:16', 'confirmed'],
        ]);
        if ($validator->fails()) {
            foreach ($validator->errors()->all() as $error) {
                $this->error($error);
            }
            return self::FAILURE;
        }
        $user = new User($validator->validated());
        $user->role = 'owner';
        $user->save();
        $this->info('Vlastník vytvořen. Po přihlášení je nutné potvrdit druhý faktor.');

        return self::SUCCESS;
    }
}
