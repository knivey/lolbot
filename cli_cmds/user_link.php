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
use library\user\DoctrineUserRepo;
use library\user\DoctrineUserLinkRepo;

#[AsCommand("user:link")]
class user_link extends Command
{
    protected function configure(): void
    {
        $this->addArgument("networkA", InputArgument::REQUIRED, "Network name of the first account");
        $this->addArgument("nameA", InputArgument::REQUIRED, "Account name on the first network");
        $this->addArgument("networkB", InputArgument::REQUIRED, "Network name of the second account");
        $this->addArgument("nameB", InputArgument::REQUIRED, "Account name on the second network");
    }

    protected function execute(InputInterface $input, OutputInterface $output): int {
        global $entityManager;

        $sideA = $this->resolveSide($input, "networkA", "nameA", $output);
        if ($sideA === null) {
            return Command::FAILURE;
        }
        $sideB = $this->resolveSide($input, "networkB", "nameB", $output);
        if ($sideB === null) {
            return Command::FAILURE;
        }
        [$networkA, $userA] = $sideA;
        [$networkB, $userB] = $sideB;

        $links = new DoctrineUserLinkRepo($entityManager);

        if ($userA->id === $userB->id) {
            $output->writeln("<error>{$userA->name} on {$networkA->name} is the same account on both sides — refusing to link an account with itself</error>");
            return Command::FAILURE;
        }
        if ($links->areLinked($userA->id, $userB->id)) {
            // duplicates are friendly, not errors (spec §Edge policies)
            $output->writeln("{$userA->name} on {$networkA->name} and {$userB->name} on {$networkB->name} are already linked");
            return Command::SUCCESS;
        }

        $links->link($userA->id, $userB->id, "cli");

        $output->writeln("Linked {$userA->name} on {$networkA->name} with {$userB->name} on {$networkB->name}");
        return Command::SUCCESS;
    }

    /**
     * Resolve one side of the pair: network by name (case-insensitive),
     * then the user row by lowered account name. Writes the user_flags
     * style error line and returns null when either lookup misses.
     *
     * @return array{0: Network, 1: User}|null
     */
    private function resolveSide(InputInterface $input, string $networkArg, string $nameArg, OutputInterface $output): ?array
    {
        global $entityManager;

        $networkName = $input->getArgument($networkArg);
        if (!is_string($networkName)) {
            throw new \LogicException("'$networkArg' argument must be a string");
        }
        $name = $input->getArgument($nameArg);
        if (!is_string($name)) {
            throw new \LogicException("'$nameArg' argument must be a string");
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
