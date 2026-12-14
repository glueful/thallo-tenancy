<?php

declare(strict_types=1);

namespace Thallo\Tenancy\Console;

use Glueful\Console\BaseCommand;
use Symfony\Component\Console\Attribute\AsCommand;
use Symfony\Component\Console\Input\InputInterface;
use Symfony\Component\Console\Input\InputOption;
use Symfony\Component\Console\Output\OutputInterface;
use Thallo\Tenancy\Enablement\EnablementStep;
use Thallo\Tenancy\Enablement\TenancyEnablement;

#[AsCommand(name: 'thallo:tenancy:status', description: 'Show multi-tenancy enablement status.')]
final class TenancyStatusCommand extends BaseCommand
{
    protected function configure(): void
    {
        $this->addOption('json', null, InputOption::VALUE_NONE, 'Print the raw status as JSON, for scripts');
    }

    protected function execute(InputInterface $input, OutputInterface $output): int
    {
        $status = $this->getService(TenancyEnablement::class)->status();
        StatusOutput::write($output, $status->toArray(), (bool) $input->getOption('json'));

        if ($status->waitingFor !== []) {
            $this->warning('Workspaces are not on yet, and content cannot be changed until they are. See '
                . '"waiting for" above, then run php glueful thallo:tenancy:enable.');
        } elseif ($status->step === EnablementStep::RELOADING) {
            $this->warning('Nothing is missing. Run php glueful thallo:tenancy:enable to finish; content cannot be '
                . 'changed until then.');
        } elseif ($status->step === EnablementStep::FINALIZING) {
            $this->warning('A crash-recovery finalization is pending; run thallo:tenancy:enable.');
        } elseif ($status->step->needsFreshBoot()) {
            $this->warning('A fresh process is required to continue enablement.');
        }

        return $status->step === EnablementStep::FAILED ? self::FAILURE : self::SUCCESS;
    }
}
