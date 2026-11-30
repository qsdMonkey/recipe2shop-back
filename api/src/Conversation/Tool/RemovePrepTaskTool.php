<?php

declare(strict_types=1);

namespace App\Conversation\Tool;

use App\Prep\PrepTaskPlanner;
use App\Repository\PrepTaskRepository;
use Doctrine\ORM\EntityManagerInterface;
use Psr\Log\LoggerInterface;
use Symfony\Component\DependencyInjection\Attribute\Autowire;

/** remove_prep_task({task_id}) : « enlève le rappel du poulet » (spec 13). */
final class RemovePrepTaskTool implements ToolHandlerInterface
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
        return 'remove_prep_task';
    }

    public function declaration(): array
    {
        return [
            'description' => 'Supprime une tâche « à prévoir » et son alarme (« enlève le rappel du poulet »). task_id dans l\'état de la session.',
            'parameters' => [
                'type' => 'object',
                'properties' => ['task_id' => ['type' => 'integer']],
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
        $label = $task->getLabel();
        $id = $task->getId();
        $this->planner->dismiss($task);
        $this->em->flush();
        $this->appLogger->info('prep_task.deleted', ['session_id' => $context->session->getId(), 'task_id' => $id, 'source' => 'ai']);

        return ToolResult::ok(['status' => 'ok', 'removed' => $label]);
    }
}
