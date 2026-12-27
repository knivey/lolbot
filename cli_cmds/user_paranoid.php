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
use library\user\DoctrineUserHostmaskRepo;
use library\user\DoctrineUserRepo;

#[AsCommand("user:paranoid")]
class user_paranoid extends Command
{
    protected function configure(): void
    {
        $this->addArgument("network", InputArgument::REQUIRED, "Network name");
        $this->addArgument("name", InputArgument::REQUIRED, "User name");
        $this->addArgument("state", InputArgument::REQUIRED, "Paranoid state: on or off");
    }

    protected function execute(InputInterface $input, OutputInterface $output): int {
        global $entityManager;

        $stateArg = $input->getArgument("state");
        if (!is_string($stateArg)) {
            throw new \LogicException("'state' argument must be a string");
        }

        $resolved = $this->resolveSide($input, $output);
        if ($resolved === null) {
            return Command::FAILURE;
        }
        [$network, $user] = $resolved;

        // same state grammar as the IRC .paranoid command: on/off
        // matched case-insensitively, anything else is a usage error
        $state = strtolower($stateArg);
        if ($state === "on") {
            $user->paranoid = true;
        } elseif ($state === "off") {
            $user->paranoid = false;
        } else {
            $output->writeln("<error>usage: user:paranoid <network> <name> <on|off></error>");
            return Command::FAILURE;
        }
        $entityManager->persist($user);
        $entityManager->flush();

        if ($user->paranoid) {
            // paranoid forces manual auth each connect: any stored mask
            // would keep resolving through the hostmask engine, so drop
            // them now, exactly like the IRC .paranoid on does (the
            // engine also skips paranoid-owned rows as a second line of
            // defense for masks stored before the toggle)
            $removed = $entityManager->getRepository(UserHostmask::class)->count(["user_id" => $user->id]);
            (new DoctrineUserHostmaskRepo($entityManager))->deleteForUser($user->id);
            $output->writeln("Paranoid is now on for {$user->name} on {$network->name}"
                . " ($removed hostmask(s) removed)");
        } else {
            // off only clears the property, the same as the IRC command:
            // whatever masks are stored stay exactly as they are
            $output->writeln("Paranoid is now off for {$user->name} on {$network->name}");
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
