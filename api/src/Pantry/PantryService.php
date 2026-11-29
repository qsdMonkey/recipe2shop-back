<?php

declare(strict_types=1);

namespace App\Pantry;

use App\Entity\Ingredient;
use App\Entity\PantryItem;
use App\Entity\PantryKind;
use App\Entity\PantrySource;
use App\Entity\PantryStatus;
use App\Entity\SessionStatus;
use App\Entity\User;
use App\Ingredient\IngredientMatcher;
use App\Repository\PantryItemRepository;
use Doctrine\ORM\EntityManagerInterface;
use Symfony\Component\DependencyInjection\Attribute\Autowire;

/**
 * Garde-manger (spec 11 C) : basiques (« staples ») et restes de paquets (« leftovers »), par utilisateur.
 * Toute écriture marque la liste principale des sessions actives comme pas à jour. Ne flush pas.
 */
final class PantryService
{
    /** Durée de conservation d'un reste quand le référentiel ne la donne pas. */
    private const DEFAULT_LEFTOVER_DAYS = 5;
    /** Restes signalés en priorité au générateur de recettes. */
    public const EXPIRING_SOON_DAYS = 4;

    public function __construct(
        private readonly PantryItemRepository $items,
        private readonly IngredientMatcher $matcher,
        private readonly EntityManagerInterface $em,
        #[Autowire('%app.user_timezone%')]
        private readonly string $userTimezone,
    ) {
    }

    public function today(): \DateTimeImmutable
    {
        return new \DateTimeImmutable('today', new \DateTimeZone($this->userTimezone));
    }

    /**
     * Basique : mis à jour s'il existe déjà (même libellé normalisé ou même ingrédient). Reste : toujours créé.
     *
     * @return array{0: PantryItem, 1: bool} l'élément et true s'il a été créé
     */
    public function save(User $user, PantryKind $kind, string $label, PantryStatus $status, PantrySource $source, ?float $quantity = null, ?string $unit = null, ?\DateTimeImmutable $expiresAt = null): array
    {
        $label = mb_substr(trim($label), 0, 100);
        $ingredient = $this->matcher->find($label);
        $item = PantryKind::Staple === $kind ? $this->findStaple($user, $label, $ingredient) : null;
        $created = null === $item;
        if ($created) {
            $item = new PantryItem($user, $kind, $label, PantryKind::Leftover === $kind ? PantryStatus::Have : $status, $source, $ingredient);
            $this->em->persist($item);
        } else {
            $item->setStatus($status, $source);
        }
        if (null !== $quantity || $created) {
            $item->setAmount($quantity, $unit);
        }
        if (PantryKind::Leftover === $kind) {
            $item->setExpiresAt($expiresAt ?? $this->estimatedExpiry($ingredient));
        }
        $this->bumpActiveSessions($user);

        return [$item, $created];
    }

    /**
     * @param array{label?: string, status?: PantryStatus, quantity?: ?float, unit?: ?string, expires_at?: ?\DateTimeImmutable} $changes
     */
    public function update(PantryItem $item, array $changes, PantrySource $source = PantrySource::User): void
    {
        if (isset($changes['label'])) {
            $label = mb_substr(trim($changes['label']), 0, 100);
            $item->rename($label, $this->matcher->find($label));
        }
        if (isset($changes['status'])) {
            $item->setStatus($item->isStaple() ? $changes['status'] : PantryStatus::Have, $source);
        }
        if (\array_key_exists('quantity', $changes) || \array_key_exists('unit', $changes)) {
            $quantity = \array_key_exists('quantity', $changes) ? $changes['quantity'] : $item->getQuantity();
            $item->setAmount($quantity, \array_key_exists('unit', $changes) ? $changes['unit'] : $item->getUnit());
        }
        if (\array_key_exists('expires_at', $changes) && !$item->isStaple()) {
            $item->setExpiresAt($changes['expires_at']);
        }
        $this->bumpActiveSessions($item->getUser());
    }

    public function delete(PantryItem $item): void
    {
        $this->bumpActiveSessions($item->getUser());
        $this->em->remove($item);
    }

    /** @return array<int, PantryItem> basiques par id d'ingrédient du référentiel */
    public function staplesByIngredient(User $user): array
    {
        $result = [];
        foreach ($this->items->findForUser($user, PantryKind::Staple) as $item) {
            $ingredient = $item->getIngredient() ?? $this->matcher->find($item->getLabel());
            if (null !== $ingredient?->getId()) {
                $result[(int) $ingredient->getId()] = $item;
            }
        }

        return $result;
    }

    /** @return list<PantryItem> restes non périmés, du plus urgent au moins urgent */
    public function usableLeftovers(User $user): array
    {
        $today = $this->today();
        $items = array_values(array_filter($this->items->findForUser($user, PantryKind::Leftover), static fn (PantryItem $i): bool => !$i->isExpired($today)));
        usort($items, static fn (PantryItem $a, PantryItem $b): int => [$a->getExpiresAt() ?? new \DateTimeImmutable('9999-12-31'), $a->getId()] <=> [$b->getExpiresAt() ?? new \DateTimeImmutable('9999-12-31'), $b->getId()]);

        return $items;
    }

    public function estimatedExpiry(?Ingredient $ingredient): \DateTimeImmutable
    {
        return $this->today()->modify('+'.($ingredient?->getShelfLifeDays() ?? self::DEFAULT_LEFTOVER_DAYS).' days');
    }

    /** La liste principale des sessions actives de l'utilisateur doit être recalculée. */
    public function bumpActiveSessions(User $user): void
    {
        $this->em->getConnection()->executeStatement(
            'UPDATE shopping_session SET list_inputs_version = list_inputs_version + 1 WHERE user_id = ? AND status = ?',
            [$user->getId(), SessionStatus::Active->value],
        );
    }

    private function findStaple(User $user, string $label, ?Ingredient $ingredient): ?PantryItem
    {
        $normalized = IngredientMatcher::normalize($label);
        foreach ($this->items->findForUser($user, PantryKind::Staple) as $item) {
            if (IngredientMatcher::normalize($item->getLabel()) === $normalized
                || (null !== $ingredient && null !== $item->getIngredient() && $item->getIngredient()->getId() === $ingredient->getId())) {
                return $item;
            }
        }

        return null;
    }
}
