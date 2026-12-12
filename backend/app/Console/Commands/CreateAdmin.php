<?php

namespace App\Console\Commands;

use App\Models\User;
use Database\Seeders\RoleSeeder;
use Illuminate\Console\Command;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Validator;
use Illuminate\Validation\Rules\Password;

class CreateAdmin extends Command
{
    protected $signature = 'app:create-admin {email} {--name=Администратор}';

    protected $description = 'Создать администратора (пароль вводится скрыто)';

    public function handle(): int
    {
        $data = ['email' => $this->argument('email'), 'name' => $this->option('name'), 'password' => $this->secret('Пароль (минимум 12 символов)')];
        $validator = Validator::make($data, ['email' => 'required|email|max:255|unique:users', 'name' => 'required|string|max:255', 'password' => ['required', Password::min(12)]]);
        if ($validator->fails()) {
            foreach ($validator->errors()->all() as $error) {
                $this->error($error);
            }

            return self::FAILURE;
        }
        DB::transaction(function () use ($data) {
            (new RoleSeeder)->run();
            User::create($data)->assignRole('admin');
        });
        $this->info('Администратор создан.');

        return self::SUCCESS;
    }
}
