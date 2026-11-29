<?php

declare(strict_types=1);

namespace App\Reminder;

use App\Entity\InventoryItem;
use App\Entity\SessionRecipeStatus;
use App\Entity\ShoppingSession;
use App\Ingredient\IngredientMatcher;
use App\Repository\SessionRecipeRepository;
use Doctrine\ORM\EntityManagerInterface;
use Symfony\Component\DependencyInjection\Attribute\Autowire;

/**
 * Rappels de décongélation (spec 11 F) : pour chaque recette gardée, non cuisinée, prévue aujourd'hui ou plus tard,
 * les ingrédients à sortir du congélateur la veille (référentiel needs_thaw, ou inventaire marqué frozen).
 * L'app planifie la notification locale (la veille à 19 h).
 */
final class ThawReminders
{
    public function __construct(
        private readonly SessionRecipeRepository $sessionRecipes,
        private readonly IngredientMatcher $matcher,
        private readonly EntityManagerInterface $em,
        #[Autowire('%app.user_timezone%')]
        private readonly string $userTimezone,
    ) {
    }

    /** @return list<array{type: string, recipe_id: int, title: string, ingredient: string, planned_date: string}> */
    public function forSession(ShoppingSession $session): array
    {
        if (!$session->isActive()) {
            return [];
        }
        $timezone = new \DateTimeZone($this->userTimezone);
        $today = new \DateTimeImmutable('today', $timezone);

        // Inventaire congelé : par ingrédient du référentiel, ou par libellé normalisé.
        $frozenIds = $frozenLabels = [];
        foreach ($this->em->getRepository(InventoryItem::class)->findBy(['session' => $session, 'frozen' => true]) as $item) {
            $ingredient = $item->getIngredient() ?? $this->matcher->find($item->getLabel());
            if (null !== $ingredient?->getId()) {
                $frozenIds[(int) $ingredient->getId()] = true;
            }
            $frozenLabels[IngredientMatcher::normalize($item->getLabel())] = true;
        }

        $reminders = [];
        foreach ($this->sessionRecipes->findForSession($session) as $position => $sr) {
            $date = $sr->getPlannedDate($timezone);
            if (SessionRecipeStatus::Accepted !== $sr->getStatus() || $sr->isCooked() || null === $date || $date->format('Y-m-d') < $today->format('Y-m-d')) {
                continue;
            }
            $recipe = $sr->getRecipe();
            foreach ($recipe->getIngredients() as $ri) {
                $ingredient = $ri->getIngredient() ?? $this->matcher->find($ri->getName());
                $thaw = (null !== $ingredient && ($ingredient->needsThaw() || isset($frozenIds[(int) $ingredient->getId()])))
                    || isset($frozenLabels[IngredientMatcher::normalize($ri->getName())]);
                if ($thaw) {
                    $reminders[] = ['sort' => [$date->format('Y-m-d'), $position], 'type' => 'thaw', 'recipe_id' => (int) $recipe->getId(), 'title' => $recipe->getTitle(), 'ingredient' => $ri->getName(), 'planned_date' => $date->format('Y-m-d')];
                }
            }
        }
        usort($reminders, static fn (array $a, array $b): int => $a['sort'] <=> $b['sort']);

        return array_map(static function (array $r): array {
            unset($r['sort']);

            return $r;
        }, $reminders);
    }
}
