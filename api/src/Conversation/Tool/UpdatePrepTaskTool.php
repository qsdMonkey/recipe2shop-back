<?php

declare(strict_types=1);

namespace App\Conversation\Tool;

use App\Prep\PrepTaskPlanner;
use App\Repository\PrepTaskRepository;
use Doctrine\ORM\EntityManagerInterface;
use Psr\Log\LoggerInterface;
use Symfony\Component\DependencyInjection\Attribute\Autowire;

/** update_prep_task({task_id, label?, due_at?, done?, remind?, details?}) : « décale la marinade à 18 h » (spec 13). */
final class UpdatePrepTaskTool implements ToolHandlerInterface
{
    use ShoppingToolTrait;

    public function __construct(
        private readonly PrepTaskRepository $tasks,
        private readonly PrepTaskPlanner $planner,
        private readonly EntityManagerInterface $em,
        #[Autowire(service: 'monolog.logger.recipe2shop')]
        private readonly LoggerInterface $appLogger,
    ) {
    }

    public function name(): string
    {
        return 'update_prep_task';
    }

    public function declaration(): array
    {
        return [
            'description' => 'Modifie une tâche « à prévoir » (task_id dans l\'état de la session) : texte, heure (« décale la marinade à 18 h »), '
                .'faite (« c\'est fait, le poulet est sorti »), alarme (« pas besoin d\'alarme »).',
            'parameters' => [
                'type' => 'object',
                'properties' => [
                    'task_id' => ['type' => 'integer'],
                    'label' => ['type' => 'string'],
                    'due_at' => ['type' => 'string', 'description' => 'AAAA-MM-JJTHH:MM, heure de l\'utilisateur.'],
                    'done' => ['type' => 'boolean'],
                    'remind' => ['type' => 'boolean'],
                    'details' => ['type' => 'string'],
                ],
                'required' => ['task_id'],
            ],
        ];
    }

    public function handle(array $args, ToolContext $context): ToolResult
    {
        $task = \is_int($args['task_id'] ?? null) ? $this->tasks->findOneInSession($context->session, $args['task_id']) : null;
        if (null === $task) {
            return ToolResult::error('Tâche introuvable dans cette session (vérifie task_id dans l\'état de la session).');
        }
        $dueAt = null;
        if (\is_string($args['due_at'] ?? null)) {
            $dueAt = $this->planner->parseDateTime($args['due_at']);
            if (null === $dueAt) {
                return ToolResult::error('due_at doit être au format AAAA-MM-JJTHH:MM.');
            }
        }
        $label = \is_string($args['label'] ?? null) && '' !== trim($args['label']) ? $args['label'] : null;
        if (null === $label && null === $dueAt && !\is_bool($args['done'] ?? null) && !\is_bool($args['remind'] ?? null) && !\is_string($args['details'] ?? null)) {
            return ToolResult::error('Donne au moins label, due_at, done, remind ou details.');
        }

        $task->edit($label, null !== $dueAt, $dueAt);
        if (\is_string($args['details'] ?? null)) {
            $task->setDetails($args['details']);
        }
        if (\is_bool($args['done'] ?? null)) {
            $task->setDone($args['done']);
        }
        if (\is_bool($args['remind'] ?? null)) {
            $task->setRemind($args['remind']);
        }
        $this->em->flush();
        $this->planner->touch($task);
        $this->appLogger->info('prep_task.updated', ['session_id' => $context->session->getId(), 'task_id' => $task->getId(), 'source' => 'ai']);

        return ToolResult::ok(['status' => 'ok', 'task' => $this->planner->describe($task)]);
    }
}
