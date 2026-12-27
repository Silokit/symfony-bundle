<?php

declare(strict_types=1);

namespace SiloKit\Symfony\Database;

use SiloKit\Contracts\Context\SiloResolver;
use SiloKit\Contracts\Database\AppendOnlyExpiry;
use SiloKit\Symfony\Auth\SignInBridge;
use Symfony\Component\Console\Command\Command;
use Symfony\Component\Console\Input\InputArgument;
use Symfony\Component\Console\Input\InputInterface;
use Symfony\Component\Console\Input\InputOption;
use Symfony\Component\Console\Output\OutputInterface;

/**
 * `silokit:append-only:expire <table> [--silo=…]… [--limit=…]` (D70): deletes the expired rows of one of the
 * application's expiring append-only tables, in each Silo named (the bundle's Silo by default), as that Silo's
 * integration principal. It needs Policy `EXPIRE` on `<table>`. A Silo under a legal hold is skipped and reported.
 * Safe to repeat; run it daily.
 */
final class ExpireAppendOnlyCommand extends Command
{
    public function __construct(
        private readonly AppendOnlyExpiry $expiry,
        private readonly SiloResolver $resolver,
        private readonly SignInBridge $bridge,
    ) {
        parent::__construct('silokit:append-only:expire');
        $this->setDescription('Deletes the expired rows of an expiring append-only table (D70).')
            ->addArgument('table', InputArgument::REQUIRED, 'The application table, marked with silokit_append_only_expires()')
            ->addOption('silo', null, InputOption::VALUE_REQUIRED | InputOption::VALUE_IS_ARRAY, 'A Silo with an integration principal (default: the bundle\'s)')
            ->addOption('limit', null, InputOption::VALUE_REQUIRED, 'At most this many rows per Silo', '10000');
    }

    protected function execute(InputInterface $input, OutputInterface $output): int
    {
        $table = (string) $input->getArgument('table');
        $silos = (array) $input->getOption('silo');
        $failed = false;
        foreach ($silos === [] ? [null] : $silos as $silo) {
            $context = $this->resolver->resolve($this->bridge->integrationRequest($silo));
            try {
                $n = $this->expiry->expire($context, $table, (int) $input->getOption('limit'));
                $output->writeln(sprintf('%s: %s, %d expired', $context->siloId->value, $table, $n));
            } catch (\SiloKit\Contracts\Error\SiloKitException $e) {
                $output->writeln(sprintf('%s: %s, not expired (%s: %s)', $context->siloId->value, $table, $e->errorCode->value, $e->getMessage()));
                $failed = true;
            }
        }

        return $failed ? Command::FAILURE : Command::SUCCESS;
    }
}
