<?php

declare(strict_types=1);

namespace App\Conversation\Tool;

use App\Entity\ShoppingItemStatus;
use App\Entity\ShoppingListItem;
use App\Http\ApiException;
use App\Ingredient\IngredientMatcher;
use App\Recipe\RecipeVocabulary;
use App\Repository\ShoppingListRepository;
use App\ShoppingList\ShoppingListService;
use Doctrine\ORM\EntityManagerInterface;

/**
 * update_list_items({list_id, items[{item_id? | label?, quantity?, unit?, status?, remove?}]}) : modifier, cocher ou
 * retirer des articles (spec 11 E, status : spec 12). Un article calculé depuis les recettes peut seulement être retiré (exclu ensuite).
 */
final class UpdateListItemsTool implements ToolHandlerInterface
{
    use ShoppingToolTrait;

    private const MAX_ITEMS = 60;

    public function __construct(
        private readonly ShoppingListRepository $lists,
        private readonly ShoppingListService $service,
        private readonly EntityManagerInterface $em,
    ) {
    }

    public function name(): string
    {
        return 'update_list_items';
    }

    public function declaration(): array
    {
        return [
            'description' => 'Modifie des articles d\'une liste : quantité, retrait (« enlève le PQ », « mets 2 l de lait ») ou état (« j\'ai pris le lait » → in_cart, « pas trouvé de coriandre » → not_found, « remets la feta à prendre » → to_buy). '
                .'Un article calculé depuis les recettes peut seulement être retiré : pour changer sa quantité, modifie la recette (edit_recipe).',
            'parameters' => [
                'type' => 'object',
                'properties' => [
                    'list_id' => ['type' => 'integer'],
                    'items' => [
                        'type' => 'array',
                        'items' => [
                            'type' => 'object',
                            'properties' => [
                                'item_id' => ['type' => 'integer'],
                                'label' => ['type' => 'string', 'description' => 'Libellé de l\'article, si item_id n\'est pas connu.'],
                                'quantity' => ['type' => 'number'],
                                'unit' => ['type' => 'string', 'enum' => RecipeVocabulary::UNITS],
                                'remove' => ['type' => 'boolean'],
                                'status' => ['type' => 'string', 'enum' => ['to_buy', 'in_cart', 'not_found'], 'description' => 'to_buy : à prendre ; in_cart : dans le caddie (« j\'ai pris le lait ») ; not_found : pas trouvé.'],
                            ],
                        ],
                    ],
                ],
                'required' => ['list_id', 'items'],
            ],
        ];
    }

    public function handle(array $args, ToolContext $context): ToolResult
    {
        $list = \is_int($args['list_id'] ?? null) ? $this->lists->find($args['list_id']) : null;
        if (null === $list || $list->getSession() !== $context->session) {
            return ToolResult::error('Liste introuvable dans cette session (vérifie list_id dans l\'état de la session).');
        }
        if ($list->isFinished()) {
            return ToolResult::error('Cette liste est terminée (courses faites, lecture seule). Pour ce qui manque, crée une liste top_up avec generate_shopping_list.');
        }
        $items = $args['items'] ?? null;
        if (!\is_array($items) || [] === $items || \count($items) > self::MAX_ITEMS) {
            return ToolResult::error(\sprintf('"items" doit contenir entre 1 et %d articles.', self::MAX_ITEMS));
        }

        $done = [];
        foreach ($items as $n => $change) {
            $item = \is_array($change) ? $this->find($list->getItems()->toArray(), $change) : null;
            if (null === $item) {
                return ToolResult::error(\sprintf('items[%d] : article introuvable dans la liste (donne item_id ou le libellé exact).', $n));
            }
            try {
                if (true === ($change['remove'] ?? false)) {
                    $this->service->deleteItem($item);
                    $done[] = 'retiré : '.$item->getLabel();
                    continue;
                }
                $edits = [];
                $status = \is_string($change['status'] ?? null) ? ShoppingItemStatus::tryFrom($change['status']) : null;
                if (isset($change['status']) && null === $status) {
                    return ToolResult::error(\sprintf('items[%d] : status vaut to_buy, in_cart ou not_found.', $n));
                }
                if (null !== $status) {
                    $this->service->updateItem($item, ['status' => $status]);
                    $done[] = $status->value.' : '.$item->getLabel();
                    if (!isset($change['quantity']) && !isset($change['unit'])) {
                        continue;
                    }
                }
                if (is_numeric($change['quantity'] ?? null) && $change['quantity'] > 0) {
                    $edits['quantity'] = (float) $change['quantity'];
                }
                if (\is_string($change['unit'] ?? null) && \in_array($change['unit'], RecipeVocabulary::UNITS, true)) {
                    $edits['unit'] = $change['unit'];
                }
                if ([] === $edits) {
                    return ToolResult::error(\sprintf('items[%d] : donne quantity (et unit), status ou remove: true.', $n));
                }
                $this->service->updateItem($item, $edits);
                $done[] = 'modifié : '.$item->getLabel();
            } catch (ApiException $e) {
                return ToolResult::error('recipe_item_readonly' === $e->errorCode
                    ? \sprintf('« %s » vient des recettes : tu peux seulement le retirer (remove), ou modifier la recette avec edit_recipe.', $item->getLabel())
                    : $e->getMessage());
            }
        }
        $this->em->flush();

        return ToolResult::ok(
            ['status' => 'ok', 'list_id' => $list->getId(), 'done' => $done] + $this->service->counts($list),
            [['type' => 'shopping_list', 'list_id' => $list->getId()]],
        );
    }

    /**
     * @param list<ShoppingListItem> $items
     * @param array<string, mixed>   $change
     */
    private function find(array $items, array $change): ?ShoppingListItem
    {
        foreach ($items as $item) {
            if (\is_int($change['item_id'] ?? null) && $item->getId() === $change['item_id']) {
                return $item;
            }
        }
        $label = \is_string($change['label'] ?? null) ? IngredientMatcher::normalize($change['label']) : '';
        foreach ('' === $label ? [] : $items as $item) {
            if (IngredientMatcher::normalize($item->getLabel()) === $label && !$item->isCoveredByInventory()) {
                return $item;
            }
        }

        return null;
    }
}
