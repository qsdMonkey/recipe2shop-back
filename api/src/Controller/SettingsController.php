<?php

declare(strict_types=1);

namespace App\Controller;

use App\Entity\User;
use App\Http\ApiException;
use App\Prep\PrepTaskPlanner;
use Doctrine\ORM\EntityManagerInterface;
use Symfony\Component\HttpFoundation\JsonResponse;
use Symfony\Component\HttpFoundation\Request;
use Symfony\Component\Routing\Attribute\Route;
use Symfony\Component\Security\Http\Attribute\CurrentUser;

/** Réglages de l'utilisateur (spec 13) : heures des repas et de « la veille au soir » pour les tâches à prévoir. */
final class SettingsController
{
    private const TIME = '/^([01]\d|2[0-3]):[0-5]\d$/';

    public function __construct(
        private readonly EntityManagerInterface $em,
        private readonly PrepTaskPlanner $planner,
    ) {
    }

    #[Route('/me/settings', name: 'me_settings_show', methods: ['GET'])]
    public function show(#[CurrentUser] User $user): JsonResponse
    {
        return new JsonResponse(self::present($user));
    }

    #[Route('/me/settings', name: 'me_settings_update', methods: ['PATCH'])]
    public function update(#[CurrentUser] User $user, Request $request): JsonResponse
    {
        try {
            $data = $request->toArray();
        } catch (\Throwable) {
            throw new ApiException(400, 'bad_request', 'Invalid JSON body.');
        }
        $errors = [];
        foreach (['lunch_time', 'dinner_time'] as $field) {
            if (\array_key_exists($field, $data) && (!\is_string($data[$field]) || 1 !== preg_match(self::TIME, $data[$field]))) {
                $errors[] = ['field' => $field, 'message' => $field.' must be a time HH:MM.'];
            }
        }
        if (\array_key_exists('evening_hour', $data) && (!\is_int($data['evening_hour']) || $data['evening_hour'] < 0 || $data['evening_hour'] > 23)) {
            $errors[] = ['field' => 'evening_hour', 'message' => 'evening_hour must be an integer from 0 to 23.'];
        }
        if ([] === $errors && [] === array_intersect_key($data, array_flip(['lunch_time', 'dinner_time', 'evening_hour']))) {
            $errors[] = ['field' => '', 'message' => 'Nothing to change: send lunch_time, dinner_time or evening_hour.'];
        }
        if ([] !== $errors) {
            throw ApiException::validation($errors);
        }

        $this->em->wrapInTransaction(function () use ($user, $data): void {
            $user->setPrepSettings($data['lunch_time'] ?? $user->getLunchTime(), $data['dinner_time'] ?? $user->getDinnerTime(), $data['evening_hour'] ?? $user->getEveningHour());
            $this->em->flush();
            $this->planner->syncUser($user); // tâches auto recalculées (sauf edited)
        });

        return new JsonResponse(self::present($user));
    }

    /** @return array{lunch_time: string, dinner_time: string, evening_hour: int} */
    private static function present(User $user): array
    {
        return ['lunch_time' => $user->getLunchTime(), 'dinner_time' => $user->getDinnerTime(), 'evening_hour' => $user->getEveningHour()];
    }
}
