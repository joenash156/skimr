<?php

declare(strict_types=1);

namespace App\Discovery;

use GuzzleHttp\ClientInterface;
use GuzzleHttp\Exception\ClientException;
use RuntimeException;

/**
 * OpenAlex and Semantic Scholar over HTTP (spec 7, F16, F21). Returns their raw
 * JSON records: Works turns them into the API's `Work` shape. Every paper Skimr
 * shows comes from here, never from a language model.
 */
final class ScholarlyClient implements PaperDatabase
{
    private const OPENALEX = 'https://api.openalex.org';
    private const SEMANTIC_SCHOLAR = 'https://api.semanticscholar.org/graph/v1';
    private const S2_FIELDS = 'title,authors,year,venue,citationCount,externalIds,openAccessPdf,abstract,url';

    public function __construct(
        private readonly ClientInterface $http,
        private readonly ?string $openAlexKey = null,
        private readonly ?string $semanticScholarKey = null,
    ) {
    }

    /**
     * @return array{total: int, works: list<array<string, mixed>>}
     */
    public function searchOpenAlex(string $query, bool $openAccessOnly, int $page, int $perPage = 20): array
    {
        $params = ['search' => $query, 'page' => $page, 'per-page' => $perPage];
        if ($openAccessOnly) {
            $params['filter'] = 'open_access.is_oa:true';
        }
        $body = $this->openAlex('/works', $params);

        return [
            'total' => is_int($body['meta']['count'] ?? null) ? $body['meta']['count'] : 0,
            'works' => self::list($body['results'] ?? null),
        ];
    }

    /**
     * One work by OpenAlex ID (`W123`) or DOI (`10.x/y`). Null when OpenAlex has no record.
     *
     * @return array<string, mixed>|null
     */
    public function work(string $idOrDoi): ?array
    {
        $key = str_starts_with($idOrDoi, '10.') ? 'doi:' . $idOrDoi : $idOrDoi;
        try {
            $work = $this->openAlex('/works/' . rawurlencode($key), []);
        } catch (ClientException $exception) {
            if ($exception->getResponse()->getStatusCode() === 404) {
                return null;
            }
            throw $exception;
        }

        return isset($work['id']) ? $work : null;
    }

    /**
     * @param list<string> $ids OpenAlex IDs, at most 50
     * @return list<array<string, mixed>>
     */
    public function worksByIds(array $ids): array
    {
        if ($ids === []) {
            return [];
        }
        $body = $this->openAlex('/works', [
            'filter' => 'openalex_id:' . implode('|', array_slice($ids, 0, 50)),
            'per-page' => min(50, count($ids)),
        ]);

        return self::list($body['results'] ?? null);
    }

    /** @return list<array<string, mixed>> the most cited works that cite $id */
    public function citing(string $id, int $limit = 25): array
    {
        $body = $this->openAlex('/works', [
            'filter' => 'cites:' . $id,
            'sort' => 'cited_by_count:desc',
            'per-page' => $limit,
        ]);

        return self::list($body['results'] ?? null);
    }

    /** @return list<array<string, mixed>> */
    public function searchSemanticScholar(string $query, int $limit = 20): array
    {
        $headers = ['Accept' => 'application/json'];
        if ($this->semanticScholarKey !== null && $this->semanticScholarKey !== '') {
            $headers['x-api-key'] = $this->semanticScholarKey;
        }
        $response = $this->http->request('GET', self::SEMANTIC_SCHOLAR . '/paper/search', [
            'query' => ['query' => $query, 'limit' => $limit, 'fields' => self::S2_FIELDS],
            'headers' => $headers,
        ]);

        return self::list(self::decode((string) $response->getBody())['data'] ?? null);
    }

    /**
     * @param array<string, scalar> $params
     * @return array<string, mixed>
     */
    private function openAlex(string $path, array $params): array
    {
        if ($this->openAlexKey !== null && $this->openAlexKey !== '') {
            $params['api_key'] = $this->openAlexKey;
        }
        $response = $this->http->request('GET', self::OPENALEX . $path, [
            'query' => $params,
            'headers' => ['Accept' => 'application/json'],
        ]);

        return self::decode((string) $response->getBody());
    }

    /** @return array<string, mixed> */
    private static function decode(string $body): array
    {
        $data = json_decode($body, true);
        if (!is_array($data)) {
            throw new RuntimeException('The paper database answered with invalid JSON.');
        }

        /** @var array<string, mixed> $data */
        return $data;
    }

    /** @return list<array<string, mixed>> */
    private static function list(mixed $items): array
    {
        if (!is_array($items)) {
            return [];
        }

        /** @var list<array<string, mixed>> */
        return array_values(array_filter($items, 'is_array'));
    }
}
