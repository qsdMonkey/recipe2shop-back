<?php

declare(strict_types=1);

namespace App\Conversation\Tool;

use App\Entity\PlannedMeal;
use App\Entity\SessionRecipeStatus;
use App\Prep\PrepTaskPlanner;
use App\Repository\SessionRecipeRepository;
use Doctrine\ORM\EntityManagerInterface;

/**
 * set_recipe_plan({recipe_id, planned_date?, planned_meal?, cooked?}) : « je fais le curry jeudi », « en fait je ne l'ai pas fait »
 * (spec 12). La date prévue sert aux rappels de décongélation.
 */
final class SetRecipePlanTool implements ToolHandlerInterface
{
    use ShoppingToolTrait;

    public function __construct(
        private readonly SessionRecipeRepository $sessionRecipes,
        private readonly EntityManagerInterface $em,
        private readonly PrepTaskPlanner $prepTasks,
    ) {
    }

    public function name(): string
    {
        return 'set_recipe_plan';
    }

    public function declaration(): array
    {
        return [
            'description' => 'Change le jour prévu d\'une recette acceptée (« je fais le curry jeudi »), le repas (midi ou soir) ou son état cuisinée (cooked: false si « en fait je ne l\'ai pas fait »). '
                .'La carte mise à jour s\'affiche.',
            'parameters' => [
                'type' => 'object',
                'properties' => [
                    'recipe_id' => ['type' => 'integer'],
                    'planned_date' => ['type' => 'string', 'description' => 'Date prévue, au format AAAA-MM-JJ (calcule-la depuis la date du jour du contexte).'],
                    'planned_meal' => ['type' => 'string', 'enum' => ['lunch', 'dinner'], 'description' => 'lunch : ce midi / le midi ; dinner : le soir.'],
                    'cooked' => ['type' => 'boolean'],
                ],
                'required' => ['recipe_id'],
            ],
        ];
    }

    public function handle(array $args, ToolContext $context): ToolResult
    {
        $sessionRecipe = \is_int($args['recipe_id'] ?? null) ? $this->sessionRecipes->findOneInSession($context->session, $args['recipe_id']) : null;
        if (null === $sessionRecipe || SessionRecipeStatus::Accepted !== $sessionRecipe->getStatus()) {
            return ToolResult::error('Recette acceptée introuvable dans cette session (vérifie recipe_id dans l\'état de la session).');
        }
        $date = null;
        if (isset($args['planned_date'])) {
            $date = \is_string($args['planned_date']) ? \DateTimeImmutable::createFromFormat('!Y-m-d', $args['planned_date']) : false;
            if (false === $date || $date->format('Y-m-d') !== $args['planned_date']) {
                return ToolResult::error('planned_date doit être une date AAAA-MM-JJ.');
            }
        }
        $meal = isset($args['planned_meal']) ? (\is_string($args['planned_meal']) ? PlannedMeal::tryFrom($args['planned_meal']) : null) : null;
        if (isset($args['planned_meal']) && null === $meal) {
            return ToolResult::error('planned_meal vaut lunch ou dinner.');
        }
        if (null === $date && null === $meal && !\is_bool($args['cooked'] ?? null)) {
            return ToolResult::error('Donne planned_date, planned_meal ou cooked.');
        }
        if (null !== $date) {
            $sessionRecipe->setPlannedDate($date);
        }
        if (null !== $meal) {
            $sessionRecipe->setPlannedMeal($meal);
        }
        if (\is_bool($args['cooked'] ?? null)) {
            $sessionRecipe->setCooked($args['cooked']);
            if ($args['cooked']) {
                $this->prepTasks->markCooked($sessionRecipe);
            }
        }
        $this->em->flush();
        if (null !== $date || null !== $meal) {
            $this->prepTasks->syncSession($context->session); // tâches à prévoir recalculées
        }

        return ToolResult::ok(
            [
                'status' => 'ok',
                'recipe_id' => $sessionRecipe->getRecipe()->getId(),
                'title' => $sessionRecipe->getRecipe()->getTitle(),
                'planned_date' => $date?->format('Y-m-d'),
                'planned_meal' => $sessionRecipe->getPlannedMeal()->value,
                'cooked' => $sessionRecipe->isCooked(),
                'prep_tasks' => $this->prepTasks->describeForRecipe($sessionRecipe),
            ],
            [['type' => 'recipe', 'session_recipe_id' => $sessionRecipe->getId()]],
        );
    }
}
