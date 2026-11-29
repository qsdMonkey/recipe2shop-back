<?php

declare(strict_types=1);

namespace App\Entity;

use App\Repository\PantryItemRepository;
use Doctrine\DBAL\Types\Types;
use Doctrine\ORM\Mapping as ORM;

/**
 * Garde-manger persistant de l'utilisateur (au-delà des sessions, spec 11 C) :
 * - staple : épices et basiques du placard, avec un statut (have / low / out) ;
 * - leftover : reste d'un paquet acheté, avec une date limite estimée.
 */
#[ORM\Entity(repositoryClass: PantryItemRepository::class)]
#[ORM\Table(name: 'pantry_item')]
#[ORM\Index(name: 'idx_pantry_user_kind', columns: ['user_id', 'kind'])]
class PantryItem
{
    /** Un statut de basique plus vieux que ça est à revérifier (question groupée avant la liste). */
    public const STALE_DAYS = 30;

    #[ORM\Id]
    #[ORM\GeneratedValue]
    #[ORM\Column]
    private ?int $id = null;

    #[ORM\ManyToOne]
    #[ORM\JoinColumn(nullable: false, onDelete: 'CASCADE')]
    private User $user;

    #[ORM\ManyToOne]
    #[ORM\JoinColumn(nullable: true, onDelete: 'SET NULL')]
    private ?Ingredient $ingredient;

    #[ORM\Column(length: 100)]
    private string $label;

    #[ORM\Column(length: 10, enumType: PantryKind::class)]
    private PantryKind $kind;

    #[ORM\Column(length: 10, enumType: PantryStatus::class)]
    private PantryStatus $status;

    #[ORM\Column(nullable: true)]
    private ?float $quantity = null;

    #[ORM\Column(length: 10, nullable: true)]
    private ?string $unit = null;

    #[ORM\Column(type: Types::DATE_IMMUTABLE, nullable: true)]
    private ?\DateTimeImmutable $expiresAt = null;

    #[ORM\Column(length: 10, enumType: PantrySource::class)]
    private PantrySource $source;

    #[ORM\Column]
    private \DateTimeImmutable $updatedAt;

    public function __construct(User $user, PantryKind $kind, string $label, PantryStatus $status, PantrySource $source, ?Ingredient $ingredient = null)
    {
        $this->user = $user;
        $this->kind = $kind;
        $this->label = $label;
        $this->status = $status;
        $this->source = $source;
        $this->ingredient = $ingredient;
        $this->updatedAt = new \DateTimeImmutable();
    }

    public function getId(): ?int
    {
        return $this->id;
    }

    public function getUser(): User
    {
        return $this->user;
    }

    public function getIngredient(): ?Ingredient
    {
        return $this->ingredient;
    }

    public function getLabel(): string
    {
        return $this->label;
    }

    public function getKind(): PantryKind
    {
        return $this->kind;
    }

    public function isStaple(): bool
    {
        return PantryKind::Staple === $this->kind;
    }

    public function getStatus(): PantryStatus
    {
        return $this->status;
    }

    public function getQuantity(): ?float
    {
        return $this->quantity;
    }

    public function getUnit(): ?string
    {
        return $this->unit;
    }

    public function getExpiresAt(): ?\DateTimeImmutable
    {
        return $this->expiresAt;
    }

    public function getSource(): PantrySource
    {
        return $this->source;
    }

    public function getUpdatedAt(): \DateTimeImmutable
    {
        return $this->updatedAt;
    }

    public function rename(string $label, ?Ingredient $ingredient): void
    {
        $this->label = $label;
        $this->ingredient = $ingredient;
        $this->touch();
    }

    public function setStatus(PantryStatus $status, PantrySource $source): void
    {
        $this->status = $status;
        $this->source = $source;
        $this->touch();
    }

    public function setAmount(?float $quantity, ?string $unit): void
    {
        $this->quantity = $quantity;
        $this->unit = null === $quantity ? null : $unit;
        $this->touch();
    }

    public function setExpiresAt(?\DateTimeImmutable $expiresAt): void
    {
        $this->expiresAt = $expiresAt;
        $this->touch();
    }

    public function isStale(\DateTimeImmutable $now): bool
    {
        return $this->isStaple() && $this->updatedAt < $now->modify('-'.self::STALE_DAYS.' days');
    }

    public function isExpired(\DateTimeImmutable $today): bool
    {
        return !$this->isStaple() && null !== $this->expiresAt && $this->expiresAt < $today;
    }

    private function touch(): void
    {
        $this->updatedAt = new \DateTimeImmutable();
    }
}
