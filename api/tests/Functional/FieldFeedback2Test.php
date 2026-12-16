<?php

declare(strict_types=1);

namespace App\Tests\Functional;

use App\Conversation\Status\TurnStatus;
use App\Entity\ShoppingSession;
use App\Tests\Support\FakeGemini;
use App\Tests\Support\RecipeFixtures;
use Doctrine\ORM\EntityManagerInterface;

/** Retours terrain n°2, lot 1 (spec 14) : précision des étapes, surgelés, courses optionnelles, statuts réels. */
final class FieldFeedback2Test extends ApiTestCase
{
    private string $token;

    protected function setUp(): void
    {
        parent::setUp();
        $this->token = $this->registerUser();
    }

    public function testStepsMustUseEveryIngredientAndSayHowToCutIt(): void
    {
        $session = $this->startSession();
        $ingredients = [
            ['name' => 'poulet', 'quantity' => 400, 'unit' => 'g', 'category' => 'boucherie_poissonnerie', 'optional' => false],
            ['name' => 'courgette', 'quantity' => 400, 'unit' => 'g', 'category' => 'fruits_legumes', 'optional' => false],
            ['name' => 'riz', 'quantity' => 160, 'unit' => 'g', 'category' => 'epicerie', 'optional' => false],
            ['name' => 'sel', 'quantity' => null, 'unit' => null, 'category' => 'epicerie', 'optional' => false],
            ['name' => 'persil', 'quantity' => 1, 'unit' => 'botte', 'category' => 'fruits_legumes', 'optional' => true],
        ];
        $vague = RecipeFixtures::chili(['title' => 'Poulet courgettes', 'servings' => 2, 'meals_covered' => 1, 'ingredients' => $ingredients,
            'steps' => ['Fais dorer le poulet 10 min.', 'Ajoute les courgettes et cuis 10 min.']]);
        $precise = ['steps' => [
            'Coupe le poulet en morceaux de 2 cm et les courgettes en rondelles de 5 mm.',
            'Fais cuire le riz 10 min dans l\'eau bouillante.',
            'Fais dorer le poulet 10 min, ajoute les courgettes, sale et cuis encore 12 min.',
        ]] + $vague;
        FakeGemini::queueFunctionCall('propose_recipe', ['brief' => 'poulet courgettes', 'servings' => 2]);
        FakeGemini::queueJson($vague);
        FakeGemini::queueJson($precise);
        FakeGemini::queueText('Voici !');

        $card = $this->say($session, 'Une idée ?')['messages'][1]['blocks'][0];

        $retry = FakeGemini::$requests[3]['body']['contents'][2]['parts'][0]['text'];
        self::assertStringContainsString('« riz » n\'apparaît dans aucune étape', $retry);
        self::assertStringContainsString('« sel » n\'apparaît dans aucune étape', $retry);
        self::assertStringContainsString('aucune étape ne dit comment découper « poulet »', $retry);
        self::assertStringContainsString('aucune étape ne dit comment découper « courgette »', $retry);
        self::assertStringNotContainsString('persil', $retry); // facultatif
        self::assertSame($precise['steps'][0], $card['recipe']['steps'][0]);
        self::assertStringContainsString('PRÉPARATION EXPLICITE', FakeGemini::$requests[2]['body']['systemInstruction']['parts'][0]['text']); // recipe_v12, repris dans recipe_v13
    }

    public function testFrozenVegetablesAreCookedFromFrozenWithTheReferenceTip(): void
    {
        $session = $this->startSession();
        FakeGemini::queueFunctionCall('set_inventory', ['items' => [['label' => 'poivrons', 'frozen' => true]]]);
        FakeGemini::queueText('Noté.');
        $this->say($session, 'J\'ai des poivrons au congélateur');

        $ingredients = [
            ['name' => 'épinards surgelés', 'quantity' => 600, 'unit' => 'g', 'category' => 'surgeles', 'optional' => false],
            ['name' => 'poivron', 'quantity' => 300, 'unit' => 'g', 'category' => 'fruits_legumes', 'optional' => false],
            ['name' => 'œuf', 'quantity' => 4, 'unit' => 'piece', 'category' => 'cremerie', 'optional' => false],
        ];
        $thawed = RecipeFixtures::chili(['title' => 'Gratin', 'servings' => 2, 'meals_covered' => 1, 'ingredients' => $ingredients, 'steps' => [
            'Laisse décongeler les épinards 2 h.',
            'Coupe le poivron en lanières et fais-le revenir 8 min.',
            'Mélange les épinards, le poivron et les œufs battus, enfourne 20 min.',
        ]]);
        $fixed = $thawed;
        $fixed['steps'][0] = 'Fais cuire les épinards 10 min à feu moyen, puis égoutte-les bien.';
        FakeGemini::queueFunctionCall('propose_recipe', ['brief' => 'gratin', 'servings' => 2]);
        FakeGemini::queueJson($thawed);
        FakeGemini::queueJson($fixed);
        FakeGemini::queueText('Voici !');

        $card = $this->say($session, 'Un gratin ?')['messages'][1]['blocks'][0];

        $generation = FakeGemini::$requests[\count(FakeGemini::$requests) - 3]['body'];
        $system = $generation['systemInstruction']['parts'][0]['text'];
        self::assertStringContainsString('- Dans le congélateur de l\'utilisateur : poivrons (à cuire SANS décongeler', $system);
        self::assertStringContainsString('- épinards surgelés : 8 à 10 min de cuisson depuis surgelé.', $system);
        $retry = FakeGemini::$requests[\count(FakeGemini::$requests) - 2]['body']['contents'][2]['parts'][0]['text'];
        self::assertStringContainsString('« épinards surgelés » est surgelé et se cuit SANS décongeler', $retry);

        // Consigne ajoutée à la première étape qui utilise le surgelé.
        self::assertStringEndsWith('Surgelé : cuire sans décongeler à feu moyen, puis à découvert pour évaporer l\'eau, bien égoutter avant un gratin (8 à 10 min depuis surgelé).', $card['recipe']['steps'][0]);
        self::assertStringEndsWith('Surgelé : cuire sans décongeler, à feu vif sans couvercle pour évaporer l\'eau ; saler en fin de cuisson.', $card['recipe']['steps'][1]); // poivron du congélateur
    }

    public function testCookWithWhatIHaveMode(): void
    {
        FakeGemini::queueText('On cuisine avec ce que tu as : dis-moi ce qu\'il y a dans ton frigo.');
        $session = $this->request('POST', '/sessions', ['type' => 'shopping', 'shopping' => 'none'], $this->token);
        self::assertResponseStatusCodeSame(201);
        self::assertSame('none', $session['shopping']);
        self::assertStringContainsString('Courses : AUCUNE', FakeGemini::$requests[0]['body']['systemInstruction']['parts'][0]['text']);
        self::assertStringContainsString('# Cuisiner avec ce qu\'il a', FakeGemini::$requests[0]['body']['systemInstruction']['parts'][0]['text']); // system_v14

        // Pas de liste principale en mode « ce que j'ai » ; une liste d'appoint reste possible.
        FakeGemini::queueFunctionCall('generate_shopping_list', ['type' => 'main']);
        FakeGemini::queueText('Pas de liste.');
        $this->say($session, 'Fais la liste');
        self::assertStringContainsString('set_shopping_mode(list)', $this->lastFunctionResponse()['error']);

        // « Finalement fais-moi la liste » : l'IA bascule.
        FakeGemini::queueFunctionCall('set_shopping_mode', ['mode' => 'list']);
        FakeGemini::queueText('OK, on fait une liste.');
        $this->say($session, 'Finalement fais-moi la liste');
        self::assertSame('list', $this->request('GET', '/sessions/'.$session['id'], null, $this->token)['shopping']);

        // À la main dans l'app.
        self::assertSame('none', $this->request('PATCH', '/sessions/'.$session['id'], ['shopping' => 'none'], $this->token)['shopping']);
        self::assertSame('none', $this->request('GET', '/sessions', null, $this->token)['sessions'][0]['shopping'] ?? $this->request('GET', '/sessions/'.$session['id'], null, $this->token)['shopping']);
        foreach ([['shopping' => 'maybe'], []] as $body) {
            $this->request('PATCH', '/sessions/'.$session['id'], $body, $this->token);
            self::assertResponseStatusCodeSame(422, json_encode($body));
        }
        $this->request('POST', '/sessions', ['type' => 'shopping', 'shopping' => 'maybe'], $this->token);
        self::assertResponseStatusCodeSame(422);

        // Par défaut : liste.
        FakeGemini::queueText('Salut !');
        self::assertSame('list', $this->request('POST', '/sessions', ['type' => 'shopping'], $this->token)['shopping']);
        $this->request('PATCH', '/sessions/'.$session['id'], ['shopping' => 'list'], $this->token);
        self::assertResponseStatusCodeSame(409); // archivée par la nouvelle session
    }

    public function testGreetingFallbackInCookWithWhatIHaveMode(): void
    {
        FakeGemini::queueHttpError(500);
        $session = $this->request('POST', '/sessions', ['type' => 'shopping', 'shopping' => 'none'], $this->token);
        self::assertStringStartsWith('Salut ! On cuisine avec ce que tu as ?', $session['messages'][0]['blocks'][0]['text']);
    }

    public function testTurnStatusFollowsWhatTheServerIsDoing(): void
    {
        $session = $this->startSession();
        $status = self::getContainer()->get(TurnStatus::class);
        $entity = self::getContainer()->get(EntityManagerInterface::class)->find(ShoppingSession::class, $session['id']);
        $seen = [];
        FakeGemini::$onRequest = static function () use ($status, $entity, &$seen): void {
            $seen[] = $status->read($entity);
        };

        $bad = RecipeFixtures::chili();
        $bad['steps'] = ['Mijoter 30 min.'];
        FakeGemini::queueFunctionCall('propose_recipe', ['brief' => 'chili', 'meals_covered' => 3]);
        FakeGemini::queueJson($bad);
        FakeGemini::queueJson(RecipeFixtures::chili());
        FakeGemini::queueText('Voici !');
        $this->say($session, 'Une idée ?');

        self::assertSame([
            ['thinking', 'Je réfléchis à ta demande…'],
            ['recipe', 'Je cherche une recette avec ce que tu as…'],
            ['recipe', 'Je corrige « Chili sin carne »…'],
            ['writing', 'Je rédige ma réponse…'],
        ], array_map(static fn (array $s): array => [$s['phase'], $s['label']], $seen));
        self::assertSame([true, 2, 3], [$seen[0]['active'], $seen[0]['step'], $seen[0]['steps_hint']]); // après « Je lis ta demande… »
        self::assertNotNull($seen[0]['started_at']);
        self::assertSame($seen[3]['step'], $seen[3]['steps_hint']); // rédaction : dernière étape

        // Hors tour : inactif.
        self::assertSame(['active' => false, 'phase' => null, 'label' => null, 'step' => 0, 'steps_hint' => 0, 'started_at' => null],
            $this->request('GET', '/sessions/'.$session['id'].'/turn-status', null, $this->token));
        $this->request('GET', '/sessions/'.$session['id'].'/turn-status', null, $this->registerUser('bob@example.com'));
        self::assertResponseStatusCodeSame(404);
    }

    /** @return array<string, mixed> */
    private function startSession(): array
    {
        FakeGemini::queueText('Salut !');
        $session = $this->request('POST', '/sessions', ['type' => 'shopping'], $this->token);
        self::assertResponseStatusCodeSame(201);

        return $session;
    }

    /** @return array<string, mixed> */
    private function say(array $session, string $text): array
    {
        $turn = $this->request('POST', \sprintf('/sessions/%d/messages', $session['id']), ['text' => $text], $this->token);
        self::assertResponseIsSuccessful();

        return $turn;
    }

    /** @return array<string, mixed> */
    private function lastFunctionResponse(): array
    {
        return end(end(FakeGemini::$requests)['body']['contents'])['parts'][0]['functionResponse']['response'];
    }
}
