<?php

declare(strict_types=1);

namespace App\Entity;

use Doctrine\Common\Collections\ArrayCollection;
use Doctrine\Common\Collections\Collection;
use Doctrine\DBAL\Types\Types;
use Doctrine\ORM\Mapping as ORM;

/**
 * Recette générée par l'IA. Toujours conservée : survit à la suppression des conversations
 * et, anonymisée (created_by = NULL), à la suppression du compte.
 */
#[ORM\Entity]
#[ORM\Table(name: 'recipe')]
class Recipe
{
    #[ORM\Id]
    #[ORM\GeneratedValue]
    #[ORM\Column]
    private ?int $id = null;

    #[ORM\Column(length: 150)]
    private string $title;

    #[ORM\Column(type: Types::TEXT, nullable: true)]
    private ?string $description;

    #[ORM\Column]
    private int $servings;

    #[ORM\Column]
    private int $mealsCovered;

    /** @var list<string> */
    #[ORM\Column(type: Types::JSON)]
    private array $mealTags;

    #[ORM\Column]
    private int $prepTimeMin;

    #[ORM\Column]
    private int $cookTimeMin;

    #[ORM\Column(length: 10)]
    private string $difficulty;

    /** @var list<string> */
    #[ORM\Column(type: Types::JSON)]
    private array $usesInventory;

    /** @var list<string> */
    #[ORM\Column(type: Types::JSON)]
    private array $steps;

    /** @var list<string> astuces (variantes, erreurs à éviter, conservation) ; [] pour les recettes d'avant recipe_v4 */
    #[ORM\Column(type: Types::JSON)]
    private array $tips;

    /** @var list<string> */
    #[ORM\Column(type: Types::JSON)]
    private array $equipment;

    #[ORM\Column(type: Types::TEXT, nullable: true)]
    private ?string $storageTip;

    /** @var Collection<int, RecipeIngredient> */
    #[ORM\OneToMany(targetEntity: RecipeIngredient::class, mappedBy: 'recipe', cascade: ['persist'], orphanRemoval: true)]
    #[ORM\OrderBy(['position' => 'ASC'])]
    private Collection $ingredients;

    #[ORM\ManyToOne]
    #[ORM\JoinColumn(nullable: true, onDelete: 'SET NULL')]
    private ?User $createdBy;

    #[ORM\Column(length: 50)]
    private string $promptVersion;

    /** Variante (spec 11 E) : recette modifiée dont celle-ci est la copie ; null pour une recette d'origine. */
    #[ORM\ManyToOne]
    #[ORM\JoinColumn(nullable: true, onDelete: 'SET NULL')]
    private ?Recipe $parent = null;

    /** @var list<array{kind: string, label: string, lead_minutes: int}> préparations à l'avance listées par la génération (spec 13) */
    #[ORM\Column(type: Types::JSON)]
    private array $advancePrep = [];

    /** ai : générée ou modifiée par l'IA ; user : modifiée dans l'app. */
    #[ORM\Column(length: 10, options: ['default' => 'ai'])]
    private string $source = 'ai';

    #[ORM\Column]
    private \DateTimeImmutable $createdAt;

    /**
     * @param array{title: string, description: ?string, servings: int, meals_covered: int, meal_tags: list<string>, prep_time_min: int, cook_time_min: int, difficulty: string, uses_inventory: list<string>, ingredients: list<array{name: string, quantity: float|int|null, unit: ?string, category: string, optional: bool}>, steps: list<string>, tips?: list<string>, equipment: list<string>, storage_tip: ?string} $data
     */
    public function __construct(array $data, ?User $createdBy, string $promptVersion)
    {
        $this->title = $data['title'];
        $this->description = $data['description'];
        $this->servings = $data['servings'];
        $this->mealsCovered = $data['meals_covered'];
        $this->mealTags = array_values($data['meal_tags']);
        $this->prepTimeMin = $data['prep_time_min'];
        $this->cookTimeMin = $data['cook_time_min'];
        $this->difficulty = $data['difficulty'];
        $this->usesInventory = array_values($data['uses_inventory']);
        $this->steps = array_values($data['steps']);
        $this->tips = array_values($data['tips'] ?? []);
        $this->equipment = array_values($data['equipment']);
        $this->storageTip = $data['storage_tip'];
        $this->advancePrep = self::cleanAdvancePrep($data['advance_prep'] ?? []);
        $this->createdBy = $createdBy;
        $this->promptVersion = $promptVersion;
        $this->createdAt = new \DateTimeImmutable();
        $this->ingredients = new ArrayCollection();
        foreach (array_values($data['ingredients']) as $position => $ingredient) {
            $this->ingredients->add(new RecipeIngredient($this, $position, $ingredient['name'], $ingredient['quantity'], $ingredient['unit'], $ingredient['category'], $ingredient['optional']));
        }
    }

    public function getId(): ?int
    {
        return $this->id;
    }

    public function getTitle(): string
    {
        return $this->title;
    }

    public function getDescription(): ?string
    {
        return $this->description;
    }

    public function getServings(): int
    {
        return $this->servings;
    }

    public function getMealsCovered(): int
    {
        return $this->mealsCovered;
    }

    /** @return list<string> */
    public function getMealTags(): array
    {
        return $this->mealTags;
    }

    public function getPrepTimeMin(): int
    {
        return $this->prepTimeMin;
    }

    public function getCookTimeMin(): int
    {
        return $this->cookTimeMin;
    }

    public function getDifficulty(): string
    {
        return $this->difficulty;
    }

    /** @return list<string> */
    public function getUsesInventory(): array
    {
        return $this->usesInventory;
    }

    /** @return list<string> */
    public function getSteps(): array
    {
        return $this->steps;
    }

    /** @return list<string> */
    public function getTips(): array
    {
        return $this->tips;
    }

    /** @return list<string> */
    public function getEquipment(): array
    {
        return $this->equipment;
    }

    public function getStorageTip(): ?string
    {
        return $this->storageTip;
    }

    /** @return Collection<int, RecipeIngredient> */
    public function getIngredients(): Collection
    {
        return $this->ingredients;
    }

    /** @param list<string> $steps étapes mises à jour après une correction de quantités */
    public function replaceSteps(array $steps): void
    {
        $this->steps = array_values($steps);
    }

    public function getParent(): ?Recipe
    {
        return $this->parent;
    }

    public function getSource(): string
    {
        return $this->source;
    }

    public function getPromptVersion(): string
    {
        return $this->promptVersion;
    }

    /** Recette donnée par l'utilisateur (spec 12) : pas de parent. */
    public function markAsSource(string $source): void
    {
        $this->source = $source;
    }

    /** Copie modifiée de $parent (variante). */
    public function markAsVariantOf(Recipe $parent, string $source): void
    {
        $this->parent = $parent;
        $this->source = $source;
    }

    /**
     * Format tableau de la recette (celui de la génération), pour créer une variante ou la valider.
     *
     * @return array<string, mixed>
     */
    public function toData(): array
    {
        return [
            'title' => $this->title,
            'description' => $this->description,
            'servings' => $this->servings,
            'meals_covered' => $this->mealsCovered,
            'meal_tags' => $this->mealTags,
            'prep_time_min' => $this->prepTimeMin,
            'cook_time_min' => $this->cookTimeMin,
            'difficulty' => $this->difficulty,
            'uses_inventory' => $this->usesInventory,
            'ingredients' => array_values(array_map(static fn (RecipeIngredient $i): array => [
                'name' => $i->getName(),
                'quantity' => $i->getQuantity(),
                'unit' => $i->getUnit(),
                'category' => $i->getCategory(),
                'optional' => $i->isOptional(),
            ], $this->ingredients->toArray())),
            'steps' => $this->steps,
            'tips' => $this->tips,
            'equipment' => $this->equipment,
            'storage_tip' => $this->storageTip,
            'advance_prep' => $this->advancePrep,
        ];
    }

    /** @return list<array{kind: string, label: string, lead_minutes: int}> */
    public function getAdvancePrep(): array
    {
        return $this->advancePrep;
    }

    /**
     * Préparations valides seulement (au plus 5) : kind connu, libellé, avance de 15 min à 3 jours. thaw est permis pour une
     * décongélation explicite que le code ne déduit pas (légume surgelé à égoutter avant un gratin).
     *
     * @return list<array{kind: string, label: string, lead_minutes: int}>
     */
    public static function cleanAdvancePrep(mixed $list): array
    {
        $clean = [];
        foreach (\is_array($list) ? $list : [] as $prep) {
            $kind = \is_array($prep) && \is_string($prep['kind'] ?? null) ? PrepKind::tryFrom($prep['kind']) : null;
            $label = \is_array($prep) && \is_string($prep['label'] ?? null) ? trim($prep['label']) : '';
            $lead = \is_array($prep) && \is_int($prep['lead_minutes'] ?? null) ? $prep['lead_minutes'] : 0;
            if (null === $kind || '' === $label || $lead < 15 || $lead > 4320) {
                continue;
            }
            $clean[] = ['kind' => $kind->value, 'label' => mb_substr($label, 0, 150), 'lead_minutes' => $lead];
        }

        return \array_slice($clean, 0, 5);
    }

    public function getCreatedBy(): ?User
    {
        return $this->createdBy;
    }
}
