<?php

namespace Tests\Unit;

use App\Services\NameNormalizer;
use App\Services\Scorer;
use PHPUnit\Framework\TestCase;

class DomainTest extends TestCase
{
    public function test_norm_removes_accents_and_uppercases(): void
    {
        $this->assertSame('SIDIBE', NameNormalizer::norm('  Sidibé '));
        $this->assertSame('JEAN PIERRE', NameNormalizer::norm("jean   pierre"));
        $this->assertSame('SIDIBE|ELEONORE', NameNormalizer::key('sidibé', 'Éléonore'));
    }

    public function test_title_case(): void
    {
        $this->assertSame("Jean-Pierre D'Arc", NameNormalizer::titleCase("  jean-pierre   d'arc "));
        $this->assertSame('Éléonore', NameNormalizer::titleCase('éLÉONORE'));
    }

    public function test_scorer_requires_exact_set_and_rejects_empty(): void
    {
        $this->assertTrue(Scorer::isCorrect([3], [3]));
        $this->assertTrue(Scorer::isCorrect([2, 1], [1, 2]));
        $this->assertFalse(Scorer::isCorrect([1], [1, 2]));       // incomplet
        $this->assertFalse(Scorer::isCorrect([1, 2, 3], [1, 2])); // en trop
        $this->assertFalse(Scorer::isCorrect([], [1]));           // sans réponse
    }

    public function test_points_choix_unique_et_vrai_faux_restent_tout_ou_rien(): void
    {
        foreach (['u', 'v'] as $type) {
            $this->assertSame(1.0, Scorer::points([3], [3], $type));
            $this->assertSame(0.0, Scorer::points([2], [3], $type));
            $this->assertSame(0.0, Scorer::points([], [3], $type));
            $this->assertSame(0.0, Scorer::points([2, 3], [3], $type));   // plusieurs réponses à une question à réponse unique
        }
    }

    public function test_points_choix_multiples_bonnes_moins_mauvaises_sur_le_nombre_de_bonnes(): void
    {
        // 3 bonnes (1, 2, 3) parmi 5 propositions (4 et 5 sont fausses)
        $c = [1, 2, 3];
        $this->assertSame(1.0, Scorer::points([3, 2, 1], $c, 'm'));          // tout juste
        $this->assertSame(0.667, Scorer::points([1, 2], $c, 'm'));           // 2 bonnes sur 3
        $this->assertSame(0.333, Scorer::points([1], $c, 'm'));              // 1 bonne
        $this->assertSame(0.333, Scorer::points([1, 2, 4], $c, 'm'));        // 2 bonnes - 1 mauvaise
        $this->assertSame(0.667, Scorer::points([1, 2, 3, 4], $c, 'm'));     // 3 bonnes - 1 mauvaise
        $this->assertSame(0.0, Scorer::points([1, 4], $c, 'm'));             // 1 - 1
        $this->assertSame(0.0, Scorer::points([4, 5], $c, 'm'));             // seulement des fausses : jamais négatif
        $this->assertSame(0.333, Scorer::points([1, 2, 3, 4, 5], $c, 'm'));  // tout cocher : 3 bonnes - 2 mauvaises = 1/3
        $this->assertSame(0.0, Scorer::points([], $c, 'm'));                 // rien coché
        $this->assertSame(0.667, Scorer::points([1, 1, 2, 2], $c, 'm'));     // doublons ignorés
    }

    public function test_cocher_toutes_les_propositions_ne_donne_jamais_le_point_complet(): void
    {
        foreach ([[2, 4], [3, 4], [3, 5], [4, 5], [4, 6]] as [$good, $total]) {
            $correct = range(1, $good);
            $all = range(1, $total);
            $this->assertLessThan(1.0, Scorer::points($all, $correct, 'm'), "$good bonnes sur $total");
        }
        // 4 bonnes sur 5 propositions : tout cocher = (4 - 1) / 4
        $this->assertSame(0.75, Scorer::points([1, 2, 3, 4, 5], [1, 2, 3, 4], 'm'));
    }

    public function test_format_du_score_a_la_francaise(): void
    {
        $this->assertSame('27,5', Scorer::format(27.5));
        $this->assertSame('14', Scorer::format(14.0));
        $this->assertSame('0', Scorer::format(0));
        $this->assertSame('100', Scorer::format(100.0));
        $this->assertSame('15,42', Scorer::format(15.42));
        $this->assertSame('0,67', Scorer::format(0.667));
        $this->assertSame('0', Scorer::format(null));
    }

    public function test_etat_d_une_question(): void
    {
        $this->assertNull(Scorer::state(null));
        $this->assertSame('full', Scorer::state(1.0));
        $this->assertSame('partial', Scorer::state(0.333));
        $this->assertSame('none', Scorer::state(0.0));
    }
}
