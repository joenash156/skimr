<?php

declare(strict_types=1);

namespace App\Export\Http;

use App\Export\BibliographyWriter;
use App\Export\CitationFormatter;
use App\Export\ExportException;
use App\Export\ExportRepository;
use App\Export\WordExporter;
use App\Projects\ProjectRepository;
use App\Research\ResearchService;
use App\Security\ProjectPolicy;
use App\Shared\Exception\NotFoundException;
use App\Shared\Exception\UnauthorizedException;
use App\Shared\Exception\ValidationException;
use App\Shared\Http\RequestAttributes;
use App\Users\User;
use Psr\Http\Message\ResponseInterface;
use Psr\Http\Message\ServerRequestInterface;
use Ramsey\Uuid\Uuid;

/**
 * GET /projects/{id}/export?format=docx|bibtex|ris&style=apa7|mla9|harvard (spec F17).
 * A download: the file is built on request and never stored.
 */
final class ExportController
{
    private const TYPES = [
        'docx' => ['application/vnd.openxmlformats-officedocument.wordprocessingml.document', 'docx'],
        'bibtex' => ['application/x-bibtex; charset=utf-8', 'bib'],
        'ris' => ['application/x-research-info-systems; charset=utf-8', 'ris'],
    ];

    public function __construct(
        private readonly ProjectRepository $projects,
        private readonly ProjectPolicy $policy,
        private readonly ExportRepository $exports,
        private readonly ResearchService $research,
        private readonly WordExporter $word,
        private readonly BibliographyWriter $bibliography,
    ) {
    }

    /** @param array<string, string> $args */
    public function download(ServerRequestInterface $request, ResponseInterface $response, array $args): ResponseInterface
    {
        $user = $request->getAttribute(RequestAttributes::USER);
        if (!$user instanceof User) {
            throw new UnauthorizedException();
        }
        $project = $this->projects->findByUuid($args['projectId'] ?? '', $user->id);
        if ($project === null || !$this->policy->can($user, 'view', $project)) {
            throw new NotFoundException();
        }
        $params = $request->getQueryParams();
        $format = $params['format'] ?? null;
        $style = $params['style'] ?? 'apa7';
        $synthesisId = $params['synthesis_id'] ?? null;
        $errors = [];
        if (!is_string($format) || !isset(self::TYPES[$format])) {
            $errors['format'] = 'validation.invalid';
        }
        if (!is_string($style) || !in_array($style, CitationFormatter::STYLES, true)) {
            $errors['style'] = 'validation.invalid';
        }
        if ($synthesisId !== null && (!is_string($synthesisId) || !Uuid::isValid($synthesisId))) {
            $errors['synthesis_id'] = 'validation.invalid';
        }
        if ($errors !== []) {
            throw new ValidationException($errors);
        }
        /** @var string $format */
        /** @var string $style */
        $sources = $this->exports->sources($project->id);
        if ($sources === []) {
            throw ExportException::noSources();
        }

        if ($format === 'docx') {
            if (!is_string($synthesisId)) {
                $synthesisId = $this->research->syntheses($project)['versions'][0]['id'] ?? null;
            }
            if (!is_string($synthesisId)) {
                throw ExportException::synthesisRequired();
            }
            $body = $this->word->synthesis(
                ['title' => $project->title, 'research_question' => $project->researchQuestion],
                $this->research->synthesis($project, $synthesisId),
                $sources,
                $style,
                $project->language,
            );
            $name = 'synthesis';
        } else {
            $body = $format === 'bibtex' ? $this->bibliography->bibtex($sources) : $this->bibliography->ris($sources);
            $name = 'references';
        }

        [$type, $extension] = self::TYPES[$format];
        $file = self::slug($project->title) . '-' . $name . '.' . $extension;
        $response->getBody()->write($body);

        return $response
            ->withHeader('Content-Type', $type)
            ->withHeader('Content-Disposition', 'attachment; filename="' . $file . '"; filename*=UTF-8\'\'' . rawurlencode($file))
            ->withHeader('Cache-Control', 'no-store');
    }

    private static function slug(string $title): string
    {
        $ascii = (string) (iconv('UTF-8', 'ASCII//TRANSLIT//IGNORE', $title) ?: $title);
        $slug = trim((string) preg_replace('/[^a-z0-9]+/', '-', strtolower($ascii)), '-');

        return $slug === '' ? 'skimr' : substr($slug, 0, 60);
    }
}
