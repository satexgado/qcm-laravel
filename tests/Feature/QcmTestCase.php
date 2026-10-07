<?php

namespace Tests\Feature;

use App\Enums\TestType;
use App\Models\Question;
use App\Models\Setting;
use App\Models\Theme;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Hash;
use Tests\TestCase;

abstract class QcmTestCase extends TestCase
{
    use RefreshDatabase;

    protected const CODE = 'secret-code';

    protected function setUp(): void
    {
        parent::setUp();
        Setting::set('access_code', Hash::make(self::CODE));
        // Valeurs fixées explicitement : les tests ne dépendent pas des défauts de config/qcm.php.
        foreach (TestType::cases() as $t) {
            $this->configureType($t, 20, 60, 60);
        }
        $this->bank(4, 8); // 4 thèmes × 8 questions = 32 questions
    }

    /** Petite banque : types u/m/v en rotation ; la première option est toujours correcte (la 2ᵉ aussi pour « m »). */
    protected function bank(int $themes, int $perTheme): void
    {
        $n = 0;
        for ($t = 0; $t < $themes; $t++) {
            $theme = Theme::create(['name' => "Thème $t", 'position' => $t]);
            for ($i = 0; $i < $perTheme; $i++) {
                $type = ['u', 'm', 'v'][$n % 3];
                $q = Question::create(['code' => 'Q'.str_pad((string) ++$n, 3, '0', STR_PAD_LEFT), 'theme_id' => $theme->id, 'type' => $type,
                    'text' => "Question $n ?", 'explanation' => "Explication $n", 'source' => 'test']);
                $labels = $type === 'v' ? ['Vrai', 'Faux'] : ['A', 'B', 'C', 'D'];
                foreach ($labels as $pos => $label) {
                    $q->options()->create(['position' => $pos, 'label' => $label, 'is_correct' => $pos === 0 || ($type === 'm' && $pos === 1)]);
                }
            }
        }
    }

    protected function configureType(TestType $type, int $questions, int $duration, int $threshold): void
    {
        Setting::set($type->settingKey('questions'), $questions);
        Setting::set($type->settingKey('duration'), $duration);
        Setting::set($type->settingKey('threshold'), $threshold);
    }

    protected function startAttempt(string $nom = 'Sidibé', string $prenom = 'Adama', string $type = 'normale')
    {
        return $this->post('/start', ['type' => $type, 'nom' => $nom, 'prenom' => $prenom, 'code' => self::CODE]);
    }
}
