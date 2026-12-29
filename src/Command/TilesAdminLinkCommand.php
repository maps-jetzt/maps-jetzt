<?php declare(strict_types=1);

namespace App\Command;

use App\Repository\TileAdminInvitationRepository;
use App\Security\PasskeyCeremony;
use Symfony\Component\Console\Attribute\AsCommand;
use Symfony\Component\Console\Command\Command;
use Symfony\Component\Console\Input\InputInterface;
use Symfony\Component\Console\Output\OutputInterface;
use Symfony\Component\Routing\Generator\UrlGeneratorInterface;

#[AsCommand(
    name: 'app:tiles:admin-link',
    description: 'Create a one-time link to register a passkey for the tile admin area',
)]
class TilesAdminLinkCommand extends Command
{
    public function __construct(
        private readonly TileAdminInvitationRepository $invitations,
        private readonly PasskeyCeremony $ceremony,
        private readonly UrlGeneratorInterface $urls,
    ) {
        parent::__construct();
    }

    protected function execute(InputInterface $input, OutputInterface $output): int
    {
        $output->writeln($this->ceremony->origin() . $this->urls->generate('tiles_admin_register', ['_fragment' => $this->invitations->issue()]));
        $output->writeln(\sprintf('Valid once, for %d minutes. Any earlier link is void.', TileAdminInvitationRepository::LIFETIME_MINUTES));

        return Command::SUCCESS;
    }
}
