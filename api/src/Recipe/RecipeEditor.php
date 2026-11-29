<?php

declare(strict_types=1);

namespace App\Recipe;

use App\Entity\Recipe;
use App\Entity\SessionRecipe;
use App\Entity\SessionRecipeStatus;
use App\Entity\ShoppingList;
use App\Ingredient\IngredientMatcher;
use App\Memory\MemoryManager;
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
        #[Autowire(service: 'monolog.logger.recipe2shop')]
        private readonly LoggerInterface $appLogger,
    ) {
    }

    /**
     * Données de la recette après les modifications demandées, sans rien enregistrer.
     *
     * @param array{servings?: int, ingredients?: list<array{name: string, quantity: float|int|null, unit: ?string, category?: ?string, optional?: bool}>, steps?: list<string>} $changes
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
        if (isset($changes['servings']) && $changes['servings'] !== $data['servings']) {
            if (!isset($changes['ingredients'])) { // portions seules : toutes les quantités suivent, étapes comprises
                $data = $this->portions->scaleAll($data, $changes['servings'] / $data['servings']);
            }
            $data['servings'] = $changes['servings'];
        }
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
        $violations = [];
        foreach ($this->generator->validate($data + ['suggested_day' => $sessionRecipe->getSuggestedDay() ?? 1], $sessionRecipe->getSession()->getPeriodDays()) as $error) {
            [$path, $message] = array_map('trim', explode(' : ', $error, 2)) + [1 => ''];
            $path = (string) preg_replace('/\s*\(.*\)$/u', '', $path); // « [ingredients][1] (« carotte ») »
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
        $warnings = [...$warnings, ...$this->generator->equipmentWarnings($sessionRecipe->getSession(), $data['equipment'])];

        $variant = new Recipe($data, $sessionRecipe->getSession()->getUser(), $original->getPromptVersion());
        $variant->markAsVariantOf($original, $source);
        foreach ($variant->getIngredients() as $ingredient) {
            $reference = $this->matcher->findOrCreate($ingredient->getName(), $ingredient->getCategory());
            $ingredient->linkIngredient($reference);
            if (!$reference->isToReview() && 1 !== preg_match('/[^\x00-\x7F]/', $ingredient->getName())
                && MemoryManager::normalize($ingredient->getName()) === MemoryManager::normalize($reference->getName())) {
                $ingredient->rename($reference->getName());
            }
        }
        $this->em->persist($variant);
        $sessionRecipe->replaceRecipe($variant);
        $sessionRecipe->replaceWarnings($warnings);
        $sessionRecipe->getSession()->bumpListInputsVersion();
        $this->em->flush();
        $this->appLogger->info('recipe.edited', ['recipe_id' => $variant->getId(), 'parent_id' => $original->getId(), 'source' => $source, 'warnings' => \count($warnings)]);

        $list = SessionRecipeStatus::Accepted === $sessionRecipe->getStatus() ? $this->shoppingLists->refreshMain($sessionRecipe->getSession()) : null;

        return [$variant, $list];
    }
}
