<?php

declare(strict_types=1);

namespace App\Recipe;

use App\Entity\Ingredient;
use App\Entity\InventoryItem;
use App\Entity\ShoppingSession;
use App\Ingredient\IngredientMatcher;
use App\Prep\PrepTaskPlanner;
use Doctrine\ORM\EntityManagerInterface;

/**
 * Surgelés (spec 14, lot 1) : modalités du référentiel (cuire directement, ou décongeler d'abord pour viandes et
 * poissons), temps depuis surgelé et consigne. La génération les reçoit ; le code refuse « décongeler » pour un surgelé
 * à cuire directement et ajoute la consigne à l'étape qui l'utilise.
 */
final class FrozenGuidance
{
    public const GENERIC_TIP = 'Cuire sans décongeler, à feu vif sans couvercle pour évaporer l\'eau ; saler en fin de cuisson.';

    public function __construct(
        private readonly IngredientMatcher $matcher,
        private readonly EntityManagerInterface $em,
    ) {
    }

    /** @return list<string> lignes de contexte pour la génération */
    public function contextLines(ShoppingSession $session): array
    {
        $lines = ['## Surgelés'];
        $own = [];
        foreach ($this->em->getRepository(InventoryItem::class)->findBy(['session' => $session, 'frozen' => true], ['id' => 'ASC']) as $item) {
            $reference = $item->getIngredient() ?? $this->matcher->find($item->getLabel());
            $own[] = $item->getLabel().' ('.($this->thawFirst($reference) ? 'à décongeler la veille au frigo : l\'application pose le rappel' : 'à cuire SANS décongeler : '.$this->tip($reference)).')';
        }
        $lines[] = '- Dans le congélateur de l\'utilisateur : '.([] === $own ? 'rien de signalé.' : implode(' ; ', $own).'.');
        $products = [];
        foreach ($this->em->getRepository(Ingredient::class)->findBy(['category' => 'surgeles'], ['name' => 'ASC']) as $product) {
            if (null === $product->getFrozenTip()) {
                continue;
            }
            $products[] = \sprintf('- %s : %s%s', $product->getName(), null === $product->getFrozenMinMinutes() ? '' : \sprintf('%d à %d min de cuisson depuis surgelé. ', $product->getFrozenMinMinutes(), $product->getFrozenMaxMinutes()), $product->getFrozenTip());
        }
        if ([] !== $products) {
            $lines[] = '- Produits surgelés courants (temps et consignes à respecter) :';
            array_push($lines, ...$products);
        }

        return $lines;
    }

    /**
     * Un surgelé à cuire directement ne se décongèle pas.
     *
     * @param array<string, mixed> $data
     *
     * @return list<string>
     */
    public function errors(ShoppingSession $session, array $data): array
    {
        $steps = array_map(StepCoverage::normalize(...), $data['steps']);
        $errors = [];
        foreach ($this->cookFromFrozen($session, $data) as $name => $tip) {
            foreach (StepCoverage::mentions($name, $steps) as $i) {
                if (str_contains($steps[$i], 'decongel')) {
                    $errors[] = \sprintf('steps : « %s » est surgelé et se cuit SANS décongeler (%s). Retire la décongélation et donne le temps de cuisson depuis surgelé.', $name, $tip);
                    break;
                }
            }
        }

        return $errors;
    }

    /**
     * Ajoute la consigne du surgelé à la première étape qui l'utilise, si elle n'en parle pas déjà.
     *
     * @param array<string, mixed> $data
     *
     * @return array<string, mixed>
     */
    public function apply(ShoppingSession $session, array $data): array
    {
        $steps = array_map(StepCoverage::normalize(...), $data['steps']);
        foreach ($this->cookFromFrozen($session, $data) as $name => $tip) {
            $mentioned = StepCoverage::mentions($name, $steps);
            if ([] === $mentioned) {
                continue;
            }
            $first = $mentioned[0];
            if (str_contains($steps[$first], 'surgel') || str_contains($steps[$first], 'sans decongeler')) {
                continue;
            }
            $data['steps'][$first] = rtrim($data['steps'][$first]).' Surgelé : '.lcfirst(rtrim($tip, '.')).'.';
            $steps[$first] = StepCoverage::normalize($data['steps'][$first]);
        }

        return $data;
    }

    /**
     * Ingrédients surgelés de la recette à cuire directement : produit surgelé du référentiel (hors viande et poisson),
     * ou légume congelé de l'inventaire.
     *
     * @param array<string, mixed> $data
     *
     * @return array<string, string> nom → consigne
     */
    private function cookFromFrozen(ShoppingSession $session, array $data): array
    {
        $frozenIds = $frozenLabels = [];
        foreach ($this->em->getRepository(InventoryItem::class)->findBy(['session' => $session, 'frozen' => true]) as $item) {
            $reference = $item->getIngredient() ?? $this->matcher->find($item->getLabel());
            if (null !== $reference?->getId()) {
                $frozenIds[(int) $reference->getId()] = true;
            }
            $frozenLabels[IngredientMatcher::normalize($item->getLabel())] = true;
        }
        $result = [];
        foreach ($data['ingredients'] as $ingredient) {
            $reference = $this->matcher->find($ingredient['name']);
            if (null === $reference || $this->thawFirst($reference)) {
                continue;
            }
            $frozenProduct = 'surgeles' === $reference->getCategory() && null !== $reference->getFrozenTip();
            $frozenAtHome = (isset($frozenIds[(int) $reference->getId()]) || isset($frozenLabels[IngredientMatcher::normalize($ingredient['name'])]))
                && \in_array($reference->getPortionFamily(), ['legume', 'pomme_de_terre'], true);
            if ($frozenProduct || $frozenAtHome) {
                $result[$ingredient['name']] = $this->tip($reference);
            }
        }

        return $result;
    }

    private function thawFirst(?Ingredient $reference): bool
    {
        // Viande ou poisson : à décongeler, sauf produit surgelé prévu pour cuire tel quel (poisson pané).
        return null !== $reference && ($reference->needsThaw() || ('surgeles' !== $reference->getCategory() && PrepTaskPlanner::isProtein($reference)));
    }

    private function tip(?Ingredient $reference): string
    {
        $tip = $reference?->getFrozenTip() ?? self::GENERIC_TIP;
        if (null !== $reference?->getFrozenMinMinutes()) {
            $tip = rtrim($tip, '.').\sprintf(' (%d à %d min depuis surgelé).', $reference->getFrozenMinMinutes(), $reference->getFrozenMaxMinutes());
        }

        return $tip;
    }
}
