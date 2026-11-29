<?php

declare(strict_types=1);

namespace App\Repository;

use App\Entity\PantryItem;
use App\Entity\PantryKind;
use App\Entity\User;
use Doctrine\Bundle\DoctrineBundle\Repository\ServiceEntityRepository;
use Doctrine\Persistence\ManagerRegistry;

/**
 * @extends ServiceEntityRepository<PantryItem>
 */
class PantryItemRepository extends ServiceEntityRepository
{
    public function __construct(ManagerRegistry $registry)
    {
        parent::__construct($registry, PantryItem::class);
    }

    /** @return list<PantryItem> */
    public function findForUser(User $user, ?PantryKind $kind = null): array
    {
        $qb = $this->createQueryBuilder('p')->where('p.user = :user')->setParameter('user', $user)->orderBy('p.id');
        if (null !== $kind) {
            $qb->andWhere('p.kind = :kind')->setParameter('kind', $kind);
        }

        return $qb->getQuery()->getResult();
    }

    public function findOneForUser(User $user, int $id): ?PantryItem
    {
        return $this->findOneBy(['user' => $user, 'id' => $id]);
    }
}
