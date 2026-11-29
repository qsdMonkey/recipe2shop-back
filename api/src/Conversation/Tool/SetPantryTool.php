<?php

declare(strict_types=1);

namespace App\Conversation\Tool;

use App\Entity\PantryKind;
use App\Entity\PantrySource;
use App\Entity\PantryStatus;
use App\Pantry\PantryService;
use Doctrine\ORM\EntityManagerInterface;

/**
 * set_pantry({items: [{label, status}]}) : épices et basiques du garde-manger (spec 11 C), souvent la réponse à la
 * question groupée posée avant la liste principale. Ne touche qu'aux basiques cités.
 */
final class SetPantryTool implements ToolHandlerInterface
{
    use ShoppingToolTrait;

    private const MAX_ITEMS = 50;

    public function __construct(
        private readonly PantryService $pantry,
        private readonly EntityManagerInterface $em,
    ) {
    }

    public function name(): string
    {
        return 'set_pantry';
    }

    public function declaration(): array
    {
        return [
            'description' => 'Met à jour le garde-manger de l\'utilisateur (épices et basiques du placard : sel, huile, cumin, sauce soja, farine…), '
                .'d\'après ce qu\'il dit : « il me reste du cumin » → have ; « presque plus d\'huile » → low ; « plus de paprika » → out. '
                .'Ne cite que les basiques dont il a parlé. Le garde-manger dure au-delà de la session.',
            'parameters' => [
                'type' => 'object',
                'properties' => [
                    'items' => [
                        'type' => 'array',
                        'items' => [
                            'type' => 'object',
                            'properties' => [
                                'label' => ['type' => 'string', 'description' => 'Nom simple (« cumin », « huile d\'olive »).'],
                                'status' => ['type' => 'string', 'enum' => ['have', 'low', 'out'], 'description' => 'have : j\'en ai ; low : bientôt fini ; out : plus du tout.'],
                            ],
                            'required' => ['label', 'status'],
                        ],
                    ],
                ],
                'required' => ['items'],
            ],
        ];
    }

    public function handle(array $args, ToolContext $context): ToolResult
    {
        $items = $args['items'] ?? null;
        if (!\is_array($items) || [] === $items || \count($items) > self::MAX_ITEMS) {
            return ToolResult::error(\sprintf('"items" doit être une liste de 1 à %d éléments.', self::MAX_ITEMS));
        }
        $clean = [];
        foreach ($items as $i => $item) {
            $label = \is_array($item) && \is_string($item['label'] ?? null) ? trim($item['label']) : '';
            $status = PantryStatus::tryFrom(\is_array($item) && \is_string($item['status'] ?? null) ? $item['status'] : '');
            if ('' === $label || mb_strlen($label) > 100 || null === $status) {
                return ToolResult::error(\sprintf('items[%d] : label (100 caractères max) et status (have, low ou out) sont obligatoires.', $i));
            }
            $clean[] = [mb_strtolower($label), $status];
        }
        foreach ($clean as [$label, $status]) {
            $this->pantry->save($context->user, PantryKind::Staple, $label, $status, PantrySource::Ai);
        }
        $this->em->flush();

        return ToolResult::ok(['status' => 'ok', 'items' => \count($clean), 'note' => 'Garde-manger à jour. Si tu attendais cette réponse pour la liste, rappelle generate_shopping_list(main).']);
    }
}
