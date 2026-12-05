<?php

declare(strict_types=1);

namespace App\Discovery;

/** Where papers come from (OpenAlex, Semantic Scholar). Raw records; Works shapes them. */
interface PaperDatabase
{
    /** @return array{total: int, works: list<array<string, mixed>>} */
    public function searchOpenAlex(string $query, bool $openAccessOnly, int $page, int $perPage = 20): array;

    /** @return array<string, mixed>|null one work by OpenAlex ID or DOI */
    public function work(string $idOrDoi): ?array;

    /**
     * @param list<string> $ids
     * @return list<array<string, mixed>>
     */
    public function worksByIds(array $ids): array;

    /** @return list<array<string, mixed>> */
    public function citing(string $id, int $limit = 25): array;

    /** @return list<array<string, mixed>> */
    public function searchSemanticScholar(string $query, int $limit = 20): array;
}
