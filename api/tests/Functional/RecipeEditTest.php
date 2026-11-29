<?php

declare(strict_types=1);

namespace App\Tests\Functional;

use App\Entity\InventoryItem;
use App\Entity\Recipe;
use App\Entity\SessionRecipe;
use App\Entity\SessionRecipeStatus;
use App\Entity\ShoppingSession;
use App\Tests\Support\FakeGemini;
use App\Tests\Support\RecipeFixtures;
use Doctrine\ORM\EntityManagerInterface;

/** Recettes modifiables et liste toujours juste (spec 11 E), date prévue et rappels de décongélation (spec 11 F). */
final class RecipeEditTest extends ApiTestCase
{
    private string $token;

    /** @var array<string, mixed> */
    private array $session;

    private int $position = 0;

    protected function setUp(): void
    {
        parent::setUp();
        $this->token = $this->registerUser();
        FakeGemini::queueText('Salut !');
        $this->session = $this->request('POST', '/sessions', ['type' => 'shopping'], $this->token);
    }

    public function testManualEditCreatesAVariantAndRefreshesTheList(): void
    {
        $recipe = $this->givenRecipe();
        $this->request('PUT', '/me/favorites/'.$recipe->getId(), null, $this->token);
        $list = $this->generateMainList();
        $items = $this->itemsByLabel($list);
        $this->request('PATCH', '/shopping-lists/'.$list['id'].'/items/'.$items['tomate']['id'], ['status' => 'in_cart'], $this->token);
        $this->request('POST', '/shopping-lists/'.$list['id'].'/items', ['label' => 'PQ'], $this->token);

        $body = $this->request('PATCH', $this->uri($recipe->getId()), [
            'ingredients' => [
                ['name' => 'pâtes', 'quantity' => 180, 'unit' => 'g'],
                ['name' => 'mozzarella', 'quantity' => 125, 'unit' => 'g'],
                ['name' => 'tomate', 'quantity' => 300, 'unit' => 'g', 'category' => 'fruits_legumes'],
                ['name' => 'huile d\'olive', 'quantity' => 1, 'unit' => 'cas', 'optional' => true],
            ],
            'steps' => ['Cuire les 180 g de pâtes 10 min.', 'Couper la mozzarella sur les tomates.', 'Mélanger avec l\'huile.'],
        ], $this->token);

        self::assertResponseIsSuccessful();
        $card = $body['recipe'];
        $variantId = $card['recipe']['id'];
        self::assertNotSame($recipe->getId(), $variantId);
        self::assertSame([$recipe->getId(), 'user', 'accepted', false], [$card['recipe']['parent_id'], $card['recipe']['source'], $card['status'], $card['favorite']]);
        self::assertSame(['id', 'parent_id', 'source', 'title'], \array_slice(array_keys($card['recipe']), 0, 4));
        self::assertSame(['cremerie', true], [$card['recipe']['ingredients'][1]['category'], $card['recipe']['ingredients'][3]['optional']]); // rayon déduit du référentiel
        self::assertSame('Couper la mozzarella sur les tomates.', $card['recipe']['steps'][1]);

        // Liste recalculée tout de suite : coches et ajouts conservés.
        self::assertSame($list['id'], $body['list']['id']);
        $items = $this->itemsByLabel($this->request('GET', '/shopping-lists/'.$list['id'], null, $this->token));
        self::assertArrayNotHasKey('feta', $items);
        self::assertSame(['in_cart', 'manual'], [$items['tomate']['status'], $items['PQ']['origin']]);
        self::assertSame($variantId, $items['mozzarella']['sources'][0]['recipe_id']);

        // La session pointe sur la variante ; l'ancien id n'y est plus ; les favoris gardent l'originale.
        $detail = $this->request('GET', '/sessions/'.$this->session['id'], null, $this->token);
        self::assertSame([$variantId], array_map(static fn (array $r): int => $r['recipe']['id'], $detail['recipes']));
        $this->request('PATCH', $this->uri($recipe->getId()), ['servings' => 3], $this->token);
        self::assertResponseStatusCodeSame(404);
        self::assertSame($recipe->getId(), $this->request('GET', '/me/favorites', null, $this->token)['favorites'][0]['recipe']['id']);

        // Une variante de variante pointe vers la variante modifiée.
        $again = $this->request('PATCH', $this->uri($variantId), ['servings' => 4], $this->token);
        self::assertSame($variantId, $again['recipe']['recipe']['parent_id']);
    }

    public function testServingsAloneScaleQuantitiesAndSteps(): void
    {
        $recipe = $this->givenRecipe();

        $card = $this->request('PATCH', $this->uri($recipe->getId()), ['servings' => 4], $this->token)['recipe'];

        self::assertSame(4, $card['recipe']['servings']);
        self::assertSame([360, 200], [$card['recipe']['ingredients'][0]['quantity'], $card['recipe']['ingredients'][1]['quantity']]);
        self::assertSame('Cuire les 360 g de pâtes 10 min.', $card['recipe']['steps'][0]);
        self::assertNull($this->request('PATCH', $this->uri($card['recipe']['id']), ['servings' => 2], $this->token)['list']); // pas de liste principale
    }

    public function testValidationAndUnusualPortions(): void
    {
        $recipe = $this->givenRecipe();

        $error = $this->request('PATCH', $this->uri($recipe->getId()), ['ingredients' => [
            ['name' => 'pâtes', 'quantity' => 180, 'unit' => 'brouette'],
            ['name' => 'carotte', 'quantity' => 3, 'unit' => 'piece', 'category' => 'fruits_legumes'],
            ['name' => 'riz', 'quantity' => 100, 'unit' => null],
        ]], $this->token);
        self::assertResponseStatusCodeSame(422);
        self::assertSame('validation_failed', $error['error']);
        self::assertEqualsCanonicalizing(['ingredients[0].unit', 'ingredients[1]', 'ingredients[2]'], array_column($error['violations'], 'field'));

        foreach ([[], ['servings' => 0], ['steps' => []], ['planned_date' => '02/12'], ['ingredients' => [['quantity' => 2]]]] as $body) {
            $this->request('PATCH', $this->uri($recipe->getId()), $body, $this->token);
            self::assertResponseStatusCodeSame(422, json_encode($body));
        }

        // Portions : jamais bloquantes pour une modification manuelle, signalées dans warnings.
        $card = $this->request('PATCH', $this->uri($recipe->getId()), ['ingredients' => [['name' => 'pâtes', 'quantity' => 500, 'unit' => 'g']]], $this->token)['recipe'];
        self::assertSame(500, $card['recipe']['ingredients'][0]['quantity']);
        self::assertSame(['Quantité inhabituelle : féculents secs (pâtes, riz, semoule, lentilles…) = 250 g par portion (habituel : 70 à 100 g).'], $card['warnings']);
    }

    public function testPlannedDateDefaultsToTheSuggestedDayAndCanBeChosen(): void
    {
        $recipe = $this->givenRecipe(suggestedDay: 3);
        $start = $this->day('+2 days');

        $detail = $this->request('GET', '/sessions/'.$this->session['id'], null, $this->token);
        self::assertSame([3, $start], [$detail['recipes'][0]['suggested_day'], $detail['recipes'][0]['planned_date']]);

        $body = $this->request('PATCH', $this->uri($recipe->getId()), ['planned_date' => '2026-12-24'], $this->token);
        self::assertSame([$recipe->getId(), '2026-12-24', null], [$body['recipe']['recipe']['id'], $body['recipe']['planned_date'], $body['list']]); // pas de variante
        self::assertSame($start, $this->request('PATCH', $this->uri($recipe->getId()), ['planned_date' => null], $this->token)['recipe']['planned_date']);
    }

    public function testAssistantEditsARecipeAndTheList(): void
    {
        $recipe = $this->givenRecipe();
        $list = $this->generateMainList();

        FakeGemini::queueFunctionCall('edit_recipe', ['recipe_id' => $recipe->getId(), 'changes' => [['action' => 'replace', 'name' => 'Feta', 'new_name' => 'chèvre'], ['action' => 'remove', 'name' => 'huile']]]);
        FakeGemini::queueText('C\'est fait : du chèvre à la place de la feta, et ta liste est à jour.');
        $blocks = $this->say('Pas de feta au magasin')['messages'][1]['blocks'];

        self::assertSame(['recipe', 'text'], array_column($blocks, 'type'));
        self::assertStringContainsString('edit_recipe(recipe_id, changes, steps)', end(FakeGemini::$requests)['body']['systemInstruction']['parts'][0]['text']); // system_v12
        $variant = $blocks[0]['recipe'];
        self::assertSame(['ai', $recipe->getId()], [$variant['source'], $variant['parent_id']]);
        self::assertSame(['pâtes', 'chèvre', 'tomate'], array_column($variant['ingredients'], 'name'));
        self::assertSame([100, 'g', 'cremerie'], [$variant['ingredients'][1]['quantity'], $variant['ingredients'][1]['unit'], $variant['ingredients'][1]['category']]);
        self::assertSame('Émietter la chèvre sur les tomates.', $variant['steps'][1]); // nom remplacé dans les étapes
        $response = $this->lastFunctionResponse();
        self::assertSame([true, $recipe->getId()], [$response['shopping_list_updated'], $response['previous_recipe_id']]);
        self::assertArrayHasKey('chèvre', $this->itemsByLabel($this->request('GET', '/shopping-lists/'.$list['id'], null, $this->token)));

        // Ingrédient introuvable : erreur, rien d'enregistré.
        FakeGemini::queueFunctionCall('edit_recipe', ['recipe_id' => $variant['id'], 'changes' => [['action' => 'remove', 'name' => 'saumon']]]);
        FakeGemini::queueText('Il n\'y a pas de saumon.');
        $this->say('Enlève le saumon');
        $response = $this->lastFunctionResponse();
        self::assertSame('error', $response['status']);
        self::assertSame(['Ingrédients actuels : pâtes, chèvre, tomate'], $response['details']);
    }

    public function testUpdateListItemsTool(): void
    {
        $this->givenRecipe();
        $list = $this->generateMainList();
        $this->request('POST', '/shopping-lists/'.$list['id'].'/items', ['label' => 'lait', 'quantity' => 1, 'unit' => 'l'], $this->token);
        $items = $this->itemsByLabel($this->request('GET', '/shopping-lists/'.$list['id'], null, $this->token));

        FakeGemini::queueFunctionCall('update_list_items', ['list_id' => $list['id'], 'items' => [['label' => 'Lait', 'quantity' => 2], ['item_id' => $items['tomate']['id'], 'remove' => true]]]);
        FakeGemini::queueText('C\'est noté.');
        $blocks = $this->say('2 litres de lait, et pas de tomates')['messages'][1]['blocks'];
        self::assertSame('shopping_list', $blocks[0]['type']);
        $items = $this->itemsByLabel($this->request('GET', '/shopping-lists/'.$list['id'], null, $this->token));
        self::assertSame(2, $items['lait']['quantity']);
        self::assertArrayNotHasKey('tomate', $items);

        FakeGemini::queueFunctionCall('update_list_items', ['list_id' => $list['id'], 'items' => [['label' => 'pâtes', 'quantity' => 500, 'unit' => 'g']]]);
        FakeGemini::queueText('Je modifie la recette.');
        $this->say('500 g de pâtes');
        self::assertStringContainsString('edit_recipe', $this->lastFunctionResponse()['error']);
    }

    public function testThawReminders(): void
    {
        $fish = $this->givenRecipe('Poisson au four', [['filet de poisson surgelé', 250, 'g', 'surgeles'], ['citron', 1, 'piece', 'fruits_legumes']], suggestedDay: 2);
        $chicken = $this->givenRecipe('Sauté de poulet', [['poulet', 250, 'g', 'boucherie_poissonnerie'], ['riz', 150, 'g', 'epicerie']], suggestedDay: 3);
        $this->givenRecipe('Cuisiné', [['crevettes surgelées', 200, 'g', 'surgeles']], suggestedDay: 2, cooked: true);
        $this->givenRecipe('Refusé', [['crevettes surgelées', 200, 'g', 'surgeles']], suggestedDay: 2, status: SessionRecipeStatus::Rejected);
        $past = $this->givenRecipe('Passé', [['crevettes surgelées', 200, 'g', 'surgeles']], suggestedDay: 1);
        $this->request('PATCH', $this->uri($past->getId()), ['planned_date' => $this->day('-1 day')], $this->token);

        // « J'ai du poulet au congél » : inventaire frozen.
        FakeGemini::queueFunctionCall('set_inventory', ['items' => [['label' => 'poulet', 'quantity' => 500, 'unit' => 'g', 'frozen' => true], ['label' => 'riz']]]);
        FakeGemini::queueText('Noté.');
        $this->say('J\'ai du poulet au congél et du riz');
        $frozen = $this->em()->getRepository(InventoryItem::class)->findOneBy(['session' => $this->session['id'], 'label' => 'poulet']);
        self::assertTrue($frozen->isFrozen());

        $reminders = $this->request('GET', '/sessions/'.$this->session['id'].'/reminders', null, $this->token)['reminders'];
        self::assertSame([
            ['type' => 'thaw', 'recipe_id' => $fish->getId(), 'title' => 'Poisson au four', 'ingredient' => 'filet de poisson surgelé', 'planned_date' => $this->day('+1 day')],
            ['type' => 'thaw', 'recipe_id' => $chicken->getId(), 'title' => 'Sauté de poulet', 'ingredient' => 'poulet', 'planned_date' => $this->day('+2 days')],
        ], $reminders);

        FakeGemini::queueText('OK');
        $this->say('Merci');
        self::assertStringContainsString('poulet (500 g, congelé)', end(FakeGemini::$requests)['body']['systemInstruction']['parts'][0]['text']);

        $this->request('GET', '/sessions/999999/reminders', null, $this->token);
        self::assertResponseStatusCodeSame(404);
    }

    public function testMealsCoveredAndCookedByHand(): void
    {
        $recipe = $this->givenRecipe();

        // « Fais-en pour 2 repas » : 2 personnes × 2 repas, les quantités doublent (variante).
        $card = $this->request('PATCH', $this->uri($recipe->getId()), ['meals_covered' => 2], $this->token)['recipe'];
        self::assertSame([2, 2, 360], [$card['recipe']['servings'], $card['recipe']['meals_covered'], $card['recipe']['ingredients'][0]['quantity']]);
        self::assertSame($recipe->getId(), $card['recipe']['parent_id']);

        // « En fait 1 personne × 4 repas » : même total de portions, quantités inchangées.
        $card = $this->request('PATCH', $this->uri($card['recipe']['id']), ['servings' => 1, 'meals_covered' => 4], $this->token)['recipe'];
        self::assertSame([1, 4, 360], [$card['recipe']['servings'], $card['recipe']['meals_covered'], $card['recipe']['ingredients'][0]['quantity']]);

        // Cuisinée / pas encore : sans variante.
        $id = $card['recipe']['id'];
        $body = $this->request('PATCH', $this->uri($id), ['cooked' => true], $this->token);
        self::assertSame([$id, true, null], [$body['recipe']['recipe']['id'], $body['recipe']['cooked'], $body['list']]);
        self::assertFalse($this->request('PATCH', $this->uri($id), ['cooked' => false], $this->token)['recipe']['cooked']);

        foreach ([['meals_covered' => 0], ['meals_covered' => 8], ['meals_covered' => '2'], ['cooked' => 'yes']] as $body) {
            $this->request('PATCH', $this->uri($id), $body, $this->token);
            self::assertResponseStatusCodeSame(422, json_encode($body));
        }
        $rejected = $this->givenRecipe('Refusée', status: SessionRecipeStatus::Rejected);
        $error = $this->request('PATCH', $this->uri($rejected->getId()), ['cooked' => true], $this->token);
        self::assertSame([['field' => 'cooked', 'message' => 'Only an accepted recipe can be marked as cooked.']], $error['violations']);
    }

    public function testRemoveRecipeByHand(): void
    {
        $recipe = $this->givenRecipe(cooked: true);
        $other = $this->givenRecipe('Riz sauté', [['riz', 150, 'g', 'epicerie'], ['oignon', 100, 'g', 'fruits_legumes']]);
        $this->request('PUT', '/me/favorites/'.$recipe->getId(), null, $this->token);
        $list = $this->generateMainList();

        $body = $this->request('DELETE', $this->uri($recipe->getId()), null, $this->token);
        self::assertResponseIsSuccessful();
        self::assertSame(['list'], array_keys($body));
        self::assertSame($list['id'], $body['list']['id']);
        $items = $this->itemsByLabel($this->request('GET', '/shopping-lists/'.$list['id'], null, $this->token));
        self::assertArrayNotHasKey('feta', $items);
        self::assertArrayHasKey('riz', $items);

        $detail = $this->request('GET', '/sessions/'.$this->session['id'], null, $this->token);
        self::assertSame([$other->getId()], array_map(static fn (array $r): int => $r['recipe']['id'], $detail['recipes']));
        self::assertSame($recipe->getId(), $this->request('GET', '/me/favorites', null, $this->token)['favorites'][0]['recipe']['id']); // favori intact

        $this->request('DELETE', $this->uri($recipe->getId()), null, $this->token);
        self::assertResponseStatusCodeSame(404);
        $this->request('DELETE', $this->uri($other->getId()), null, $this->registerUser('bob@example.com'));
        self::assertResponseStatusCodeSame(404);

        // Recette non acceptée : pas de recalcul.
        $proposed = $this->givenRecipe('Proposée', status: SessionRecipeStatus::Proposed);
        self::assertSame(['list' => null], $this->request('DELETE', $this->uri($proposed->getId()), null, $this->token));
    }

    public function testAssistantCanChangeEverything(): void
    {
        $recipe = $this->givenRecipe();
        $list = $this->generateMainList();

        // « Ajoute ma quiche, je l'ai faite hier » : acceptée directement, source user, liste recalculée.
        FakeGemini::queueFunctionCall('add_recipe', [
            'title' => 'Quiche aux poireaux', 'servings' => 2, 'meals_covered' => 2, 'cooked' => true,
            'ingredients' => [['name' => 'poireau', 'quantity' => 400, 'unit' => 'g'], ['name' => 'œuf', 'quantity' => 3, 'unit' => 'piece'], ['name' => 'pâte brisée', 'quantity' => 230, 'unit' => 'g']],
            'steps' => ['Faire fondre les poireaux 15 min.', 'Battre les œufs, garnir la pâte.', 'Cuire 35 min à 180 °C.'],
        ]);
        FakeGemini::queueText('C\'est ajouté : 2 personnes × 2 repas.');
        $blocks = $this->say('Ajoute ma quiche aux poireaux, je l\'ai faite hier')['messages'][1]['blocks'];
        self::assertSame(['recipe', 'text'], array_column($blocks, 'type'));
        self::assertSame(['accepted', true, 'user', null], [$blocks[0]['status'], $blocks[0]['cooked'], $blocks[0]['recipe']['source'], $blocks[0]['recipe']['parent_id']]);
        self::assertSame([2, 2, 50], [$blocks[0]['recipe']['servings'], $blocks[0]['recipe']['meals_covered'], $blocks[0]['recipe']['cook_time_min']]);
        $quiche = $blocks[0]['recipe']['id'];
        self::assertTrue($this->lastFunctionResponse()['shopping_list_updated']);
        self::assertArrayHasKey('poireau', $this->itemsByLabel($this->request('GET', '/shopping-lists/'.$list['id'], null, $this->token)));

        // Recette invalide : erreur détaillée, rien d'ajouté.
        FakeGemini::queueFunctionCall('add_recipe', ['title' => 'Soupe', 'servings' => 2, 'meals_covered' => 1, 'ingredients' => [['name' => 'carotte', 'quantity' => 3, 'unit' => 'piece']], 'steps' => ['Cuire.']]);
        FakeGemini::queueText('Je corrige.');
        $this->say('Ajoute ma soupe');
        self::assertStringContainsString('« Quiche aux poireaux » (recipe_id '.$quiche.', 2 personnes × 2 repas', FakeGemini::$requests[\count(FakeGemini::$requests) - 2]['body']['systemInstruction']['parts'][0]['text']);
        self::assertSame('error', $this->lastFunctionResponse()['status']);
        FakeGemini::queueFunctionCall('add_recipe', ['title' => 'Soupe', 'servings' => 4, 'ingredients' => [], 'steps' => []]);
        FakeGemini::queueText('Pour combien ?');
        $this->say('Ajoute ma soupe pour 4');
        self::assertStringContainsString('meals_covered', $this->lastFunctionResponse()['error']);

        // « En fait je ne l'ai pas faite, je la fais jeudi » : date et état.
        FakeGemini::queueFunctionCall('set_recipe_plan', ['recipe_id' => $quiche, 'planned_date' => '2026-12-03', 'cooked' => false]);
        FakeGemini::queueText('OK, jeudi.');
        $blocks = $this->say('En fait je la fais jeudi')['messages'][1]['blocks'];
        self::assertSame(['2026-12-03', false], [$blocks[0]['planned_date'], $blocks[0]['cooked']]);
        FakeGemini::queueFunctionCall('set_recipe_plan', ['recipe_id' => $quiche, 'planned_date' => 'jeudi']);
        FakeGemini::queueText('?');
        $this->say('jeudi');
        self::assertSame('error', $this->lastFunctionResponse()['status']);

        // « Fais les pâtes pour 2 repas » : edit_recipe meals_covered, quantités doublées.
        FakeGemini::queueFunctionCall('edit_recipe', ['recipe_id' => $recipe->getId(), 'meals_covered' => 2]);
        FakeGemini::queueText('C\'est fait : 2 personnes × 2 repas.');
        $variant = $this->say('Fais les pâtes pour 2 repas')['messages'][1]['blocks'][0]['recipe'];
        self::assertSame([2, 2, 360], [$variant['servings'], $variant['meals_covered'], $variant['ingredients'][0]['quantity']]);
        self::assertSame([2, 2], [$this->lastFunctionResponse()['servings'], $this->lastFunctionResponse()['meals_covered']]);

        // « Retire les pâtes » : retirée, liste recalculée, carte de liste affichée.
        FakeGemini::queueFunctionCall('remove_recipe', ['recipe_id' => $variant['id']]);
        FakeGemini::queueText('C\'est retiré.');
        $blocks = $this->say('Finalement pas de pâtes')['messages'][1]['blocks'];
        self::assertSame(['shopping_list', 'text'], array_column($blocks, 'type'));
        $items = $this->itemsByLabel($this->request('GET', '/shopping-lists/'.$list['id'], null, $this->token));
        self::assertArrayNotHasKey('feta', $items);

        // « J'ai pris les poireaux », « pas trouvé de pâte brisée ».
        FakeGemini::queueFunctionCall('update_list_items', ['list_id' => $list['id'], 'items' => [['label' => 'poireau', 'status' => 'in_cart'], ['item_id' => $items['pâte brisée']['id'], 'status' => 'not_found'], ['label' => 'œuf', 'status' => 'perdu']]]);
        FakeGemini::queueText('?');
        $this->say('J\'ai pris les poireaux, pas de pâte brisée');
        self::assertStringContainsString('status vaut', $this->lastFunctionResponse()['error']);
        FakeGemini::queueFunctionCall('update_list_items', ['list_id' => $list['id'], 'items' => [['label' => 'poireau', 'status' => 'in_cart'], ['item_id' => $items['pâte brisée']['id'], 'status' => 'not_found']]]);
        FakeGemini::queueText('Noté.');
        $this->say('J\'ai pris les poireaux, pas de pâte brisée');
        $items = $this->itemsByLabel($this->request('GET', '/shopping-lists/'.$list['id'], null, $this->token));
        self::assertSame(['in_cart', 'not_found'], [$items['poireau']['status'], $items['pâte brisée']['status']]);
        self::assertStringContainsString('remove_recipe(recipe_id)', end(FakeGemini::$requests)['body']['systemInstruction']['parts'][0]['text']); // system_v12
    }

    /**
     * @param list<array{0: string, 1: int|float|null, 2: ?string, 3: string}>|null $ingredients
     */
    private function givenRecipe(string $title = 'Pâtes à la feta', ?array $ingredients = null, int $suggestedDay = 2, SessionRecipeStatus $status = SessionRecipeStatus::Accepted, bool $cooked = false): Recipe
    {
        $ingredients ??= [['pâtes', 180, 'g', 'epicerie'], ['feta', 100, 'g', 'cremerie'], ['tomate', 300, 'g', 'fruits_legumes'], ['huile d\'olive', 1, 'cas', 'epicerie']];
        $em = $this->em();
        $session = $em->find(ShoppingSession::class, $this->session['id']);
        $data = RecipeFixtures::chili([
            'title' => $title,
            'servings' => 2,
            'meals_covered' => 1,
            'equipment' => [],
            'prep_time_min' => 5,
            'cook_time_min' => 10,
            'ingredients' => array_map(static fn (array $i): array => ['name' => $i[0], 'quantity' => $i[1], 'unit' => $i[2], 'category' => $i[3], 'optional' => false], $ingredients),
            'steps' => ['Cuire les 180 g de pâtes 10 min.', 'Émietter la feta sur les tomates.', 'Mélanger avec l\'huile.'],
        ]);
        $recipe = new Recipe($data, $session->getUser(), 'recipe_v8');
        $sessionRecipe = new SessionRecipe($session, $recipe, $suggestedDay, ++$this->position, []);
        $sessionRecipe->decide($status);
        if ($cooked) {
            $sessionRecipe->markCooked();
        }
        $em->persist($recipe);
        $em->persist($sessionRecipe);
        $em->flush();

        return $recipe;
    }

    private function uri(?int $recipeId): string
    {
        return \sprintf('/sessions/%d/recipes/%d', $this->session['id'], $recipeId);
    }

    /** @return array<string, mixed> */
    private function generateMainList(): array
    {
        FakeGemini::queueFunctionCall('generate_shopping_list', ['type' => 'main']);
        FakeGemini::queueFunctionCall('generate_shopping_list', ['type' => 'main']);
        FakeGemini::queueText('Voici ta liste.');
        $card = $this->say('La liste')['messages'][1]['blocks'][0];
        self::assertSame('shopping_list', $card['type']);

        return $this->request('GET', '/shopping-lists/'.$card['list']['id'], null, $this->token);
    }

    /** @return array<string, array<string, mixed>> */
    private function itemsByLabel(array $list): array
    {
        $items = [];
        foreach ($list['sections'] as $section) {
            foreach ($section['items'] as $item) {
                $items[$item['label']] = $item;
            }
        }

        return $items;
    }

    /** @return array<string, mixed> */
    private function lastFunctionResponse(): array
    {
        return end(end(FakeGemini::$requests)['body']['contents'])['parts'][0]['functionResponse']['response'];
    }

    /** @return array<string, mixed> */
    private function say(string $text): array
    {
        $turn = $this->request('POST', \sprintf('/sessions/%d/messages', $this->session['id']), ['text' => $text], $this->token);
        self::assertResponseIsSuccessful();

        return $turn;
    }

    private function day(string $modifier): string
    {
        return (new \DateTimeImmutable('today '.$modifier, new \DateTimeZone('Europe/Paris')))->format('Y-m-d');
    }

    private function em(): EntityManagerInterface
    {
        return self::getContainer()->get(EntityManagerInterface::class);
    }
}
