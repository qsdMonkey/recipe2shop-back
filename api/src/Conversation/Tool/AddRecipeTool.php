<?php

declare(strict_types=1);

namespace App\Conversation\Tool;

use App\Recipe\RecipeEditor;
use App\Recipe\RecipeVocabulary;

/**
 * add_recipe({title, servings, meals_covered, ingredients[], steps[], cooked?}) : recette donnée par l'utilisateur
 * (« ajoute ma recette de lasagnes », « j'ai fait une quiche hier ») — spec 12. Acceptée directement, source user,
 * validée par le code comme une génération ; la liste principale est recalculée.
 */
final class AddRecipeTool implements ToolHandlerInterface
{
    use ShoppingToolTrait;

    public function __construct(
        private readonly RecipeEditor $editor,
        private readonly \App\Prep\PrepTaskPlanner $prepTasks,
    ) {
    }

    public function name(): string
    {
        return 'add_recipe';
    }

    public function declaration(): array
    {
        return [
            'description' => 'Ajoute à la session une recette donnée par l\'utilisateur (sa recette, une recette d\'un livre, un plat déjà fait). '
                .'Elle est acceptée directement, sa carte s\'affiche et la liste de courses principale est recalculée. '
                .'Retranscris fidèlement ses ingrédients et ses étapes, quantités en poids (g, kg) ou volume (ml, cl, l).',
            'parameters' => [
                'type' => 'object',
                'properties' => [
                    'title' => ['type' => 'string'],
                    'servings' => ['type' => 'integer', 'description' => 'Nombre de personnes à chaque repas.'],
                    'meals_covered' => ['type' => 'integer', 'description' => 'Nombre de repas couverts par le plat (1 à 7). Les quantités couvrent personnes × repas portions.'],
                    'ingredients' => [
                        'type' => 'array',
                        'items' => [
                            'type' => 'object',
                            'properties' => [
                                'name' => ['type' => 'string', 'description' => 'Nom simple, au singulier, sans quantité.'],
                                'quantity' => ['type' => 'number', 'nullable' => true],
                                'unit' => ['type' => 'string', 'enum' => RecipeVocabulary::UNITS, 'nullable' => true],
                                'category' => ['type' => 'string', 'enum' => RecipeVocabulary::CATEGORIES],
                                'optional' => ['type' => 'boolean'],
                            ],
                            'required' => ['name'],
                        ],
                    ],
                    'steps' => ['type' => 'array', 'items' => ['type' => 'string']],
                    'prep_time_min' => ['type' => 'integer'],
                    'cook_time_min' => ['type' => 'integer'],
                    'equipment' => ['type' => 'array', 'items' => ['type' => 'string']],
                    'cooked' => ['type' => 'boolean', 'description' => 'true si l\'utilisateur l\'a déjà cuisinée.'],
                    'advance_prep' => [
                        'type' => 'array',
                        'description' => 'Préparations à l\'avance de la recette (mariner, faire tremper…), hors décongélation. Des tâches avec alarme sont créées.',
                        'items' => [
                            'type' => 'object',
                            'properties' => [
                                'kind' => ['type' => 'string', 'enum' => ['thaw', 'marinate', 'soak', 'rest', 'prep', 'other']],
                                'label' => ['type' => 'string'],
                                'lead_minutes' => ['type' => 'integer'],
                            ],
                            'required' => ['kind', 'label', 'lead_minutes'],
                        ],
                    ],
                ],
                'required' => ['title', 'servings', 'meals_covered', 'ingredients', 'steps'],
            ],
        ];
    }

    public function handle(array $args, ToolContext $context): ToolResult
    {
        $title = \is_string($args['title'] ?? null) ? trim($args['title']) : '';
        $servings = $args['servings'] ?? null;
        $meals = $args['meals_covered'] ?? null;
        if ('' === $title || !\is_int($servings) || $servings < 1 || $servings > 20 || !\is_int($meals) || $meals < 1 || $meals > 7) {
            return ToolResult::error('title, servings (1 à 20 personnes) et meals_covered (1 à 7 repas) sont obligatoires. Si le nombre de personnes ou de repas est ambigu, demande-le à l\'utilisateur.');
        }
        $ingredients = [];
        foreach (\is_array($args['ingredients'] ?? null) ? $args['ingredients'] : [] as $ingredient) {
            if (!\is_array($ingredient) || !\is_string($ingredient['name'] ?? null) || '' === trim($ingredient['name'])) {
                continue;
            }
            $quantity = is_numeric($ingredient['quantity'] ?? null) && !\is_string($ingredient['quantity']) ? 0 + $ingredient['quantity'] : null;
            $ingredients[] = [
                'name' => $ingredient['name'],
                'quantity' => $quantity,
                'unit' => \is_string($ingredient['unit'] ?? null) ? $ingredient['unit'] : null,
                'category' => \is_string($ingredient['category'] ?? null) ? $ingredient['category'] : null,
                'optional' => true === ($ingredient['optional'] ?? false),
            ];
        }
        $steps = array_values(array_filter(\is_array($args['steps'] ?? null) ? $args['steps'] : [], static fn ($s): bool => \is_string($s) && '' !== trim($s)));
        $extra = array_filter([
            'prep_time_min' => \is_int($args['prep_time_min'] ?? null) ? $args['prep_time_min'] : null,
            'cook_time_min' => \is_int($args['cook_time_min'] ?? null) ? $args['cook_time_min'] : null,
            'equipment' => \is_array($args['equipment'] ?? null) ? array_values(array_filter($args['equipment'], 'is_string')) : null,
            'advance_prep' => \is_array($args['advance_prep'] ?? null) ? \App\Entity\Recipe::cleanAdvancePrep($args['advance_prep']) : null,
        ], static fn ($v): bool => null !== $v);

        $data = $this->editor->newData($context->session, $title, $servings, $meals, $ingredients, $steps, $extra);
        $violations = $this->editor->validateNew($context->session, $data);
        if ([] !== $violations) {
            return ToolResult::error('Recette refusée : corrige ces erreurs et rappelle add_recipe.', array_map(static fn (array $v): string => $v['field'].' : '.$v['message'], $violations));
        }
        [$sessionRecipe, $list] = $this->editor->create($context->session, $data, true === ($args['cooked'] ?? false));
        $recipe = $sessionRecipe->getRecipe();

        return ToolResult::ok(
            [
                'status' => 'ok',
                'recipe_id' => $recipe->getId(),
                'title' => $recipe->getTitle(),
                'servings' => $recipe->getServings(),
                'meals_covered' => $recipe->getMealsCovered(),
                'cooked' => $sessionRecipe->isCooked(),
                'warnings' => $sessionRecipe->getWarnings(),
                'prep_tasks' => $this->prepTasks->describeForRecipe($sessionRecipe),
                'shopping_list_updated' => null !== $list,
                'note' => 'La carte de la recette est affichée (acceptée) : confirme en une phrase, avec les personnes et les repas (« 2 personnes × 2 repas »)'.(null !== $list ? ', et dis que la liste de courses est à jour' : '').'.',
            ],
            [['type' => 'recipe', 'session_recipe_id' => $sessionRecipe->getId()]],
        );
    }
}
