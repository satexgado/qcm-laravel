<?php

namespace Database\Seeders;

use App\Models\Setting;
use Illuminate\Database\Seeder;
use Illuminate\Support\Facades\Hash;

class DatabaseSeeder extends Seeder
{
    public function run(): void
    {
        $this->call(QuestionsSeeder::class);

        // Code d'accès initial : variable QCM_ACCESS_CODE du .env (modifiable ensuite dans Réglages).
        if (! Setting::get('access_code') && ($code = config('qcm.initial_access_code'))) {
            Setting::set('access_code', Hash::make(mb_strtolower(trim($code))));
        }
    }
}
