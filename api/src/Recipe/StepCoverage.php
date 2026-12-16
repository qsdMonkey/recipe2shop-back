<?php

declare(strict_types=1);

namespace App\Recipe;

use App\Entity\Ingredient;
use App\Ingredient\IngredientMatcher;

/**
 * Précision des étapes (spec 14, lot 1) : tout ingrédient non facultatif apparaît dans au moins une étape, et une viande
 * ou un légume à découper a une étape de découpe explicite. Erreurs « douces » : renvoyées une fois à l'IA.
 */
final class StepCoverage
{
    private const CUT = '/\b(coupe[rsz]?|decoupe[rsz]?|emince[rsz]?|hache[rsz]?|cisele[rsz]?|detaille[rsz]?|tranche[rsz]?|taille[rsz]?|rape[rsz]?|epluche[rsz]?|en des|en cubes?|en rondelles?|en lamelles?|en morceaux|en lanieres?|en batonnets?|en quartiers?|en tranches?|en julienne|en brunoise|en demi-lunes?|en fines? lamelles?|en petits morceaux)\b/u';

    /** Mots trop généraux pour reconnaître un ingrédient dans une étape. */
    private const STOP = ['de', 'du', 'des', 'la', 'le', 'les', 'en', 'au', 'aux', 'a', 'd', 'l', 'frais', 'fraiche', 'fraiches', 'surgele', 'surgeles', 'surgelee', 'surgelees',
        'rouge', 'rouges', 'vert', 'verts', 'verte', 'jaune', 'jaunes', 'blanc', 'blancs', 'blanche', 'filet', 'filets', 'boite', 'conserve', 'sec', 'secs', 'seche', 'seches',
        'entier', 'entiere', 'gros', 'grosse', 'petit', 'petits', 'petite', 'nature', 'bio', 'cuit', 'cuite', 'cuits'];

    /** Noms qui se cuisent entiers ou n'ont pas besoin de découpe. */
    private const NO_CUT = ['cerise', 'salade', 'roquette', 'mache', 'pousse', 'epinard', 'petits pois', 'haricots verts', 'mais', 'asperge', 'concasse',
        'crevette', 'saumon', 'cabillaud', 'thon', 'poisson', 'steak', 'escalope', 'pave', 'cuisse', 'pilon', 'cote', 'entier', 'hache', 'magret', 'saucisse', 'merguez', 'puree', 'coulis', 'surgele'];

    /** Ingrédients cités par un verbe (« sale », « poivre ») ou un générique. */
    private const VERBS = [
        'sel' => ['sale[erz]?', 'salee?s?', 'saler'],
        'poivre' => ['poivre[erz]?', 'poivree?s?'],
        'huile' => ['huile'],
        'beurre' => ['beurre[rz]?'],
    ];

    public function __construct(private readonly IngredientMatcher $matcher)
    {
    }

    /**
     * @param array<string, mixed> $data recette normalisée
     *
     * @return list<string>
     */
    public function errors(array $data): array
    {
        $steps = array_map(self::normalize(...), $data['steps']);
        $errors = [];
        foreach ($data['ingredients'] as $ingredient) {
            if ($ingredient['optional']) {
                continue;
            }
            $mentioned = self::mentions($ingredient['name'], $steps);
            if ([] === $mentioned) {
                $errors[] = \sprintf('steps : « %s » n\'apparaît dans aucune étape. Dis quand et comment l\'utiliser, préparation comprise (laver, éplucher, couper).', $ingredient['name']);
                continue;
            }
            if ($this->needsCut($ingredient['name'], $this->matcher->find($ingredient['name']))
                && [] === array_filter($mentioned, static fn (int $i): bool => 1 === preg_match(self::CUT, $steps[$i]))) {
                $errors[] = \sprintf('steps : aucune étape ne dit comment découper « %s ». Ajoute une étape de préparation avant la cuisson, avec la forme et la taille (« coupe le poulet en morceaux de 2 cm », « émince l\'oignon finement »).', $ingredient['name']);
            }
        }

        return $errors;
    }

    /**
     * Étapes (texte normalisé) qui citent l'ingrédient : un de ses mots significatifs, au singulier ou au pluriel.
     *
     * @param list<string> $normalizedSteps
     *
     * @return list<int>
     */
    public static function mentions(string $name, array $normalizedSteps): array
    {
        $words = array_values(array_filter(preg_split('/[^a-z0-9]+/', self::normalize($name)) ?: [], static fn (string $w): bool => mb_strlen($w) >= 3 && !\in_array($w, self::STOP, true)));
        if ([] === $words) {
            $words = [self::normalize($name)];
        }
        $alternatives = array_map(static fn (string $w): string => preg_quote((string) preg_replace('/(s|x)$/', '', $w), '/').'(?:s|x|es)?', $words);
        foreach ($words as $word) {
            array_push($alternatives, ...(self::VERBS[$word] ?? [])); // « sale et poivre », « huile »
        }
        $pattern = '/\b('.implode('|', $alternatives).')\b/u';

        return array_keys(array_filter($normalizedSteps, static fn (string $step): bool => 1 === preg_match($pattern, $step)));
    }

    /** Minuscules, sans accents ni apostrophes (comme MemoryManager::normalize, sans limite de longueur). */
    public static function normalize(string $text): string
    {
        $text = strtr(mb_strtolower($text), ['œ' => 'oe', 'æ' => 'ae']);
        $text = (string) preg_replace('/\p{Mn}+/u', '', (string) \Normalizer::normalize($text, \Normalizer::FORM_D));

        return trim((string) preg_replace('/[\s\x{2019}\']+/u', ' ', $text));
    }

    private function needsCut(string $name, ?Ingredient $reference): bool
    {
        if (null === $reference) {
            return false;
        }
        $cuttable = ('fruits_legumes' === $reference->getCategory() && \in_array($reference->getPortionFamily(), ['legume', 'pomme_de_terre'], true))
            || ('boucherie_poissonnerie' === $reference->getCategory() && 'viande' === $reference->getPortionFamily());
        if (!$cuttable) {
            return false;
        }
        $normalized = self::normalize($name.' '.$reference->getName());
        foreach (self::NO_CUT as $word) {
            if (str_contains($normalized, $word)) {
                return false;
            }
        }

        return true;
    }
}
