<?php

declare(strict_types=1);

namespace App\Tests\Functional;

use App\Tests\Support\FakeGemini;
use App\Tests\Support\RecipeFixtures;

/** Tâches « à prévoir » avec alarme (spec 13) : tâches auto, recalcul, gestes manuels, outils de l'IA, réglages. */
final class PrepTaskTest extends ApiTestCase
{
    private string $token;

    /** @var array<string, mixed> */
    private array $session;

    protected function setUp(): void
    {
        parent::setUp();
        $this->token = $this->registerUser();
        FakeGemini::queueText('Salut !');
        $this->session = $this->request('POST', '/sessions', ['type' => 'shopping'], $this->token);
    }

    public function testAutoTasksFollowTheMealTheSettingsAndEdits(): void
    {
        $recipeId = $this->proposeAndAccept();

        // Carte « à prévoir » dans le tour d'acceptation, avant le texte de l'IA ; triées par heure.
        $tasks = $this->turn['messages'][1]['blocks'][0]['tasks'];
        self::assertSame(['prep_tasks', 'text'], array_column($this->turn['messages'][1]['blocks'], 'type'));
        self::assertSame([
            'id' => $tasks[0]['id'],
            'recipe_id' => $recipeId,
            'recipe_title' => 'Chili au poulet',
            'kind' => 'thaw',
            'label' => 'Sortir du congélateur : poulet surgelé',
            'details' => 'Au frigo, dans une assiette, environ 12 h avant.',
            'due_at' => $this->at('today 19:00'),
            'meal_at' => $this->at('tomorrow 19:30'),
            'remind' => true,
            'done' => false,
            'source' => 'auto',
            'edited' => false,
        ], $tasks[0]);
        self::assertSame(['marinate', 'Mettre le poulet à mariner', $this->at('tomorrow 15:30')], [$tasks[1]['kind'], $tasks[1]['label'], $tasks[1]['due_at']]);
        self::assertCount(2, $tasks); // kind et lead_minutes invalides ignorés
        // L'IA les voit dès ce tour.
        self::assertStringContainsString('« Sortir du congélateur : poulet surgelé » pour « Chili au poulet »', $this->systemInstruction());

        // Midi : la marinade avance, la décongélation reste la veille au soir.
        $card = $this->request('PATCH', $this->recipeUri($recipeId), ['planned_meal' => 'lunch'], $this->token)['recipe'];
        self::assertSame([$recipeId, 'lunch'], [$card['recipe']['id'], $card['planned_meal']]); // pas de variante
        self::assertSame([$this->at('today 19:00'), $this->at('tomorrow 08:30')], array_column($this->tasks(), 'due_at'));

        // Réglages : midi à 12 h, « la veille au soir » à 20 h.
        self::assertSame(['lunch_time' => '12:30', 'dinner_time' => '19:30', 'evening_hour' => 19], $this->request('GET', '/me/settings', null, $this->token));
        $settings = $this->request('PATCH', '/me/settings', ['lunch_time' => '12:00', 'evening_hour' => 20], $this->token);
        self::assertSame(['lunch_time' => '12:00', 'dinner_time' => '19:30', 'evening_hour' => 20], $settings);
        self::assertSame([$this->at('today 20:00'), $this->at('tomorrow 08:00')], array_column($this->tasks(), 'due_at'));

        // Tâche modifiée à la main : plus recalculée.
        $thaw = $this->tasks()[0];
        $edited = $this->request('PATCH', $this->taskUri($thaw['id']), ['due_at' => $this->at('tomorrow 07:00')], $this->token)['task'];
        self::assertSame([true, $this->at('tomorrow 07:00')], [$edited['edited'], $edited['due_at']]);
        $this->request('PATCH', $this->recipeUri($recipeId), ['planned_date' => $this->day('+2 days')], $this->token);
        $tasks = $this->tasks();
        self::assertSame([$this->at('tomorrow 07:00'), $this->at('+2 days 08:00')], array_column($tasks, 'due_at'));
        self::assertSame($this->at('+2 days 12:00'), $tasks[1]['meal_at']);

        foreach ([['lunch_time' => '25:00'], ['evening_hour' => 24], ['dinner_time' => 19], []] as $body) {
            $this->request('PATCH', '/me/settings', $body, $this->token);
            self::assertResponseStatusCodeSame(422, json_encode($body));
        }
        $this->request('PATCH', $this->recipeUri($recipeId), ['planned_meal' => 'brunch'], $this->token);
        self::assertResponseStatusCodeSame(422);

        // Cuisinée → tâches faites ; retirée → tâches supprimées.
        $this->request('PATCH', $this->recipeUri($recipeId), ['cooked' => true], $this->token);
        self::assertSame([true, true], array_column($this->tasks(), 'done'));
        $this->request('DELETE', $this->recipeUri($recipeId), null, $this->token);
        self::assertSame([], $this->tasks());
    }

    public function testManualTasks(): void
    {
        $free = $this->request('POST', $this->tasksUri(), ['label' => 'Sortir le beurre', 'due_at' => $this->at('tomorrow 08:00'), 'kind' => 'prep', 'details' => 'Pour le gâteau'], $this->token);
        self::assertResponseStatusCodeSame(201);
        self::assertSame([null, null, 'prep', 'Pour le gâteau', $this->at('tomorrow 08:00'), null, true, false, 'user', false], [
            $free['task']['recipe_id'], $free['task']['recipe_title'], $free['task']['kind'], $free['task']['details'], $free['task']['due_at'], $free['task']['meal_at'],
            $free['task']['remind'], $free['task']['done'], $free['task']['source'], $free['task']['edited'],
        ]);
        $later = $this->request('POST', $this->tasksUri(), ['label' => 'Acheter du pain', 'due_at' => null, 'remind' => false], $this->token)['task'];
        $early = $this->request('POST', $this->tasksUri(), ['label' => 'Appeler le boucher', 'due_at' => (new \DateTimeImmutable('today 09:00', new \DateTimeZone('Europe/Paris')))->format('Y-m-d\TH:i')], $this->token)['task'];
        self::assertSame($this->at('today 09:00'), $early['due_at']); // sans décalage : heure de l'utilisateur
        self::assertSame([$early['id'], $free['task']['id'], $later['id']], array_column($this->tasks(), 'id')); // null en dernier

        $task = $this->request('PATCH', $this->taskUri($free['task']['id']), ['done' => true, 'remind' => false, 'details' => null], $this->token)['task'];
        self::assertSame([true, false, null, false], [$task['done'], $task['remind'], $task['details'], $task['edited']]);
        self::assertTrue($this->request('PATCH', $this->taskUri($free['task']['id']), ['label' => 'Sortir le beurre doux'], $this->token)['task']['edited']);

        foreach ([[], ['label' => ''], ['due_at' => 'demain'], ['done' => 'yes'], ['details' => str_repeat('x', 301)]] as $body) {
            $this->request('PATCH', $this->taskUri($free['task']['id']), $body, $this->token);
            self::assertResponseStatusCodeSame(422, json_encode($body));
        }
        foreach ([['due_at' => null], ['label' => 'x', 'kind' => 'bake'], ['label' => 'x', 'recipe_id' => 999999]] as $body) {
            $this->request('POST', $this->tasksUri(), $body, $this->token);
            self::assertResponseStatusCodeSame(422, json_encode($body));
        }

        $this->request('DELETE', $this->taskUri($later['id']), null, $this->token);
        self::assertResponseStatusCodeSame(204);
        $this->request('DELETE', $this->taskUri($later['id']), null, $this->token);
        self::assertResponseStatusCodeSame(404);
        $this->request('GET', $this->tasksUri(), null, $this->registerUser('bob@example.com'));
        self::assertResponseStatusCodeSame(404);
    }

    public function testAssistantManagesTasks(): void
    {
        $recipeId = $this->proposeAndAccept();
        self::assertStringContainsString('il est ', $this->systemInstruction()); // heure du jour dans le contexte

        // « Rappelle-moi de sortir le beurre demain à 8 h » + une tâche liée à la recette, qui suit son repas.
        $tomorrow = $this->day('+1 day');
        FakeGemini::queueFunctionCall('add_prep_task', ['label' => 'Sortir le beurre', 'due_at' => $tomorrow.'T08:00', 'kind' => 'prep']);
        FakeGemini::queueFunctionCall('add_prep_task', ['label' => 'Préparer la sauce', 'recipe_id' => $recipeId, 'lead_minutes' => 60]);
        FakeGemini::queueText('C\'est noté, alarmes posées.');
        $blocks = $this->say('Rappelle-moi de sortir le beurre demain à 8 h, et de préparer la sauce une heure avant')['messages'][1]['blocks'];
        self::assertSame(['prep_tasks', 'text'], array_column($blocks, 'type'));
        self::assertSame([['Sortir le beurre', 'ai', $this->at('tomorrow 08:00')], ['Préparer la sauce', 'ai', $this->at('tomorrow 18:30')]],
            array_map(static fn (array $t): array => [$t['label'], $t['source'], $t['due_at']], $blocks[0]['tasks']));
        self::assertStringContainsString('« Préparer la sauce » pour « Chili au poulet » — ', $this->lastFunctionResponse()['task']);
        $butter = $blocks[0]['tasks'][0]['id'];

        // Le jour de la recette change : la tâche liée suit.
        FakeGemini::queueFunctionCall('set_recipe_plan', ['recipe_id' => $recipeId, 'planned_meal' => 'lunch']);
        FakeGemini::queueText('OK, ce sera le midi.');
        $blocks = $this->say('On le mangera le midi')['messages'][1]['blocks'];
        self::assertSame(['recipe', 'prep_tasks', 'text'], array_column($blocks, 'type'));
        self::assertSame('lunch', $blocks[0]['planned_meal']);
        self::assertContains($this->at('tomorrow 11:30'), array_column($blocks[1]['tasks'], 'due_at'));

        // Décaler, marquer faite, supprimer.
        FakeGemini::queueFunctionCall('update_prep_task', ['task_id' => $butter, 'due_at' => $tomorrow.'T07:30']);
        FakeGemini::queueText('Décalé.');
        $tasks = $this->say('Plutôt 7 h 30')['messages'][1]['blocks'][0]['tasks'];
        self::assertSame([[$butter, $this->at('tomorrow 07:30'), true]], array_map(static fn (array $t): array => [$t['id'], $t['due_at'], $t['edited']], $tasks));
        self::assertStringContainsString('(task_id '.$butter.', alarme)', $this->systemInstruction());

        FakeGemini::queueFunctionCall('remove_prep_task', ['task_id' => $butter]);
        FakeGemini::queueText('Supprimé.');
        self::assertSame(['text'], array_column($this->say('Enlève le rappel du beurre')['messages'][1]['blocks'], 'type'));
        self::assertNotContains($butter, array_column($this->tasks(), 'id'));

        foreach ([
            ['add_prep_task', ['label' => 'x']],
            ['add_prep_task', ['label' => 'x', 'due_at' => 'demain']],
            ['update_prep_task', ['task_id' => 999999, 'done' => true]],
            ['remove_prep_task', ['task_id' => $butter]],
        ] as [$tool, $args]) {
            FakeGemini::queueFunctionCall($tool, $args);
            FakeGemini::queueText('?');
            $this->say('…');
            self::assertSame('error', $this->lastFunctionResponse()['status'], $tool);
        }
    }

    public function testListCatchesUpRecipesAcceptedBeforeTasksExisted(): void
    {
        $this->proposeAndAccept();
        $db = self::getContainer()->get(\Doctrine\DBAL\Connection::class);
        $db->executeStatement('DELETE FROM prep_task'); // comme une recette acceptée avant la mise en production
        self::assertSame(['thaw', 'marinate'], array_column($this->tasks(), 'kind'));
    }

    public function testFrozenInventoryCreatesAThawTask(): void
    {
        $recipeId = $this->proposeAndAccept(['ingredients' => [
            ['name' => 'poulet', 'quantity' => 900, 'unit' => 'g', 'category' => 'boucherie_poissonnerie', 'optional' => false],
            ['name' => 'riz', 'quantity' => 480, 'unit' => 'g', 'category' => 'epicerie', 'optional' => false],
        ], 'advance_prep' => []]);
        self::assertSame([], $this->tasks());

        FakeGemini::queueFunctionCall('set_inventory', ['items' => [['label' => 'poulet', 'quantity' => 1, 'unit' => 'kg', 'frozen' => true]]]);
        FakeGemini::queueText('Noté.');
        $blocks = $this->say('J\'ai du poulet au congélateur')['messages'][1]['blocks'];
        self::assertSame(['prep_tasks', 'text'], array_column($blocks, 'type'));
        self::assertSame([['thaw', $recipeId]], array_map(static fn (array $t): array => [$t['kind'], $t['recipe_id']], $blocks[0]['tasks']));
    }

    public function testDeletedAutoTaskDoesNotComeBack(): void
    {
        // Bug prod (session 27, 30/11) : la tâche auto supprimée revenait au GET suivant ou après un tour.
        $recipeId = $this->proposeAndAccept();
        [$thaw, $marinate] = $this->tasks();
        self::assertSame(['thaw', 'marinate'], [$thaw['kind'], $marinate['kind']]);

        $this->request('DELETE', $this->taskUri($thaw['id']), null, $this->token);
        self::assertResponseStatusCodeSame(204);
        self::assertSame([$marinate['id']], array_column($this->tasks(), 'id'));
        $this->request('PATCH', $this->recipeUri($recipeId), ['planned_meal' => 'lunch'], $this->token); // recalcul
        self::assertSame([$marinate['id']], array_column($this->tasks(), 'id'));

        // Par l'IA : pareil, même après un tour qui recalcule.
        FakeGemini::queueFunctionCall('remove_prep_task', ['task_id' => $marinate['id']]);
        FakeGemini::queueText('Supprimé.');
        $this->say('Enlève la marinade');
        FakeGemini::queueFunctionCall('set_recipe_plan', ['recipe_id' => $recipeId, 'planned_meal' => 'dinner']);
        FakeGemini::queueText('OK.');
        self::assertSame(['recipe', 'text'], array_column($this->say('Finalement le soir')['messages'][1]['blocks'], 'type'));
        self::assertSame([], $this->tasks());

        // Nouvelle raison (autre ingrédient à décongeler après une édition) : nouvelle tâche.
        $card = $this->request('PATCH', $this->recipeUri($recipeId), ['ingredients' => [
            ['name' => 'poulet surgelé', 'quantity' => 900, 'unit' => 'g', 'category' => 'surgeles'],
            ['name' => 'crevettes surgelées', 'quantity' => 300, 'unit' => 'g', 'category' => 'surgeles'],
            ['name' => 'haricots rouges', 'quantity' => 800, 'unit' => 'g', 'category' => 'epicerie'],
        ]], $this->token)['recipe'];
        self::assertNotSame($recipeId, $card['recipe']['id']); // variante : même recette de session
        self::assertSame([['thaw', 'Sortir du congélateur : crevettes surgelées']], array_map(static fn (array $t): array => [$t['kind'], $t['label']], $this->tasks()));
    }

    public function testFrozenVegetablesAreNeverThawedUnlessTheRecipeAsks(): void
    {
        // Constaté en prod (30/11) : « Sortir du congélateur : oignons », « poivrons », « épinards surgelés ».
        FakeGemini::queueFunctionCall('set_inventory', ['items' => [
            ['label' => 'oignons', 'frozen' => true], ['label' => 'poivrons', 'frozen' => true], ['label' => 'épinards surgelés', 'frozen' => true],
            ['label' => 'aiguillettes de poulet', 'frozen' => true],
        ]]);
        FakeGemini::queueText('Noté.');
        $this->say('Au congélateur : oignons, poivrons, épinards et aiguillettes de poulet');

        $this->proposeAndAccept(['ingredients' => [
            ['name' => 'aiguillettes de poulet', 'quantity' => 900, 'unit' => 'g', 'category' => 'boucherie_poissonnerie', 'optional' => false],
            ['name' => 'oignon', 'quantity' => 300, 'unit' => 'g', 'category' => 'fruits_legumes', 'optional' => false],
            ['name' => 'poivron', 'quantity' => 450, 'unit' => 'g', 'category' => 'fruits_legumes', 'optional' => false],
            ['name' => 'épinards surgelés', 'quantity' => 600, 'unit' => 'g', 'category' => 'surgeles', 'optional' => false],
        ], 'advance_prep' => [['kind' => 'thaw', 'label' => 'Décongeler les épinards au frigo pour les égoutter', 'lead_minutes' => 720]]]);

        $expected = [
            ['thaw', 'Sortir du congélateur : aiguillettes de poulet'],
            ['thaw', 'Décongeler les épinards au frigo pour les égoutter'],
        ];
        self::assertSame($expected, array_map(static fn (array $t): array => [$t['kind'], $t['label']], $this->tasks()));

        // Tâche fautive créée par acce173 : supprimée au recalcul suivant (ouverture de l'écran).
        $db = self::getContainer()->get(\Doctrine\DBAL\Connection::class);
        $db->executeStatement("INSERT INTO prep_task (session_id, session_recipe_id, kind, label, due_at, lead_minutes, auto_key, remind, done, source, edited, created_at, updated_at)
            SELECT session_id, id, 'thaw', 'Sortir du congélateur : oignon', NOW(), 720, 'thaw:oignon', 1, 0, 'auto', 0, NOW(), NOW() FROM session_recipe WHERE session_id = ?", [$this->session['id']]);
        self::assertSame($expected, array_map(static fn (array $t): array => [$t['kind'], $t['label']], $this->tasks()));
    }

    /** @var array<string, mixed> dernier tour d'acceptation */
    private array $turn = [];

    /** @param array<string, mixed> $overrides */
    private function proposeAndAccept(array $overrides = []): int
    {
        FakeGemini::queueFunctionCall('propose_recipe', ['brief' => 'poulet', 'meals_covered' => 3, 'suggested_day' => 2]);
        // Étapes qui citent et découpent chaque ingrédient (contrôle des étapes, spec 14).
        $names = array_column($overrides['ingredients'] ?? [['name' => 'poulet surgelé'], ['name' => 'haricots rouges']], 'name');
        $overrides += ['steps' => [...array_map(static fn (string $n): string => 'Coupe '.$n.' en morceaux de 2 cm.', $names), 'Fais mijoter le tout 30 min.']];
        FakeGemini::queueJson(RecipeFixtures::chili($overrides + [
            'title' => 'Chili au poulet',
            'suggested_day' => 2,
            'ingredients' => [
                ['name' => 'poulet surgelé', 'quantity' => 900, 'unit' => 'g', 'category' => 'surgeles', 'optional' => false],
                ['name' => 'haricots rouges', 'quantity' => 800, 'unit' => 'g', 'category' => 'epicerie', 'optional' => false],
            ],
            'advance_prep' => [
                ['kind' => 'marinate', 'label' => 'Mettre le poulet à mariner', 'lead_minutes' => 240],
                ['kind' => 'bake', 'label' => 'Inconnu', 'lead_minutes' => 720],
                ['kind' => 'prep', 'label' => 'Trop court', 'lead_minutes' => 5],
            ],
        ]));
        FakeGemini::queueText('Ça te va ?');
        $recipeId = $this->say('Une idée ?')['messages'][1]['blocks'][0]['recipe']['id'];

        FakeGemini::queueText('Super !');
        $this->turn = $this->request('POST', \sprintf('/sessions/%d/recipes/%d/accept', $this->session['id'], $recipeId), [], $this->token);
        self::assertResponseIsSuccessful();

        return $recipeId;
    }

    /** @return list<array<string, mixed>> */
    private function tasks(): array
    {
        return $this->request('GET', $this->tasksUri(), null, $this->token)['tasks'];
    }

    private function tasksUri(): string
    {
        return \sprintf('/sessions/%d/prep-tasks', $this->session['id']);
    }

    private function taskUri(int $taskId): string
    {
        return $this->tasksUri().'/'.$taskId;
    }

    private function recipeUri(int $recipeId): string
    {
        return \sprintf('/sessions/%d/recipes/%d', $this->session['id'], $recipeId);
    }

    /** « today 19:00 » → ISO 8601 avec décalage, à Paris. */
    private function at(string $when): string
    {
        return (new \DateTimeImmutable($when, new \DateTimeZone('Europe/Paris')))->format(\DateTimeInterface::ATOM);
    }

    private function day(string $modifier): string
    {
        return (new \DateTimeImmutable('today '.$modifier, new \DateTimeZone('Europe/Paris')))->format('Y-m-d');
    }

    private function systemInstruction(): string
    {
        return end(FakeGemini::$requests)['body']['systemInstruction']['parts'][0]['text'];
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
}
