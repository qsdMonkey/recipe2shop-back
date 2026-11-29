<?php

declare(strict_types=1);

namespace App\Tests\Functional;

use App\Entity\InventoryItem;
use App\Entity\PantryItem;
use App\Entity\Recipe;
use App\Entity\SessionRecipe;
use App\Entity\SessionRecipeStatus;
use App\Entity\ShoppingSession;
use App\Tests\Support\FakeGemini;
use App\Tests\Support\RecipeFixtures;
use Doctrine\ORM\EntityManagerInterface;

/** Garde-manger (spec 11 C) et liste v2 : question groupée, restes de paquets, fin des courses (spec 11 D). */
final class PantryTest extends ApiTestCase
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

    public function testPantryRoutes(): void
    {
        $cumin = $this->request('POST', '/me/pantry', ['label' => 'Cumin', 'kind' => 'staple'], $this->token);
        self::assertResponseStatusCodeSame(201);
        self::assertSame(['Cumin', 'staple', 'have', null, 'user', false, false], [$cumin['item']['label'], $cumin['item']['kind'], $cumin['item']['status'], $cumin['item']['expires_at'], $cumin['item']['source'], $cumin['item']['stale'], $cumin['item']['expired']]);

        // Même basique (accents et casse ignorés) : mis à jour, pas dupliqué.
        $again = $this->request('POST', '/me/pantry', ['label' => 'cumin', 'kind' => 'staple', 'status' => 'low'], $this->token);
        self::assertResponseStatusCodeSame(200);
        self::assertSame([$cumin['item']['id'], 'low'], [$again['item']['id'], $again['item']['status']]);

        // Reste : date estimée avec le référentiel (crème fraîche : 10 jours).
        $cream = $this->request('POST', '/me/pantry', ['label' => 'crème fraîche', 'kind' => 'leftover', 'quantity' => 10, 'unit' => 'cl'], $this->token);
        self::assertResponseStatusCodeSame(201);
        self::assertSame([10, 'cl', 'have', $this->day('+10 days')], [$cream['item']['quantity'], $cream['item']['unit'], $cream['item']['status'], $cream['item']['expires_at']]);
        $this->request('POST', '/me/pantry', ['label' => 'riz', 'kind' => 'leftover', 'quantity' => 300, 'unit' => 'g', 'expires_at' => $this->day('-1 day')], $this->token);
        $this->request('POST', '/me/pantry', ['label' => 'ail', 'kind' => 'staple', 'status' => 'out'], $this->token);

        $pantry = $this->request('GET', '/me/pantry', null, $this->token);
        self::assertSame(['ail', 'cumin'], array_map(static fn (array $i): string => mb_strtolower($i['label']), $pantry['staples']));
        self::assertSame([['riz', true], ['crème fraîche', false]], array_map(static fn (array $i): array => [$i['label'], $i['expired']], $pantry['leftovers'])); // périmés d'abord

        $patched = $this->request('PATCH', '/me/pantry/'.$cream['item']['id'], ['quantity' => 5, 'expires_at' => '2026-12-24'], $this->token);
        self::assertSame([5, 'cl', '2026-12-24'], [$patched['item']['quantity'], $patched['item']['unit'], $patched['item']['expires_at']]);

        $error = $this->request('POST', '/me/pantry', ['label' => '', 'kind' => 'frigo', 'status' => 'beaucoup', 'expires_at' => '24/12'], $this->token);
        self::assertResponseStatusCodeSame(422);
        self::assertSame(['kind', 'label', 'status', 'expires_at'], array_column($error['violations'], 'field'));

        $this->request('DELETE', '/me/pantry/'.$cream['item']['id'], null, $this->token);
        self::assertResponseStatusCodeSame(204);
        $other = $this->registerUser('bob@example.com');
        $this->request('PATCH', '/me/pantry/'.$cumin['item']['id'], ['status' => 'out'], $other);
        self::assertResponseStatusCodeSame(404);
        self::assertSame(['staples' => [], 'leftovers' => []], $this->request('GET', '/me/pantry', null, $other));
    }

    public function testGroupedQuestionOnStaplesBeforeTheMainListThenSetPantry(): void
    {
        $this->request('POST', '/me/pantry', ['label' => 'cumin', 'kind' => 'staple'], $this->token);
        $this->givenAcceptedRecipe('Chili', [['oignon', 300, 'g', 'fruits_legumes'], ['cumin', 1, 'cac', 'epicerie'], ['sel', null, null, 'epicerie'], ['huile d\'olive', 2, 'cas', 'epicerie'], ['eau', 200, 'ml', 'boissons']]);

        FakeGemini::queueFunctionCall('generate_shopping_list', ['type' => 'main']);
        FakeGemini::queueText('Pour la liste : il te reste du sel et de l\'huile d\'olive ?');
        $blocks = $this->say('Fais-moi la liste')['messages'][1]['blocks'];

        self::assertSame(['text'], array_column($blocks, 'type')); // pas de carte : une question en texte
        $response = $this->lastFunctionResponse();
        self::assertSame('pantry_check_needed', $response['status']);
        self::assertEqualsCanonicalizing(['sel', 'huile d\'olive'], $response['staples']); // cumin connu, eau jamais
        self::assertStringContainsString('UNE seule question groupée', $response['note']);

        FakeGemini::queueFunctionCall('set_pantry', ['items' => [['label' => 'sel', 'status' => 'have'], ['label' => 'Huile d\'olive', 'status' => 'low']]]);
        FakeGemini::queueFunctionCall('generate_shopping_list', ['type' => 'main']);
        FakeGemini::queueText('Voici ta liste.');
        $card = $this->say('Du sel oui, presque plus d\'huile')['messages'][1]['blocks'][0];

        self::assertSame('shopping_list', $card['type']);
        $list = $this->request('GET', '/shopping-lists/'.$card['list']['id'], null, $this->token);
        self::assertEqualsCanonicalizing([['cumin', 'pantry'], ['sel', 'pantry']], array_map(static fn (array $a): array => [$a['label'], $a['reason']], $list['already_have']));
        self::assertSame(['oignon', 'huile d\'olive'], array_merge(...array_map(static fn (array $s): array => array_column($s['items'], 'label'), $list['sections'])));
        $pantry = $this->request('GET', '/me/pantry', null, $this->token)['staples'];
        self::assertSame([['cumin', 'have', 'user'], ['huile d\'olive', 'low', 'ai'], ['sel', 'have', 'ai']], array_map(static fn (array $i): array => [$i['label'], $i['status'], $i['source']], $pantry));

        // Une seule question par session, même si un nouveau basique arrive.
        $this->givenAcceptedRecipe('Curry', [['curcuma', 1, 'cac', 'epicerie']]);
        FakeGemini::queueFunctionCall('generate_shopping_list', ['type' => 'main']);
        FakeGemini::queueText('Liste à jour.');
        self::assertSame('shopping_list', $this->say('Mets la liste à jour')['messages'][1]['blocks'][0]['type']);
        $system = end(FakeGemini::$requests)['body']['systemInstruction']['parts'][0]['text'];
        self::assertStringContainsString('- Garde-manger, épices et basiques (set_pantry) : en a : cumin, sel ; bientôt fini : huile d\'olive.', $system);
        self::assertStringContainsString('Pose alors UNE seule question groupée', $system); // prompt system_v10
    }

    public function testLeftoversAreDeductedAndExpiringOnesAreGivenToTheAi(): void
    {
        $this->request('POST', '/me/pantry', ['label' => 'crème fraîche', 'kind' => 'leftover', 'quantity' => 10, 'unit' => 'cl', 'expires_at' => $this->day('+2 days')], $this->token);
        $this->request('POST', '/me/pantry', ['label' => 'riz', 'kind' => 'leftover', 'quantity' => 600, 'unit' => 'g', 'expires_at' => $this->day('+200 days')], $this->token);
        $this->request('POST', '/me/pantry', ['label' => 'lardons', 'kind' => 'leftover', 'quantity' => 100, 'unit' => 'g', 'expires_at' => $this->day('-1 day')], $this->token);
        $this->givenAcceptedRecipe('Pâtes', [['crème fraîche', 30, 'cl', 'cremerie'], ['riz', 400, 'g', 'epicerie'], ['lardons', 150, 'g', 'boucherie_poissonnerie']]);

        $list = $this->generateMainList();
        $items = $this->itemsByLabel($list);

        self::assertSame([20, 'cl', ['quantity' => 10, 'unit' => 'cl']], [$items['crème fraîche']['quantity'], $items['crème fraîche']['unit'], $items['crème fraîche']['inventory_deducted']]);
        self::assertSame('1 brique de 20 cl', $items['crème fraîche']['purchase']['label']);
        self::assertSame([['riz', 'leftover']], array_map(static fn (array $a): array => [$a['label'], $a['reason']], $list['already_have']));
        self::assertSame([150, null], [$items['lardons']['quantity'], $items['lardons']['inventory_deducted']]); // reste périmé : pas déduit

        $system = end(FakeGemini::$requests)['body']['systemInstruction']['parts'][0]['text'];
        self::assertStringContainsString('crème fraîche (10 cl) jusqu\'au '.(new \DateTimeImmutable('+2 days', new \DateTimeZone('Europe/Paris')))->format('d/m').' [À UTILISER EN PRIORITÉ]', $system);
        self::assertStringNotContainsString('lardons (100', $system);
    }

    public function testFinishShoppingMovesPurchasesToInventoryAndPantryAndLocksTheList(): void
    {
        $this->givenAcceptedRecipe('Chili', [
            ['crème fraîche', 10, 'cl', 'cremerie'],
            ['huile d\'olive', 2, 'cas', 'epicerie'],
            ['oignon', 300, 'g', 'fruits_legumes'],
            ['riz', 400, 'g', 'epicerie'],
            ['feta', 100, 'g', 'cremerie'],
        ]);
        $list = $this->generateMainList();
        $items = $this->itemsByLabel($list);
        $base = '/shopping-lists/'.$list['id'];
        $this->request('PATCH', $base.'/items/'.$items['crème fraîche']['id'], ['status' => 'in_cart'], $this->token);
        $this->request('PATCH', $base.'/items/'.$items['huile d\'olive']['id'], ['checked' => true], $this->token);
        $this->request('PATCH', $base.'/items/'.$items['feta']['id'], ['status' => 'not_found'], $this->token);

        // Une régénération garde les états.
        $list = $this->request('POST', $base.'/regenerate', null, $this->token);
        $items = $this->itemsByLabel($list);
        self::assertSame(['in_cart', 'not_found', 'to_buy'], [$items['crème fraîche']['status'], $items['feta']['status'], $items['riz']['status']]);

        $result = $this->request('POST', $base.'/finish', null, $this->token);
        self::assertResponseIsSuccessful();

        self::assertSame(['finished', true], [$result['list']['status'], $result['list']['read_only']]);
        self::assertNotNull($result['list']['finished_at']);
        self::assertSame(['oignon', 'feta', 'riz'], array_column($result['missing'], 'label')); // ordre des rayons
        self::assertSame([['crème fraîche', 'leftover', 'have', 10, 'cl'], ['huile d\'olive', 'staple', 'have', null, null]], array_map(static fn (array $p): array => [$p['label'], $p['kind'], $p['status'], $p['quantity'], $p['unit']], $result['pantry_added']));
        self::assertSame(['purchase', $this->day('+10 days'), 'purchase'], [$result['pantry_added'][0]['source'], $result['pantry_added'][0]['expires_at'], $result['pantry_added'][1]['source']]);

        // Inventaire de la session : ce que les recettes utilisent.
        $inventory = $this->em()->getRepository(InventoryItem::class)->findBy(['session' => $this->session['id']]);
        self::assertSame([['crème fraîche', 10.0, 'cl']], array_map(static fn (InventoryItem $i): array => [$i->getLabel(), $i->getQuantity(), $i->getUnit()], $inventory));

        // Ce qui manque est écrit dans la session (l'IA le voit au tour suivant).
        $detail = $this->request('GET', '/sessions/'.$this->session['id'], null, $this->token);
        $last = end($detail['messages']);
        self::assertSame(['system', '🛒 Courses terminées (« Courses de la semaine »). Pas trouvé ou pas pris : oignon, feta, riz.'], [$last['role'], $last['blocks'][0]['text']]);
        self::assertSame(['finished', 0, 2, 1], [$detail['shopping_lists'][0]['status'], $detail['shopping_lists'][0]['to_buy_count'] - 2, $detail['shopping_lists'][0]['in_cart_count'], $detail['shopping_lists'][0]['not_found_count']]);

        // Lecture seule.
        foreach ([['POST', $base.'/finish', null], ['POST', $base.'/regenerate', null], ['POST', $base.'/items', ['label' => 'PQ']], ['PATCH', $base.'/items/'.$items['riz']['id'], ['checked' => true]], ['DELETE', $base.'/items/'.$items['riz']['id'], null]] as [$method, $uri, $body]) {
            self::assertSame('list_finished', $this->request($method, $uri, $body, $this->token)['error'], $method.' '.$uri);
            self::assertResponseStatusCodeSame(409);
        }
        FakeGemini::queueFunctionCall('generate_shopping_list', ['type' => 'main']);
        FakeGemini::queueText('La liste est terminée.');
        $this->say('Refais la liste');
        self::assertStringContainsString('crée une liste top_up', $this->lastFunctionResponse()['error']);
        self::assertStringContainsString('TERMINÉE', end(FakeGemini::$requests)['body']['systemInstruction']['parts'][0]['text']);
    }

    /**
     * @param list<array{0: string, 1: int|float|null, 2: ?string, 3: string}> $ingredients
     */
    private function givenAcceptedRecipe(string $title, array $ingredients): Recipe
    {
        $em = $this->em();
        $session = $em->find(ShoppingSession::class, $this->session['id']);
        $data = RecipeFixtures::chili(['title' => $title, 'ingredients' => array_map(static fn (array $i): array => ['name' => $i[0], 'quantity' => $i[1], 'unit' => $i[2], 'category' => $i[3], 'optional' => false], $ingredients)]);
        $recipe = new Recipe($data, $session->getUser(), 'recipe_v1');
        $sessionRecipe = new SessionRecipe($session, $recipe, 1, ++$this->position, []);
        $sessionRecipe->decide(SessionRecipeStatus::Accepted);
        $em->persist($recipe);
        $em->persist($sessionRecipe);
        $em->flush();

        return $recipe;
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
