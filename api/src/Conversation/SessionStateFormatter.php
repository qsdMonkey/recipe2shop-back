<?php

declare(strict_types=1);

namespace App\Conversation;

use App\Entity\InventoryItem;
use App\Entity\PantryKind;
use App\Entity\PlannedMeal;
use App\Entity\SessionRecipe;
use App\Entity\SessionRecipeStatus;
use App\Entity\ShoppingMode;
use App\Entity\ShoppingSession;
use App\Ingredient\IngredientMatcher;
use App\Pantry\PantryService;
use App\Prep\PrepTaskPlanner;
use App\Repository\FavoriteRecipeRepository;
use App\Repository\PantryItemRepository;
use App\Repository\PrepTaskRepository;
use App\Repository\SessionRecipeRepository;
use App\Repository\ShoppingListRepository;
use App\ShoppingList\ShoppingListService;
use Doctrine\ORM\EntityManagerInterface;

/**
 * État d'une session de courses, lu en base (et non dans l'historique) : repas prévus, inventaire, recettes.
 */
final class SessionStateFormatter
{
    public const FAVORITES_IN_CONTEXT = 30;

    public function __construct(
        private readonly SessionRecipeRepository $sessionRecipes,
        private readonly EntityManagerInterface $em,
        private readonly ShoppingListRepository $shoppingLists,
        private readonly ShoppingListService $shoppingListService,
        private readonly IngredientMatcher $matcher,
        private readonly FavoriteRecipeRepository $favorites,
        private readonly PantryItemRepository $pantryItems,
        private readonly PantryService $pantry,
        private readonly PrepTaskPlanner $prepTasks,
        private readonly PrepTaskRepository $prepTaskRepository,
    ) {
    }

    /** @return list<string> */
    /** « — prévue mar. 2/12 midi » : jour et repas d'une recette acceptée (spec 13). */
    private function plan(SessionRecipe $sessionRecipe): string
    {
        $mealAt = $this->prepTasks->mealAt($sessionRecipe);
        if (null === $mealAt) {
            return '';
        }
        $days = ['dim.', 'lun.', 'mar.', 'mer.', 'jeu.', 'ven.', 'sam.'];

        return \sprintf(' — prévue %s %s %s', $days[(int) $mealAt->format('w')], $mealAt->format('j/n'), PlannedMeal::Lunch === $sessionRecipe->getPlannedMeal() ? 'midi' : 'soir');
    }

    public function lines(ShoppingSession $session): array
    {
        $lines = [];

        $planned = $session->getMealsPlanned();
        $covered = $this->sessionRecipes->mealsCovered($session);
        if (null === $planned) {
            $lines[] = '- Repas prévus : pas encore connus (demande-les, puis enregistre-les avec set_meal_plan).';
        } else {
            $details = $session->getMealPlan() ?? [];
            $parts = [];
            foreach (['dinners' => 'dîners', 'lunches' => 'déjeuners', 'lunchboxes' => 'gamelles'] as $key => $label) {
                if (isset($details[$key]) && (int) $details[$key] > 0) {
                    $parts[] = $details[$key].' '.$label;
                }
            }
            $detail = [] === $parts ? '' : ' ('.implode(', ', $parts).')';
            $notes = isset($details['notes']) && '' !== $details['notes'] ? ' — notes : '.$details['notes'] : '';
            $lines[] = \sprintf('- Repas prévus : %d%s%s.', $planned, $detail, $notes);
            $lines[] = \sprintf('- Repas couverts par les recettes acceptées : %d sur %d%s', $covered, $planned, $covered >= $planned ? ' → c\'est complet, ne propose plus de recette sauf si l\'utilisateur en redemande.' : '.');
        }

        $lines[] = ShoppingMode::None === $session->getShopping()
            ? '- Courses : AUCUNE (mode « cuisiner avec ce que j\'ai », set_shopping_mode) : pars de son inventaire et de son garde-manger ; pas de liste principale ; au plus 1 ou 2 achats vraiment indispensables, sur une liste top_up s\'il accepte.'
            : '- Courses : liste de courses (grosse course).';
        $inventory = $this->em->getRepository(InventoryItem::class)->findBy(['session' => $session], ['id' => 'ASC']);
        $lines[] = '- Ce que l\'utilisateur a déjà (inventaire, set_inventory) : '.([] === $inventory ? 'rien de déclaré.' : implode(', ', array_map(self::formatInventory(...), $inventory)).'.');
        array_push($lines, ...$this->pantryLines($session));

        $accepted = $pending = $rejected = [];
        $inSession = [];
        foreach ($this->sessionRecipes->findForSession($session) as $sr) {
            $recipe = $sr->getRecipe();
            $inSession[(int) $recipe->getId()] = $sr->getStatus();
            $label = \sprintf('« %s » (recipe_id %d, %d personne%s × %d repas%s)', $recipe->getTitle(), $recipe->getId(), $recipe->getServings(), $recipe->getServings() > 1 ? 's' : '', $recipe->getMealsCovered(), null === $sr->getSuggestedDay() ? '' : ', jour '.$sr->getSuggestedDay());
            match ($sr->getStatus()) {
                SessionRecipeStatus::Accepted => $accepted[] = $label.$this->plan($sr).($sr->isCooked() ? ' [déjà cuisinée]' : ''),
                SessionRecipeStatus::Proposed => $pending[] = $label,
                SessionRecipeStatus::Rejected => $rejected[] = $label.(null === $sr->getComment() ? '' : ' — « '.$sr->getComment().' »'),
            };
        }
        $lines[] = '- Recettes acceptées : '.([] === $accepted ? 'aucune.' : implode(' ; ', $accepted).'.');
        if ([] !== $pending) {
            $lines[] = '- Recette proposée, en attente de la réponse de l\'utilisateur : '.implode(' ; ', $pending).'. S\'il répond par écrit, enregistre sa décision avec record_recipe_decision avant toute nouvelle proposition.';
        }
        $lines[] = '- Recettes refusées (ne pas les reproposer, tenir compte des commentaires) : '.([] === $rejected ? 'aucune.' : implode(' ; ', $rejected).'.');

        // Tâches à prévoir (spec 13) : celles qui restent à faire, puis le nombre de faites.
        $tasks = $this->prepTaskRepository->findForSession($session);
        $todo = array_filter($tasks, static fn ($t): bool => !$t->isDone());
        $lines[] = '- À prévoir (tâches avec alarme ; add_prep_task, update_prep_task, remove_prep_task) : '
            .([] === $todo ? 'rien.' : implode(' ; ', array_map($this->prepTasks->describe(...), $todo)).'.')
            .(\count($tasks) > \count($todo) ? \sprintf(' (%d déjà faite%s.)', \count($tasks) - \count($todo), \count($tasks) - \count($todo) > 1 ? 's' : '') : '');

        array_push($lines, ...$this->favoriteLines($session, $inSession));

        $lists = [];
        foreach ($this->shoppingLists->findForSession($session) as $list) {
            $counts = $this->shoppingListService->counts($list);
            $lists[] = \sprintf(
                '%s « %s » (list_id %d, %d articles : %d à prendre, %d dans le caddie, %d pas trouvés%s)',
                $list->getType()->value,
                $list->getName(),
                $list->getId(),
                $counts['item_count'],
                $counts['to_buy_count'],
                $counts['in_cart_count'],
                $counts['not_found_count'],
                match (true) {
                    $list->isFinished() => ', TERMINÉE : courses faites, lecture seule',
                    $this->shoppingListService->isOutdated($list) => ', PAS À JOUR : rappelle generate_shopping_list(main)',
                    default => '',
                },
            );
        }
        $lines[] = '- Listes de courses : '.([] === $lists ? 'aucune.' : implode(' ; ', $lists).'.');

        $fragile = $this->fragileProducts($session);
        if ([] !== $fragile) {
            $lines[] = '- Durées de conservation indicatives (référentiel) des produits frais de la session : '.implode(', ', $fragile).'. Prévois-les en début de période.';
        }

        return $lines;
    }

    /**
     * Recettes favorites (les 30 plus récentes), reproposables telles quelles avec propose_favorite.
     *
     * @param array<int, SessionRecipeStatus> $inSession statut des recettes déjà dans la session, par recipe_id
     *
     * @return list<string>
     */
    private function favoriteLines(ShoppingSession $session, array $inSession): array
    {
        $favorites = $this->favorites->findForUser($session->getUser(), self::FAVORITES_IN_CONTEXT);
        if ([] === $favorites) {
            return ['- Recettes favorites de l\'utilisateur : aucune.'];
        }
        $lines = ['- Recettes favorites de l\'utilisateur (à reproposer avec propose_favorite, sans les régénérer) :'];
        foreach ($favorites as $favorite) {
            $recipe = $favorite->getRecipe();
            $status = $inSession[(int) $recipe->getId()] ?? null;
            $lines[] = \sprintf(
                '  - « %s » (recipe_id %d, %d repas, %s, %d min de préparation + %d min de cuisson, %d personnes)%s',
                $recipe->getTitle(),
                $recipe->getId(),
                $recipe->getMealsCovered(),
                [] === $recipe->getMealTags() ? 'sans étiquette' : implode('/', $recipe->getMealTags()),
                $recipe->getPrepTimeMin(),
                $recipe->getCookTimeMin(),
                $recipe->getServings(),
                match ($status) {
                    SessionRecipeStatus::Rejected => ' [REFUSÉE dans cette session : ne pas la reproposer]',
                    SessionRecipeStatus::Accepted => ' [déjà acceptée dans cette session]',
                    SessionRecipeStatus::Proposed => ' [proposée, en attente de réponse]',
                    null => '',
                },
            );
        }

        return $lines;
    }

    /** @return list<string> produits (recettes acceptées / en attente, inventaire) qui se gardent 7 jours ou moins */
    private function fragileProducts(ShoppingSession $session): array
    {
        $days = [];
        foreach ($this->sessionRecipes->findForSession($session) as $sr) {
            if (SessionRecipeStatus::Rejected === $sr->getStatus()) {
                continue;
            }
            foreach ($sr->getRecipe()->getIngredients() as $ri) {
                $ingredient = $ri->getIngredient() ?? $this->matcher->find($ri->getName());
                if (null !== $ingredient && null !== $ingredient->getShelfLifeDays() && $ingredient->getShelfLifeDays() <= 7) {
                    $days[$ingredient->getName()] = $ingredient->getShelfLifeDays();
                }
            }
        }
        foreach ($this->em->getRepository(InventoryItem::class)->findBy(['session' => $session]) as $item) {
            $ingredient = $item->getIngredient() ?? $this->matcher->find($item->getLabel());
            if (null !== $ingredient && null !== $ingredient->getShelfLifeDays() && $ingredient->getShelfLifeDays() <= 7) {
                $days[$ingredient->getName()] = $ingredient->getShelfLifeDays();
            }
        }
        asort($days);

        return array_map(static fn (string $name, int $d): string => \sprintf('%s %d j', $name, $d), array_keys($days), array_values($days));
    }

    /**
     * Garde-manger : basiques par statut, restes de paquets non périmés (les plus urgents signalés).
     *
     * @return list<string>
     */
    private function pantryLines(ShoppingSession $session): array
    {
        $byStatus = ['have' => [], 'low' => [], 'out' => []];
        foreach ($this->pantryItems->findForUser($session->getUser(), PantryKind::Staple) as $item) {
            $byStatus[$item->getStatus()->value][] = $item->getLabel();
        }
        $parts = [];
        foreach (['have' => 'en a', 'low' => 'bientôt fini', 'out' => 'plus du tout'] as $status => $label) {
            if ([] !== $byStatus[$status]) {
                $parts[] = $label.' : '.implode(', ', $byStatus[$status]);
            }
        }
        $lines = ['- Garde-manger, épices et basiques (set_pantry) : '.([] === $parts ? 'rien de connu.' : implode(' ; ', $parts).'.')];

        $soon = $this->pantry->today()->modify('+'.PantryService::EXPIRING_SOON_DAYS.' days');
        $leftovers = [];
        foreach ($this->pantry->usableLeftovers($session->getUser()) as $item) {
            $leftovers[] = \sprintf(
                '%s%s jusqu\'au %s%s',
                $item->getLabel(),
                null === $item->getQuantity() ? '' : ' ('.rtrim(rtrim(number_format($item->getQuantity(), 2, '.', ''), '0'), '.').' '.$item->getUnit().')',
                $item->getExpiresAt()?->format('d/m') ?? '?',
                null !== $item->getExpiresAt() && $item->getExpiresAt() <= $soon ? ' [À UTILISER EN PRIORITÉ]' : '',
            );
        }
        if ([] !== $leftovers) {
            $lines[] = '- Restes de paquets au garde-manger (déduits de la liste ; utilise-les dans les recettes) : '.implode(' ; ', $leftovers).'.';
        }

        return $lines;
    }

    private static function formatInventory(InventoryItem $item): string
    {
        $frozen = $item->isFrozen() ? ', congelé' : '';
        if (null === $item->getQuantity()) {
            return $item->getLabel().('' === $frozen ? '' : ' (congelé)');
        }
        $quantity = rtrim(rtrim(number_format($item->getQuantity(), 2, '.', ''), '0'), '.');

        return \sprintf('%s (%s%s%s)', $item->getLabel(), $quantity, null === $item->getUnit() ? '' : ' '.$item->getUnit(), $frozen);
    }
}
