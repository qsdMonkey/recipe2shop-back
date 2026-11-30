<?php

declare(strict_types=1);

namespace App\Repository;

use App\Entity\PrepTask;
use App\Entity\SessionRecipe;
use App\Entity\ShoppingSession;
use Doctrine\Bundle\DoctrineBundle\Repository\ServiceEntityRepository;
use Doctrine\Persistence\ManagerRegistry;

/** @extends ServiceEntityRepository<PrepTask> */
class PrepTaskRepository extends ServiceEntityRepository
{
    public function __construct(ManagerRegistry $registry)
    {
        parent::__construct($registry, PrepTask::class);
    }

    /** @return list<PrepTask> triées par due_at (null en dernier), puis id */
    public function findForSession(ShoppingSession $session): array
    {
        return $this->createQueryBuilder('t')
            ->addSelect('CASE WHEN t.dueAt IS NULL THEN 1 ELSE 0 END AS HIDDEN noDue')
            ->where('t.session = :session')->setParameter('session', $session)
            ->orderBy('noDue', 'ASC')->addOrderBy('t.dueAt', 'ASC')->addOrderBy('t.id', 'ASC')
            ->getQuery()->getResult();
    }

    /** @return list<PrepTask> */
    public function findForSessionRecipe(SessionRecipe $sessionRecipe): array
    {
        return $this->findBy(['sessionRecipe' => $sessionRecipe], ['id' => 'ASC']);
    }

    public function findOneInSession(ShoppingSession $session, int $id): ?PrepTask
    {
        return $this->findOneBy(['session' => $session, 'id' => $id]);
    }

    /**
     * @param list<int> $ids
     *
     * @return array<int, PrepTask>
     */
    public function findByIds(array $ids): array
    {
        $tasks = [];
        foreach ([] === $ids ? [] : $this->findBy(['id' => $ids]) as $task) {
            $tasks[(int) $task->getId()] = $task;
        }

        return $tasks;
    }
}
