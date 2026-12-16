# Prompts versionnés

Les prompts envoyés à Gemini sont des fichiers, jamais du texte en dur dans le PHP.
Pour changer un prompt : créer `<nom>_v2.md`, puis pointer le paramètre correspondant dans `config/services.yaml`.
La version utilisée est enregistrée dans `generation_log.prompt_version` à chaque appel.

| Fichier | Rôle |
|---------|------|
| `system_v14.md` | Prompt système des sessions de courses (v14 : mode « cuisiner avec ce que j'ai » sans liste, set_shopping_mode ; v13 : tâches « à prévoir » avec alarme, add_prep_task, update_prep_task, remove_prep_task, planned_meal ; v12 : « X personnes × Y repas », question si un seul nombre ambigu, l'IA agit avec remove_recipe, add_recipe, set_recipe_plan, edit_recipe meals_covered, update_list_items status ; v11 : ustensiles vérifiés avec leur taille, edit_recipe, update_list_items, congélateur ; v10 : garde-manger, question groupée sur les basiques, set_pantry, fin des courses ; v9 : 1 repas par recette par défaut, plusieurs repas seulement si demandé, annoncé dans le texte ; v8 : photos, l'IA reformule ce qu'elle voit). v7 : start_cooking, quantités en poids, v6 : recettes favorites, v5 : nom de l'app « Recett'IA », v4 : listes, v3 : recettes, v2 : mémoire, v1 : étape 3 |
| `recipe_v13.md` | Génération d'une recette (appel dédié, JSON imposé par responseSchema ; v13 : jamais de durée « 0 min » pour un geste immédiat ; v12 : préparation explicite de chaque ingrédient, un geste par étape, tous les ingrédients cités, durées réalistes, surgelés ; v11 : décongélation jamais pour les légumes surgelés, thaw explicite seulement si indispensable ; v10 : advance_prep, préparations à l'avance avec alarme ; v9 : seulement les ustensiles du profil, taille respectée ; v8 : restes de paquets à utiliser en priorité ; v7 : servings = nombre de personnes de la consigne, féculents 80 g ; v6 : meals_covered exactement celui de la consigne, 1 par défaut ; v5 : portions de référence, temps réalistes, style cuisinier ; v4 : quantités en poids, pas-à-pas détaillé, astuces ; v3 : accents exigés ; v2 : nom « Recett'IA ») |
| `memory_review_v2.md` | Relecture mémoire de fin de session (JSON imposé ; v2 : nom « Recett'IA ») |
| `memory_review_intro.md` | Texte au-dessus des puces de la relecture, au début de la session suivante |
| `onboarding_v3.md` | Prompt système de l'onboarding (v3 : nom « Recett'IA » ; v2 : update_memory / finish_onboarding). v1 : étape 3 |
| `kickoff_v1.md` | Message automatique (invisible) qui déclenche le message d'accueil de l'IA |
| `empty_answer_fallback.md` | Réponse de repli si Gemini ne renvoie aucun texte |
| `greeting_fallback_shopping.md` / `greeting_fallback_onboarding.md` | Accueil statique si Gemini est indisponible à la création d'une session |
