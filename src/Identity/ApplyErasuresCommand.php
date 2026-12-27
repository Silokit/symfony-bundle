<?php

declare(strict_types=1);

namespace SiloKit\Symfony\Identity;

use Symfony\Component\Console\Command\Command;
use Symfony\Component\Console\Input\InputInterface;
use Symfony\Component\Console\Output\OutputInterface;

/** `silokit:erasure:apply` (D68): PersonErasureWorker::apply() once; registered where symfony/console is installed. */
final class ApplyErasuresCommand extends Command
{
    public function __construct(private readonly PersonErasureWorker $worker)
    {
        parent::__construct('silokit:erasure:apply');
        $this->setDescription('Applies ordered PERSON erasures (tombstones in the Hub and each Silo, then the final Hub step).');
    }

    protected function execute(InputInterface $input, OutputInterface $output): int
    {
        $r = $this->worker->apply();
        $output->writeln(sprintf('applied %d, failed %d, completed %d', $r['applied'], $r['failed'], $r['completed']));

        return $r['failed'] === 0 ? Command::SUCCESS : Command::FAILURE;
    }
}
