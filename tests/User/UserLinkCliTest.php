<?php

namespace Tests\User;

use lolbot\entities\Network;
use lolbot\entities\User;
use lolbot\entities\UserLink;
use library\user\DoctrineUserLinkRepo;
use Symfony\Component\Console\Application;
use Symfony\Component\Console\Command\Command;
use Symfony\Component\Console\Input\StringInput;
use Symfony\Component\Console\Output\BufferedOutput;
use Tests\Config\ConfigTestCase;

require_once __DIR__ . '/../../vendor/autoload.php';

class UserLinkCliTest extends ConfigTestCase
{
    private int $kniveyId;
    private int $bobId;
    private int $carolId;

    protected function setUp(): void
    {
        parent::setUp();
        $netA = new Network();
        $netA->name = 'ScratchNet';
        $this->em->persist($netA);
        $netB = new Network();
        $netB->name = 'OtherNet';
        $this->em->persist($netB);
        $this->em->flush();

        // bob is persisted first so his id is LOWER than knivey's: every
        // link call passes the pair high-low and the stored row must be
        // canonical (user_a = min, user_b = max) — the observable
        // ordering contract of the user_links table.
        $mk = function (Network $net, string $name): User {
            $user = new User();
            $user->network_id = $net->id;
            $user->name = $name;
            $user->nameLowered = mb_strtolower($name);
            $this->em->persist($user);
            return $user;
        };
        $bob = $mk($netB, 'Bob');
        $knivey = $mk($netA, 'Knivey');
        $carol = $mk($netA, 'Carol');
        $this->em->flush();
        $this->bobId = $bob->id;
        $this->kniveyId = $knivey->id;
        $this->carolId = $carol->id;
    }

    /**
     * Run the command with a real tokenized command line (including the
     * command name, consumed by the synthetic 'command' argument exactly
     * like the application does).
     *
     * @return array{0: int, 1: string} exit code and output
     */
    private function runCli(string $commandLine, Command $command): array
    {
        $GLOBALS['entityManager'] = $this->em;
        $command->setApplication(new Application('test'));
        $output = new BufferedOutput();
        $code = $command->run(new StringInput($commandLine), $output);
        return [$code, $output->fetch()];
    }

    /**
     * @return array{0: int, 1: string}
     */
    private function runLink(string $commandLine): array
    {
        return $this->runCli($commandLine, new \lolbot\cli_cmds\user_link());
    }

    /**
     * @return array{0: int, 1: string}
     */
    private function runUnlink(string $commandLine): array
    {
        return $this->runCli($commandLine, new \lolbot\cli_cmds\user_unlink());
    }

    private function links(): DoctrineUserLinkRepo
    {
        return new DoctrineUserLinkRepo($this->em);
    }

    private function persistedLink(int $a, int $b): ?UserLink
    {
        $this->em->clear();
        [$min, $max] = $a < $b ? [$a, $b] : [$b, $a];
        return $this->em->getRepository(UserLink::class)->findOneBy([
            'user_a' => $min,
            'user_b' => $max,
        ]);
    }

    private function linkRowCount(): int
    {
        $this->em->clear();
        return $this->em->getRepository(UserLink::class)->count([]);
    }

    public function test_link_creates_canonical_row_created_by_cli(): void
    {
        // the CLI passes the pair high-low (knivey id > bob id); the row
        // must be stored canonically low-high so the pair key is
        // symmetric no matter which side is named first
        [$code, $out] = $this->runLink('user:link ScratchNet Knivey OtherNet Bob');
        $this->assertSame(0, $code, $out);
        // success names both sides
        $this->assertStringContainsString('Knivey on ScratchNet', $out);
        $this->assertStringContainsString('Bob on OtherNet', $out);

        $row = $this->persistedLink($this->kniveyId, $this->bobId);
        $this->assertNotNull($row);
        $this->assertSame($this->bobId, $row->user_a);
        $this->assertSame($this->kniveyId, $row->user_b);
        $this->assertSame('cli', $row->createdBy);
        $this->assertNotNull($row->created);
    }

    public function test_link_pair_is_visible_via_repo_queries(): void
    {
        [$code, $out] = $this->runLink('user:link ScratchNet Knivey OtherNet Bob');
        $this->assertSame(0, $code, $out);

        // fresh identity map: the pair must survive a cleared EM (the
        // row is committed, not just staged in the identity map)
        $this->em->clear();
        $links = $this->links();
        $this->assertTrue($links->areLinked($this->kniveyId, $this->bobId));
        $this->assertTrue($links->areLinked($this->bobId, $this->kniveyId));

        $kniveyPartners = $links->partnersOf($this->kniveyId);
        $this->assertCount(1, $kniveyPartners);
        $this->assertInstanceOf(User::class, $kniveyPartners[0]);
        $this->assertSame($this->bobId, $kniveyPartners[0]->id);
        $bobPartners = $links->partnersOf($this->bobId);
        $this->assertCount(1, $bobPartners);
        $this->assertInstanceOf(User::class, $bobPartners[0]);
        $this->assertSame($this->kniveyId, $bobPartners[0]->id);
    }

    public function test_duplicate_link_in_either_order_is_friendly(): void
    {
        [$code, $out] = $this->runLink('user:link ScratchNet Knivey OtherNet Bob');
        $this->assertSame(0, $code, $out);

        // the second call names the sides in the opposite order: still
        // success, still friendly, never a second row
        [$code, $out] = $this->runLink('user:link OtherNet Bob ScratchNet Knivey');
        $this->assertSame(0, $code, $out);
        $this->assertStringContainsString('already linked', $out);
        $this->assertStringContainsString('Knivey on ScratchNet', $out);
        $this->assertStringContainsString('Bob on OtherNet', $out);

        // and a third call in the original order is friendly too
        [$code, $out] = $this->runLink('user:link ScratchNet Knivey OtherNet Bob');
        $this->assertSame(0, $code, $out);
        $this->assertStringContainsString('already linked', $out);
        $this->assertSame(1, $this->linkRowCount());
    }

    public function test_self_link_is_refused(): void
    {
        // both sides resolve to the same row (name match is lowered);
        // refused before the repo is ever called
        [$code, $out] = $this->runLink('user:link ScratchNet Knivey ScratchNet knivey');
        $this->assertSame(1, $code, $out);
        $this->assertStringContainsString('same account on both sides', $out);
        $this->assertStringContainsString('itself', $out);
        $this->assertSame(0, $this->linkRowCount());
    }

    public function test_link_unknown_network_errors_on_both_sides(): void
    {
        [$code, $out] = $this->runLink('user:link NopeNet Knivey OtherNet Bob');
        $this->assertSame(1, $code, $out);
        $this->assertStringContainsString('No network by name NopeNet', $out);

        [$code, $out] = $this->runLink('user:link ScratchNet Knivey NopeNet Bob');
        $this->assertSame(1, $code, $out);
        $this->assertStringContainsString('No network by name NopeNet', $out);
        $this->assertSame(0, $this->linkRowCount());
    }

    public function test_link_unknown_account_errors_on_both_sides(): void
    {
        [$code, $out] = $this->runLink('user:link ScratchNet Ghost OtherNet Bob');
        $this->assertSame(1, $code, $out);
        $this->assertStringContainsString('No user Ghost on network ScratchNet', $out);

        [$code, $out] = $this->runLink('user:link ScratchNet Knivey OtherNet Ghost');
        $this->assertSame(1, $code, $out);
        $this->assertStringContainsString('No user Ghost on network OtherNet', $out);
        $this->assertSame(0, $this->linkRowCount());
    }

    public function test_link_resolves_networks_and_names_case_insensitively(): void
    {
        [$code, $out] = $this->runLink('user:link scratchnet KNIVEY othernet bob');
        $this->assertSame(0, $code, $out);
        $row = $this->persistedLink($this->kniveyId, $this->bobId);
        $this->assertNotNull($row);
    }

    public function test_unlink_removes_the_pair(): void
    {
        [$code, $out] = $this->runLink('user:link ScratchNet Knivey OtherNet Bob');
        $this->assertSame(0, $code, $out);

        [$code, $out] = $this->runUnlink('user:unlink ScratchNet Knivey OtherNet Bob');
        $this->assertSame(0, $code, $out);
        // success names both sides
        $this->assertStringContainsString('Knivey on ScratchNet', $out);
        $this->assertStringContainsString('Bob on OtherNet', $out);

        $this->em->clear();
        $links = $this->links();
        $this->assertFalse($links->areLinked($this->kniveyId, $this->bobId));
        $this->assertFalse($links->areLinked($this->bobId, $this->kniveyId));
        $this->assertSame([], $links->partnersOf($this->kniveyId));
        $this->assertSame([], $links->partnersOf($this->bobId));
        $this->assertSame(0, $this->linkRowCount());
    }

    public function test_unlink_not_linked_is_friendly_and_idempotent(): void
    {
        // unlinking a pair that was never linked is a friendly no-op
        [$code, $out] = $this->runUnlink('user:unlink ScratchNet Knivey OtherNet Bob');
        $this->assertSame(0, $code, $out);
        $this->assertStringContainsString('not linked', $out);

        // a real unlink, then a repeat in the opposite order: still
        // success, still friendly
        [$code, $out] = $this->runLink('user:link ScratchNet Knivey OtherNet Bob');
        $this->assertSame(0, $code, $out);
        [$code, $out] = $this->runUnlink('user:unlink ScratchNet Knivey OtherNet Bob');
        $this->assertSame(0, $code, $out);
        [$code, $out] = $this->runUnlink('user:unlink OtherNet Bob ScratchNet Knivey');
        $this->assertSame(0, $code, $out);
        $this->assertStringContainsString('not linked', $out);
        $this->assertSame(0, $this->linkRowCount());

        // a self-pair can never be linked (the repo refuses those rows),
        // so unlinking one lands in the same friendly no-op
        [$code, $out] = $this->runUnlink('user:unlink ScratchNet Knivey ScratchNet knivey');
        $this->assertSame(0, $code, $out);
        $this->assertStringContainsString('not linked', $out);
    }

    public function test_unlink_unknown_network_and_account_error(): void
    {
        [$code, $out] = $this->runUnlink('user:unlink NopeNet Knivey OtherNet Bob');
        $this->assertSame(1, $code, $out);
        $this->assertStringContainsString('No network by name NopeNet', $out);

        [$code, $out] = $this->runUnlink('user:unlink ScratchNet Ghost OtherNet Bob');
        $this->assertSame(1, $code, $out);
        $this->assertStringContainsString('No user Ghost on network ScratchNet', $out);
    }

    public function test_unlink_leaves_other_pairs_alone(): void
    {
        // two independent pairs; removing one must not touch the other
        [$code, $out] = $this->runLink('user:link ScratchNet Knivey OtherNet Bob');
        $this->assertSame(0, $code, $out);
        [$code, $out] = $this->runLink('user:link ScratchNet Carol OtherNet Bob');
        $this->assertSame(0, $code, $out);
        $this->assertSame(2, $this->linkRowCount());

        [$code, $out] = $this->runUnlink('user:unlink ScratchNet Knivey OtherNet Bob');
        $this->assertSame(0, $code, $out);
        $this->assertSame(1, $this->linkRowCount());

        $this->em->clear();
        $links = $this->links();
        $this->assertFalse($links->areLinked($this->kniveyId, $this->bobId));
        $this->assertTrue($links->areLinked($this->carolId, $this->bobId));
        $this->assertSame([$this->bobId], array_map(
            static fn (User $u): int => $u->id,
            $links->partnersOf($this->carolId),
        ));
    }
}
