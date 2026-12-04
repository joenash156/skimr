<?php

declare(strict_types=1);

namespace App\Sources\Http;

use App\Ai\AiJobRepository;
use App\Ai\Job;
use App\Media\CloudinaryService;
use App\Projects\Project;
use App\Projects\ProjectRepository;
use App\Shared\Clock\Clock;
use App\Shared\Exception\NotFoundException;
use App\Shared\Exception\UnauthorizedException;
use App\Shared\Exception\ValidationException;
use App\Shared\Http\JsonResponder;
use App\Shared\Http\RequestAttributes;
use App\Shared\Translator;
use App\Security\ProjectPolicy;
use App\Sources\Source;
use App\Sources\SourceRepository;
use App\Sources\SourceService;
use App\Users\User;
use Psr\Http\Message\ResponseInterface;
use Psr\Http\Message\ServerRequestInterface;
use Psr\Http\Message\UploadedFileInterface;

final class SourceController
{
    private const SOURCE_TYPES = ['pdf', 'images', 'url', 'text', 'discovered'];
    private const SOURCE_STATUSES = ['uploaded', 'processing', 'ready', 'failed', 'unreadable', 'abstract_only'];
    private const WORK_TYPES = ['journal_article', 'book', 'chapter', 'report', 'web_page', 'thesis', 'other'];

    public function __construct(
        private readonly SourceRepository $sources,
        private readonly ProjectRepository $projects,
        private readonly ProjectPolicy $policy,
        private readonly SourceService $sourceService,
        private readonly AiJobRepository $jobs,
        private readonly CloudinaryService $cloudinary,
        private readonly JsonResponder $json,
        private readonly Translator $translator,
        private readonly Clock $clock,
    ) {
    }

    /** @param array<string, string> $args */
    public function index(ServerRequestInterface $request, ResponseInterface $response, array $args): ResponseInterface
    {
        $user = $this->currentUser($request);
        $project = $this->project($args['projectId'] ?? '', $user);
        $params = $request->getQueryParams();
        $type = $params['type'] ?? null;
        $status = $params['status'] ?? null;
        $errors = [];
        if ($type !== null && (!is_string($type) || !in_array($type, self::SOURCE_TYPES, true))) {
            $errors['type'] = 'validation.invalid';
        }
        if ($status !== null && (!is_string($status) || !in_array($status, self::SOURCE_STATUSES, true))) {
            $errors['status'] = 'validation.invalid';
        }
        if ($errors !== []) {
            throw new ValidationException($errors);
        }

        $sources = $this->sources->listForProject(
            $user,
            $project,
            is_string($type) ? $type : null,
            is_string($status) ? $status : null,
        );
        $data = array_map(fn (Source $source): array => $this->present($source, $user), $sources);

        return $this->json->success($response, $data);
    }

    /** @param array<string, string> $args */
    public function create(ServerRequestInterface $request, ResponseInterface $response, array $args): ResponseInterface
    {
        $user = $this->currentUser($request);
        $project = $this->project($args['projectId'] ?? '', $user);
        $body = $request->getParsedBody();
        $type = is_array($body) ? ($body['type'] ?? null) : null;
        if ($type !== 'pdf') {
            throw new ValidationException(['type' => 'sources.type.unsupported']);
        }
        $file = $request->getUploadedFiles()['file'] ?? null;
        if (!$file instanceof UploadedFileInterface) {
            throw new ValidationException(['file' => 'validation.required']);
        }

        $created = $this->sourceService->addPdf($user, $project, $file);
        $source = $created['source'];
        $job = $created['job'];

        return $this->json->created($response, [
            'source' => $this->present($source, $user, $job),
            'job' => $job->toArray(),
        ]);
    }

    /** @param array<string, string> $args */
    public function show(ServerRequestInterface $request, ResponseInterface $response, array $args): ResponseInterface
    {
        $user = $this->currentUser($request);
        $project = $this->project($args['projectId'] ?? '', $user);
        $source = $this->source($args['sourceId'] ?? '', $user, $project, 'view');

        return $this->json->success($response, $this->present($source, $user));
    }

    /** @param array<string, string> $args */
    public function update(ServerRequestInterface $request, ResponseInterface $response, array $args): ResponseInterface
    {
        $user = $this->currentUser($request);
        $project = $this->project($args['projectId'] ?? '', $user);
        $source = $this->source($args['sourceId'] ?? '', $user, $project, 'edit');
        $values = $this->metadataValues($request);
        $source = $this->sources->updateMetadata($user, $project, $source, $values);

        return $this->json->success($response, $this->present($source, $user));
    }

    /** @param array<string, string> $args */
    public function delete(ServerRequestInterface $request, ResponseInterface $response, array $args): ResponseInterface
    {
        $user = $this->currentUser($request);
        $project = $this->project($args['projectId'] ?? '', $user);
        $source = $this->source($args['sourceId'] ?? '', $user, $project, 'edit');
        foreach ($this->sources->filesFor($user, $project, $source) as $file) {
            $this->cloudinary->delete($file['cloudinary_public_id']);
        }
        $this->sources->delete($user, $project, $source);

        return $this->json->noContent($response);
    }

    /** @param array<string, string> $args */
    public function files(ServerRequestInterface $request, ResponseInterface $response, array $args): ResponseInterface
    {
        $user = $this->currentUser($request);
        $project = $this->project($args['projectId'] ?? '', $user);
        $source = $this->source($args['sourceId'] ?? '', $user, $project, 'view');
        $expiresAt = $this->clock->now()->setTimezone(new \DateTimeZone('UTC'))->modify('+10 minutes');
        $files = array_map(
            fn (array $file): array => [
                'ordinal' => $file['ordinal'],
                'kind' => $file['kind'],
                'mime' => $file['mime'],
                'bytes' => $file['bytes'],
                'url' => $this->cloudinary->signedUrl($file['cloudinary_public_id'], 600),
                'expires_at' => $expiresAt->format(DATE_ATOM),
            ],
            $this->sources->filesFor($user, $project, $source),
        );

        return $this->json->success($response, $files);
    }

    /** @param array<string, string> $args */
    public function retry(ServerRequestInterface $request, ResponseInterface $response, array $args): ResponseInterface
    {
        $user = $this->currentUser($request);
        $project = $this->project($args['projectId'] ?? '', $user);
        $source = $this->source($args['sourceId'] ?? '', $user, $project, 'edit');
        $retried = $this->sourceService->retry($user, $project, $source);

        return $this->json->success($response, [
            'source' => $this->present($retried['source'], $user, $retried['job']),
            'job' => $retried['job']->toArray(),
        ], [], 202);
    }

    private function project(string $uuid, User $user): Project
    {
        $project = $this->projects->findByUuid($uuid, $user->id) ?? throw new NotFoundException();
        $this->assertCan($user, 'view', $project);

        return $project;
    }

    private function source(string $uuid, User $user, Project $project, string $ability): Source
    {
        return $this->sources->findByUuid($user, $project, $uuid, $ability) ?? throw new NotFoundException();
    }

    /** @return array<string, mixed> */
    private function present(Source $source, User $user, ?Job $job = null): array
    {
        $latest = $job ?? $this->jobs->latestForSource($source->id);
        $message = $source->errorCode === null
            ? null
            : $this->translator->trans('sources.error.' . $source->errorCode, [], $user->locale);

        return $source->toArray($message, $latest?->toArray());
    }

    private function assertCan(User $user, string $ability, Project $project): void
    {
        if (!$this->policy->can($user, $ability, $project)) {
            throw new NotFoundException();
        }
    }

    private function currentUser(ServerRequestInterface $request): User
    {
        $user = $request->getAttribute(RequestAttributes::USER);
        if (!$user instanceof User) {
            throw new UnauthorizedException();
        }
        return $user;
    }

    /** @return array<string, mixed> */
    private function metadataValues(ServerRequestInterface $request): array
    {
        $body = $request->getParsedBody();
        if (!is_array($body)) {
            throw new ValidationException(['body' => 'validation.invalid']);
        }
        $allowed = ['title', 'authors', 'year', 'venue', 'publisher', 'page_range', 'doi', 'work_type'];
        $errors = [];
        foreach ($body as $key => $_) {
            if (!in_array((string) $key, $allowed, true)) {
                $errors[(string) $key] = 'validation.invalid';
            }
        }
        if ($body === []) {
            $errors['body'] = 'validation.invalid';
        }

        $values = [];
        foreach (['title' => 500, 'venue' => 300, 'publisher' => 300, 'page_range' => 100, 'doi' => 255] as $field => $limit) {
            if (!array_key_exists($field, $body)) {
                continue;
            }
            $value = $body[$field];
            if ($field === 'title') {
                if (!is_string($value)) {
                    $errors[$field] = 'validation.invalid';
                    continue;
                }
                $trimmed = trim($value);
                if ($trimmed === '' || mb_strlen($trimmed) > $limit) {
                    $errors[$field] = $trimmed === '' ? 'validation.invalid' : 'validation.too_long';
                    continue;
                }
                $values[$field] = $trimmed;
                continue;
            }
            if ($value !== null && !is_string($value)) {
                $errors[$field] = 'validation.invalid';
                continue;
            }
            if (is_string($value) && mb_strlen($value) > $limit) {
                $errors[$field] = 'validation.too_long';
                continue;
            }
            $values[$field] = $value;
        }
        if (array_key_exists('year', $body)) {
            $year = $body['year'];
            if ($year !== null && (!is_int($year) || $year < 1000 || $year > 2100)) {
                $errors['year'] = 'validation.invalid';
            } else {
                $values['year'] = $year;
            }
        }
        if (array_key_exists('work_type', $body)) {
            if (!is_string($body['work_type']) || !in_array($body['work_type'], self::WORK_TYPES, true)) {
                $errors['work_type'] = 'validation.invalid';
            } else {
                $values['work_type'] = $body['work_type'];
            }
        }
        if (array_key_exists('authors', $body)) {
            $authors = $body['authors'];
            if (!is_array($authors) || !array_is_list($authors) || count($authors) > 50) {
                $errors['authors'] = 'validation.invalid';
            } else {
                $normalized = [];
                foreach ($authors as $index => $author) {
                    if (
                        !is_array($author)
                        || !is_string($author['given'] ?? null)
                        || !is_string($author['family'] ?? null)
                        || mb_strlen($author['given']) > 120
                        || mb_strlen($author['family']) > 120
                    ) {
                        $errors['authors.' . $index] = 'validation.invalid';
                        continue;
                    }
                    $normalized[] = ['given' => trim($author['given']), 'family' => trim($author['family'])];
                }
                $values['authors'] = $normalized;
            }
        }
        if ($errors !== []) {
            throw new ValidationException($errors);
        }

        return $values;
    }
}
