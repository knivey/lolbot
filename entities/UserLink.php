<?php
namespace lolbot\entities;

use Doctrine\ORM\Mapping as ORM;

/**
 * @psalm-suppress PropertyNotSetInConstructor
 */
#[ORM\Entity]
#[ORM\Table("user_links")]
#[ORM\UniqueConstraint(name: "user_links_pair_uniq", columns: ["user_a", "user_b"])]
class UserLink
{
    //Cant be readonly due to doctrine bug on remove
    #[ORM\Id]
    #[ORM\GeneratedValue]
    #[ORM\Column(updatable: false)]
    public int $id;

    #[ORM\Column]
    public int $user_a;

    #[ORM\Column]
    public int $user_b;

    #[ORM\Column(name: "created_by")]
    public string $createdBy = 'cli';

    #[ORM\Column(type: "datetime_immutable")]
    public ?\DateTimeImmutable $created = null;
}
