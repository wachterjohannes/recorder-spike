<?php

declare(strict_types=1);

namespace App\Command;

use Doctrine\DBAL\Connection;
use Symfony\Component\Console\Attribute\AsCommand;
use Symfony\Component\Console\Command\Command;
use Symfony\Component\Console\Input\InputArgument;
use Symfony\Component\Console\Input\InputInterface;
use Symfony\Component\Console\Output\OutputInterface;

/**
 * Stands in for a cron job. With "broken" it runs a query that fails, so the demo has a failed command.
 */
#[AsCommand(name: 'app:report', description: 'Count articles and comments')]
final class ReportCommand extends Command
{
    public function __construct(private readonly Connection $connection)
    {
        parent::__construct();
    }

    protected function configure(): void
    {
        $this->addArgument('what', InputArgument::OPTIONAL, 'totals or broken', 'totals');
    }

    protected function execute(InputInterface $input, OutputInterface $output): int
    {
        if ('broken' === $input->getArgument('what')) {
            $this->connection->fetchOne('SELECT COUNT(*) FROM table_that_does_not_exist');
        }
        $output->writeln(\sprintf('%d articles, %d comments', $this->connection->fetchOne('SELECT COUNT(*) FROM article'), $this->connection->fetchOne('SELECT COUNT(*) FROM comment')));

        return Command::SUCCESS;
    }
}
