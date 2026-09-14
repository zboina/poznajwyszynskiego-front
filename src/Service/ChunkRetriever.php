<?php

namespace App\Service;

use Doctrine\DBAL\Connection;
use Doctrine\DBAL\ParameterType;

/**
 * Hybrid retrieval over document_chunks: semantic (bge-m3 cosine) + Polish
 * full-text, merged with Reciprocal Rank Fusion. Returns chunks enriched with
 * citation metadata (document title, volume number, printed-page range).
 */
class ChunkRetriever
{
    private const OLLAMA_URL = 'http://localhost:11434/api/embeddings';
    private const MODEL = 'bge-m3';
    private const RRF_K = 60;
    private const CANDIDATES = 50; // per-arm candidate pool before fusion

    /**
     * Najwyżej tyle fragmentów jednego dokumentu trafia do wyników. Bez limitu
     * kilka miejsc w kontekście modelu potrafiło zająć to samo przemówienie
     * (np. 4 z 8 fragmentów z jednego tekstu), wypychając inne źródła.
     */
    public const MAX_PER_DOCUMENT = 2;

    /**
     * Słowo obecne w większej części fragmentów niczego nie zawęża („Kościół”,
     * „Boży”, „życie”), a w zapytaniu OR zalewa ranking przypadkowymi trafieniami
     * — ts_rank nie uwzględnia rzadkości słowa. Taki próg dał na pytaniach o znane
     * dokumenty więcej trafień niż samo wyszukiwanie wektorowe bez pogorszenia
     * pozycji; do dostrojenia na zestawie ewaluacyjnym.
     */
    private const COMMON_WORD_SHARE = 0.20;

    /** Ogranicza kandydatów do chunków z tomów opublikowanych (alias chunków: c). */
    private const PUBLISHED_FILTER = "AND c.volume_id IN (SELECT vp.id FROM volumes vp WHERE vp.status = 'opublikowany')";

    /**
     * Leksemy, które nie niosą tematu pytania, pomijane w gałęzi pełnotekstowej.
     *
     * Konfiguracja 'polish' ma listę słów pomijalnych angielską, więc „co”, „o”,
     * „jak” zostają w zapytaniu. Do tego czytelnicy niemal zawsze pytają „co
     * Kardynał mówił o…” — takie słowa ramowe pasują do przypadkowych fragmentów,
     * a nie do tematu. Lista zawiera leksemy z obu konfiguracji: po lematyzacji
     * ('polish') i bez polskich znaków ('polish_unaccent', który form spoza
     * słownika nie lematyzuje, stąd np. „mowil”).
     */
    private const STOP_LEXEMES = [
        // słowa funkcyjne (ispell zwraca też warianty: „co” → ca, „jak” → jaka)
        'aby', 'ale', 'albo', 'ani', 'bez', 'by', 'być', 'był', 'była', 'było', 'były', 'byl', 'byla', 'bylo', 'byly',
        'ca', 'co', 'czego', 'czemu', 'czy', 'czym', 'dla', 'do', 'gdy', 'gdzie', 'ich', 'jak', 'jaka', 'jaki', 'jakie',
        'jakim', 'jako', 'jego', 'jej', 'jest', 'już', 'juz', 'kiedy', 'kim', 'kto', 'która', 'który', 'które', 'ktora',
        'ktory', 'ktore', 'lub', 'ma', 'mieć', 'miał', 'miała', 'mial', 'miala', 'mi', 'mnie', 'na', 'nad', 'nie', 'od',
        'oraz', 'po', 'pod', 'przez', 'przy', 'się', 'sie', 'są', 'sa', 'tak', 'także', 'takze', 'tego', 'ten', 'to',
        'tym', 'we', 'za', 'ze', 'że', 'temat', 'temacie',
        // słowa ramowe pytań o autora
        'kardynał', 'kardynal', 'kardynala', 'prymas', 'prymasa', 'wyszyński', 'wyszynski', 'wyszynskiego', 'stefan',
        'ksiądz', 'ksiadz', 'św', 'sw',
        'mówić', 'mowic', 'mowil', 'mowila', 'pisać', 'pisac', 'pisal', 'pisala', 'powiedzieć', 'powiedzial',
        'nauczać', 'nauczal', 'uważać', 'uwazal', 'twierdzić', 'twierdzil', 'oceniać', 'ocenial', 'sądzić', 'sadzil',
        'myśleć', 'myslal', 'wypowiadać', 'wypowiadal', 'wspominać', 'wspominal',
    ];

    public function __construct(private Connection $db) {}

    /**
     * Volumes that currently have chunks (i.e. are answerable by the assistant),
     * ordered by volume number.
     *
     * @return array<int, array{number:int, title:string, chunks:int}>
     */
    public function availableVolumes(): array
    {
        $sql = "
            SELECT v.number, v.title, COUNT(c.id) AS chunks
            FROM document_chunks c
            JOIN volumes v ON v.id = c.volume_id
            WHERE v.status = 'opublikowany'
            GROUP BY v.number, v.title
            ORDER BY v.number
        ";
        $rows = $this->db->fetchAllAssociative($sql);
        return array_map(static fn($r) => [
            'number' => (int) $r['number'],
            'title' => (string) $r['title'],
            'chunks' => (int) $r['chunks'],
        ], $rows);
    }

    /**
     * @return array<int, array{
     *   id:int, document_id:int, content:string, page_start:?int, page_end:?int,
     *   chunk_index:int, title:string, slug:?string, volume_number:int, score:float
     * }>
     */
    public function retrieve(string $query, int $k = 8, ?int $volumeId = null): array
    {
        $query = trim($query);
        if ($query === '') {
            return [];
        }

        $embedding = $this->embed($query);
        if ($embedding === null) {
            // Semantic arm unavailable → fall back to pure FTS.
            return $this->ftsOnly($query, $k, $volumeId);
        }

        // Tylko tomy opublikowane są odpytywalne — zembedowany tom w korekcie nie
        // może trafić do odpowiedzi/cytatów, dopóki nie zmieni statusu na 'opublikowany'.
        $volFilter = self::PUBLISHED_FILTER;
        if ($volumeId) {
            $volFilter .= ' AND c.volume_id = :vol';
        }

        // Pytanie złożone z samych słów ramowych („Kim był Prymas?”) nie ma tematu
        // dla gałęzi pełnotekstowej — zostaje wtedy samo wyszukiwanie wektorowe.
        $tsq = $this->ftsQueryFor($query);
        $fts = $tsq === null
            ? 'SELECT NULL::bigint AS id, NULL::bigint AS rn WHERE false'
            : "SELECT c.id, ROW_NUMBER() OVER (
                       ORDER BY ts_rank(c.search_vector, to_tsquery('simple', :tsq)) DESC
                   ) AS rn
               FROM document_chunks c
               WHERE c.search_vector @@ to_tsquery('simple', :tsq)
                     {$volFilter}
               ORDER BY rn
               LIMIT :cand";

        $sql = "
            WITH fts AS (
                {$fts}
            ),
            sem AS (
                SELECT c.id, ROW_NUMBER() OVER (ORDER BY c.embedding <=> :emb::vector) AS rn
                FROM document_chunks c
                WHERE c.embedding IS NOT NULL
                      {$volFilter}
                ORDER BY c.embedding <=> :emb::vector
                LIMIT :cand
            ),
            rrf AS (
                SELECT COALESCE(fts.id, sem.id) AS id,
                       COALESCE(1.0 / (:rrfk + fts.rn), 0) + COALESCE(1.0 / (:rrfk + sem.rn), 0) AS score
                FROM fts FULL OUTER JOIN sem ON fts.id = sem.id
            ),
            ranked AS (
                SELECT rrf.id, rrf.score,
                       ROW_NUMBER() OVER (PARTITION BY c.document_id ORDER BY rrf.score DESC, rrf.id) AS per_doc
                FROM rrf
                JOIN document_chunks c ON c.id = rrf.id
            )
            SELECT c.id, c.document_id, c.content, c.page_start, c.page_end, c.chunk_index,
                   d.title, d.slug, v.number AS volume_number, ranked.score
            FROM ranked
            JOIN document_chunks c ON c.id = ranked.id
            JOIN documents d ON d.id = c.document_id
            JOIN volumes   v ON v.id = c.volume_id
            WHERE ranked.per_doc <= :perdoc
            ORDER BY ranked.score DESC, c.id
            LIMIT :k
        ";

        $params = [
            'emb' => '[' . implode(',', $embedding) . ']',
            'rrfk' => self::RRF_K,
            'cand' => self::CANDIDATES,
            'perdoc' => self::MAX_PER_DOCUMENT,
            'k' => $k,
        ];
        $types = [
            'rrfk' => ParameterType::INTEGER,
            'cand' => ParameterType::INTEGER,
            'perdoc' => ParameterType::INTEGER,
            'k' => ParameterType::INTEGER,
        ];
        if ($tsq !== null) {
            $params['tsq'] = $tsq;
        }
        if ($volumeId) {
            $params['vol'] = $volumeId;
            $types['vol'] = ParameterType::INTEGER;
        }

        return $this->normalize($this->db->executeQuery($sql, $params, $types)->fetchAllAssociative());
    }

    /**
     * Zapytanie pełnotekstowe dla pytania czytelnika, zbudowane ze słów tematycznych.
     *
     * Najpierw wszystkie słowa naraz (AND) — jeśli jakiś fragment zawiera każde z
     * nich, to najpewniejszy sygnał. Gdy żaden, zostają słowa na tyle rzadkie, by
     * coś zawężały, połączone przez OR. Warianty jednego słowa (formy ze słownika
     * i zapis bez ogonków) zawsze są alternatywą.
     *
     * Wcześniej websearch_to_tsquery wymagało wszystkich słów pytania łącznie z
     * „co”, „o”, „mówił” — ponad połowa prawdziwych pytań nie miała w tej gałęzi
     * ani jednego trafienia, a hybryda działała jak samo wyszukiwanie wektorowe.
     *
     * @return string|null wyrażenie dla to_tsquery('simple', …) albo null, gdy
     *                     w pytaniu nie ma nic poza słowami pomijalnymi
     */
    public function ftsQueryFor(string $question): ?string
    {
        // Pozycje liczone osobno dla każdej konfiguracji: łączenie tsvectorów
        // operatorem || przesuwa pozycje prawego i warianty jednego słowa by się rozjechały.
        $rows = $this->db->fetchAllAssociative(
            "SELECT lexeme, unnest(positions) AS pos FROM unnest(to_tsvector('polish', :q))
             UNION ALL
             SELECT lexeme, unnest(positions) AS pos FROM unnest(to_tsvector('polish_unaccent', :q))",
            ['q' => $question]
        );
        $words = self::topicWords($rows);
        if ($words === []) {
            return null;
        }

        $all = self::tsqueryAll($words);
        $matchesAll = (int) $this->db->fetchOne(
            "SELECT EXISTS (SELECT 1 FROM document_chunks WHERE search_vector @@ to_tsquery('simple', :t))",
            ['t' => $all]
        );
        if ($matchesAll) {
            return $all;
        }

        $lexemes = array_values(array_unique(array_merge(...$words)));
        $freq = [];
        foreach ($this->db->fetchAllAssociative(
            "SELECT t.lx, (SELECT count(*) FROM document_chunks c WHERE c.search_vector @@ to_tsquery('simple', t.lx)) AS n
             FROM unnest(string_to_array(:lx, ' ')) AS t(lx)",
            ['lx' => implode(' ', $lexemes)]
        ) as $r) {
            $freq[$r['lx']] = (int) $r['n'];
        }
        $total = (int) $this->db->fetchOne('SELECT count(*) FROM document_chunks');

        return self::tsqueryAny(self::rareWords($words, $freq, $total));
    }

    /**
     * Słowa tematyczne pytania: leksemy zgrupowane po pozycji słowa, bez słów
     * pomijalnych i bez leksemów, które mogłyby przemycić operatory tsquery.
     *
     * @param iterable<array{lexeme:string, pos:int|string}> $rows wiersze z unnest(tsvector)
     *
     * @return list<list<string>> dla każdego słowa lista jego wariantów
     */
    public static function topicWords(iterable $rows): array
    {
        static $stop = null;
        $stop ??= array_flip(self::STOP_LEXEMES);

        $byPosition = [];
        foreach ($rows as $row) {
            $lexeme = mb_strtolower(trim((string) $row['lexeme']));
            $byPosition[(int) $row['pos']][$lexeme] = true;
        }
        ksort($byPosition);

        $words = [];
        foreach ($byPosition as $variants) {
            $variants = array_keys($variants);
            // Słowo ramowe odpada w całości — wystarczy, że którykolwiek wariant jest
            // na liście („co” daje też „ca”, „Prymasa” bez ogonków to wciąż „prymas”).
            if (array_filter($variants, static fn (string $v): bool => isset($stop[$v]))) {
                continue;
            }
            // Tylko litery i cyfry: gwarantuje brak operatorów tsquery w parametrze.
            // Jednoznakowe leksemy („w”, „o”, „3”) niczego nie zawężają.
            $variants = array_values(array_filter(
                $variants,
                static fn (string $v): bool => mb_strlen($v) >= 2 && preg_match('/^[\p{L}\p{N}]+$/u', $v) === 1
            ));
            if ($variants !== []) {
                $words[] = $variants;
            }
        }

        return $words;
    }

    /**
     * Słowa, których najczęstszy wariant występuje w co najwyżej COMMON_WORD_SHARE
     * fragmentów. Liczy się najczęstszy wariant, nie najrzadszy: zapis bez ogonków
     * („boza”) prawie nie występuje w tekście, a samo słowo („Boży”) jest wszędzie.
     *
     * @param list<list<string>> $words
     * @param array<string,int>  $frequency liczba fragmentów zawierających leksem
     *
     * @return list<list<string>>
     */
    public static function rareWords(array $words, array $frequency, int $totalChunks): array
    {
        $limit = self::COMMON_WORD_SHARE * $totalChunks;

        return array_values(array_filter(
            $words,
            static fn (array $variants): bool => max(array_map(static fn (string $v): int => $frequency[$v] ?? 0, $variants)) <= $limit
        ));
    }

    /** @param list<list<string>> $words */
    public static function tsqueryAll(array $words): ?string
    {
        if ($words === []) {
            return null;
        }

        return implode(' & ', array_map(static fn (array $v): string => '(' . implode(' | ', $v) . ')', $words));
    }

    /** @param list<list<string>> $words */
    public static function tsqueryAny(array $words): ?string
    {
        if ($words === []) {
            return null;
        }

        return implode(' | ', array_values(array_unique(array_merge(...$words))));
    }

    private function ftsOnly(string $query, int $k, ?int $volumeId): array
    {
        $tsq = $this->ftsQueryFor($query);
        if ($tsq === null) {
            return [];
        }

        $volFilter = self::PUBLISHED_FILTER;
        if ($volumeId) {
            $volFilter .= ' AND c.volume_id = :vol';
        }
        $sql = "
            WITH ranked AS (
                SELECT c.id,
                       ts_rank(c.search_vector, to_tsquery('simple', :tsq)) AS score,
                       ROW_NUMBER() OVER (
                           PARTITION BY c.document_id
                           ORDER BY ts_rank(c.search_vector, to_tsquery('simple', :tsq)) DESC, c.id
                       ) AS per_doc
                FROM document_chunks c
                WHERE c.search_vector @@ to_tsquery('simple', :tsq) {$volFilter}
            )
            SELECT c.id, c.document_id, c.content, c.page_start, c.page_end, c.chunk_index,
                   d.title, d.slug, v.number AS volume_number, ranked.score
            FROM ranked
            JOIN document_chunks c ON c.id = ranked.id
            JOIN documents d ON d.id = c.document_id
            JOIN volumes   v ON v.id = c.volume_id
            WHERE ranked.per_doc <= :perdoc
            ORDER BY ranked.score DESC, c.id
            LIMIT :k
        ";
        $params = ['tsq' => $tsq, 'perdoc' => self::MAX_PER_DOCUMENT, 'k' => $k];
        $types = ['perdoc' => ParameterType::INTEGER, 'k' => ParameterType::INTEGER];
        if ($volumeId) {
            $params['vol'] = $volumeId;
            $types['vol'] = ParameterType::INTEGER;
        }
        return $this->normalize($this->db->executeQuery($sql, $params, $types)->fetchAllAssociative());
    }

    private function normalize(array $rows): array
    {
        return array_map(fn($r) => [
            'id' => (int) $r['id'],
            'document_id' => (int) $r['document_id'],
            'content' => (string) $r['content'],
            'page_start' => $r['page_start'] !== null ? (int) $r['page_start'] : null,
            'page_end' => $r['page_end'] !== null ? (int) $r['page_end'] : null,
            'chunk_index' => (int) $r['chunk_index'],
            'title' => (string) $r['title'],
            'slug' => $r['slug'] !== null ? (string) $r['slug'] : null,
            'volume_number' => (int) $r['volume_number'],
            'score' => (float) $r['score'],
        ], $rows);
    }

    /** @return float[]|null */
    public function embed(string $text): ?array
    {
        $ch = curl_init(self::OLLAMA_URL);
        curl_setopt_array($ch, [
            CURLOPT_POST => true,
            CURLOPT_POSTFIELDS => json_encode(['model' => self::MODEL, 'prompt' => $text]),
            CURLOPT_HTTPHEADER => ['Content-Type: application/json'],
            CURLOPT_RETURNTRANSFER => true,
            CURLOPT_TIMEOUT => 30,
        ]);
        $resp = curl_exec($ch);
        $code = curl_getinfo($ch, CURLINFO_HTTP_CODE);
        curl_close($ch);
        if ($code !== 200 || !$resp) {
            return null;
        }
        $emb = json_decode($resp, true)['embedding'] ?? null;
        return is_array($emb) ? $emb : null;
    }
}
