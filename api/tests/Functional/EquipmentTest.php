<?php

declare(strict_types=1);

namespace App\Tests\Functional;

use App\Tests\Support\FakeGemini;
use App\Tests\Support\RecipeFixtures;

/** Ustensiles vérifiés, avec leur taille (spec 11 A). */
final class EquipmentTest extends ApiTestCase
{
    private string $token;

    protected function setUp(): void
    {
        parent::setUp();
        $this->token = $this->registerUser();
    }

    public function testEquipmentSizeInMemory(): void
    {
        $created = $this->request('POST', '/me/memory', ['category' => 'ustensile', 'value' => 'airfryer', 'details' => ['taille' => '4 L']], $this->token);
        self::assertResponseStatusCodeSame(201);
        self::assertSame(['airfryer', ['taille' => '4 L']], [$created['item']['value'], $created['item']['details']]);
        $id = $created['item']['id'];

        $patched = $this->request('PATCH', "/me/memory/$id", ['value' => 'airfryer', 'details' => ['taille' => '5,5 L']], $this->token);
        self::assertSame(['taille' => '5,5 L'], $patched['item']['details']);
        self::assertSame(['taille' => '5,5 L'], $this->request('PATCH', "/me/memory/$id", ['value' => 'Airfryer'], $this->token)['item']['details']); // absent : gardé
        self::assertNull($this->request('PATCH', "/me/memory/$id", ['value' => 'airfryer', 'details' => null], $this->token)['item']['details']);

        foreach ([['category' => 'allergie', 'value' => 'noix', 'details' => ['taille' => '4 L']], ['category' => 'ustensile', 'value' => 'wok', 'details' => ['taille' => str_repeat('x', 31)]], ['category' => 'ustensile', 'value' => 'robot', 'details' => ['marque' => 'X']]] as $body) {
            $this->request('POST', '/me/memory', $body, $this->token);
            self::assertResponseStatusCodeSame(422, json_encode($body));
        }
        self::assertNull($this->request('GET', '/me/memory', null, $this->token)['memory'][0]['items'][0]['details'] ?? null);

        // L'IA retient la taille (y compris d'un ustensile déjà connu) et la voit dans le contexte.
        FakeGemini::queueText('Salut !');
        $session = $this->request('POST', '/sessions', ['type' => 'shopping'], $this->token);
        FakeGemini::queueFunctionCall('update_memory', ['action' => 'add', 'category' => 'ustensile', 'value' => 'airfryer', 'details' => ['taille' => '4 L'], 'reason' => 'durable']);
        FakeGemini::queueFunctionCall('update_memory', ['action' => 'add', 'category' => 'ustensile', 'value' => 'cocotte', 'details' => ['taille' => '6 L'], 'reason' => 'durable']);
        FakeGemini::queueText('Noté !');
        $this->request('POST', \sprintf('/sessions/%d/messages', $session['id']), ['text' => 'Mon airfryer fait 4 L, et j\'ai une cocotte de 6 L'], $this->token);
        FakeGemini::queueText('OK');
        $this->request('POST', \sprintf('/sessions/%d/messages', $session['id']), ['text' => 'Merci'], $this->token);
        self::assertStringContainsString('« airfryer (taille : 4 L) », « cocotte (taille : 6 L) »', end(FakeGemini::$requests)['body']['systemInstruction']['parts'][0]['text']);
    }

    public function testUnknownEquipmentIsSentBackToGeminiUnlessTheUserMentionedIt(): void
    {
        $this->request('POST', '/me/memory', ['category' => 'ustensile', 'value' => 'airfryer', 'details' => ['taille' => '4 L']], $this->token);
        FakeGemini::queueText('Salut !');
        $session = $this->request('POST', '/sessions', ['type' => 'shopping'], $this->token);

        FakeGemini::queueFunctionCall('propose_recipe', ['brief' => 'poulet rôti', 'meals_covered' => 3]);
        FakeGemini::queueJson(RecipeFixtures::chili(['equipment' => ['four', 'airfryer', 'poêle']]));
        FakeGemini::queueJson(RecipeFixtures::chili(['equipment' => ['airfryer']]));
        FakeGemini::queueText('Voici !');
        $card = $this->say($session, 'Un poulet ?')['messages'][1]['blocks'][0];

        $retry = FakeGemini::$requests[3]['body']['contents'][2]['parts'][0]['text'];
        self::assertStringContainsString('equipment : « four » n\'est pas dans les ustensiles de l\'utilisateur (connus : airfryer (4 L) ;', $retry);
        self::assertSame(['airfryer'], $card['recipe']['equipment']);
        self::assertStringContainsString('N\'utilise QUE des ustensiles du profil', FakeGemini::$requests[2]['body']['systemInstruction']['parts'][0]['text']); // recipe_v9
        self::assertStringContainsString('airfryer (taille : 4 L)', FakeGemini::$requests[2]['body']['systemInstruction']['parts'][0]['text']);
        self::assertStringContainsString('pose la question UNE fois (« As-tu un four ? »)', FakeGemini::$requests[1]['body']['systemInstruction']['parts'][0]['text']); // system_v11
        self::assertSame([], $card['warnings']);

        // Ustensile cité par l'utilisateur dans la session : accepté sans 2e essai (avertissement sur la carte).
        FakeGemini::queueText('Validé.');
        $this->request('POST', \sprintf('/sessions/%d/recipes/%d/accept', $session['id'], $card['recipe']['id']), null, $this->token);
        FakeGemini::queueFunctionCall('propose_recipe', ['brief' => 'wok de légumes', 'meals_covered' => 3]);
        FakeGemini::queueJson(RecipeFixtures::chili(['title' => 'Wok', 'equipment' => ['wok']]));
        FakeGemini::queueText('Voici !');
        $calls = \count(FakeGemini::$requests);
        $card = $this->say($session, 'Je viens d\'acheter un wok, une idée ?')['messages'][1]['blocks'][0];
        self::assertCount($calls + 3, FakeGemini::$requests);
        self::assertSame(['Ustensile absent de ton profil : wok'], $card['warnings']);
    }

    /**
     * @param array<string, mixed> $session
     *
     * @return array<string, mixed>
     */
    private function say(array $session, string $text): array
    {
        $turn = $this->request('POST', \sprintf('/sessions/%d/messages', $session['id']), ['text' => $text], $this->token);
        self::assertResponseIsSuccessful();

        return $turn;
    }
}
