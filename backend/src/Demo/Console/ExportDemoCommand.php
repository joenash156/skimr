<?php

declare(strict_types=1);

namespace App\Demo\Console;

use App\Demo\DemoProject;
use Symfony\Component\Console\Attribute\AsCommand;
use Symfony\Component\Console\Command\Command;
use Symfony\Component\Console\Input\InputInterface;
use Symfony\Component\Console\Input\InputOption;
use Symfony\Component\Console\Output\OutputInterface;
use Throwable;

/**
 * Saves a project built with the real pipeline as the demo fixture (P1, local only):
 *
 *     php bin/console app:demo-export --project=<uuid>
 */
#[AsCommand(name: 'app:demo-export', description: 'Save a project as the demo fixture that app:seed-demo copies')]
final class ExportDemoCommand extends Command
{
    public function __construct(private readonly DemoProject $demo)
    {
        parent::__construct();
    }

    protected function configure(): void
    {
        $this
            ->addOption('project', null, InputOption::VALUE_REQUIRED, 'The project UUID')
            ->addOption('out', null, InputOption::VALUE_REQUIRED, 'Where to write it (default: the bundled fixture)');
    }

    protected function execute(InputInterface $input, OutputInterface $output): int
    {
        try {
            $data = $this->demo->export(trim((string) $input->getOption('project')));
            $out = $input->getOption('out');
            $path = is_string($out) && $out !== '' ? $out : DemoProject::FIXTURE;
            file_put_contents($path, json_encode($data, JSON_THROW_ON_ERROR | JSON_PRETTY_PRINT | JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES | JSON_INVALID_UTF8_SUBSTITUTE) . "\n");
        } catch (Throwable $exception) {
            $output->writeln('<error>' . $exception->getMessage() . '</error>');

            return Command::FAILURE;
        }
        $output->writeln(sprintf('Exported %d sources to %s', count($data['sources']), $path));

        return Command::SUCCESS;
    }
}
