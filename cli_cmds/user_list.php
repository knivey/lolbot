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
use library\user\Flags;

#[AsCommand("user:list")]
class user_list extends Command
{
    protected function configure(): void
    {
        $this->addArgument("network", InputArgument::REQUIRED, "Network name");
    }

    protected function execute(InputInterface $input, OutputInterface $output): int {
        global $entityManager;

        $networkArg = $input->getArgument("network");
        if (!is_string($networkArg)) {
            throw new \LogicException("'network' argument must be a string");
        }

        // Networks are a tiny table; match case-insensitively in PHP so
        // mb case-folding applies regardless of the db's LOWER() semantics.
        $network = null;
        foreach ($entityManager->getRepository(Network::class)->findAll() as $net) {
            if (mb_strtolower($net->name) === mb_strtolower($networkArg)) {
                $network = $net;
                break;
            }
        }
        if (!$network) {
            $output->writeln("<error>No network by name $networkArg</error>");
            return Command::FAILURE;
        }

        $users = $entityManager->getRepository(User::class)->findBy(
            ["network_id" => $network->id],
            ["name" => "ASC"]
        );
        if ($users === []) {
            $output->writeln("No users on network {$network->name}");
            return Command::SUCCESS;
        }
        foreach ($users as $user) {
            if (!$user instanceof User) {
                // unreachable while the users table is the repo's source
                continue;
            }
            $flags = $user->flags === [] ? "(none)" : Flags::formatList($user->flags);
            $line = "id: {$user->id} name: {$user->name} flags: $flags";
            if ($user->paranoid) {
                $line .= " [paranoid]";
            }
            $output->writeln($line);
        }
        return Command::SUCCESS;
    }
}
