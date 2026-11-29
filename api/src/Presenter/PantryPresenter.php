<?php

declare(strict_types=1);

namespace App\Presenter;

use App\Entity\PantryItem;

final class PantryPresenter
{
    /** @return array<string, mixed> PantryItem */
    public function item(PantryItem $item, \DateTimeImmutable $today): array
    {
        $quantity = $item->getQuantity();

        return [
            'id' => $item->getId(),
            'label' => $item->getLabel(),
            'kind' => $item->getKind()->value,
            'status' => $item->getStatus()->value,
            'quantity' => null === $quantity ? null : (floor($quantity) === $quantity ? (int) $quantity : round($quantity, 2)),
            'unit' => $item->getUnit(),
            'expires_at' => $item->getExpiresAt()?->format('Y-m-d'),
            'source' => $item->getSource()->value,
            'updated_at' => $item->getUpdatedAt()->format(\DateTimeInterface::ATOM),
            'stale' => $item->isStale(new \DateTimeImmutable()),
            'expired' => $item->isExpired($today),
        ];
    }

    /**
     * @param list<PantryItem> $items
     *
     * @return array{staples: list<array<string, mixed>>, leftovers: list<array<string, mixed>>}
     */
    public function grouped(array $items, \DateTimeImmutable $today): array
    {
        $staples = $leftovers = [];
        foreach ($items as $item) {
            if ($item->isStaple()) {
                $staples[] = $item;
            } else {
                $leftovers[] = $item;
            }
        }
        $collator = new \Collator('fr_FR');
        usort($staples, static fn (PantryItem $a, PantryItem $b): int => $collator->compare($a->getLabel(), $b->getLabel()));
        usort($leftovers, static fn (PantryItem $a, PantryItem $b): int => [$a->getExpiresAt() ?? new \DateTimeImmutable('9999-12-31'), $a->getId()] <=> [$b->getExpiresAt() ?? new \DateTimeImmutable('9999-12-31'), $b->getId()]);

        return [
            'staples' => array_map(fn (PantryItem $i): array => $this->item($i, $today), $staples),
            'leftovers' => array_map(fn (PantryItem $i): array => $this->item($i, $today), $leftovers),
        ];
    }
}
