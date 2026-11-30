<?php

declare(strict_types=1);

namespace App\Conversation\Tool;

use App\Entity\PrepKind;
use App\Entity\PrepSource;
use App\Entity\PrepTask;
use App\Prep\PrepTaskPlanner;
use App\Repository\SessionRecipeRepository;
use Doctrine\ORM\EntityManagerInterface;
use Psr\Log\LoggerInterface;
use Symfony\Component\DependencyInjection\Attribute\Autowire;

/**
 * add_prep_task({label, due_at? | recipe_id + lead_minutes, kind?, details?}) : « rappelle-moi de mariner le poulet
 * demain 8 h » (spec 13). Avec recipe_id + lead_minutes, l'heure suit le jour et le repas de la recette.
 */
final class AddPrepTaskTool implements ToolHandlerInterface
{
    use ShoppingToolTrait;

    public function __construct(
        private readonly SessionRecipeRepository $sessionRecipes,
        private readonly PrepTaskPlanner $planner,
        private readonly EntityManagerInterface $em,
        #[Autowire(service: 'monolog.logger.recipe2shop')]
        private readonly LoggerInterface $appLogger,
    ) {
    }

    public function name(): string
    {
        return 'add_prep_task';
    }

    public function declaration(): array
    {
        return [
            'description' => 'Crée une tâche « à prévoir » avec alarme (« rappelle-moi de mariner le poulet demain 8 h », « fais-moi penser à sortir le beurre »). '
                .'Donne due_at (heure précise), ou recipe_id + lead_minutes (avance sur le repas de la recette : l\'heure suivra si le jour change). '
                .'La carte « ⏰ À prévoir » s\'affiche.',
            'parameters' => [
                'type' => 'object',
                'properties' => [
                    'label' => ['type' => 'string', 'description' => 'Action courte, à l\'infinitif : « Mettre le poulet à mariner ».'],
                    'due_at' => ['type' => 'string', 'description' => 'AAAA-MM-JJTHH:MM, heure de l\'utilisateur (calcule-la depuis la date du jour du contexte).'],
                    'recipe_id' => ['type' => 'integer', 'description' => 'Recette concernée (facultatif).'],
                    'lead_minutes' => ['type' => 'integer', 'description' => 'Avec recipe_id, sans due_at : minutes avant le repas (12 h ou plus → la veille au soir).'],
                    'kind' => ['type' => 'string', 'enum' => array_map(static fn (PrepKind $k): string => $k->value, PrepKind::cases())],
                    'details' => ['type' => 'string'],
                ],
                'required' => ['label'],
            ],
        ];
    }

    public function handle(array $args, ToolContext $context): ToolResult
    {
        $label = \is_string($args['label'] ?? null) ? trim($args['label']) : '';
        if ('' === $label) {
            return ToolResult::error('"label" est obligatoire.');
        }
        $sessionRecipe = null;
        if (isset($args['recipe_id'])) {
            $sessionRecipe = \is_int($args['recipe_id']) ? $this->sessionRecipes->findOneInSession($context->session, $args['recipe_id']) : null;
            if (null === $sessionRecipe) {
                return ToolResult::error('Recette introuvable dans cette session (vérifie recipe_id dans l\'état de la session).');
            }
        }
        $lead = null;
        if (\is_string($args['due_at'] ?? null)) {
            $dueAt = $this->planner->parseDateTime($args['due_at']);
            if (null === $dueAt) {
                return ToolResult::error('due_at doit être au format AAAA-MM-JJTHH:MM.');
            }
        } elseif (null !== $sessionRecipe && \is_int($args['lead_minutes'] ?? null) && $args['lead_minutes'] >= 1 && $args['lead_minutes'] <= 4320) {
            $lead = $args['lead_minutes'];
            $dueAt = $this->planner->dueFor($sessionRecipe, $lead);
        } else {
            return ToolResult::error('Donne due_at, ou recipe_id avec lead_minutes (1 à 4320).');
        }
        $kind = \is_string($args['kind'] ?? null) ? (PrepKind::tryFrom($args['kind']) ?? PrepKind::Other) : PrepKind::Other;

        $task = new PrepTask($context->session, $sessionRecipe, $kind, $label, \is_string($args['details'] ?? null) ? $args['details'] : null, $dueAt, PrepSource::Ai, $lead);
        $this->em->persist($task);
        $this->em->flush();
        $this->planner->touch($task);
        $this->appLogger->info('prep_task.created', ['session_id' => $context->session->getId(), 'task_id' => $task->getId(), 'kind' => $kind->value, 'source' => 'ai']);

        return ToolResult::ok([
            'status' => 'ok',
            'task' => $this->planner->describe($task),
            'note' => 'La carte « ⏰ À prévoir » est affichée : confirme en une phrase, avec le jour et l\'heure de l\'alarme.',
        ]);
    }
}
