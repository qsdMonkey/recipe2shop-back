<?php

declare(strict_types=1);

namespace App\Prep;

use App\Entity\InventoryItem;
use App\Entity\PrepKind;
use App\Entity\PrepSource;
use App\Entity\PrepTask;
use App\Entity\SessionRecipe;
use App\Entity\SessionRecipeStatus;
use App\Entity\ShoppingSession;
use App\Entity\User;
use App\Ingredient\IngredientMatcher;
use App\Repository\PrepTaskRepository;
use App\Repository\SessionRecipeRepository;
use Doctrine\ORM\EntityManagerInterface;
use Psr\Log\LoggerInterface;
use Symfony\Component\DependencyInjection\Attribute\Autowire;

/**
 * Tâches « à prévoir » (spec 13).
 *
 * - Tâches auto : décongélation (référentiel needs_thaw, ou inventaire frozen) et préparations à l'avance listées par la
 *   génération (advance_prep), pour chaque recette acceptée. Recalculées quand le jour, le repas, la recette ou les
 *   réglages changent, sauf si edited ; supprimées quand la raison disparaît.
 * - due_at = heure du repas − avance ; avance de 12 h ou plus → la veille à evening_hour (ou plus tôt si l'avance l'exige).
 * - Les tâches créées ou modifiées pendant un tour sont gardées ici, pour le bloc prep_tasks du message de l'IA.
 */
final class PrepTaskPlanner
{
    /** Décongélation au frigo : la veille au soir. */
    public const THAW_LEAD_MINUTES = 720;
    public const LONG_LEAD_MINUTES = 720;

    /** Seuls viandes, volailles, poissons et fruits de mer se décongèlent : légumes, fruits, herbes, pâtes, pain surgelés se cuisent tels quels. */
    private const THAW_CATEGORIES = ['boucherie_poissonnerie'];
    private const THAW_FAMILIES = ['viande', 'viande_os', 'hache'];

    /** @var array<int, PrepTask> tâches créées ou modifiées pendant le tour (spl_object_id → tâche) */
    private array $touched = [];

    public function __construct(
        private readonly PrepTaskRepository $tasks,
        private readonly SessionRecipeRepository $sessionRecipes,
        private readonly IngredientMatcher $matcher,
        private readonly EntityManagerInterface $em,
        #[Autowire(service: 'monolog.logger.recipe2shop')]
        private readonly LoggerInterface $appLogger,
        #[Autowire('%app.user_timezone%')]
        private readonly string $userTimezone,
        private readonly \App\Conversation\Status\TurnStatus $status,
    ) {
    }

    public function timezone(): \DateTimeZone
    {
        return new \DateTimeZone($this->userTimezone);
    }

    /** Heure du repas : date prévue + heure du midi ou du soir (réglages). null sans date. */
    public function mealAt(SessionRecipe $sessionRecipe): ?\DateTimeImmutable
    {
        $date = $sessionRecipe->getPlannedDate($this->timezone());
        if (null === $date) {
            return null;
        }
        [$hour, $minute] = array_map('intval', explode(':', $sessionRecipe->getSession()->getUser()->getMealTime($sessionRecipe->getPlannedMeal())));

        return new \DateTimeImmutable($date->format('Y-m-d'), $this->timezone())->setTime($hour, $minute);
    }

    public function dueFor(SessionRecipe $sessionRecipe, int $leadMinutes): ?\DateTimeImmutable
    {
        $mealAt = $this->mealAt($sessionRecipe);
        if (null === $mealAt) {
            return null;
        }
        $due = $mealAt->modify(\sprintf('-%d minutes', $leadMinutes));
        if ($leadMinutes >= self::LONG_LEAD_MINUTES) {
            $evening = $mealAt->modify('-1 day')->setTime($sessionRecipe->getSession()->getUser()->getEveningHour(), 0);
            $due = min($due, $evening);
        }

        return $due;
    }

    /** Recalcule les tâches de toutes les recettes de la session. À appeler après tout changement de recette ou de plan. */
    public function syncSession(ShoppingSession $session): void
    {
        if (!$session->isActive()) {
            return;
        }
        $this->em->flush(); // décisions, variantes et inventaire visibles par les requêtes
        $frozen = $this->frozen($session);
        foreach ($this->sessionRecipes->findForSession($session) as $sessionRecipe) {
            $this->syncRecipe($sessionRecipe, $frozen);
        }
        $this->em->flush();
    }

    /** « Sortir du congélateur : poulet » — lun. 1/12 à 19:00 (task_id 12) : pour l'IA. */
    public function describe(PrepTask $task): string
    {
        static $days = ['dim.', 'lun.', 'mar.', 'mer.', 'jeu.', 'ven.', 'sam.'];
        $due = $task->getDueAt()?->setTimezone($this->timezone());

        return \sprintf('« %s »%s — %s (task_id %d%s%s)',
            $task->getLabel(),
            null === $task->getSessionRecipe() ? '' : ' pour « '.$task->getSessionRecipe()->getRecipe()->getTitle().' »',
            null === $due ? 'à planifier (recette sans jour prévu)' : $days[(int) $due->format('w')].' '.$due->format('j/n').' à '.$due->format('H:i'),
            (int) $task->getId(),
            $task->isRemind() ? ', alarme' : ', sans alarme',
            $task->isDone() ? ', FAITE' : '',
        );
    }

    /** @return list<string> tâches d'une recette, décrites pour l'IA */
    public function describeForRecipe(SessionRecipe $sessionRecipe): array
    {
        return array_map($this->describe(...), $this->tasks->findForSessionRecipe($sessionRecipe));
    }

    /** Toutes les sessions actives de l'utilisateur (après un changement de réglages). */
    public function syncUser(User $user): void
    {
        foreach ($this->em->getRepository(ShoppingSession::class)->findBy(['user' => $user]) as $session) {
            $this->syncSession($session);
        }
    }

    /** Recette cuisinée → ses tâches passent faites. */
    public function markCooked(SessionRecipe $sessionRecipe): void
    {
        foreach ($this->tasks->findForSessionRecipe($sessionRecipe) as $task) {
            if (!$task->isDone()) {
                $task->setDone(true);
            }
        }
    }

    /** Recette retirée : ses tâches sont supprimées (aussi en cascade en base). */
    public function removeForRecipe(SessionRecipe $sessionRecipe): void
    {
        foreach ($this->tasks->findForSessionRecipe($sessionRecipe) as $task) {
            $this->remove($task);
        }
    }

    /**
     * Suppression voulue par l'utilisateur ou l'IA : une tâche auto est mémorisée pour ne jamais revenir au recalcul
     * (même recette de session, même raison). Une nouvelle raison (autre ingrédient) donne une autre clé.
     */
    public function dismiss(PrepTask $task): void
    {
        if (PrepSource::Auto === $task->getSource() && null !== $task->getAutoKey() && null !== $task->getSessionRecipe()) {
            $task->getSessionRecipe()->dismissPrep($task->getAutoKey());
        }
        $this->remove($task);
    }

    public function remove(PrepTask $task): void
    {
        unset($this->touched[spl_object_id($task)]);
        $this->em->remove($task);
    }

    public function touch(PrepTask $task): void
    {
        $this->touched[spl_object_id($task)] = $task;
    }

    public function resetTouched(): void
    {
        $this->touched = [];
    }

    /** @return list<int> ids des tâches créées ou modifiées pendant le tour (encore en base), par échéance */
    public function touchedIds(): array
    {
        $tasks = array_filter($this->touched, fn (PrepTask $t): bool => null !== $t->getId() && $this->em->contains($t));
        usort($tasks, static fn (PrepTask $a, PrepTask $b): int => [null === $a->getDueAt(), $a->getDueAt(), $a->getId()] <=> [null === $b->getDueAt(), $b->getDueAt(), $b->getId()]);

        return array_values(array_map(static fn (PrepTask $t): int => (int) $t->getId(), $tasks));
    }

    /**
     * « 2026-12-01T19:00:00+01:00 », « 2026-12-01T19:00 » ou « 2026-12-01 19:00 » (sans décalage : heure de l'utilisateur).
     */
    public function parseDateTime(string $value): ?\DateTimeImmutable
    {
        $value = trim($value);
        foreach (['!Y-m-d\TH:i:sP', '!Y-m-d\TH:iP', '!Y-m-d\TH:i:s.vP'] as $format) {
            $at = \DateTimeImmutable::createFromFormat($format, $value);
            if (false !== $at && 0 === (\DateTimeImmutable::getLastErrors() ?: ['warning_count' => 0])['warning_count']) {
                return $at;
            }
        }
        foreach (['!Y-m-d\TH:i:s', '!Y-m-d\TH:i', '!Y-m-d H:i'] as $format) {
            $at = \DateTimeImmutable::createFromFormat($format, $value, $this->timezone());
            if (false !== $at && 0 === (\DateTimeImmutable::getLastErrors() ?: ['warning_count' => 0])['warning_count']) {
                return $at;
            }
        }

        return null;
    }

    /** @param array{ids: array<int, true>, labels: array<string, true>} $frozen */
    private function syncRecipe(SessionRecipe $sessionRecipe, array $frozen): void
    {
        $existing = $this->tasks->findForSessionRecipe($sessionRecipe);
        if (SessionRecipeStatus::Accepted !== $sessionRecipe->getStatus()) {
            foreach ($existing as $task) {
                if (PrepSource::Auto === $task->getSource()) {
                    $this->remove($task);
                }
            }

            return;
        }

        $desired = $this->desired($sessionRecipe, $frozen);
        foreach ($existing as $task) {
            if (PrepSource::Auto !== $task->getSource()) {
                // Tâche de l'IA liée à la recette avec une avance : suit le jour et le repas.
                if (null !== $task->getLeadMinutes() && !$task->isEdited()
                    && $task->recompute($task->getKind(), $task->getLabel(), $task->getDetails(), $this->dueFor($sessionRecipe, $task->getLeadMinutes()))) {
                    $this->touch($task);
                }
                continue;
            }
            $key = (string) $task->getAutoKey();
            if (!isset($desired[$key])) {
                $this->remove($task); // la raison a disparu (ingrédient remplacé, plus congelé…)
                continue;
            }
            [$kind, $label, $details, $lead] = $desired[$key];
            unset($desired[$key]);
            if (!$task->isEdited() && $task->recompute($kind, $label, $details, $this->dueFor($sessionRecipe, $lead))) {
                $this->touch($task);
            }
        }
        foreach ($desired as $key => [$kind, $label, $details, $lead]) {
            if ($sessionRecipe->isPrepDismissed($key)) {
                continue; // supprimée volontairement : ne revient pas
            }
            $task = new PrepTask($sessionRecipe->getSession(), $sessionRecipe, $kind, $label, $details, $this->dueFor($sessionRecipe, $lead), PrepSource::Auto, $lead, $key);
            if ($sessionRecipe->isCooked()) {
                $task->setDone(true);
            }
            $this->status->phase('prep', 'Je pose les rappels…');
            $this->em->persist($task);
            $this->touch($task);
            $this->appLogger->info('prep_task.created', ['session_id' => $sessionRecipe->getSession()->getId(), 'kind' => $kind->value, 'source' => 'auto']);
        }
    }

    /**
     * @param array{ids: array<int, true>, labels: array<string, true>} $frozen
     *
     * @return array<string, array{0: PrepKind, 1: string, 2: ?string, 3: int}> clé → [kind, label, details, avance]
     */
    private function desired(SessionRecipe $sessionRecipe, array $frozen): array
    {
        $desired = [];
        foreach ($sessionRecipe->getRecipe()->getIngredients() as $ri) {
            $ingredient = $ri->getIngredient() ?? $this->matcher->find($ri->getName());
            // Référentiel « à décongeler » (viande, poisson surgelés), ou article congelé de l'inventaire s'il s'agit d'une protéine.
            $isFrozen = (null !== $ingredient && isset($frozen['ids'][(int) $ingredient->getId()])) || isset($frozen['labels'][IngredientMatcher::normalize($ri->getName())]);
            $thaw = (null !== $ingredient && $ingredient->needsThaw())
                || ($isFrozen && (\in_array($ri->getCategory(), self::THAW_CATEGORIES, true) || self::isProtein($ingredient)));
            if ($thaw) {
                $desired['thaw:'.mb_substr(IngredientMatcher::normalize($ri->getName()), 0, 100)] = [
                    PrepKind::Thaw,
                    'Sortir du congélateur : '.$ri->getName(),
                    'Au frigo, dans une assiette, environ 12 h avant.',
                    self::THAW_LEAD_MINUTES,
                ];
            }
        }
        // advance_prep peut demander une décongélation explicite (épinards à égoutter pour un gratin).
        foreach ($sessionRecipe->getRecipe()->getAdvancePrep() as $prep) {
            $desired['prep:'.mb_substr(IngredientMatcher::normalize($prep['label']), 0, 100)] = [
                PrepKind::from($prep['kind']),
                $prep['label'],
                null,
                $prep['lead_minutes'],
            ];
        }

        return $desired;
    }

    public static function isProtein(?\App\Entity\Ingredient $ingredient): bool
    {
        return null !== $ingredient && (\in_array($ingredient->getCategory(), self::THAW_CATEGORIES, true) || \in_array($ingredient->getPortionFamily(), self::THAW_FAMILIES, true));
    }

    /** @return array{ids: array<int, true>, labels: array<string, true>} inventaire congelé de la session */
    private function frozen(ShoppingSession $session): array
    {
        $frozen = ['ids' => [], 'labels' => []];
        foreach ($this->em->getRepository(InventoryItem::class)->findBy(['session' => $session, 'frozen' => true]) as $item) {
            $ingredient = $item->getIngredient() ?? $this->matcher->find($item->getLabel());
            if (null !== $ingredient?->getId()) {
                $frozen['ids'][(int) $ingredient->getId()] = true;
            }
            $frozen['labels'][IngredientMatcher::normalize($item->getLabel())] = true;
        }

        return $frozen;
    }
}
