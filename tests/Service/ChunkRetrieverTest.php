<?php

namespace App\Tests\Service;

use App\Service\ChunkRetriever;
use PHPUnit\Framework\TestCase;

/**
 * Budowa zapytania pełnotekstowego asystenta. Wiersze wejściowe odwzorowują to,
 * co Postgres zwraca z unnest(to_tsvector('polish' / 'polish_unaccent', pytanie))
 * — łącznie z wariantami ispell („co” → ca, co) i zapisem bez ogonków.
 */
class ChunkRetrieverTest extends TestCase
{
    /** @param array<int, list<string>> $byPosition pozycja słowa => leksemy z obu konfiguracji */
    private function rows(array $byPosition): array
    {
        $rows = [];
        foreach ($byPosition as $pos => $lexemes) {
            foreach ($lexemes as $lexeme) {
                $rows[] = ['lexeme' => $lexeme, 'pos' => $pos];
            }
        }
        return $rows;
    }

    public function testFramingAndFunctionWordsAreDropped(): void
    {
        // „Co Prymas mówił o rodzinie?”
        $words = ChunkRetriever::topicWords($this->rows([
            1 => ['ca', 'co'],
            2 => ['prymas'],
            3 => ['mówić', 'mowil'],
            4 => ['o'],
            5 => ['rodzina'],
        ]));

        self::assertSame([['rodzina']], $words);
    }

    public function testVariantsOfOneWordStayTogether(): void
    {
        // „Matka Boża Jasnogórska” — 'polish' i 'polish_unaccent' na tych samych pozycjach.
        $words = ChunkRetriever::topicWords($this->rows([
            1 => ['matka', 'matka'],
            2 => ['boży', 'boza'],
            3 => ['jasnogórski', 'jasnogorska'],
        ]));

        self::assertSame([['matka'], ['boży', 'boza'], ['jasnogórski', 'jasnogorska']], $words);
    }

    public function testWordIsDroppedWhenAnyVariantIsFraming(): void
    {
        // Forma bez ogonków „kardynala” nie lematyzuje się, ale 'kardynał' już tak.
        $words = ChunkRetriever::topicWords($this->rows([
            1 => ['kardynał', 'kardynala'],
            2 => ['sobór'],
        ]));

        self::assertSame([['sobór']], $words);
    }

    public function testLexemesThatCouldCarryTsqueryOperatorsAreRejected(): void
    {
        $words = ChunkRetriever::topicWords($this->rows([
            1 => ['a|b', 'x&y', 'foo:*', '(bar)', "o'brien", 'watykan'],
        ]));

        self::assertSame([['watykan']], $words);
        self::assertSame('(watykan)', ChunkRetriever::tsqueryAll($words));
    }

    public function testAllWordsQueryRequiresEachWordButAnyOfItsVariants(): void
    {
        $query = ChunkRetriever::tsqueryAll([['matka'], ['boży', 'boza']]);

        self::assertSame('(matka) & (boży | boza)', $query);
    }

    public function testAnyWordQueryListsEachLexemeOnce(): void
    {
        $query = ChunkRetriever::tsqueryAny([['matka'], ['boży', 'boza'], ['matka']]);

        self::assertSame('matka | boży | boza', $query);
    }

    public function testCommonWordIsJudgedByItsMostFrequentVariant(): void
    {
        // „boza” prawie nie występuje w tekście, ale „boży” jest w połowie fragmentów.
        $words = [['boży', 'boza'], ['wawrzyniec', 'wawrzyncu']];
        $frequency = ['boży' => 5000, 'boza' => 3, 'wawrzyniec' => 12, 'wawrzyncu' => 0];

        self::assertSame([['wawrzyniec', 'wawrzyncu']], ChunkRetriever::rareWords($words, $frequency, 10000));
    }

    public function testQuestionWithoutTopicWordsGivesNoQuery(): void
    {
        // „Kim był Prymas?”
        $words = ChunkRetriever::topicWords($this->rows([1 => ['kim'], 2 => ['być', 'byl'], 3 => ['prymas']]));

        self::assertSame([], $words);
        self::assertNull(ChunkRetriever::tsqueryAll($words));
        self::assertNull(ChunkRetriever::tsqueryAny($words));
    }
}
