<?php

declare(strict_types=1);

namespace App\Controller;

use App\Conversation\TurnRunner;
use App\Entity\PrepKind;
use App\Entity\PrepSource;
use App\Entity\PrepTask;
use App\Entity\ShoppingSession;
use App\Entity\User;
use App\Http\ApiException;
use App\Prep\PrepTaskPlanner;
use App\Presenter\PrepTaskPresenter;
use App\Repository\PrepTaskRepository;
use App\Repository\SessionRecipeRepository;
use App\Repository\ShoppingSessionRepository;
use Doctrine\ORM\EntityManagerInterface;
use Psr\Log\LoggerInterface;
use Symfony\Component\DependencyInjection\Attribute\Autowire;
use Symfony\Component\HttpFoundation\JsonResponse;
use Symfony\Component\HttpFoundation\Request;
use Symfony\Component\HttpFoundation\Response;
use Symfony\Component\Routing\Attribute\Route;
use Symfony\Component\Routing\Requirement\Requirement;
use Symfony\Component\Security\Http\Attribute\CurrentUser;

/** Tâches « à prévoir » d'une session (spec 13) : liste, ajout, modification, suppression à la main. */
final class PrepTaskController
{
    public function __construct(
        private readonly ShoppingSessionRepository $sessions,
        private readonly SessionRecipeRepository $sessionRecipes,
        private readonly PrepTaskRepository $tasks,
        private readonly PrepTaskPlanner $planner,
        private readonly PrepTaskPresenter $presenter,
        private readonly TurnRunner $turnRunner,
        private readonly EntityManagerInterface $em,
        #[Autowire(service: 'monolog.logger.recipe2shop')]
        private readonly LoggerInterface $appLogger,
    ) {
    }

    #[Route('/sessions/{id}/prep-tasks', name: 'prep_tasks_list', requirements: ['id' => Requirement::DIGITS], methods: ['GET'])]
    public function list(#[CurrentUser] User $user, int $id): JsonResponse
    {
        $session = $this->findSession($user, $id);
        if ($session->isActive()) {
            // Rattrapage : recettes acceptées avant la spec 13, ou changées sans recalcul. Idempotent ;
            // ignoré si un tour est en cours (il recalculera lui-même).
            try {
                $this->turnRunner->runLocked($session, fn () => $this->planner->syncSession($session));
            } catch (ApiException) {
            }
        }

        return new JsonResponse(['tasks' => $this->presenter->tasks($this->tasks->findForSession($session))]);
    }

    #[Route('/sessions/{id}/prep-tasks', name: 'prep_tasks_create', requirements: ['id' => Requirement::DIGITS], methods: ['POST'])]
    public function create(#[CurrentUser] User $user, int $id, Request $request): JsonResponse
    {
        $session = $this->findSession($user, $id);
        $data = self::body($request);
        $errors = [];
        $label = self::label($data, $errors, required: true);
        $dueAt = $this->dueAt($data, $errors);
        $details = self::details($data, $errors);
        $kind = PrepKind::Other;
        if (\array_key_exists('kind', $data)) {
            $kind = \is_string($data['kind']) ? PrepKind::tryFrom($data['kind']) : null;
            if (null === $kind) {
                $errors[] = ['field' => 'kind', 'message' => 'kind must be thaw, marinate, soak, rest, prep or other.'];
            }
        }
        if (\array_key_exists('remind', $data) && !\is_bool($data['remind'])) {
            $errors[] = ['field' => 'remind', 'message' => 'remind must be a boolean.'];
        }
        $recipeId = $data['recipe_id'] ?? null;
        if (null !== $recipeId && !\is_int($recipeId)) {
            $errors[] = ['field' => 'recipe_id', 'message' => 'recipe_id must be an integer or null.'];
        }
        if ([] !== $errors) {
            throw ApiException::validation($errors);
        }

        $task = $this->turnRunner->runLocked($session, function () use ($session, $recipeId, $kind, $label, $details, $dueAt, $data): PrepTask {
            $sessionRecipe = null;
            if (\is_int($recipeId)) {
                $sessionRecipe = $this->sessionRecipes->findOneInSession($session, $recipeId)
                    ?? throw ApiException::validation([['field' => 'recipe_id', 'message' => 'This recipe is not in the session.']]);
            }
            $task = new PrepTask($session, $sessionRecipe, $kind ?? PrepKind::Other, (string) $label, $details[1] ?? null, $dueAt[1] ?? null, PrepSource::User);
            $task->setRemind($data['remind'] ?? true);
            $this->em->persist($task);
            $this->em->flush();
            $this->appLogger->info('prep_task.created', ['session_id' => $session->getId(), 'task_id' => $task->getId(), 'kind' => $task->getKind()->value, 'source' => 'user']);

            return $task;
        });

        return new JsonResponse(['task' => $this->presenter->task($task)], 201);
    }

    #[Route('/sessions/{id}/prep-tasks/{taskId}', name: 'prep_tasks_update', requirements: ['id' => Requirement::DIGITS, 'taskId' => Requirement::DIGITS], methods: ['PATCH'])]
    public function update(#[CurrentUser] User $user, int $id, int $taskId, Request $request): JsonResponse
    {
        $session = $this->findSession($user, $id);
        $data = self::body($request);
        $errors = [];
        $label = self::label($data, $errors, required: false);
        $dueAt = $this->dueAt($data, $errors);
        $details = self::details($data, $errors);
        foreach (['done', 'remind'] as $flag) {
            if (\array_key_exists($flag, $data) && !\is_bool($data[$flag])) {
                $errors[] = ['field' => $flag, 'message' => $flag.' must be a boolean.'];
            }
        }
        if ([] === $errors && [] === array_intersect_key($data, array_flip(['label', 'due_at', 'done', 'remind', 'details']))) {
            $errors[] = ['field' => '', 'message' => 'Nothing to change: send label, due_at, done, remind or details.'];
        }
        if ([] !== $errors) {
            throw ApiException::validation($errors);
        }

        $task = $this->turnRunner->runLocked($session, function () use ($session, $taskId, $label, $dueAt, $details, $data): PrepTask {
            $task = $this->findTask($session, $taskId);
            $task->edit($label, null !== $dueAt, $dueAt[1] ?? null);
            if (null !== $details) {
                $task->setDetails($details[1]);
            }
            if (\is_bool($data['done'] ?? null)) {
                $task->setDone($data['done']);
            }
            if (\is_bool($data['remind'] ?? null)) {
                $task->setRemind($data['remind']);
            }
            $this->em->flush();
            $this->appLogger->info('prep_task.updated', ['session_id' => $session->getId(), 'task_id' => $task->getId(), 'source' => 'user']);

            return $task;
        });

        return new JsonResponse(['task' => $this->presenter->task($task)]);
    }

    #[Route('/sessions/{id}/prep-tasks/{taskId}', name: 'prep_tasks_delete', requirements: ['id' => Requirement::DIGITS, 'taskId' => Requirement::DIGITS], methods: ['DELETE'])]
    public function delete(#[CurrentUser] User $user, int $id, int $taskId): Response
    {
        $session = $this->findSession($user, $id);
        $this->turnRunner->runLocked($session, function () use ($session, $taskId): void {
            $this->planner->dismiss($this->findTask($session, $taskId));
            $this->em->flush();
            $this->appLogger->info('prep_task.deleted', ['session_id' => $session->getId(), 'task_id' => $taskId, 'source' => 'user']);
        });

        return new Response(null, 204);
    }

    /** @return array<string, mixed> */
    private static function body(Request $request): array
    {
        try {
            return $request->toArray();
        } catch (\Throwable) {
            throw new ApiException(400, 'bad_request', 'Invalid JSON body.');
        }
    }

    /**
     * @param array<string, mixed>                              $data
     * @param list<array{field: string, message: string}>       $errors
     */
    private static function label(array $data, array &$errors, bool $required): ?string
    {
        if (!\array_key_exists('label', $data) && !$required) {
            return null;
        }
        $label = \is_string($data['label'] ?? null) ? trim($data['label']) : '';
        if ('' === $label || mb_strlen($label) > 150) {
            $errors[] = ['field' => 'label', 'message' => 'label must be 1 to 150 characters.'];

            return null;
        }

        return $label;
    }

    /**
     * Absent → null ; présent → [true, date|null].
     *
     * @param array<string, mixed>                        $data
     * @param list<array{field: string, message: string}> $errors
     *
     * @return array{0: true, 1: ?\DateTimeImmutable}|null
     */
    private function dueAt(array $data, array &$errors): ?array
    {
        if (!\array_key_exists('due_at', $data)) {
            return null;
        }
        if (null === $data['due_at']) {
            return [true, null];
        }
        $at = \is_string($data['due_at']) ? $this->planner->parseDateTime($data['due_at']) : null;
        if (null === $at) {
            $errors[] = ['field' => 'due_at', 'message' => 'due_at must be an ISO 8601 date-time (2026-12-01T19:00:00+01:00) or null.'];

            return null;
        }

        return [true, $at];
    }

    /**
     * @param array<string, mixed>                        $data
     * @param list<array{field: string, message: string}> $errors
     *
     * @return array{0: true, 1: ?string}|null
     */
    private static function details(array $data, array &$errors): ?array
    {
        if (!\array_key_exists('details', $data)) {
            return null;
        }
        if (null !== $data['details'] && (!\is_string($data['details']) || mb_strlen($data['details']) > 300)) {
            $errors[] = ['field' => 'details', 'message' => 'details must be a text of at most 300 characters, or null.'];

            return null;
        }

        return [true, $data['details']];
    }

    private function findSession(User $user, int $id): ShoppingSession
    {
        return $this->sessions->findOneOwnedBy($id, $user) ?? throw new ApiException(404, 'not_found', 'Session not found.');
    }

    private function findTask(ShoppingSession $session, int $taskId): PrepTask
    {
        return $this->tasks->findOneInSession($session, $taskId) ?? throw new ApiException(404, 'not_found', 'Task not found.');
    }
}
