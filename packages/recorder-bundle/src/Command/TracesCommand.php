<?php

declare(strict_types=1);

namespace Recorder\Bundle\Command;

use Recorder\Cli\Commands;
use Symfony\Component\Console\Attribute\AsCommand;
use Symfony\Component\Console\Command\Command;
use Symfony\Component\Console\Input\InputInterface;
use Symfony\Component\Console\Input\InputOption;
use Symfony\Component\Console\Output\OutputInterface;

#[AsCommand(name: 'recorder:traces', description: 'Summaries of recent traces')]
final class TracesCommand extends Command
{
    public function __construct(private readonly Commands $commands)
    {
        parent::__construct();
    }

    protected function configure(): void
    {
        $this
            ->addOption('type', null, InputOption::VALUE_REQUIRED, 'http, console or messenger')
            ->addOption('route', null, InputOption::VALUE_REQUIRED, 'Part of the route or name')
            ->addOption('status', null, InputOption::VALUE_REQUIRED, 'ok or error')
            ->addOption('slower-than', null, InputOption::VALUE_REQUIRED, 'Minimum duration in ms')
            ->addOption('since', null, InputOption::VALUE_REQUIRED, 'Date string, e.g. "-1 hour"')
            ->addOption('limit', null, InputOption::VALUE_REQUIRED, 'Maximum number of traces', '20')
            ->addOption('format', null, InputOption::VALUE_REQUIRED, 'json or table', 'json');
    }

    protected function execute(InputInterface $input, OutputInterface $output): int
    {
        $options = [];
        foreach (['type', 'route', 'status', 'slower-than', 'since', 'limit', 'format'] as $name) {
            $options[$name] = $input->getOption($name);
        }
        $output->write($this->commands->traces($options), false, OutputInterface::OUTPUT_RAW);

        return Command::SUCCESS;
    }
}
