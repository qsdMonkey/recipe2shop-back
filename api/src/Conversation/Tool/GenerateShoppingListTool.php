<?php

declare(strict_types=1);

namespace App\Conversation\Tool;

use App\Entity\ShoppingListType;
use App\Http\ApiException;
use App\Presenter\ShoppingListPresenter;
use App\ShoppingList\ShoppingListBuilder;
use App\ShoppingList\ShoppingListService;
use Doctrine\ORM\EntityManagerInterface;

/**
 * generate_shopping_list({type, name?}) : l'IA déclenche, le code calcule (agrégation déterministe).
 */
final class GenerateShoppingListTool implements ToolHandlerInterface
{
    use ShoppingToolTrait;

    public function __construct(
        private readonly ShoppingListService $service,
        private readonly ShoppingListPresenter $presenter,
        private readonly EntityManagerInterface $em,
        private readonly ShoppingListBuilder $builder,
    ) {
    }

    public function name(): string
    {
        return 'generate_shopping_list';
    }

    public function declaration(): array
    {
        return [
            'description' => 'Crée une liste de courses, affichée en carte. main : la liste principale, CALCULÉE PAR L\'APPLICATION depuis les recettes acceptées '
                .'(quantités additionnées, inventaire et garde-manger déduits, conditionnements) ; rappelle-la pour la mettre à jour après un changement de recettes. '
                .'top_up (appoint) ou event (fête) : crée une liste vide nommée, à remplir ensuite avec add_list_items.',
            'parameters' => [
                'type' => 'object',
                'properties' => [
                    'type' => ['type' => 'string', 'enum' => ['main', 'top_up', 'event']],
                    'name' => ['type' => 'string', 'description' => 'Nom court (ex. « Apéro samedi (10 pers.) »). Facultatif.'],
                ],
                'required' => ['type'],
            ],
        ];
    }

    public function handle(array $args, ToolContext $context): ToolResult
    {
        $type = ShoppingListType::tryFrom(\is_string($args['type'] ?? null) ? $args['type'] : '');
        if (null === $type) {
            return ToolResult::error('"type" doit valoir main, top_up ou event.');
        }

        // Mode « cuisiner avec ce que j'ai » (spec 14) : pas de liste principale sans bascule explicite.
        if (ShoppingListType::Main === $type && \App\Entity\ShoppingMode::None === $context->session->getShopping()) {
            return ToolResult::error('Cette session est en mode « cuisiner avec ce que j\'ai » : pas de liste principale. Pour 1 ou 2 achats indispensables que l\'utilisateur accepte, crée une liste top_up puis add_list_items. S\'il demande une vraie liste de courses, appelle d\'abord set_shopping_mode(list).');
        }

        // Question groupée sur les basiques (une fois par session) avant la liste principale (spec 11 C).
        if (ShoppingListType::Main === $type && !$context->session->isPantryCheckAsked() && $this->builder->hasAcceptedRecipes($context->session)) {
            $staples = $this->builder->staplesToCheck($context->session);
            if ([] !== $staples) {
                $context->session->markPantryCheckAsked();
                $this->em->flush();

                return ToolResult::ok([
                    'status' => 'pantry_check_needed',
                    'staples' => $staples,
                    'note' => 'Avant la liste, pose UNE seule question groupée sur ces basiques (« Pour la liste : il te reste du cumin, du paprika et de la sauce soja ? »). '
                        .'Enregistre la réponse avec set_pantry, puis rappelle generate_shopping_list(main). S\'il ne veut pas répondre, rappelle-la directement : '
                        .'les basiques inconnus seront mis à acheter.',
                ]);
            }
        }

        try {
            $list = $this->service->generate($context->session, $type, \is_string($args['name'] ?? null) ? $args['name'] : null);
            $this->em->flush();
        } catch (ApiException $e) {
            return ToolResult::error(match ($e->errorCode) {
                'no_accepted_recipe' => 'Aucune recette acceptée : propose et fais valider des recettes avant de générer la liste principale.',
                'list_finished' => 'La liste principale est terminée (courses faites). Pour ce qui manque, crée une liste top_up et remplis-la avec add_list_items.',
                default => $e->getMessage(),
            });
        }

        $detail = $this->presenter->detail($list);
        $bySection = [];
        foreach ($detail['sections'] as $section) {
            $bySection[$section['category']] = \count($section['items']);
        }

        return ToolResult::ok(
            [
                'status' => 'ok',
                'list_id' => $list->getId(),
                'type' => $type->value,
                'name' => $list->getName(),
                'items_to_buy' => $detail['to_buy_count'],
                'items_by_aisle' => $bySection,
                'already_have' => array_column($detail['already_have'], 'label'),
                'note' => ShoppingListType::Main === $type
                    ? 'La carte de la liste est affichée : n\'énumère pas les articles, résume en une phrase.'
                    : 'Liste vide créée : ajoute les articles avec add_list_items(list_id, items).',
            ],
            [['type' => 'shopping_list', 'list_id' => $list->getId()]],
        );
    }
}
