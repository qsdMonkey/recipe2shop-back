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

final class ShoppingListTest extends ApiTestCase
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

    public function testMainListAggregatesConvertsDeductsAndGroupsByAisle(): void
    {
        $this->givenAcceptedRecipe('Chili', [
            ['oignons', 2, 'piece', 'fruits_legumes'],
            ['oignon', 150, 'g', 'fruits_legumes'],          // règle des poids : les pièces sont converties en g (150 g/pièce)
            ['riz', 400, 'g', 'epicerie'],
            ['crème fraîche', 20, 'cl', 'cremerie', true],
            ['sel', null, null, 'epicerie'],
            ['huile d\'olive', 2, 'cas', 'epicerie'],
            ['cumin', 1, 'cac', 'epicerie'],
            ['cumin', 1, 'pincee', 'epicerie'],
        ]);
        $this->givenAcceptedRecipe('Gratin', [
            ['Oignon', 1, 'piece', 'fruits_legumes'],
            ['riz', 0.5, 'kg', 'epicerie'],
            ['crème liquide', 10, 'cl', 'cremerie'],
            ['pommes de terre', 2, 'piece', 'fruits_legumes'], // 2 × 150 g
            ['pomme de terre', 500, 'g', 'fruits_legumes'],
            ['Coriandre', 1, 'botte', 'fruits_legumes', true],
            ['persil', 2, 'cas', 'fruits_legumes'],             // herbes en botte : 1 botte par recette
        ]);
        $this->givenAcceptedRecipe('Refusée', [['saumon', 300, 'g', 'boucherie_poissonnerie']], SessionRecipeStatus::Rejected);
        $this->givenInventory([['riz', 500, 'g'], ['sel', null, null], ['courgette', null, null]]);

        $list = $this->generateMainList();

        self::assertSame('main', $list['type']);
        self::assertSame('Courses de la semaine', $list['name']);
        self::assertFalse($list['outdated']);
        self::assertSame(['fruits_legumes', 'cremerie', 'epicerie'], array_column($list['sections'], 'category'));

        $items = $this->itemsByLabel($list);
        self::assertSame([600, 'g'], [$items['oignon']['quantity'], $items['oignon']['unit']]); // 4 pièces × 150 g
        self::assertCount(3, $items['oignon']['sources']);
        self::assertSame(['Chili', 2, 'piece'], [$items['oignon']['sources'][0]['recipe_title'], $items['oignon']['sources'][0]['quantity'], $items['oignon']['sources'][0]['unit']]);
        self::assertSame([400, 'g', ['quantity' => 500, 'unit' => 'g']], [$items['riz']['quantity'], $items['riz']['unit'], $items['riz']['inventory_deducted']]);
        self::assertSame([30, 'cl', false], [$items['crème fraîche']['quantity'], $items['crème fraîche']['unit'], $items['crème fraîche']['optional']]);
        self::assertSame([800, 'g'], [$items['pommes de terre']['quantity'], $items['pommes de terre']['unit']]);
        self::assertSame([1, 'botte', true], [$items['coriandre']['quantity'], $items['coriandre']['unit'], $items['coriandre']['optional']]);
        self::assertSame([1, 'botte'], [$items['persil']['quantity'], $items['persil']['unit']]);
        self::assertArrayNotHasKey('saumon', $items);
        self::assertSame('recipe', $items['oignon']['origin']);

        // Unités non convertibles : 2 lignes pour le cumin.
        $cumin = array_values(array_filter($list['sections'][2]['items'], static fn (array $i): bool => 'cumin' === $i['label']));
        self::assertEqualsCanonicalizing(['cac', 'pincee'], array_column($cumin, 'unit'));

        // Liste v2 : plus de rubrique « basics » ; un basique au statut inconnu est à acheter, « déjà chez toi » pour
        // ce que couvre l'inventaire.
        self::assertArrayNotHasKey('basics', $list);
        self::assertSame([['label' => 'sel', 'reason' => 'inventory']], array_map(static fn (array $a): array => ['label' => $a['label'], 'reason' => $a['reason']], $list['already_have']));
        self::assertSame(['quantity' => 1, 'unit' => 'bouteille', 'label' => '1 bouteille de 75 cl'], $items['huile d\'olive']['purchase']);
        self::assertSame([9, 0, 9, 0, 0], [$list['item_count'], $list['checked_count'], $list['to_buy_count'], $list['in_cart_count'], $list['not_found_count']]);

        // Conditionnements : ce qu'on achète, ce que les recettes utilisent, le reste du paquet.
        self::assertSame(['quantity' => 2, 'unit' => 'brique', 'label' => '2 briques de 20 cl'], $items['crème fraîche']['purchase']);
        self::assertSame([['quantity' => 30, 'unit' => 'cl'], ['quantity' => 10, 'unit' => 'cl']], [$items['crème fraîche']['used'], $items['crème fraîche']['leftover']]);
        self::assertSame(['1 paquet de 1 kg', ['quantity' => 600, 'unit' => 'g']], [$items['riz']['purchase']['label'], $items['riz']['leftover']]);
        self::assertSame([null, ['quantity' => 600, 'unit' => 'g'], null], [$items['oignon']['purchase'], $items['oignon']['used'], $items['oignon']['leftover']]); // vendu au poids
        self::assertSame('to_buy', $items['oignon']['status']);

        // Ordre alphabétique dans un rayon.
        self::assertSame(['coriandre', 'oignon', 'persil', 'pommes de terre'], array_column($list['sections'][0]['items'], 'label'));
    }

    public function testRegenerationKeepsManualItemsCheckedStateAndExclusions(): void
    {
        $this->givenAcceptedRecipe('Chili', [['oignon', 2, 'piece', 'fruits_legumes'], ['riz', 400, 'g', 'epicerie'], ['ail', 2, 'gousse', 'fruits_legumes']]);
        $list = $this->generateMainList();
        $items = $this->itemsByLabel($list);
        $base = '/shopping-lists/'.$list['id'];

        $checked = $this->request('PATCH', $base.'/items/'.$items['oignon']['id'], ['checked' => true], $this->token);
        self::assertResponseIsSuccessful();
        self::assertSame(['item_count' => 3, 'checked_count' => 1, 'to_buy_count' => 2, 'in_cart_count' => 1, 'not_found_count' => 0], $checked['list']);
        self::assertSame('in_cart', $checked['item']['status']);
        $this->request('DELETE', $base.'/items/'.$items['ail']['id'], null, $this->token);
        self::assertResponseStatusCodeSame(204);
        $manual = $this->request('POST', $base.'/items', ['label' => 'Lait', 'quantity' => 1, 'unit' => 'l'], $this->token);
        self::assertResponseStatusCodeSame(201);
        self::assertSame(['manual', 'cremerie', []], [$manual['item']['origin'], $manual['item']['category'], $manual['item']['sources']]);

        $this->givenAcceptedRecipe('Wok', [['oignon', 1, 'piece', 'fruits_legumes'], ['ail', 1, 'gousse', 'fruits_legumes'], ['courgette', 2, 'piece', 'fruits_legumes']]);
        self::assertTrue($this->request('GET', $base, null, $this->token)['outdated']);

        $list = $this->request('POST', $base.'/regenerate', null, $this->token);
        self::assertResponseIsSuccessful();
        self::assertFalse($list['outdated']);
        $items = $this->itemsByLabel($list);
        self::assertSame([450, true], [$items['oignon']['quantity'], $items['oignon']['checked']]); // quantité recalculée, case gardée
        self::assertArrayNotHasKey('ail', $items);                                               // exclu par l'utilisateur
        self::assertSame([1, 'l', 'manual'], [$items['Lait']['quantity'], $items['Lait']['unit'], $items['Lait']['origin']]);
        self::assertSame([500, 'g'], [$items['courgette']['quantity'], $items['courgette']['unit']]); // 2 pièces × 250 g
    }

    public function testItemRoutes(): void
    {
        $this->givenAcceptedRecipe('Chili', [['oignon', 2, 'piece', 'fruits_legumes'], ['huile d\'olive', 1, 'cas', 'epicerie']]);
        $list = $this->generateMainList();
        $base = '/shopping-lists/'.$list['id'];
        $onion = $this->itemsByLabel($list)['oignon'];

        $body = $this->request('PATCH', $base.'/items/'.$onion['id'], ['quantity' => 5], $this->token);
        self::assertResponseStatusCodeSame(409);
        self::assertSame('recipe_item_readonly', $body['error']);

        // États d'un article (status l'emporte sur checked), y compris sur un article calculé.
        $oil = $this->itemsByLabel($list)['huile d\'olive'];
        $body = $this->request('PATCH', $base.'/items/'.$oil['id'], ['checked' => true], $this->token);
        self::assertResponseIsSuccessful();
        self::assertSame([true, 'in_cart'], [$body['item']['checked'], $body['item']['status']]);
        self::assertSame(['item_count' => 2, 'checked_count' => 1, 'to_buy_count' => 1, 'in_cart_count' => 1, 'not_found_count' => 0], $body['list']);
        $body = $this->request('PATCH', $base.'/items/'.$onion['id'], ['status' => 'not_found', 'checked' => true], $this->token);
        self::assertSame([false, 'not_found'], [$body['item']['checked'], $body['item']['status']]);
        $this->request('PATCH', $base.'/items/'.$onion['id'], ['status' => 'perdu'], $this->token);
        self::assertResponseStatusCodeSame(422);
        // Tri : à prendre, pas trouvé, dans le caddie.
        $this->request('POST', $base.'/items', ['label' => 'cumin'], $this->token);
        $epicerie = array_values(array_filter($this->request('GET', $base, null, $this->token)['sections'], static fn (array $s): bool => 'epicerie' === $s['category']))[0];
        self::assertSame(['cumin', 'huile d\'olive'], array_column($epicerie['items'], 'label'));

        $first = $this->request('POST', $base.'/items', ['label' => 'Papier toilette'], $this->token);
        self::assertResponseStatusCodeSame(201);
        self::assertSame(['hygiene_entretien', null, null], [$first['item']['category'], $first['item']['quantity'], $first['item']['unit']]);
        $this->request('POST', $base.'/items', ['label' => 'yaourt nature', 'quantity' => 4, 'unit' => 'piece'], $this->token);
        $merged = $this->request('POST', $base.'/items', ['label' => 'Yaourt nature', 'quantity' => 2], $this->token);
        self::assertResponseStatusCodeSame(200);
        self::assertSame(6, $merged['item']['quantity']);
        $other = $this->request('POST', $base.'/items', ['label' => 'Bougies d\'anniversaire'], $this->token);
        self::assertSame('autre', $other['item']['category']);

        $edited = $this->request('PATCH', $base.'/items/'.$merged['item']['id'], ['label' => 'yaourt grec', 'quantity' => null, 'category' => 'cremerie'], $this->token);
        self::assertSame(['yaourt grec', null, null], [$edited['item']['label'], $edited['item']['quantity'], $edited['item']['unit']]);

        $this->request('POST', $base.'/items', ['label' => '', 'unit' => 'brouette'], $this->token);
        self::assertResponseStatusCodeSame(422);
        $this->request('PATCH', $base.'/items/'.$onion['id'], ['checked' => 'oui'], $this->token);
        self::assertResponseStatusCodeSame(422);
        $this->request('PATCH', $base.'/items/999999', ['checked' => true], $this->token);
        self::assertResponseStatusCodeSame(404);
    }

    public function testExportText(): void
    {
        $this->givenAcceptedRecipe('Chili', [
            ['oignon', 3, 'piece', 'fruits_legumes'],
            ['coriandre', 1, 'botte', 'fruits_legumes', true],
            ['haricots rouges', 800, 'g', 'epicerie'],
            ['crème fraîche', 20, 'cl', 'cremerie'],
            ['cumin', 1, 'cac', 'epicerie'],
            ['ail', 2, 'gousse', 'fruits_legumes'],
            ['sel', null, null, 'epicerie'],
            ['poivre', null, null, 'epicerie'],
        ]);
        $list = $this->generateMainList();
        $items = $this->itemsByLabel($list);
        $this->request('PATCH', '/shopping-lists/'.$list['id'].'/items/'.$items['ail']['id'], ['checked' => true], $this->token);
        $this->request('POST', '/shopping-lists/'.$list['id'].'/items', ['label' => 'PQ'], $this->token);

        $this->client->request('GET', '/shopping-lists/'.$list['id'].'/export?format=text', server: ['HTTP_AUTHORIZATION' => 'Bearer '.$this->token]);

        self::assertResponseIsSuccessful();
        self::assertResponseHeaderSame('content-type', 'text/plain; charset=utf-8');
        self::assertSame(<<<TXT
            Courses de la semaine (8 articles)

            Fruits et légumes
            - coriandre : 1 botte (facultatif)
            - oignon : 450 g

            Crèmerie
            - crème fraîche : 1 brique de 20 cl

            Épicerie
            - cumin : 1 c. à c.
            - haricots rouges : 4 boîtes de 240 g
            - poivre
            - sel

            Hygiène et entretien
            - PQ

            TXT, $this->client->getResponse()->getContent());

        $this->request('GET', '/shopping-lists/'.$list['id'].'/export?format=pdf', null, $this->token);
        self::assertResponseStatusCodeSame(422);
    }

    public function testTopUpAndEventListsThroughTools(): void
    {
        FakeGemini::queueFunctionCall('generate_shopping_list', ['type' => 'event', 'name' => 'Apéro samedi (10 pers.)']);
        FakeGemini::queueFunctionCall('add_list_items', ['list_id' => 0, 'items' => []]); // list_id inconnu → erreur renvoyée
        FakeGemini::queueText('C\'est prêt.');
        $turn = $this->say('Apéro samedi pour 10');
        $card = $turn['messages'][1]['blocks'][0];
        self::assertSame(['shopping_list', 'event', 'Apéro samedi (10 pers.)', 0], [$card['type'], $card['list']['type'], $card['list']['name'], $card['list']['item_count']]);
        $listId = $card['list']['id'];

        FakeGemini::queueFunctionCall('add_list_items', ['list_id' => $listId, 'items' => [['label' => 'chips', 'quantity' => 4, 'unit' => 'sachet', 'category' => 'epicerie'], ['label' => 'bière', 'quantity' => 12]]]);
        FakeGemini::queueFunctionCall('add_list_items', ['list_id' => $listId, 'items' => [['label' => 'citron vert', 'quantity' => 3]]]);
        FakeGemini::queueText('Ajouté !');
        $blocks = $this->say('Ajoute chips, bières et citrons verts')['messages'][1]['blocks'];

        self::assertSame(['shopping_list', 'text'], array_column($blocks, 'type')); // une seule carte par liste
        self::assertSame(3, $blocks[0]['list']['item_count']);
        $list = $this->request('GET', '/shopping-lists/'.$listId, null, $this->token);
        self::assertNull($list['generated_at']);
        self::assertSame(['fruits_legumes', 'epicerie', 'boissons'], array_column($list['sections'], 'category'));
        self::assertSame('assistant', $list['sections'][0]['items'][0]['origin']);

        $detail = $this->request('GET', '/sessions/'.$this->session['id'], null, $this->token);
        self::assertSame([['id' => $listId, 'type' => 'event', 'name' => 'Apéro samedi (10 pers.)', 'status' => 'active', 'item_count' => 3, 'checked_count' => 0, 'to_buy_count' => 3, 'in_cart_count' => 0, 'not_found_count' => 0]], $detail['shopping_lists']);

        // Le contexte de l'IA connaît la liste.
        FakeGemini::queueText('OK');
        $this->say('Merci');
        self::assertStringContainsString('event « Apéro samedi (10 pers.) » (list_id '.$listId.', 3 articles : 3 à prendre, 0 dans le caddie, 0 pas trouvés)', end(FakeGemini::$requests)['body']['systemInstruction']['parts'][0]['text']);
    }

    public function testMainListWithoutAcceptedRecipeIsRefusedToTheAssistant(): void
    {
        FakeGemini::queueFunctionCall('generate_shopping_list', ['type' => 'main']);
        FakeGemini::queueText('Validons d\'abord des recettes.');

        $blocks = $this->say('Fais la liste')['messages'][1]['blocks'];

        self::assertSame(['text'], array_column($blocks, 'type'));
        $response = end(FakeGemini::$requests[1 + 1]['body']['contents'])['parts'][0]['functionResponse']['response'];
        self::assertStringContainsString('Aucune recette acceptée', $response['error']);
    }

    public function testMarkRecipeCookedAndShelfLifeInContext(): void
    {
        $recipe = $this->givenAcceptedRecipe('Saumon grillé', [['saumon', 300, 'g', 'boucherie_poissonnerie'], ['riz', 200, 'g', 'epicerie']]);
        FakeGemini::queueFunctionCall('mark_recipe_cooked', ['recipe_id' => $recipe->getId()]);
        FakeGemini::queueText('Bon appétit !');

        $this->say('J\'ai fait le saumon');

        $system = FakeGemini::$requests[1]['body']['systemInstruction']['parts'][0]['text'];
        self::assertStringContainsString('Durées de conservation indicatives (référentiel) des produits frais de la session : saumon 2 j', $system);
        self::assertTrue($this->request('GET', '/sessions/'.$this->session['id'], null, $this->token)['recipes'][0]['cooked']);
    }

    public function testAccessControlAndArchivedSessions(): void
    {
        $this->givenAcceptedRecipe('Chili', [['oignon', 2, 'piece', 'fruits_legumes']]);
        $list = $this->generateMainList();

        $bob = $this->registerUser('bob@example.com');
        $this->request('GET', '/shopping-lists/'.$list['id'], null, $bob);
        self::assertResponseStatusCodeSame(404);

        FakeGemini::queueText('Nouvelle session');
        $this->request('POST', '/sessions', ['type' => 'shopping'], $this->token); // archive la session
        $archived = $this->request('GET', '/shopping-lists/'.$list['id'], null, $this->token);
        self::assertTrue($archived['read_only']);
        $body = $this->request('POST', '/shopping-lists/'.$list['id'].'/items', ['label' => 'lait'], $this->token);
        self::assertResponseStatusCodeSame(409);
        self::assertSame('session_archived', $body['error']);
    }

    public function testPiecesAreConvertedToGramsInTheListAndInventoryDeduction(): void
    {
        // Ancienne recette (avant la règle des poids) encore en pièces.
        $this->givenAcceptedRecipe('Ratatouille', [
            ['courgette', 3, 'piece', 'fruits_legumes'],  // 3 × 250 g
            ['carotte', 2, 'piece', 'fruits_legumes'],    // 2 × 100 g
            ['carotte', 250, 'g', 'fruits_legumes'],
            ['œuf', 4, 'piece', 'cremerie'],              // les œufs restent en pièces
            ['laurier', 1, 'piece', 'epicerie'],
            ['ail', 2, 'gousse', 'fruits_legumes'],       // l'ail reste en gousses
            ['céleri', 1, 'piece', 'fruits_legumes'],     // poids moyen inconnu : reste en pièce
        ]);
        $this->givenInventory([['courgette', 1, 'piece']]); // déduite en grammes (250 g)

        $items = $this->itemsByLabel($this->generateMainList());

        self::assertSame([500, 'g', ['quantity' => 250, 'unit' => 'g']], [$items['courgette']['quantity'], $items['courgette']['unit'], $items['courgette']['inventory_deducted']]);
        self::assertSame([450, 'g'], [$items['carotte']['quantity'], $items['carotte']['unit']]);
        self::assertSame([4, 'piece'], [$items['œuf']['quantity'], $items['œuf']['unit']]);
        self::assertSame([1, 'piece'], [$items['laurier']['quantity'], $items['laurier']['unit']]);
        self::assertSame([2, 'gousse'], [$items['ail']['quantity'], $items['ail']['unit']]);
        self::assertSame([1, 'piece'], [$items['céleri']['quantity'], $items['céleri']['unit']]);
    }

    public function testItemsAddedByTheAssistantInPiecesAreConvertedToGrams(): void
    {
        $this->givenAcceptedRecipe('Chili', [['riz', 400, 'g', 'epicerie']]);
        $list = $this->generateMainList();

        FakeGemini::queueFunctionCall('add_list_items', ['list_id' => $list['id'], 'items' => [
            ['label' => 'carottes', 'quantity' => 3, 'unit' => 'piece'],
            ['label' => 'oeufs', 'quantity' => 6, 'unit' => 'piece'],
            ['label' => 'papier toilette', 'quantity' => 1, 'unit' => 'piece'],
        ]]);
        FakeGemini::queueText('Ajouté.');
        $this->say('Ajoute 3 carottes, 6 œufs et du PQ');

        $items = $this->itemsByLabel($this->request('GET', '/shopping-lists/'.$list['id'], null, $this->token));
        self::assertSame([300, 'g', 'assistant'], [$items['carottes']['quantity'], $items['carottes']['unit'], $items['carottes']['origin']]);
        self::assertSame([6, 'piece'], [$items['œufs']['quantity'], $items['œufs']['unit']]); // accents restaurés, œufs en pièces
        self::assertSame([1, 'piece'], [$items['papier toilette']['quantity'], $items['papier toilette']['unit']]);
        $declarations = FakeGemini::$requests[\count(FakeGemini::$requests) - 2]['body']['tools'][0]['functionDeclarations'];
        $addItems = array_values(array_filter($declarations, static fn (array $d): bool => 'add_list_items' === $d['name']))[0];
        self::assertStringContainsString('Poids (g, kg)', $addItems['parameters']['properties']['items']['items']['properties']['unit']['description']);
    }

    /** @return array<string, mixed> */
    private function generateMainList(): array
    {
        // 1er appel : question groupée sur les basiques si besoin (pantry_check_needed) ; 2e appel : la liste.
        FakeGemini::queueFunctionCall('generate_shopping_list', ['type' => 'main']);
        FakeGemini::queueFunctionCall('generate_shopping_list', ['type' => 'main']);
        FakeGemini::queueText('Voici ta liste.');
        $turn = $this->say('Fais-moi la liste de courses');
        $card = $turn['messages'][1]['blocks'][0];
        self::assertSame('shopping_list', $card['type']);

        $list = $this->request('GET', '/shopping-lists/'.$card['list']['id'], null, $this->token);
        self::assertResponseIsSuccessful();
        self::assertSame($card['list']['item_count'], $list['item_count']);

        return $list;
    }

    /**
     * @param list<array{0: string, 1: int|float|null, 2: ?string, 3: string, 4?: bool}> $ingredients
     */
    private function givenAcceptedRecipe(string $title, array $ingredients, SessionRecipeStatus $status = SessionRecipeStatus::Accepted): Recipe
    {
        $em = $this->em();
        $session = $em->find(ShoppingSession::class, $this->session['id']);
        $data = RecipeFixtures::chili(['title' => $title, 'ingredients' => array_map(static fn (array $i): array => ['name' => $i[0], 'quantity' => $i[1], 'unit' => $i[2], 'category' => $i[3], 'optional' => $i[4] ?? false], $ingredients)]);
        $recipe = new Recipe($data, $session->getUser(), 'recipe_v1');
        $sessionRecipe = new SessionRecipe($session, $recipe, 1, ++$this->position, []);
        $sessionRecipe->decide($status);
        $em->persist($recipe);
        $em->persist($sessionRecipe);
        $em->flush();

        return $recipe;
    }

    /** @param list<array{0: string, 1: int|float|null, 2: ?string}> $items */
    private function givenInventory(array $items): void
    {
        $em = $this->em();
        $session = $em->find(ShoppingSession::class, $this->session['id']);
        foreach ($items as [$label, $quantity, $unit]) {
            $em->persist(new InventoryItem($session, $label, null === $quantity ? null : (float) $quantity, $unit));
        }
        $em->flush();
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
    private function say(string $text): array
    {
        $turn = $this->request('POST', \sprintf('/sessions/%d/messages', $this->session['id']), ['text' => $text], $this->token);
        self::assertResponseIsSuccessful();

        return $turn;
    }

    private function em(): EntityManagerInterface
    {
        return self::getContainer()->get(EntityManagerInterface::class);
    }
}
