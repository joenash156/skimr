<?php

declare(strict_types=1);

namespace App\Export;

use App\Shared\Translator;
use PhpOffice\PhpWord\IOFactory;
use PhpOffice\PhpWord\PhpWord;
use PhpOffice\PhpWord\Settings;

/**
 * The synthesis as a Word document (spec F17): theme headings, findings with
 * their in-text citation and the exact quote, AI interpretations in shaded
 * boxes that say which findings they rest on, then the reference list.
 * Generated on request and never stored (spec 16).
 */
final class WordExporter
{
    private const SHADE = 'EEF2FF';
    private const ACCENT = '3730A3';

    public function __construct(
        private readonly CitationFormatter $citations,
        private readonly Translator $translator,
    ) {
    }

    /**
     * @param array{title: string, research_question: ?string} $project
     * @param array<string, mixed> $synthesis the `Synthesis` shape from ResearchService::synthesis()
     * @param list<array<string, mixed>> $sources from ExportRepository::sources()
     * @return string the .docx bytes
     */
    public function synthesis(array $project, array $synthesis, array $sources, string $style, string $locale): string
    {
        Settings::setOutputEscapingEnabled(true);
        $t = fn (string $key, array $params = []): string => $this->translator->trans('export.docx.' . $key, $params, $locale);
        $byId = [];
        foreach ($sources as $source) {
            $byId[$source['id']] = $source;
        }

        $word = new PhpWord();
        $word->setDefaultFontName('Calibri');
        $word->setDefaultFontSize(11);
        $word->getSettings()->setThemeFontLang(new \PhpOffice\PhpWord\Style\Language(match ($locale) {
            'fr' => 'fr-FR',
            'es' => 'es-ES',
            default => 'en-GB',
        }));
        $word->addTitleStyle(0, ['size' => 22, 'bold' => true], ['spaceAfter' => 120]);
        $word->addTitleStyle(1, ['size' => 15, 'bold' => true, 'color' => '111827'], ['spaceBefore' => 360, 'spaceAfter' => 120, 'keepNext' => true]);
        $word->getDocInfo()->setTitle($project['title'])->setCreator('Skimr');

        $section = $word->addSection(['marginTop' => 1200, 'marginBottom' => 1200, 'marginLeft' => 1300, 'marginRight' => 1300]);
        $section->addTitle($project['title'], 0);
        $meta = $t('version', [
            'version' => (string) $synthesis['version'],
            'date' => (new \DateTimeImmutable((string) $synthesis['created_at']))->format('j M Y'),
        ]);
        $section->addText($meta, ['color' => '6B7280', 'size' => 10], ['spaceAfter' => 200]);
        if (($project['research_question'] ?? null) !== null && trim((string) $project['research_question']) !== '') {
            $run = $section->addTextRun(['spaceAfter' => 200]);
            $run->addText($t('question') . ' ', ['bold' => true]);
            $run->addText((string) $project['research_question'], ['italic' => true]);
        }
        $section->addText($t('how_to_read'), ['size' => 9, 'color' => '6B7280'], ['spaceAfter' => 240]);

        // Findings are numbered in reading order, so interpretations can say which ones they rest on.
        $numbers = [];
        $count = 0;
        foreach ($synthesis['items'] as $item) {
            if ($item['kind'] === 'finding') {
                $numbers[$item['key']] = ++$count;
            }
        }
        $cited = [];
        foreach ($synthesis['items'] as $item) {
            switch ($item['kind']) {
                case 'heading':
                    $section->addTitle((string) $item['text'], 1);
                    break;
                case 'finding':
                    $finding = $item['finding'];
                    $source = $byId[$finding['source']['id']] ?? null;
                    $cited[$finding['source']['id']] = true;
                    $run = $section->addTextRun(['spaceBefore' => 120, 'spaceAfter' => 40]);
                    $run->addText('[' . $numbers[$item['key']] . '] ', ['bold' => true, 'color' => self::ACCENT]);
                    $run->addText((string) $finding['text']);
                    if ($source !== null) {
                        $run->addText(' ' . $this->citations->inText($source, $style, is_int($finding['page']) ? $finding['page'] : null));
                    }
                    $section->addText(
                        '“' . $finding['quote'] . '”' . (is_int($finding['page']) ? ' (' . $t('page', ['page' => (string) $finding['page']]) . ')' : ''),
                        ['italic' => true, 'color' => '4B5563', 'size' => 10],
                        ['indentation' => ['left' => 360], 'spaceAfter' => 120],
                    );
                    break;
                case 'interpretation':
                    $refs = array_map(static fn (int $key): string => (string) ($numbers[$key] ?? '?'), $item['supported_by'] ?? []);
                    $table = $section->addTable(['borderSize' => 6, 'borderColor' => 'C7D2FE', 'cellMargin' => 140, 'width' => 5000, 'unit' => 'pct']);
                    $table->addRow();
                    $cell = $table->addCell(9000, ['bgColor' => self::SHADE]);
                    $cell->addText($t('interpretation'), ['bold' => true, 'size' => 9, 'color' => self::ACCENT, 'allCaps' => true]);
                    $cell->addText((string) $item['text']);
                    $cell->addText($t('based_on', ['findings' => implode(', ', $refs)]), ['size' => 9, 'color' => '6B7280']);
                    $section->addTextBreak();
                    break;
                default: // the user's own notes
                    $section->addText((string) $item['text'], [], ['spaceAfter' => 120]);
            }
        }

        $section->addTitle($t('references'), 1);
        $listed = array_values(array_filter($sources, static fn (array $source): bool => isset($cited[$source['id']])));
        usort($listed, fn (array $a, array $b): int => strcasecmp($this->citations->referenceText($a, $style), $this->citations->referenceText($b, $style)));
        foreach ($listed as $source) {
            $run = $section->addTextRun(['indentation' => ['left' => 720, 'hanging' => 720], 'spaceAfter' => 120]);
            foreach ($this->citations->reference($source, $style) as [$text, $italic]) {
                $run->addText($text, $italic ? ['italic' => true] : []);
            }
        }
        $section->addText($t('footer'), ['size' => 8, 'color' => '9CA3AF'], ['spaceBefore' => 360]);

        $path = tempnam(sys_get_temp_dir(), 'skimr-docx-');
        if ($path === false) {
            throw new \RuntimeException('No temporary file for the export.');
        }
        try {
            IOFactory::createWriter($word, 'Word2007')->save($path);
            $bytes = file_get_contents($path);
        } finally {
            @unlink($path);
        }

        return is_string($bytes) ? $bytes : throw new \RuntimeException('The export could not be written.');
    }
}
