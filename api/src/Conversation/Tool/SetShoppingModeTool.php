<?php

declare(strict_types=1);

namespace App\Conversation\Tool;

use App\Entity\ShoppingMode;
use Doctrine\ORM\EntityManagerInterface;

/** set_shopping_mode({mode}) : « finalement fais-moi la liste » / « j'ai déjà tout, pas de courses » (spec 14). */
final class SetShoppingModeTool implements ToolHandlerInterface
{
    use ShoppingToolTrait;

    public function __construct(private readonly EntityManagerInterface $em)
    {
    }

    public function name(): string
    {
        return 'set_shopping_mode';
    }

    public function declaration(): array
    {
        return [
            'description' => 'Change le mode de la session : list (grosse course avec liste de courses) ou none (cuisiner avec ce qu\'il a, sans liste). '
                .'« Finalement fais-moi la liste » → list ; « j\'ai déjà tout, pas de courses » → none.',
            'parameters' => [
                'type' => 'object',
                'properties' => ['mode' => ['type' => 'string', 'enum' => ['list', 'none']]],
                'required' => ['mode'],
            ],
        ];
    }

    public function handle(array $args, ToolContext $context): ToolResult
    {
        $mode = \is_string($args['mode'] ?? null) ? ShoppingMode::tryFrom($args['mode']) : null;
        if (null === $mode) {
            return ToolResult::error('"mode" doit valoir list ou none.');
        }
        $context->session->setShopping($mode);
        $this->em->flush();

        return ToolResult::ok(['status' => 'ok', 'mode' => $mode->value, 'note' => ShoppingMode::List === $mode
            ? 'Mode liste de courses : génère la liste principale quand les repas sont couverts (generate_shopping_list main).'
            : 'Mode « cuisiner avec ce que j\'ai » : plus de liste principale ; pars de son inventaire et de son garde-manger.']);
    }
}
