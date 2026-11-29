<?php

declare(strict_types=1);

namespace App\Controller;

use App\Entity\PantryKind;
use App\Entity\PantrySource;
use App\Entity\PantryStatus;
use App\Entity\User;
use App\Http\ApiException;
use App\Pantry\PantryService;
use App\Presenter\PantryPresenter;
use App\Recipe\RecipeVocabulary;
use App\Repository\PantryItemRepository;
use Doctrine\ORM\EntityManagerInterface;
use Symfony\Component\HttpFoundation\JsonResponse;
use Symfony\Component\HttpFoundation\Request;
use Symfony\Component\HttpFoundation\Response;
use Symfony\Component\Routing\Attribute\Route;
use Symfony\Component\Routing\Requirement\Requirement;
use Symfony\Component\Security\Http\Attribute\CurrentUser;

/** « Mon garde-manger » (spec 11 C) : basiques et restes de paquets. */
final class PantryController
{
    public function __construct(
        private readonly PantryItemRepository $items,
        private readonly PantryService $pantry,
        private readonly PantryPresenter $presenter,
        private readonly EntityManagerInterface $em,
    ) {
    }

    #[Route('/me/pantry', name: 'pantry_list', methods: ['GET'])]
    public function list(#[CurrentUser] User $user): JsonResponse
    {
        return new JsonResponse($this->presenter->grouped($this->items->findForUser($user), $this->pantry->today()));
    }

    #[Route('/me/pantry', name: 'pantry_create', methods: ['POST'])]
    public function create(#[CurrentUser] User $user, Request $request): JsonResponse
    {
        $data = self::body($request);
        $errors = [];
        $kind = PantryKind::tryFrom(\is_string($data['kind'] ?? null) ? $data['kind'] : '');
        if (null === $kind) {
            $errors[] = ['field' => 'kind', 'message' => 'kind must be staple or leftover.'];
        }
        if (!\is_string($data['label'] ?? null) || '' === trim($data['label']) || mb_strlen(trim($data['label'])) > 100) {
            $errors[] = ['field' => 'label', 'message' => 'label must be 1 to 100 characters.'];
        }
        $changes = self::changes($data, $errors);
        if ([] !== $errors) {
            throw self::invalid($errors);
        }

        [$item, $created] = $this->pantry->save(
            $user,
            $kind,
            $data['label'],
            $changes['status'] ?? PantryStatus::Have,
            PantrySource::User,
            $changes['quantity'] ?? null,
            $changes['unit'] ?? (isset($changes['quantity']) ? 'piece' : null), // quantité sans unité : en pièces
            $changes['expires_at'] ?? null,
        );
        $this->em->flush();

        return new JsonResponse(['item' => $this->presenter->item($item, $this->pantry->today())], $created ? Response::HTTP_CREATED : Response::HTTP_OK);
    }

    #[Route('/me/pantry/{id}', name: 'pantry_update', requirements: ['id' => Requirement::DIGITS], methods: ['PATCH'])]
    public function update(#[CurrentUser] User $user, int $id, Request $request): JsonResponse
    {
        $item = $this->items->findOneForUser($user, $id) ?? throw new ApiException(404, 'not_found', 'Pantry item not found.');
        $data = self::body($request);
        $errors = [];
        if (\array_key_exists('label', $data) && (!\is_string($data['label']) || '' === trim($data['label']) || mb_strlen(trim($data['label'])) > 100)) {
            $errors[] = ['field' => 'label', 'message' => 'label must be 1 to 100 characters.'];
        }
        $changes = self::changes($data, $errors);
        if ([] !== $errors) {
            throw self::invalid($errors);
        }
        if (\array_key_exists('label', $data)) {
            $changes['label'] = $data['label'];
        }
        $this->pantry->update($item, $changes);
        $this->em->flush();

        return new JsonResponse(['item' => $this->presenter->item($item, $this->pantry->today())]);
    }

    #[Route('/me/pantry/{id}', name: 'pantry_delete', requirements: ['id' => Requirement::DIGITS], methods: ['DELETE'])]
    public function delete(#[CurrentUser] User $user, int $id): Response
    {
        $item = $this->items->findOneForUser($user, $id) ?? throw new ApiException(404, 'not_found', 'Pantry item not found.');
        $this->pantry->delete($item);
        $this->em->flush();

        return new Response(null, Response::HTTP_NO_CONTENT);
    }

    /** @return array<string, mixed> */
    private static function body(Request $request): array
    {
        try {
            return $request->toArray();
        } catch (\Throwable) {
            throw new ApiException(400, 'bad_request', 'Invalid JSON body.');
        }
    }

    /**
     * Champs facultatifs communs (présents seulement s'ils sont envoyés).
     *
     * @param array<string, mixed>                          $data
     * @param list<array{field: string, message: string}> $errors
     *
     * @return array{status?: PantryStatus, quantity?: ?float, unit?: ?string, expires_at?: ?\DateTimeImmutable}
     */
    private static function changes(array $data, array &$errors): array
    {
        $changes = [];
        if (\array_key_exists('status', $data)) {
            $status = PantryStatus::tryFrom(\is_string($data['status']) ? $data['status'] : '');
            null === $status ? $errors[] = ['field' => 'status', 'message' => 'status must be have, low or out.'] : $changes['status'] = $status;
        }
        if (\array_key_exists('quantity', $data)) {
            null === $data['quantity'] || (is_numeric($data['quantity']) && $data['quantity'] > 0 && $data['quantity'] <= 100000)
                ? $changes['quantity'] = null === $data['quantity'] ? null : (float) $data['quantity']
                : $errors[] = ['field' => 'quantity', 'message' => 'quantity must be a positive number or null.'];
        }
        if (\array_key_exists('unit', $data)) {
            null === $data['unit'] || \in_array($data['unit'], RecipeVocabulary::UNITS, true)
                ? $changes['unit'] = $data['unit']
                : $errors[] = ['field' => 'unit', 'message' => 'unit is not valid.'];
        }
        if (\array_key_exists('expires_at', $data)) {
            if (null === $data['expires_at']) {
                $changes['expires_at'] = null;
            } else {
                $date = \is_string($data['expires_at']) ? \DateTimeImmutable::createFromFormat('!Y-m-d', $data['expires_at']) : false;
                false === $date || $date->format('Y-m-d') !== $data['expires_at']
                    ? $errors[] = ['field' => 'expires_at', 'message' => 'expires_at must be a YYYY-MM-DD date or null.']
                    : $changes['expires_at'] = $date;
            }
        }
        return $changes;
    }

    /** @param list<array{field: string, message: string}> $errors */
    private static function invalid(array $errors): ApiException
    {
        return ApiException::validation($errors);
    }
}
