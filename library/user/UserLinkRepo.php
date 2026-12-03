<?php

namespace library\user;

/*
 * Storage backend for the cross-network user link table (#135): peer
 * rows pairing two users rows directly. Implemented by Doctrine in
 * wiring (UserSystemFactory) and by fakes in tests.
 */

interface UserLinkRepo
{
    /**
     * @return object{id: int} link row; creates if absent. Canonical: user_a = min(ids), user_b = max(ids). Duplicate (either order) returns the existing row, never a second one.
     */
    public function link(int $userA, int $userB, string $createdBy): object;

    /**
     * true if a link row exists for the pair (either order)
     */
    public function areLinked(int $userA, int $userB): bool;

    /**
     * remove the pair's row if present; idempotent
     */
    public function unlink(int $userA, int $userB): void;

    /**
     * direct partners of $userId, hydrated User entities, ordered by
     * ascending link row id (cascade order); self never included
     *
     * @return list<object>
     */
    public function partnersOf(int $userId): array;
}
