<?php

namespace Tests\Feature;

use Tests\TestCase;

/** Intégrité de la banque livrée (database/seeders/data/questions.json) : aucun accès base de données. */
class QuestionBankTest extends TestCase
{
    /** @return array{themes: array<int,string>, questions: array<int, array<string,mixed>>} */
    private function bank(): array
    {
        return json_decode(file_get_contents(database_path('seeders/data/questions.json')), true, 512, JSON_THROW_ON_ERROR);
    }

    public function test_bank_is_complete_and_consistent(): void
    {
        $bank = $this->bank();
        $this->assertCount(417, $bank['questions']);
        $this->assertCount(11, $bank['themes']);

        $codes = array_column($bank['questions'], 'code');
        $this->assertSame($codes, array_values(array_unique($codes)), 'codes en double');

        foreach ($bank['questions'] as $q) {
            $c = $q['code'];
            $labels = array_column($q['options'], 'label');
            $good = count(array_filter(array_column($q['options'], 'correct')));

            $this->assertContains($q['theme'], $bank['themes'], "$c : thème inconnu");
            $this->assertContains($q['type'], ['u', 'm', 'v'], "$c : type");
            $this->assertNotSame('', trim($q['text']), "$c : énoncé vide");
            $this->assertNotSame('', trim($q['explanation']), "$c : explication vide");
            $this->assertGreaterThanOrEqual(2, count($labels), "$c : moins de 2 propositions");
            $this->assertSame($labels, array_values(array_unique($labels)), "$c : libellés en double");
            foreach ($labels as $l) {
                $this->assertNotSame('', trim($l), "$c : proposition vide");
            }
            match ($q['type']) {
                'u' => $this->assertSame(1, $good, "$c : 1 seule bonne réponse attendue"),
                'm' => $this->assertGreaterThanOrEqual(2, $good, "$c : au moins 2 bonnes réponses attendues"),
                'v' => $this->assertSame(['Vrai', 'Faux'], $labels, "$c : vrai/faux"),
            };
            $this->assertGreaterThanOrEqual(1, $good, "$c : aucune bonne réponse");
        }
    }

    /**
     * Les mauvaises réponses ne doivent pas trahir la bonne : en choix unique, la bonne réponse ne doit pas être la plus longue
     * (strictement) dans la majorité des cas. Avant la révision : ~70 %. Après : 37 %. Seuil de régression : 45 %.
     */
    public function test_correct_answer_is_not_systematically_the_longest(): void
    {
        $single = array_filter($this->bank()['questions'], fn ($q) => $q['type'] === 'u');
        $this->assertCount(264, $single);

        $longest = 0;
        foreach ($single as $q) {
            $len = array_map(fn ($o) => mb_strlen($o['label']), $q['options']);
            $correct = $len[array_search(true, array_column($q['options'], 'correct'), true)];
            if ($correct === max($len) && count(array_keys($len, $correct, true)) === 1) {
                $longest++;
            }
        }

        $this->assertLessThanOrEqual(0.45, $longest / count($single), sprintf('La bonne réponse est la plus longue dans %d %% des questions à choix unique.', round($longest / count($single) * 100)));
    }
}
