<?php

declare(strict_types=1);

namespace App\Workspace\Command;

use App\Workspace\Repository\InvitationRepository;
use Psr\Clock\ClockInterface;
use Symfony\Component\Console\Attribute\AsCommand;
use Symfony\Component\Console\Command\Command;
use Symfony\Component\Console\Input\InputInterface;
use Symfony\Component\Console\Output\OutputInterface;
use Symfony\Component\Console\Style\SymfonyStyle;

#[AsCommand(
    name: 'app:workspace:purge-ended-invitations',
    description: 'Delete the invitations that ended or expired more than 30 days ago.',
)]
final class PurgeEndedInvitationsCommand extends Command
{
    private const string KEPT_FOR = '30 days';

    public function __construct(
        private readonly InvitationRepository $invitations,
        private readonly ClockInterface $clock,
    ) {
        parent::__construct();
    }

    protected function execute(InputInterface $input, OutputInterface $output): int
    {
        $deleted = $this->invitations->deleteEndedBefore($this->clock->now()->modify('-'.self::KEPT_FOR));

        (new SymfonyStyle($input, $output))->success(sprintf('Deleted %d invitation(s) that ended more than %s ago.', $deleted, self::KEPT_FOR));

        return self::SUCCESS;
    }
}
