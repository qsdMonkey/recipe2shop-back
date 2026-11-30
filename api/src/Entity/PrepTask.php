<?php

declare(strict_types=1);

namespace App\Entity;

use App\Repository\PrepTaskRepository;
use Doctrine\DBAL\Types\Types;
use Doctrine\ORM\Mapping as ORM;

/**
 * Tâche « à prévoir » (spec 13) : une action à faire avant un repas, à une heure donnée, avec alarme.
 * Liée à la recette de la session (SessionRecipe : survit aux variantes) ou libre.
 * Une tâche avec lead_minutes et non edited est recalculée quand le jour, le repas ou les réglages changent.
 */
#[ORM\Entity(repositoryClass: PrepTaskRepository::class)]
#[ORM\Table(name: 'prep_task')]
#[ORM\Index(name: 'idx_prep_task_session_due', columns: ['session_id', 'due_at'])]
class PrepTask
{
    #[ORM\Id]
    #[ORM\GeneratedValue]
    #[ORM\Column]
    private ?int $id = null;

    #[ORM\ManyToOne]
    #[ORM\JoinColumn(nullable: false, onDelete: 'CASCADE')]
    private ShoppingSession $session;

    #[ORM\ManyToOne]
    #[ORM\JoinColumn(nullable: true, onDelete: 'CASCADE')]
    private ?SessionRecipe $sessionRecipe;

    #[ORM\Column(length: 20, enumType: PrepKind::class)]
    private PrepKind $kind;

    #[ORM\Column(length: 150)]
    private string $label;

    #[ORM\Column(length: 300, nullable: true)]
    private ?string $details;

    /** Stockée dans le fuseau de PHP (UTC). null = à planifier (recette sans jour prévu). */
    #[ORM\Column(nullable: true)]
    private ?\DateTimeImmutable $dueAt;

    /** Avance sur le repas, pour recalculer due_at (tâche auto, ou créée par l'IA avec lead_minutes). */
    #[ORM\Column(nullable: true)]
    private ?int $leadMinutes;

    /** Clé d'une tâche auto (« thaw:poulet », « prep:0 ») : retrouvée et mise à jour au recalcul. */
    #[ORM\Column(length: 120, nullable: true)]
    private ?string $autoKey;

    #[ORM\Column]
    private bool $remind = true;

    #[ORM\Column]
    private bool $done = false;

    #[ORM\Column(length: 10, enumType: PrepSource::class)]
    private PrepSource $source;

    /** Libellé ou heure changés par l'utilisateur ou l'IA : le code ne la recalcule plus. */
    #[ORM\Column]
    private bool $edited = false;

    #[ORM\Column]
    private \DateTimeImmutable $createdAt;

    #[ORM\Column]
    private \DateTimeImmutable $updatedAt;

    public function __construct(ShoppingSession $session, ?SessionRecipe $sessionRecipe, PrepKind $kind, string $label, ?string $details, ?\DateTimeImmutable $dueAt, PrepSource $source, ?int $leadMinutes = null, ?string $autoKey = null)
    {
        $this->session = $session;
        $this->sessionRecipe = $sessionRecipe;
        $this->kind = $kind;
        $this->label = mb_substr(trim($label), 0, 150);
        $this->details = self::clean($details);
        $this->dueAt = self::utc($dueAt);
        $this->source = $source;
        $this->leadMinutes = $leadMinutes;
        $this->autoKey = $autoKey;
        $this->createdAt = $this->updatedAt = new \DateTimeImmutable();
    }

    public function getId(): ?int
    {
        return $this->id;
    }

    public function getSession(): ShoppingSession
    {
        return $this->session;
    }

    public function getSessionRecipe(): ?SessionRecipe
    {
        return $this->sessionRecipe;
    }

    public function getKind(): PrepKind
    {
        return $this->kind;
    }

    public function getLabel(): string
    {
        return $this->label;
    }

    public function getDetails(): ?string
    {
        return $this->details;
    }

    public function getDueAt(): ?\DateTimeImmutable
    {
        return $this->dueAt;
    }

    public function getLeadMinutes(): ?int
    {
        return $this->leadMinutes;
    }

    public function getAutoKey(): ?string
    {
        return $this->autoKey;
    }

    public function isRemind(): bool
    {
        return $this->remind;
    }

    public function isDone(): bool
    {
        return $this->done;
    }

    public function getSource(): PrepSource
    {
        return $this->source;
    }

    public function isEdited(): bool
    {
        return $this->edited;
    }

    /** Recalcul par le code (tâche auto ou avec avance) : ne marque pas edited. Renvoie true si quelque chose a changé. */
    public function recompute(PrepKind $kind, string $label, ?string $details, ?\DateTimeImmutable $dueAt): bool
    {
        $label = mb_substr(trim($label), 0, 150);
        $dueAt = self::utc($dueAt);
        $changed = $kind !== $this->kind || $label !== $this->label || self::clean($details) !== $this->details || $dueAt?->getTimestamp() !== $this->dueAt?->getTimestamp();
        [$this->kind, $this->label, $this->details, $this->dueAt] = [$kind, $label, self::clean($details), $dueAt];
        if ($changed) {
            $this->updatedAt = new \DateTimeImmutable();
        }

        return $changed;
    }

    /** Modification par l'utilisateur ou l'IA (label ou due_at → edited). */
    public function edit(?string $label, bool $setDueAt, ?\DateTimeImmutable $dueAt): void
    {
        if (null !== $label && mb_substr(trim($label), 0, 150) !== $this->label) {
            $this->label = mb_substr(trim($label), 0, 150);
            $this->edited = true;
        }
        if ($setDueAt && self::utc($dueAt)?->getTimestamp() !== $this->dueAt?->getTimestamp()) {
            $this->dueAt = self::utc($dueAt);
            $this->edited = true;
        }
        $this->updatedAt = new \DateTimeImmutable();
    }

    public function setDetails(?string $details): void
    {
        $this->details = self::clean($details);
        $this->updatedAt = new \DateTimeImmutable();
    }

    public function setDone(bool $done): void
    {
        $this->done = $done;
        $this->updatedAt = new \DateTimeImmutable();
    }

    public function setRemind(bool $remind): void
    {
        $this->remind = $remind;
        $this->updatedAt = new \DateTimeImmutable();
    }

    private static function clean(?string $text): ?string
    {
        return null === $text || '' === trim($text) ? null : mb_substr(trim($text), 0, 300);
    }

    private static function utc(?\DateTimeImmutable $at): ?\DateTimeImmutable
    {
        return $at?->setTimezone(new \DateTimeZone(date_default_timezone_get())); // colonne DATETIME sans fuseau : celui de PHP
    }
}
