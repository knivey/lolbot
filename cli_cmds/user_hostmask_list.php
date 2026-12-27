<?php
namespace lolbot\cli_cmds;
/**
 * @psalm-suppress InvalidGlobal
 */
global $entityManager;

use Symfony\Component\Console\Attribute\AsCommand;
use Symfony\Component\Console\Command\Command;
use Symfony\Component\Console\Input\InputArgument;
use Symfony\Component\Console\Input\InputInterface;
use Symfony\Component\Console\Output\OutputInterface;
use lolbot\entities\Network;
use lolbot\entities\User;
use lolbot\entities\UserHostmask;
use library\user\DoctrineUserRepo;

#[AsCommand("user:hostmask_list")]
class user_hostmask_list extends Command
{
    protected function configure(): void
    {
        $this->addArgument("network", InputArgument::REQUIRED, "Network name");
        $this->addArgument("name", InputArgument::REQUIRED, "User name");
    }

    protected function execute(InputInterface $input, OutputInterface $output): int {
        global $entityManager;

        $resolved = $this->resolveSide($input, $output);
        if ($resolved === null) {
            return Command::FAILURE;
        }
        [$network, $user] = $resolved;

        $hostmasks = $entityManager->getRepository(UserHostmask::class)->findBy(
            ["user_id" => $user->id],
            ["mask" => "ASC"]
        );
        if ($hostmasks === []) {
            $output->writeln("No hostmasks for {$user->name} on {$network->name}");
            return Command::SUCCESS;
        }
        $output->writeln("Hostmasks for {$user->name} on {$network->name}:");
        foreach ($hostmasks as $hostmask) {
            if (!$hostmask instanceof UserHostmask) {
                // unreachable while the user_hostmasks table is the repo's source
                continue;
            }
            $created = $hostmask->created->format("Y-m-d H:i:s");
            $output->writeln("  {$hostmask->mask} (added by {$hostmask->addedBy}, $created)");
        }
        return Command::SUCCESS;
    }

    /**
     * Resolve the target: network by name (case-insensitive), then the
     * user row by lowered account name. Writes the user_flags style
     * error line and returns null when either lookup misses.
     *
     * @return array{0: Network, 1: User}|null
     */
    private function resolveSide(InputInterface $input, OutputInterface $output): ?array
    {
        global $entityManager;

        $networkName = $input->getArgument("network");
        if (!is_string($networkName)) {
            throw new \LogicException("'network' argument must be a string");
        }
        $name = $input->getArgument("name");
        if (!is_string($name)) {
            throw new \LogicException("'name' argument must be a string");
        }

        // Networks are a tiny table; match case-insensitively in PHP so
        // mb case-folding applies regardless of the db's LOWER() semantics.
        $network = null;
        foreach ($entityManager->getRepository(Network::class)->findAll() as $net) {
            if (mb_strtolower($net->name) === mb_strtolower($networkName)) {
                $network = $net;
                break;
            }
        }
        if (!$network) {
            $output->writeln("<error>No network by name $networkName</error>");
            return null;
        }

        $ref = (new DoctrineUserRepo($entityManager))->findForNetwork($network->id, mb_strtolower($name));
        if ($ref === null) {
            $output->writeln("<error>No user $name on network {$network->name}</error>");
            return null;
        }
        // findForNetwork's interface promise is only {id}; hydrate the
        // full row for the output strings
        $user = $entityManager->find(User::class, $ref->id);
        if (!$user instanceof User) {
            // unreachable while the users table is the repo's source
            $output->writeln("<error>No user $name on network {$network->name}</error>");
            return null;
        }
        return [$network, $user];
    }
}
