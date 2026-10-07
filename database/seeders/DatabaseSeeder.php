<?php

namespace Database\Seeders;

use App\Enums\TestType;
use App\Models\Setting;
use Illuminate\Database\Seeder;

class DatabaseSeeder extends Seeder
{
    public function run(): void
    {
        $this->call(QuestionsSeeder::class);

        // Réglages initiaux (jamais écrasés s'ils existent déjà : le formateur reste maître).
        foreach (TestType::cases() as $type) {
            foreach (['questions', 'duration', 'threshold'] as $param) {
                $key = $type->settingKey($param);
                if (! Setting::query()->whereKey($key)->whereNotNull('value')->exists()) {
                    Setting::set($key, config("qcm.types.{$type->value}.{$param}"));
                }
            }
        }
    }
}
