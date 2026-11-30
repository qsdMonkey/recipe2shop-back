<?php

declare(strict_types=1);

namespace App\Entity;

use App\Repository\UserRepository;
use Doctrine\DBAL\Types\Types;
use Doctrine\ORM\Mapping as ORM;
use Symfony\Component\Security\Core\User\PasswordAuthenticatedUserInterface;
use Symfony\Component\Security\Core\User\UserInterface;

#[ORM\Entity(repositoryClass: UserRepository::class)]
#[ORM\Table(name: 'app_user')]
#[ORM\UniqueConstraint(name: 'uniq_app_user_email', columns: ['email'])]
class User implements UserInterface, PasswordAuthenticatedUserInterface
{
    #[ORM\Id]
    #[ORM\GeneratedValue]
    #[ORM\Column]
    private ?int $id = null;

    #[ORM\Column(length: 180)]
    private string $email;

    /** @var list<string> */
    #[ORM\Column(type: Types::JSON)]
    private array $roles = [];

    #[ORM\Column]
    private string $password = '';

    #[ORM\Column]
    private \DateTimeImmutable $createdAt;

    #[ORM\Column(nullable: true)]
    private ?\DateTimeImmutable $onboardingCompletedAt = null;

    /** Réglages des tâches à prévoir (spec 13) : heures des repas (HH:MM) et heure de « la veille au soir ». */
    #[ORM\Column(length: 5, options: ['default' => '12:30'])]
    private string $lunchTime = '12:30';

    #[ORM\Column(length: 5, options: ['default' => '19:30'])]
    private string $dinnerTime = '19:30';

    #[ORM\Column(type: Types::SMALLINT, options: ['default' => 19])]
    private int $eveningHour = 19;

    public function __construct(string $email)
    {
        $this->email = self::normalizeEmail($email);
        $this->createdAt = new \DateTimeImmutable();
    }

    public static function normalizeEmail(string $email): string
    {
        return mb_strtolower(trim($email));
    }

    public function getId(): ?int
    {
        return $this->id;
    }

    public function getEmail(): string
    {
        return $this->email;
    }

    /** @return non-empty-string */
    public function getUserIdentifier(): string
    {
        \assert('' !== $this->email);

        return $this->email;
    }

    /** @return list<string> */
    public function getRoles(): array
    {
        return array_values(array_unique([...$this->roles, 'ROLE_USER']));
    }

    public function getPassword(): string
    {
        return $this->password;
    }

    public function setPassword(string $hashedPassword): void
    {
        $this->password = $hashedPassword;
    }

    public function getCreatedAt(): \DateTimeImmutable
    {
        return $this->createdAt;
    }

    public function isOnboardingCompleted(): bool
    {
        return null !== $this->onboardingCompletedAt;
    }

    public function completeOnboarding(): void
    {
        $this->onboardingCompletedAt ??= new \DateTimeImmutable();
    }

    public function getLunchTime(): string
    {
        return $this->lunchTime;
    }

    public function getDinnerTime(): string
    {
        return $this->dinnerTime;
    }

    public function getEveningHour(): int
    {
        return $this->eveningHour;
    }

    public function getMealTime(PlannedMeal $meal): string
    {
        return PlannedMeal::Lunch === $meal ? $this->lunchTime : $this->dinnerTime;
    }

    public function setPrepSettings(string $lunchTime, string $dinnerTime, int $eveningHour): void
    {
        [$this->lunchTime, $this->dinnerTime, $this->eveningHour] = [$lunchTime, $dinnerTime, $eveningHour];
    }

    public function eraseCredentials(): void
    {
    }
}
