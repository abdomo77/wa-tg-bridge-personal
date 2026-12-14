<?php

namespace App\Console\Commands;

use App\Models\User;
use Illuminate\Console\Command;
use Illuminate\Support\Facades\Validator;
use Illuminate\Validation\Rules\Password;

class CreateOwner extends Command
{
    protected $signature = 'bridge:owner';

    protected $description = 'Create the only login for this installation';

    public function handle(): int
    {
        if (User::query()->exists()) {
            $this->error('An owner already exists.');

            return self::FAILURE;
        }

        $email = trim((string) $this->ask('Email'));
        $password = $this->secret('Password (12+ characters)');
        $validation = Validator::make([
            'email' => $email,
            'password' => $password,
            'password_confirmation' => $this->secret('Confirm password'),
        ], [
            'email' => ['required', 'email', 'max:255'],
            'password' => ['required', 'confirmed', Password::min(12), 'max:72'],
        ]);
        if ($validation->fails()) {
            $this->error($validation->errors()->first());

            return self::FAILURE;
        }
        User::create(['name' => 'Owner', 'email' => $email, 'password' => $password]);
        $this->info('Owner created. Sign in to finish setup.');

        return self::SUCCESS;
    }
}
