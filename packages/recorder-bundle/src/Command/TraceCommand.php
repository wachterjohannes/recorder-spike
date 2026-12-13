<?php

declare(strict_types=1);

namespace Recorder\Bundle\Command;

use Recorder\Cli\Commands;
use Symfony\Component\Console\Attribute\AsCommand;
use Symfony\Component\Console\Command\Command;
use Symfony\Component\Console\Input\InputArgument;
use Symfony\Component\Console\Input\InputInterface;
use Symfony\Component\Console\Input\InputOption;
use Symfony\Component\Console\Output\OutputInterface;

#[AsCommand(name: 'recorder:trace', description: 'One trace: span tree, durations and derived findings')]
final class TraceCommand extends Command
{
    public function __construct(private readonly Commands $commands)
    {
        parent::__construct();
    }

    protected function configure(): void
    {
        $this
            ->addArgument('id', InputArgument::REQUIRED, 'Trace ID')
            ->addOption('span', null, InputOption::VALUE_REQUIRED, 'One span with all attributes')
            ->addOption('format', null, InputOption::VALUE_REQUIRED, 'json or table', 'json');
    }

    protected function execute(InputInterface $input, OutputInterface $output): int
    {
        try {
            $text = $this->commands->trace($input->getArgument('id'), ['span' => $input->getOption('span'), 'format' => $input->getOption('format')]);
        } catch (\InvalidArgumentException $e) {
            $output->writeln('<error>'.$e->getMessage().'</error>');

            return Command::FAILURE;
        }
        $output->write($text, false, OutputInterface::OUTPUT_RAW);

        return Command::SUCCESS;
    }
}
