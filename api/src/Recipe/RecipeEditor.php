<?php

declare(strict_types=1);

namespace App\Recipe;

use App\Entity\Recipe;
use App\Entity\SessionRecipe;
use App\Entity\SessionRecipeStatus;
use App\Entity\ShoppingList;
use App\Entity\ShoppingSession;
use App\Ingredient\IngredientMatcher;
use App\Memory\MemoryManager;
use App\Repository\SessionRecipeRepository;
use App\ShoppingList\ShoppingListService;
use Doctrine\ORM\EntityManagerInterface;
use Psr\Log\LoggerInterface;
use Symfony\Component\DependencyInjection\Attribute\Autowire;

/**
 * Recettes modifiables (spec 11 E) : une modification crée une VARIANTE (copie, parent_id, source user|ai) qui
 * remplace l'originale dans la session ; favoris et autres sessions gardent l'originale.
 * Validée comme une génération (sans appel Gemini) ; la liste principale est recalculée si la recette est acceptée.
 * Ne flush pas avant la création de la variante : à appeler dans la transaction du tour (TurnRunner::runLocked).
 */
final class RecipeEditor
{
    public const SOURCE_USER = 'user';
    public const SOURCE_AI = 'ai';

    public function __construct(
        private readonly RecipeGenerator $generator,
        private readonly PortionChecker $portions,
        private readonly IngredientMatcher $matcher,
        private readonly ShoppingListService $shoppingLists,
        private readonly EntityManagerInterface $em,
        private readonly SessionRecipeRepository $sessionRecipes,
        private readonly \App\Prep\PrepTaskPlanner $prepTasks,
        #[Autowire(service: 'monolog.logger.recipe2shop')]
        private readonly LoggerInterface $appLogger,
        #[Autowire('%app.user_timezone%')]
        private readonly string $userTimezone,
    ) {
    }

    /**
     * Données de la recette après les modifications demandées, sans rien enregistrer.
     *
     * @param array{servings?: int, meals_covered?: int, ingredients?: list<array{name: string, quantity: float|int|null, unit: ?string, category?: ?string, optional?: bool}>, steps?: list<string>} $changes
     *
     * @return array<string, mixed>
     */
    public function apply(Recipe $recipe, array $changes): array
    {
        $data = $recipe->toData();
        if (isset($changes['ingredients'])) {
            $data['ingredients'] = array_map(fn (array $i): array => [
                'name' => trim($i['name']),
                'quantity' => $i['quantity'],
                'unit' => null === $i['quantity'] ? null : $i['unit'],
                'category' => $i['category'] ?? $this->matcher->find($i['name'])?->getCategory() ?? 'autre',
                'optional' => $i['optional'] ?? false,
            ], $changes['ingredients']);
        }
        // Personnes et repas (spec 12) : les quantités couvrent servings × meals_covered portions.
        $servings = $changes['servings'] ?? $data['servings'];
        $meals = $changes['meals_covered'] ?? $data['meals_covered'];
        $before = $data['servings'] * $data['meals_covered'];
        if ($servings * $meals !== $before && !isset($changes['ingredients'])) { // toutes les quantités suivent, étapes comprises
            $data = $this->portions->scaleAll($data, $servings * $meals / $before);
        }
        [$data['servings'], $data['meals_covered']] = [$servings, $meals];
        if (isset($changes['steps'])) {
            $data['steps'] = array_values(array_map('trim', $changes['steps']));
        }

        return $data;
    }

    /**
     * Erreurs bloquantes (mêmes règles qu'une génération) : [{field: "ingredients[2].unit", message}].
     *
     * @param array<string, mixed> $data
     *
     * @return list<array{field: string, message: string}>
     */
    public function violations(SessionRecipe $sessionRecipe, array $data): array
    {
        return self::toViolations($this->generator->validate($data + ['suggested_day' => $sessionRecipe->getSuggestedDay() ?? 1], $sessionRecipe->getSession()->getPeriodDays()));
    }

    /**
     * « [ingredients][1] (« carotte ») : message » → {field: "ingredients[1]", message}.
     *
     * @param list<string> $errors
     *
     * @return list<array{field: string, message: string}>
     */
    private static function toViolations(array $errors): array
    {
        $violations = [];
        foreach ($errors as $error) {
            [$path, $message] = array_map('trim', explode(' : ', $error, 2)) + [1 => ''];
            $path = (string) preg_replace('/\s*\(.*\)$/u', '', $path);
            preg_match_all('/\[([^\]]+)\]/', $path, $m);
            $field = '';
            foreach ($m[1] as $segment) {
                $field .= ctype_digit($segment) ? '['.$segment.']' : ('' === $field ? $segment : '.'.$segment);
            }
            $violations[] = ['field' => '' === $field ? $path : $field, 'message' => $message];
        }

        return $violations;
    }

    /**
     * Crée la variante et la met à la place de l'originale dans la session.
     * Utilisateur : portions inhabituelles signalées (warnings), jamais modifiées. IA : excès corrigés par le code.
     *
     * @param array<string, mixed> $data données validées (apply + violations vide)
     *
     * @return array{0: Recipe, 1: ?ShoppingList} la variante et la liste principale recalculée (ou null)
     */
    public function save(SessionRecipe $sessionRecipe, array $data, string $source): array
    {
        $original = $sessionRecipe->getRecipe();
        [$variant, $warnings] = $this->build($sessionRecipe->getSession(), $data, $source, $original->getPromptVersion());
        $variant->markAsVariantOf($original, $source);
        $this->em->persist($variant);
        $sessionRecipe->replaceRecipe($variant);
        $sessionRecipe->replaceWarnings($warnings);
        $sessionRecipe->getSession()->bumpListInputsVersion();
        $this->em->flush();
        $this->appLogger->info('recipe.edited', ['recipe_id' => $variant->getId(), 'parent_id' => $original->getId(), 'source' => $source, 'warnings' => \count($warnings)]);

        return [$variant, $this->refreshIfAccepted($sessionRecipe)];
    }

    /**
     * Recette donnée par l'utilisateur (« ajoute ma recette de lasagnes ») : acceptée directement, source user (spec 12).
     * Mêmes contrôles qu'une modification à la main : portions inhabituelles signalées, temps corrigés.
     *
     * @param array<string, mixed> $data données validées (validateNew vide)
     *
     * @return array{0: SessionRecipe, 1: ?ShoppingList}
     */
    public function create(ShoppingSession $session, array $data, bool $cooked): array
    {
        [$recipe, $warnings] = $this->build($session, $data, self::SOURCE_USER, 'user');
        $recipe->markAsSource(self::SOURCE_USER);
        $sessionRecipe = new SessionRecipe($session, $recipe, $data['suggested_day'], $this->sessionRecipes->nextPosition($session), $warnings);
        $sessionRecipe->decide(SessionRecipeStatus::Accepted);
        $sessionRecipe->setCooked($cooked);
        $this->em->persist($recipe);
        $this->em->persist($sessionRecipe);
        $this->em->flush();
        $this->appLogger->info('recipe.added', ['recipe_id' => $recipe->getId(), 'session_id' => $session->getId(), 'cooked' => $cooked, 'warnings' => \count($warnings)]);

        return [$sessionRecipe, $this->refreshIfAccepted($sessionRecipe)];
    }

    /**
     * Retire une recette de la session, même acceptée ou cuisinée (spec 12). La recette reste en base (favoris,
     * autres sessions) ; ses cartes disparaissent de l'historique. Liste principale recalculée si elle était acceptée.
     */
    public function remove(SessionRecipe $sessionRecipe): ?ShoppingList
    {
        $session = $sessionRecipe->getSession();
        $wasAccepted = SessionRecipeStatus::Accepted === $sessionRecipe->getStatus();
        $this->appLogger->info('recipe.removed', ['recipe_id' => $sessionRecipe->getRecipe()->getId(), 'session_id' => $session->getId(), 'status' => $sessionRecipe->getStatus()->value, 'cooked' => $sessionRecipe->isCooked()]);
        $this->prepTasks->removeForRecipe($sessionRecipe);
        $this->em->remove($sessionRecipe);
        $session->bumpListInputsVersion();
        $this->em->flush();

        return $wasAccepted ? $this->shoppingLists->refreshMain($session) : null;
    }

    /**
     * Données d'une nouvelle recette complète, avec les valeurs par défaut de ce que l'utilisateur ne donne pas.
     *
     * @param list<array{name: string, quantity: float|int|null, unit: ?string, category?: ?string, optional?: bool}> $ingredients
     * @param list<string>                                                                                          $steps
     * @param array{description?: ?string, prep_time_min?: int, cook_time_min?: int, equipment?: list<string>, advance_prep?: list<array{kind: string, label: string, lead_minutes: int}>}      $extra
     *
     * @return array<string, mixed>
     */
    public function newData(ShoppingSession $session, string $title, int $servings, int $mealsCovered, array $ingredients, array $steps, array $extra = []): array
    {
        $steps = array_values(array_map('trim', $steps));
        $cited = StepTimes::cited($steps)['minutes'];
        $tz = new \DateTimeZone($this->userTimezone);
        $day = (int) $session->getStartedAt()->setTimezone($tz)->setTime(0, 0)->diff((new \DateTimeImmutable('now', $tz))->setTime(0, 0))->days + 1;

        return [
            'title' => trim($title),
            'description' => $extra['description'] ?? null,
            'servings' => $servings,
            'meals_covered' => $mealsCovered,
            'meal_tags' => [],
            'prep_time_min' => $extra['prep_time_min'] ?? 0,
            'cook_time_min' => $extra['cook_time_min'] ?? $cited,
            'difficulty' => 'easy',
            'uses_inventory' => [],
            'ingredients' => array_map(fn (array $i): array => [
                'name' => mb_strtolower(trim($i['name'])),
                'quantity' => $i['quantity'],
                'unit' => null === $i['quantity'] ? null : $i['unit'],
                'category' => $i['category'] ?? $this->matcher->find($i['name'])?->getCategory() ?? 'autre',
                'optional' => $i['optional'] ?? false,
            ], $ingredients),
            'steps' => $steps,
            'tips' => [],
            'equipment' => $extra['equipment'] ?? [],
            'suggested_day' => max(1, min($day, $session->getPeriodDays())),
            'storage_tip' => null,
            'advance_prep' => $extra['advance_prep'] ?? [],
        ];
    }

    /**
     * Erreurs bloquantes d'une nouvelle recette (mêmes règles qu'une génération).
     *
     * @param array<string, mixed> $data
     *
     * @return list<array{field: string, message: string}>
     */
    public function validateNew(ShoppingSession $session, array $data): array
    {
        return self::toViolations($this->generator->validate($data, $session->getPeriodDays()));
    }

    /**
     * @param array<string, mixed> $data
     *
     * @return array{0: Recipe, 1: list<string>}
     */
    private function build(ShoppingSession $session, array $data, string $source, string $promptVersion): array
    {
        $warnings = [];
        if (self::SOURCE_AI === $source) {
            [$data] = $this->portions->correct($data);
        }
        foreach ($this->portions->measure($data) as $measure) {
            if ($measure->isOutOfRange()) {
                $rule = PortionRules::FAMILIES[$measure->family];
                $warnings[] = \sprintf('Quantité inhabituelle : %s = %s %s par portion (habituel : %s à %s %s).', $rule['label'], PortionChecker::format(round($measure->perPortion)), $rule['unit'], PortionChecker::format($rule['min']), PortionChecker::format($rule['max']), $rule['unit']);
            }
        }
        if (null !== StepTimes::error($data)) {
            $data = StepTimes::correct($data);
        }
        $warnings = [...$warnings, ...$this->generator->equipmentWarnings($session, $data['equipment'])];

        $recipe = new Recipe($data, $session->getUser(), $promptVersion);
        foreach ($recipe->getIngredients() as $ingredient) {
            $reference = $this->matcher->findOrCreate($ingredient->getName(), $ingredient->getCategory());
            $ingredient->linkIngredient($reference);
            if (!$reference->isToReview() && 1 !== preg_match('/[^\x00-\x7F]/', $ingredient->getName())
                && MemoryManager::normalize($ingredient->getName()) === MemoryManager::normalize($reference->getName())) {
                $ingredient->rename($reference->getName());
            }
        }

        return [$recipe, $warnings];
    }

    private function refreshIfAccepted(SessionRecipe $sessionRecipe): ?ShoppingList
    {
        if (SessionRecipeStatus::Accepted !== $sessionRecipe->getStatus()) {
            return null;
        }
        $list = $this->shoppingLists->refreshMain($sessionRecipe->getSession());
        $this->prepTasks->syncSession($sessionRecipe->getSession()); // tâches auto de la nouvelle version (spec 13)

        return $list;
    }
}
