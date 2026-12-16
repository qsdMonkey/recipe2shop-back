<?php

declare(strict_types=1);

namespace App\Conversation\Status;

use App\Entity\ShoppingSession;
use Psr\Cache\CacheItemPoolInterface;
use Symfony\Component\DependencyInjection\Attribute\Autowire;

/**
 * Statut réel d'un tour en cours (spec 14, 7a), lu chaque seconde par l'app : GET /sessions/{id}/turn-status.
 * Stocké en cache, hors transaction : le tour tourne dans une transaction SQL, invisible des autres requêtes.
 * Une requête ne fait qu'un tour à la fois : le service garde la session du tour en cours.
 */
final class TurnStatus
{
    public const PHASES = ['reading', 'thinking', 'recipe', 'checking', 'list', 'memory', 'prep', 'writing'];
    /** Au-delà, un statut abandonné (processus tué) est considéré comme inactif. */
    public const STALE_AFTER_SECONDS = 120;

    private ?int $sessionId = null;
    private int $step = 0;
    private ?string $startedAt = null;
    private ?string $phase = null;

    public function __construct(
        #[Autowire(service: 'cache.app')]
        private readonly CacheItemPoolInterface $cache,
    ) {
    }

    public function start(ShoppingSession $session, string $label): void
    {
        $this->sessionId = (int) $session->getId();
        $this->step = 0;
        $this->startedAt = new \DateTimeImmutable()->format(\DateTimeInterface::ATOM);
        $this->phase('reading', $label);
    }

    /** Nouvelle phase du tour en cours (sans effet hors tour). */
    public function phase(string $phase, string $label): void
    {
        if (null === $this->sessionId || !\in_array($phase, self::PHASES, true)) {
            return;
        }
        // Même phase et même libellé (outils en rafale) : pas d'étape de plus.
        if ($phase === $this->phase && $label === ($this->current()['label'] ?? null)) {
            return;
        }
        $this->phase = $phase;
        ++$this->step;
        $item = $this->cache->getItem(self::key($this->sessionId));
        $item->set([
            'active' => true,
            'phase' => $phase,
            'label' => $label,
            'step' => $this->step,
            // Estimation : lire, réfléchir, rédiger, plus ce qui s'ajoute en route.
            'steps_hint' => 'writing' === $phase ? $this->step : max(3, $this->step + 1),
            'started_at' => $this->startedAt,
            'updated_at' => time(),
        ]);
        $item->expiresAfter(self::STALE_AFTER_SECONDS);
        $this->cache->save($item);
    }

    public function finish(): void
    {
        if (null !== $this->sessionId) {
            $this->cache->deleteItem(self::key($this->sessionId));
        }
        $this->sessionId = $this->startedAt = $this->phase = null;
        $this->step = 0;
    }

    public function isActive(): bool
    {
        return null !== $this->sessionId;
    }

    /** @return array{active: bool, phase: ?string, label: ?string, step: int, steps_hint: int, started_at: ?string} */
    public function read(ShoppingSession $session): array
    {
        $item = $this->cache->getItem(self::key((int) $session->getId()));
        $status = $item->isHit() ? $item->get() : null;
        if (!\is_array($status) || time() - (int) ($status['updated_at'] ?? 0) > self::STALE_AFTER_SECONDS) {
            return ['active' => false, 'phase' => null, 'label' => null, 'step' => 0, 'steps_hint' => 0, 'started_at' => null];
        }
        unset($status['updated_at']);

        return $status;
    }

    /** @return array<string, mixed>|null */
    private function current(): ?array
    {
        $item = $this->cache->getItem(self::key((int) $this->sessionId));

        return $item->isHit() && \is_array($item->get()) ? $item->get() : null;
    }

    private static function key(int $sessionId): string
    {
        return 'turn_status_'.$sessionId;
    }
}
