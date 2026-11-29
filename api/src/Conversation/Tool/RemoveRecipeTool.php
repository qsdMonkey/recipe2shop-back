<?php

declare(strict_types=1);

namespace App\Conversation\Tool;

use App\Recipe\RecipeEditor;
use App\Repository\SessionRecipeRepository;

/**
 * remove_recipe({recipe_id}) : « retire le chili », « finalement pas de curry » (spec 12). Même acceptée ou déjà
 * cuisinée ; les favoris ne sont pas touchés. La liste principale est recalculée.
 */
final class RemoveRecipeTool implements ToolHandlerInterface
{
    use ShoppingToolTrait;

    public function __construct(
        private readonly SessionRecipeRepository $sessionRecipes,
        private readonly RecipeEditor $editor,
    ) {
    }

    public function name(): string
    {
        return 'remove_recipe';
    }

    public function declaration(): array
    {
        return [
            'description' => 'Retire une recette de la session quand l\'utilisateur n\'en veut plus (« retire le chili », « finalement pas de curry »), '
                .'même acceptée ou déjà cuisinée. Ses favoris ne sont pas touchés. La liste de courses principale est recalculée toute seule.',
            'parameters' => [
                'type' => 'object',
                'properties' => ['recipe_id' => ['type' => 'integer', 'description' => 'recipe_id actuel de la recette (état de la session).']],
                'required' => ['recipe_id'],
            ],
        ];
    }

    public function handle(array $args, ToolContext $context): ToolResult
    {
        $sessionRecipe = \is_int($args['recipe_id'] ?? null) ? $this->sessionRecipes->findOneInSession($context->session, $args['recipe_id']) : null;
        if (null === $sessionRecipe) {
            return ToolResult::error('Recette introuvable dans cette session (vérifie recipe_id dans l\'état de la session).');
        }
        $title = $sessionRecipe->getRecipe()->getTitle();
        $list = $this->editor->remove($sessionRecipe);

        return ToolResult::ok(
            [
                'status' => 'ok',
                'removed' => $title,
                'shopping_list_updated' => null !== $list,
                'note' => 'Confirme en une phrase que la recette est retirée'.(null !== $list ? ' et que la liste de courses est à jour' : '').'.',
            ],
            null === $list ? [] : [['type' => 'shopping_list', 'list_id' => $list->getId()]],
        );
    }
}
