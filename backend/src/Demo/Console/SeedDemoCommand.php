<?php

declare(strict_types=1);

namespace App\Demo\Console;

use App\Demo\DemoProject;
use App\Users\UserRepository;
use Symfony\Component\Console\Attribute\AsCommand;
use Symfony\Component\Console\Command\Command;
use Symfony\Component\Console\Input\InputInterface;
use Symfony\Component\Console\Input\InputOption;
use Symfony\Component\Console\Output\OutputInterface;
use Throwable;

/**
 * Gives an existing account the demo project with all results ready (R6, spec 21):
 *
 *     php bin/console app:seed-demo --email=you@example.com
 *
 * Run it again for a fresh copy; earlier copies are left alone.
 */
#[AsCommand(name: 'app:seed-demo', description: 'Copy the pre-computed demo project into an existing account')]
final class SeedDemoCommand extends Command
{
    public function __construct(
        private readonly DemoProject $demo,
        private readonly UserRepository $users,
    ) {
        parent::__construct();
    }

    protected function configure(): void
    {
        $this
            ->addOption('email', null, InputOption::VALUE_REQUIRED, 'Email of the account that gets the project')
            ->addOption('file', null, InputOption::VALUE_REQUIRED, 'Fixture path (default: the bundled demo project)');
    }

    protected function execute(InputInterface $input, OutputInterface $output): int
    {
        $email = mb_strtolower(trim((string) $input->getOption('email')));
        $user = $email === '' ? null : $this->users->findByEmail($email);
        if ($user === null) {
            $output->writeln('<error>--email must belong to an existing account.</error>');

            return Command::INVALID;
        }
        try {
            $file = $input->getOption('file');
            $uuid = $this->demo->import($user, DemoProject::readFixture(is_string($file) && $file !== '' ? $file : DemoProject::FIXTURE));
        } catch (Throwable $exception) {
            $output->writeln('<error>' . $exception->getMessage() . '</error>');

            return Command::FAILURE;
        }
        $output->writeln('Demo project created: /app/projects/' . $uuid);

        return Command::SUCCESS;
    }
}
