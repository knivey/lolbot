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
use library\user\DoctrineUserRepo;

#[AsCommand("user:create")]
class user_create extends Command
{
    protected function configure(): void
    {
        $this->addArgument("network", InputArgument::REQUIRED, "Network name");
        $this->addArgument("name", InputArgument::REQUIRED, "User name");
        $this->addArgument("flags", InputArgument::IS_ARRAY, "Flag ops: add via +flag or bare flag, remove via -flag, ^flag or !flag. On the command line put -- before dash-forms (e.g. user:create net user -- -admin) so they are not parsed as options");
    }

    protected function execute(InputInterface $input, OutputInterface $output): int {
        global $entityManager;

        $networkArg = $input->getArgument("network");
        if (!is_string($networkArg)) {
            throw new \LogicException("'network' argument must be a string");
        }
        $nameArg = $input->getArgument("name");
        if (!is_string($nameArg)) {
            throw new \LogicException("'name' argument must be a string");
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

        $repo = new DoctrineUserRepo($entityManager);
        if ($repo->findForNetwork($network->id, mb_strtolower($nameArg)) !== null) {
            // the (network_id, nameLowered) unique index is the identity
            // of an account: a lowered match is a duplicate no matter
            // the casing typed
            $output->writeln("<error>User $nameArg already exists on network {$network->name}</error>");
            return Command::FAILURE;
        }

        /** @var array<int, mixed> $rawOps */
        $rawOps = $input->getArgument("flags");
        // IS_ARRAY guarantees a list of strings, be defensive for programmatic callers
        $ops = array_values(array_filter($rawOps, "is_string"));

        // normalize every op first, then validate the whole batch against
        // the flag registry before touching the user (all-or-nothing).
        // Same parse/apply loop as user:flags — kept as a twin copy per
        // the resolveSide duplication precedent in user_link/user_unlink.
        /** @var list<array{0: '+'|'-', 1: string}> $parsed */
        $parsed = [];
        $unknown = [];
        foreach ($ops as $opArg) {
            if (str_starts_with($opArg, "+")) {
                $op = "+";
                $flag = substr($opArg, 1);
            } elseif (str_starts_with($opArg, "-") || str_starts_with($opArg, "^") || str_starts_with($opArg, "!")) {
                // '^flag' and '!flag' are removal spellings too: the console
                // tokenizes leading-dash tokens as options, so removal needs
                // prefixes that survive parsing. Normalized to the '-' op
                // applyFlag expects.
                $op = "-";
                $flag = substr($opArg, 1);
            } else {
                // bare flag name means add
                $op = "+";
                $flag = $opArg;
            }
            $parsed[] = [$op, $flag];
            if (!Flags::defined($flag)) {
                $unknown[] = $flag;
            }
        }
        if ($unknown !== []) {
            $output->writeln("<error>unknown flag(s): " . Flags::formatList(array_values(array_unique($unknown)))
                . " (valid: " . Flags::formatList(array_keys(Flags::definitions())) . ")</error>");
            return Command::FAILURE;
        }

        // ops validated: only now is the row created, so a refused batch
        // can never leave a half-created account behind
        $ref = $repo->createFromAccount($network->id, $nameArg);
        // createFromAccount's interface promise is only {id}; hydrate the
        // full row for the flag ops and output strings
        $user = $entityManager->find(User::class, $ref->id);
        if (!$user instanceof User) {
            // unreachable: createFromAccount just committed this row
            throw new \LogicException("created user row {$ref->id} could not be hydrated");
        }
        foreach ($parsed as [$op, $flag]) {
            $user->flags = User::applyFlag($user->flags, $op, $flag);
        }
        $entityManager->persist($user);
        $entityManager->flush();

        $flags = $user->flags === [] ? "(none)" : Flags::formatList($user->flags);
        $output->writeln("Created {$user->name} on {$network->name}: $flags");
        return Command::SUCCESS;
    }
}
