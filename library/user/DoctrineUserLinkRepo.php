<?php

namespace library\user;

use Doctrine\ORM\EntityManager;
use lolbot\entities\User as UserEntity;
use lolbot\entities\UserLink;

/*
 * Doctrine-backed UserLinkRepo: rows are stored canonically (user_a =
 * min(id), user_b = max(id)) so the pair lookup is one unique-index hit
 * regardless of which side initiated. link() refuses to pair a user
 * with itself; every other pair shape (including two rows on one
 * network) is allowed per the design's edge policies.
 *
 * Concurrent creations of the same pair race on the unique index; the
 * loser's flush throws (same accepted behavior as DoctrineUserRepo's
 * concurrent account creation) — in-process, the PM command flow is
 * serialized per network so the race needs two processes to appear.
 */

final class DoctrineUserLinkRepo implements UserLinkRepo
{
    public function __construct(private EntityManager $em)
    {
    }

    /**
     * @return object{id: int}
     */
    public function link(int $userA, int $userB, string $createdBy): object
    {
        if ($userA === $userB) {
            throw new \InvalidArgumentException("self-link refused: user $userA cannot be linked to itself");
        }
        [$a, $b] = $userA < $userB ? [$userA, $userB] : [$userB, $userA];
        $existing = $this->em->getRepository(UserLink::class)->findOneBy([
            'user_a' => $a,
            'user_b' => $b,
        ]);
        if ($existing !== null) {
            return $existing;
        }
        $row = new UserLink();
        $row->user_a = $a;
        $row->user_b = $b;
        $row->createdBy = $createdBy;
        $row->created = new \DateTimeImmutable();
        $this->em->persist($row);
        $this->em->flush();
        return $row;
    }

    public function areLinked(int $userA, int $userB): bool
    {
        [$a, $b] = $userA < $userB ? [$userA, $userB] : [$userB, $userA];
        return $this->em->getRepository(UserLink::class)->findOneBy([
            'user_a' => $a,
            'user_b' => $b,
        ]) !== null;
    }

    public function unlink(int $userA, int $userB): void
    {
        [$a, $b] = $userA < $userB ? [$userA, $userB] : [$userB, $userA];
        $row = $this->em->getRepository(UserLink::class)->findOneBy([
            'user_a' => $a,
            'user_b' => $b,
        ]);
        if ($row !== null) {
            $this->em->remove($row);
            $this->em->flush();
        }
    }

    /**
     * @return list<UserEntity>
     */
    public function partnersOf(int $userId): array
    {
        $q = $this->em->createQueryBuilder()
            ->select('l')
            ->from(UserLink::class, 'l')
            ->where('l.user_a = :uid OR l.user_b = :uid')
            ->orderBy('l.id', 'ASC')
            ->setParameter('uid', $userId)
            ->getQuery();
        // getResult() is untyped (mixed) in doctrine/orm 3; narrow for
        // the declared return — the query can only yield UserLink rows
        $rows = $q->getResult();
        $partners = [];
        if (is_array($rows)) {
            foreach ($rows as $row) {
                if (!$row instanceof UserLink) {
                    continue;
                }
                $partnerId = $row->user_a === $userId ? $row->user_b : $row->user_a;
                if ($partnerId === $userId) {
                    // unreachable: link() refuses self-pairs, but never
                    // include self anyway
                    continue;
                }
                $user = $this->em->find(UserEntity::class, $partnerId);
                if ($user === null) {
                    // unreachable while the FKs cascade: a deleted user
                    // row takes its link rows along
                    continue;
                }
                $partners[] = $user;
            }
        }
        return $partners;
    }
}
