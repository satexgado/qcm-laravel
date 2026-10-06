<?php

namespace Tests\Feature;

use App\Models\Question;
use App\Models\QuestionOption;
use App\Models\Theme;
use Database\Seeders\QuestionsSeeder;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Tests\TestCase;

class ImportTest extends TestCase
{
    use RefreshDatabase;

    public function test_seeder_imports_full_bank_and_is_idempotent_and_non_destructive(): void
    {
        $this->seed(QuestionsSeeder::class);
        $this->assertSame(417, Question::count());
        $this->assertSame(11, Theme::count());
        $this->assertSame(264, Question::where('type', 'u')->count());
        $this->assertSame(79, Question::where('type', 'm')->count());
        $this->assertSame(74, Question::where('type', 'v')->count());

        // Chaque question a au moins une bonne réponse ; exactement une hors choix multiples.
        foreach (Question::with('options')->get() as $q) {
            $good = $q->options->where('is_correct', true)->count();
            $this->assertGreaterThanOrEqual(1, $good, $q->code);
            if ($q->type !== 'm') {
                $this->assertSame(1, $good, $q->code);
            }
        }

        // Non-régression sur une question connue (Q001).
        $q1 = Question::where('code', 'Q001')->with('options')->first();
        $this->assertSame('1944', $q1->options->firstWhere('is_correct', true)->label);

        // Re-seed : mêmes volumes, états actifs conservés, ids d'options stables.
        $q1->update(['is_active' => false]);
        $ids = QuestionOption::orderBy('id')->pluck('id')->all();
        $this->seed(QuestionsSeeder::class);
        $this->assertSame(417, Question::count());
        $this->assertFalse(Question::where('code', 'Q001')->first()->is_active);
        $this->assertSame($ids, QuestionOption::orderBy('id')->pluck('id')->all());
    }
}
