<?php

declare(strict_types=1);

namespace App\ShoppingList;

use App\Entity\Ingredient;

/**
 * Conditionnement (liste v2, spec 11 D) : ce qu'on achète d'après le paquet usuel du référentiel, ce que les recettes
 * utilisent, et le reste du paquet (qui ira au garde-manger à la fin des courses).
 * « 10 cl de crème » → achat « 1 brique de 20 cl », utilisé 10 cl, reste 10 cl.
 */
final class Packing
{
    /** Un reste plus petit que cette part du paquet n'est pas suivi (fond de paquet). */
    private const MIN_LEFTOVER_RATIO = 0.1;

    private const PLURALS = ['morceau' => 'morceaux', 'bocal' => 'bocaux'];
    private const UNIT_LABELS = ['tranche' => 'tranches', 'piece' => '', 'gousse' => 'gousses', 'botte' => 'bottes', 'sachet' => 'sachets', 'boite' => 'boîtes'];

    /**
     * @param string       $dimension dimension de la quantité (mass, volume, piece…)
     * @param float        $needed    quantité nécessaire, dans l'unité de base de la dimension
     * @param list<string> $units     unités d'origine (lisibilité)
     *
     * @return array{purchase: array{quantity: int, unit: string, label: string}|null, used: array{quantity: float, unit: string}, leftover: array{quantity: float, unit: string}|null}
     */
    public static function compute(Ingredient $ingredient, string $dimension, float $needed, array $units): array
    {
        [$q, $u] = Units::forShopping($dimension, $needed, $units);
        $used = ['quantity' => $q, 'unit' => $u];
        $size = $ingredient->getPackSize();
        $packUnit = $ingredient->getPackUnit();
        $name = $ingredient->getPackName();
        if (null === $size || null === $packUnit || null === $name || Units::dimension($packUnit) !== $dimension || $needed <= 0) {
            return ['purchase' => null, 'used' => $used, 'leftover' => null];
        }

        $pack = Units::toBase($size, $packUnit);
        $count = (int) max(1, ceil(round($needed / $pack, 6)));
        $rest = $count * $pack - $needed;
        $leftover = null;
        if ($rest >= $pack * self::MIN_LEFTOVER_RATIO) {
            // Reste dans l'unité du paquet (cl pour la crème, g pour le riz) : arrondi vers le bas, c'est une estimation.
            [$lq, $lu] = 'mass' === $dimension || 'volume' === $dimension ? self::readable($dimension, $rest, $packUnit) : [floor($rest), $dimension];
            if ($lq > 0) {
                $leftover = ['quantity' => $lq, 'unit' => $lu];
            }
        }

        return [
            'purchase' => ['quantity' => $count, 'unit' => $name, 'label' => self::label($count, $name, $size, $packUnit)],
            'used' => $used,
            'leftover' => $leftover,
        ];
    }

    /** « 1 brique de 20 cl », « 2 paquets de 500 g », « 1 boule », « 1 paquet de 4 tranches ». */
    public static function label(int $count, string $name, float $size, string $unit): string
    {
        $noun = 1 === $count ? $name : (self::PLURALS[$name] ?? $name.'s');
        if ('piece' === $unit && 1.0 === $size) {
            return $count.' '.$noun;
        }
        $unitLabel = self::UNIT_LABELS[$unit] ?? $unit;
        $sizeLabel = floor($size) === $size ? (string) (int) $size : str_replace('.', ',', (string) $size);

        return trim(\sprintf('%d %s de %s %s', $count, $noun, $sizeLabel, $unitLabel));
    }

    /** @return array{0: float, 1: string} */
    private static function readable(string $dimension, float $value, string $packUnit): array
    {
        $factor = Units::MASS[$packUnit] ?? Units::VOLUME[$packUnit] ?? 1.0;
        if ($factor >= 1000) { // paquet en kg ou l : reste en g ou cl
            [$factor, $packUnit] = 'mass' === $dimension ? [1.0, 'g'] : [10.0, 'cl'];
        }
        $q = floor($value / $factor);

        return [$q, $packUnit];
    }
}
