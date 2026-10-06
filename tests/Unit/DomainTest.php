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
}
