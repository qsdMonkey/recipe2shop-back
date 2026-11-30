<?php

declare(strict_types=1);

namespace App\Presenter;

use App\Entity\PrepTask;
use App\Prep\PrepTaskPlanner;

/** PrepTask (spec 13) : dates ISO 8601 avec décalage, dans le fuseau de l'utilisateur. */
final class PrepTaskPresenter
{
    public function __construct(private readonly PrepTaskPlanner $planner)
    {
    }

    /** @return array<string, mixed> */
    public function task(PrepTask $task): array
    {
        $sessionRecipe = $task->getSessionRecipe();
        $tz = $this->planner->timezone();

        return [
            'id' => $task->getId(),
            'recipe_id' => $sessionRecipe?->getRecipe()->getId(),
            'recipe_title' => $sessionRecipe?->getRecipe()->getTitle(),
            'kind' => $task->getKind()->value,
            'label' => $task->getLabel(),
            'details' => $task->getDetails(),
            'due_at' => $task->getDueAt()?->setTimezone($tz)->format(\DateTimeInterface::ATOM),
            'meal_at' => null === $sessionRecipe ? null : $this->planner->mealAt($sessionRecipe)?->format(\DateTimeInterface::ATOM),
            'remind' => $task->isRemind(),
            'done' => $task->isDone(),
            'source' => $task->getSource()->value,
            'edited' => $task->isEdited(),
        ];
    }

    /**
     * @param iterable<PrepTask> $tasks
     *
     * @return list<array<string, mixed>>
     */
    public function tasks(iterable $tasks): array
    {
        $result = [];
        foreach ($tasks as $task) {
            $result[] = $this->task($task);
        }

        return $result;
    }
}
