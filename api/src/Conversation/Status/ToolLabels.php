<?php

declare(strict_types=1);

namespace App\Conversation\Status;

/** Phase et libellé affichés pendant l'exécution d'un outil (spec 14, 7a). */
final class ToolLabels
{
    private const LABELS = [
        'propose_recipe' => ['recipe', 'Je cherche une recette avec ce que tu as…'],
        'propose_favorite' => ['recipe', 'Je ressors une de tes recettes favorites…'],
        'record_recipe_decision' => ['thinking', 'J\'enregistre ta réponse…'],
        'edit_recipe' => ['recipe', 'Je modifie la recette%s…'],
        'add_recipe' => ['recipe', 'J\'ajoute ta recette%s…'],
        'remove_recipe' => ['recipe', 'Je retire la recette%s…'],
        'set_recipe_plan' => ['prep', 'Je mets à jour le jour prévu%s…'],
        'mark_recipe_cooked' => ['thinking', 'Je note que c\'est cuisiné…'],
        'start_cooking' => ['recipe', 'J\'ouvre le pas à pas%s…'],
        'generate_shopping_list' => ['list', 'Je prépare ta liste de courses…'],
        'add_list_items' => ['list', 'Je mets ta liste à jour…'],
        'update_list_items' => ['list', 'Je mets ta liste à jour…'],
        'set_shopping_mode' => ['list', 'Je change le mode des courses…'],
        'set_inventory' => ['memory', 'Je note ce que tu as…'],
        'set_pantry' => ['memory', 'Je mets ton garde-manger à jour…'],
        'update_memory' => ['memory', 'Je retiens ça…'],
        'set_meal_plan' => ['thinking', 'Je note les repas prévus…'],
        'add_prep_task' => ['prep', 'Je pose le rappel…'],
        'update_prep_task' => ['prep', 'Je mets le rappel à jour…'],
        'remove_prep_task' => ['prep', 'Je retire le rappel…'],
        'suggest_new_session' => ['thinking', 'Je prépare une nouvelle session…'],
        'finish_onboarding' => ['memory', 'Je termine ton profil…'],
    ];

    /** @return array{0: string, 1: string} [phase, libellé] ; $title : recette concernée, si connue */
    public static function for(string $tool, ?string $title = null): array
    {
        [$phase, $label] = self::LABELS[$tool] ?? ['thinking', 'Je m\'en occupe…'];

        return [$phase, \sprintf($label, null === $title ? '' : ' « '.mb_substr($title, 0, 60).' »')];
    }
}
