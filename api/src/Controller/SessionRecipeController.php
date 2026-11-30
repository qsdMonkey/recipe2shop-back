<?php

declare(strict_types=1);

namespace App\Controller;

use App\Conversation\TurnRunner;
use App\Entity\PlannedMeal;
use App\Entity\SessionRecipeStatus;
use App\Prep\PrepTaskPlanner;
use App\Entity\ShoppingSession;
use App\Entity\User;
use App\Http\ApiException;
use App\Presenter\RecipePresenter;
use App\Presenter\ShoppingListPresenter;
use App\Recipe\RecipeEditor;
use App\Reminder\ThawReminders;
use App\Repository\FavoriteRecipeRepository;
use App\Repository\SessionRecipeRepository;
use App\Repository\ShoppingSessionRepository;
use Doctrine\ORM\EntityManagerInterface;
use Symfony\Component\HttpFoundation\JsonResponse;
use Symfony\Component\HttpFoundation\Request;
use Symfony\Component\Routing\Attribute\Route;
use Symfony\Component\Routing\Requirement\Requirement;
use Symfony\Component\Security\Http\Attribute\CurrentUser;

/** Modification et retrait d'une recette de la session (spec 11 E, spec 12) et rappels de décongélation (spec 11 F). */
final class SessionRecipeController
{
    public function __construct(
        private readonly ShoppingSessionRepository $sessions,
        private readonly SessionRecipeRepository $sessionRecipes,
        private readonly RecipeEditor $editor,
        private readonly RecipePresenter $recipePresenter,
        private readonly ShoppingListPresenter $listPresenter,
        private readonly FavoriteRecipeRepository $favorites,
        private readonly TurnRunner $turnRunner,
        private readonly ThawReminders $reminders,
        private readonly EntityManagerInterface $em,
        private readonly PrepTaskPlanner $prepTasks,
    ) {
    }

    #[Route('/sessions/{id}/recipes/{recipeId}', name: 'sessions_recipe_edit', requirements: ['id' => Requirement::DIGITS, 'recipeId' => Requirement::DIGITS], methods: ['PATCH'])]
    public function edit(#[CurrentUser] User $user, int $id, int $recipeId, Request $request): JsonResponse
    {
        $session = $this->findSession($user, $id);
        $changes = self::validated($request);

        [$sessionRecipe, $list] = $this->turnRunner->runLocked($session, function () use ($session, $recipeId, $changes): array {
            $sessionRecipe = $this->sessionRecipes->findOneInSession($session, $recipeId)
                ?? throw new ApiException(404, 'not_found', 'Recipe not found in this session.');
            $replan = false;
            if (\array_key_exists('planned_date', $changes)) {
                $sessionRecipe->setPlannedDate($changes['planned_date']);
                unset($changes['planned_date']);
                $replan = true;
            }
            if (isset($changes['planned_meal'])) {
                $sessionRecipe->setPlannedMeal($changes['planned_meal']);
                unset($changes['planned_meal']);
                $replan = true;
            }
            if (\array_key_exists('cooked', $changes)) {
                if (SessionRecipeStatus::Accepted !== $sessionRecipe->getStatus()) {
                    throw ApiException::validation([['field' => 'cooked', 'message' => 'Only an accepted recipe can be marked as cooked.']]);
                }
                $sessionRecipe->setCooked($changes['cooked']);
                if ($changes['cooked']) {
                    $this->prepTasks->markCooked($sessionRecipe);
                }
                unset($changes['cooked']);
            }
            $list = null;
            if ([] !== $changes) {
                $data = $this->editor->apply($sessionRecipe->getRecipe(), $changes);
                $violations = $this->editor->violations($sessionRecipe, $data);
                if ([] !== $violations) {
                    throw ApiException::validation($violations);
                }
                [, $list] = $this->editor->save($sessionRecipe, $data, RecipeEditor::SOURCE_USER);
            } elseif ($replan) {
                $this->prepTasks->syncSession($session); // tâches à prévoir recalculées (spec 13)
            }
            $this->em->flush();

            return [$sessionRecipe, $list];
        });
        $favoriteIds = $this->favorites->recipeIdsFor($user);

        return new JsonResponse([
            'recipe' => $this->recipePresenter->sessionRecipe($sessionRecipe, isset($favoriteIds[(int) $sessionRecipe->getRecipe()->getId()])),
            'list' => null === $list ? null : $this->listPresenter->summary($list),
        ]);
    }

    #[Route('/sessions/{id}/recipes/{recipeId}', name: 'sessions_recipe_remove', requirements: ['id' => Requirement::DIGITS, 'recipeId' => Requirement::DIGITS], methods: ['DELETE'])]
    public function remove(#[CurrentUser] User $user, int $id, int $recipeId): JsonResponse
    {
        $session = $this->findSession($user, $id);
        $list = $this->turnRunner->runLocked($session, function () use ($session, $recipeId) {
            $sessionRecipe = $this->sessionRecipes->findOneInSession($session, $recipeId)
                ?? throw new ApiException(404, 'not_found', 'Recipe not found in this session.');

            return $this->editor->remove($sessionRecipe);
        });

        return new JsonResponse(['list' => null === $list ? null : $this->listPresenter->summary($list)]);
    }

    #[Route('/sessions/{id}/reminders', name: 'sessions_reminders', requirements: ['id' => Requirement::DIGITS], methods: ['GET'])]
    public function reminders(#[CurrentUser] User $user, int $id): JsonResponse
    {
        return new JsonResponse(['reminders' => $this->reminders->forSession($this->findSession($user, $id))]);
    }

    /**
     * PATCH partiel validé à la main (distinguer « absent » de null).
     *
     * @return array{servings?: int, meals_covered?: int, cooked?: bool, planned_meal?: PlannedMeal, ingredients?: list<array{name: string, quantity: float|null, unit: ?string, category?: ?string, optional?: bool}>, steps?: list<string>, planned_date?: ?\DateTimeImmutable}
     */
    private static function validated(Request $request): array
    {
        try {
            $data = $request->toArray();
        } catch (\Throwable) {
            throw new ApiException(400, 'bad_request', 'Invalid JSON body.');
        }
        $changes = $errors = [];
        if (\array_key_exists('servings', $data)) {
            \is_int($data['servings']) && $data['servings'] >= 1 && $data['servings'] <= 20
                ? $changes['servings'] = $data['servings']
                : $errors[] = ['field' => 'servings', 'message' => 'servings must be an integer from 1 to 20.'];
        }
        if (\array_key_exists('meals_covered', $data)) {
            \is_int($data['meals_covered']) && $data['meals_covered'] >= 1 && $data['meals_covered'] <= 7
                ? $changes['meals_covered'] = $data['meals_covered']
                : $errors[] = ['field' => 'meals_covered', 'message' => 'meals_covered must be an integer from 1 to 7.'];
        }
        if (\array_key_exists('planned_meal', $data)) {
            $meal = \is_string($data['planned_meal']) ? PlannedMeal::tryFrom($data['planned_meal']) : null;
            null !== $meal
                ? $changes['planned_meal'] = $meal
                : $errors[] = ['field' => 'planned_meal', 'message' => 'planned_meal must be lunch or dinner.'];
        }
        if (\array_key_exists('cooked', $data)) {
            \is_bool($data['cooked'])
                ? $changes['cooked'] = $data['cooked']
                : $errors[] = ['field' => 'cooked', 'message' => 'cooked must be a boolean.'];
        }
        if (\array_key_exists('ingredients', $data)) {
            if (!\is_array($data['ingredients']) || !array_is_list($data['ingredients']) || [] === $data['ingredients'] || \count($data['ingredients']) > 40) {
                $errors[] = ['field' => 'ingredients', 'message' => 'ingredients must be a list of 1 to 40 ingredients.'];
            } else {
                $changes['ingredients'] = [];
                foreach ($data['ingredients'] as $i => $ingredient) {
                    $name = \is_array($ingredient) && \is_string($ingredient['name'] ?? null) ? trim($ingredient['name']) : '';
                    if ('' === $name || mb_strlen($name) > 100) {
                        $errors[] = ['field' => "ingredients[$i].name", 'message' => 'name must be 1 to 100 characters.'];
                        continue;
                    }
                    $quantity = $ingredient['quantity'] ?? null;
                    if (null !== $quantity && (!is_numeric($quantity) || \is_string($quantity))) {
                        $errors[] = ['field' => "ingredients[$i].quantity", 'message' => 'quantity must be a number or null.'];
                        continue;
                    }
                    if (\array_key_exists('optional', $ingredient) && !\is_bool($ingredient['optional'])) {
                        $errors[] = ['field' => "ingredients[$i].optional", 'message' => 'optional must be a boolean.'];
                        continue;
                    }
                    $changes['ingredients'][] = [
                        'name' => $name,
                        'quantity' => null === $quantity ? null : (float) $quantity,
                        'unit' => \is_string($ingredient['unit'] ?? null) ? $ingredient['unit'] : null,
                        'category' => \is_string($ingredient['category'] ?? null) ? $ingredient['category'] : null,
                        'optional' => $ingredient['optional'] ?? false,
                    ];
                }
            }
        }
        if (\array_key_exists('steps', $data)) {
            $valid = \is_array($data['steps']) && array_is_list($data['steps']) && [] !== $data['steps'] && \count($data['steps']) <= 20;
            foreach ($valid ? $data['steps'] : [] as $step) {
                $valid = $valid && \is_string($step) && '' !== trim($step) && mb_strlen($step) <= 500;
            }
            $valid ? $changes['steps'] = $data['steps'] : $errors[] = ['field' => 'steps', 'message' => 'steps must be a list of 1 to 20 texts of 1 to 500 characters.'];
        }
        if (\array_key_exists('planned_date', $data)) {
            $date = \is_string($data['planned_date']) ? \DateTimeImmutable::createFromFormat('!Y-m-d', $data['planned_date']) : null;
            if (null === $data['planned_date']) {
                $changes['planned_date'] = null;
            } elseif (false === $date || null === $date || $date->format('Y-m-d') !== $data['planned_date']) {
                $errors[] = ['field' => 'planned_date', 'message' => 'planned_date must be a YYYY-MM-DD date or null.'];
            } else {
                $changes['planned_date'] = $date;
            }
        }
        if ([] === $errors && [] === $changes) {
            $errors[] = ['field' => '', 'message' => 'Nothing to change: send servings, meals_covered, ingredients, steps, planned_date, planned_meal or cooked.'];
        }
        if ([] !== $errors) {
            throw ApiException::validation($errors);
        }

        return $changes;
    }

    private function findSession(User $user, int $id): ShoppingSession
    {
        return $this->sessions->findOneOwnedBy($id, $user) ?? throw new ApiException(404, 'not_found', 'Session not found.');
    }
}
