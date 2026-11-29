<?php

declare(strict_types=1);

namespace App\Conversation\Tool;

use App\Ingredient\IngredientMatcher;
use App\Recipe\RecipeEditor;
use App\Recipe\RecipeVocabulary;
use App\Repository\SessionRecipeRepository;

/**
 * edit_recipe({recipe_id, changes[], steps?, servings?}) : « je n'ai pas trouvé de feta » → l'IA remplace par un
 * équivalent (spec 11 E). Le code crée la variante, la valide, corrige portions et temps, et recalcule la liste.
 */
final class EditRecipeTool implements ToolHandlerInterface
{
    use ShoppingToolTrait;

    private const ACTIONS = ['replace', 'remove', 'add', 'update'];

    public function __construct(
        private readonly SessionRecipeRepository $sessionRecipes,
        private readonly RecipeEditor $editor,
    ) {
    }

    public function name(): string
    {
        return 'edit_recipe';
    }

    public function declaration(): array
    {
        return [
            'description' => 'Modifie une recette de la session (ingrédient introuvable, à remplacer, à retirer, nombre de personnes ou de repas…). Crée une variante qui remplace '
                .'la recette dans la session ; la carte mise à jour s\'affiche et la liste de courses principale est recalculée. '
                .'Quand un ingrédient change, réécris les étapes concernées (steps, toutes les étapes).',
            'parameters' => [
                'type' => 'object',
                'properties' => [
                    'recipe_id' => ['type' => 'integer', 'description' => 'recipe_id actuel de la recette (état de la session).'],
                    'changes' => [
                        'type' => 'array',
                        'items' => [
                            'type' => 'object',
                            'properties' => [
                                'action' => ['type' => 'string', 'enum' => self::ACTIONS, 'description' => 'replace : remplacer un ingrédient ; remove : le retirer ; add : en ajouter un ; update : changer sa quantité.'],
                                'name' => ['type' => 'string', 'description' => 'Ingrédient concerné, tel qu\'il est dans la recette (pour add : le nouvel ingrédient).'],
                                'new_name' => ['type' => 'string', 'description' => 'replace : le nouvel ingrédient.'],
                                'quantity' => ['type' => 'number'],
                                'unit' => ['type' => 'string', 'enum' => RecipeVocabulary::UNITS, 'description' => 'Poids (g, kg) ou volume (ml, cl, l) ; piece seulement pour les œufs et ce qui se compte.'],
                                'category' => ['type' => 'string', 'enum' => RecipeVocabulary::CATEGORIES],
                            ],
                            'required' => ['action', 'name'],
                        ],
                    ],
                    'steps' => ['type' => 'array', 'items' => ['type' => 'string'], 'description' => 'Toutes les étapes réécrites (facultatif ; sinon le nom de l\'ingrédient remplacé est changé dans les étapes).'],
                    'servings' => ['type' => 'integer', 'description' => 'Nouveau nombre de personnes à chaque repas (les quantités suivent).'],
                    'meals_covered' => ['type' => 'integer', 'description' => 'Nouveau nombre de repas couverts par le plat, 1 à 7 (les quantités suivent : personnes × repas portions).'],
                ],
                'required' => ['recipe_id'],
            ],
        ];
    }

    public function handle(array $args, ToolContext $context): ToolResult
    {
        $sessionRecipe = \is_int($args['recipe_id'] ?? null) ? $this->sessionRecipes->findOneInSession($context->session, $args['recipe_id']) : null;
        if (null === $sessionRecipe) {
            return ToolResult::error('Recette introuvable dans cette session (vérifie recipe_id dans l\'état de la session : il change après une modification).');
        }
        $recipe = $sessionRecipe->getRecipe();
        $ingredients = array_map(static fn (array $i): array => $i, $recipe->toData()['ingredients']);
        $steps = $recipe->getSteps();
        $renamed = [];

        foreach (\is_array($args['changes'] ?? null) ? $args['changes'] : [] as $n => $change) {
            $action = \is_array($change) && \is_string($change['action'] ?? null) ? $change['action'] : '';
            $name = \is_array($change) && \is_string($change['name'] ?? null) ? trim($change['name']) : '';
            if (!\in_array($action, self::ACTIONS, true) || '' === $name) {
                return ToolResult::error(\sprintf('changes[%d] : action (replace, remove, add, update) et name sont obligatoires.', $n));
            }
            $quantity = is_numeric($change['quantity'] ?? null) && $change['quantity'] > 0 ? (float) $change['quantity'] : null;
            $unit = \is_string($change['unit'] ?? null) ? $change['unit'] : null;
            $category = \is_string($change['category'] ?? null) ? $change['category'] : null;
            if ('add' === $action) {
                $ingredients[] = ['name' => $name, 'quantity' => $quantity, 'unit' => $unit, 'category' => $category, 'optional' => false];
                continue;
            }
            $index = self::find($ingredients, $name);
            if (null === $index) {
                return ToolResult::error(\sprintf('« %s » n\'est pas dans la recette.', $name), ['Ingrédients actuels : '.implode(', ', array_column($ingredients, 'name'))]);
            }
            if ('remove' === $action) {
                array_splice($ingredients, $index, 1);
                continue;
            }
            $current = $ingredients[$index];
            if ('replace' === $action) {
                $newName = \is_string($change['new_name'] ?? null) ? trim($change['new_name']) : '';
                if ('' === $newName) {
                    return ToolResult::error(\sprintf('changes[%d] : new_name est obligatoire pour replace.', $n));
                }
                $renamed[$current['name']] = $newName;
                $current = ['name' => $newName, 'quantity' => $current['quantity'], 'unit' => $current['unit'], 'category' => null, 'optional' => $current['optional']];
            }
            if (null !== $quantity) {
                [$current['quantity'], $current['unit']] = [$quantity, $unit ?? $current['unit']];
            }
            $current['category'] = $category ?? $current['category'];
            $ingredients[$index] = $current;
        }

        $changes = ['ingredients' => $ingredients];
        if (\is_array($args['steps'] ?? null) && [] !== $args['steps']) {
            $changes['steps'] = array_values(array_filter($args['steps'], 'is_string'));
        } elseif ([] !== $renamed) {
            // Sans étapes réécrites : le nom remplacé suit dans le texte des étapes.
            $changes['steps'] = array_map(static function (string $step) use ($renamed): string {
                foreach ($renamed as $old => $new) {
                    $step = (string) preg_replace('/\b'.preg_quote($old, '/').'\b/iu', $new, $step);
                }

                return $step;
            }, $steps);
        }
        if (isset($args['meals_covered']) && (!\is_int($args['meals_covered']) || $args['meals_covered'] < 1 || $args['meals_covered'] > 7)) {
            return ToolResult::error('meals_covered doit être un entier de 1 à 7.');
        }
        foreach (['servings', 'meals_covered'] as $key) {
            if (\is_int($args[$key] ?? null)) {
                $changes[$key] = $args[$key];
            }
        }
        if ((isset($changes['servings']) || isset($changes['meals_covered'])) && [] === ($args['changes'] ?? [])) {
            unset($changes['ingredients']); // personnes / repas seuls : quantités recalculées par le code
        }

        $data = $this->editor->apply($recipe, $changes);
        $violations = $this->editor->violations($sessionRecipe, $data);
        if ([] !== $violations) {
            return ToolResult::error('Modification refusée : corrige ces erreurs et rappelle edit_recipe.', array_map(static fn (array $v): string => $v['field'].' : '.$v['message'], $violations));
        }
        [$variant, $list] = $this->editor->save($sessionRecipe, $data, RecipeEditor::SOURCE_AI);

        return ToolResult::ok(
            [
                'status' => 'ok',
                'recipe_id' => $variant->getId(),
                'previous_recipe_id' => $recipe->getId(),
                'servings' => $variant->getServings(),
                'meals_covered' => $variant->getMealsCovered(),
                'ingredients' => array_map(static fn ($i): string => $i->getName(), $variant->getIngredients()->toArray()),
                'warnings' => $sessionRecipe->getWarnings(),
                'shopping_list_updated' => null !== $list,
                'note' => 'La carte de la recette modifiée est affichée : dis en une phrase ce qui a changé (personnes et repas : toujours les deux nombres, « 2 personnes × 2 repas »)'.(null !== $list ? ' et que la liste de courses est à jour' : '').'. Le recipe_id a changé.',
            ],
            [['type' => 'recipe', 'session_recipe_id' => $sessionRecipe->getId()]],
        );
    }

    /** @param list<array{name: string}> $ingredients */
    private static function find(array $ingredients, string $name): ?int
    {
        $wanted = IngredientMatcher::normalize($name);
        foreach ($ingredients as $i => $ingredient) {
            if (IngredientMatcher::normalize($ingredient['name']) === $wanted) {
                return $i;
            }
        }
        foreach ($ingredients as $i => $ingredient) {
            $current = IngredientMatcher::normalize($ingredient['name']);
            if (str_contains($current, $wanted) || str_contains($wanted, $current)) {
                return $i;
            }
        }

        return null;
    }
}
