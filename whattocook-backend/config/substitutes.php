<?php

/**
 * Ingredient substitutes, used by App\Services\SubstituteService.
 *
 * Each group says which recipe ingredient names it covers ("match") and the swaps we suggest ("options").
 *  - ratio: how much of the substitute replaces 1 of the original in the same unit (null = no simple ratio, read the note).
 *  - note:  one short, plain tip. Amounts are approximate: taste and adjust.
 *  - contains: allergens / diet words the substitute carries that are not obvious from its name
 *    (e.g. tamari is made from soy). A swap is hidden when any of these, or its name, is something a diner avoids.
 *  - free_of: words in the swap's name that do not mean what they say ("oat milk" has no milk, "flax egg" has no egg),
 *    so a vegan or dairy-free diner still sees it. What it is really made from belongs in "contains".
 *  - exclude: words that rule the group out ("chicken cubes" is not chicken).
 *  - exact: the group only applies when the ingredient is exactly that name (so "butter" does not match "peanut butter").
 *
 * When two groups match one ingredient, the one with the longest matching name wins ("coconut milk" over "milk").
 * Order inside "options" is the order we prefer to suggest them.
 */
return [
    ['match' => ['soy sauce', 'toyo'], 'options' => [
        ['name' => 'tamari', 'ratio' => 1, 'note' => 'Same amount. Many tamari contain some wheat, so it is not a safe swap for gluten or wheat allergies.', 'contains' => ['soy', 'wheat', 'gluten']],
        ['name' => 'coconut aminos', 'ratio' => 1, 'note' => 'Milder and sweeter. Add a pinch of salt.', 'contains' => []],
    ]],
    ['match' => ['fish sauce', 'patis'], 'options' => [
        ['name' => 'soy sauce', 'ratio' => 1, 'note' => 'Less fishy. Add a pinch of salt and taste.', 'contains' => ['soy', 'wheat', 'gluten']],
        ['name' => 'salt', 'ratio' => 0.25, 'note' => 'Use a quarter of the amount, then taste.', 'contains' => []],
    ]],
    ['match' => ['bagoong', 'shrimp paste'], 'options' => [
        ['name' => 'soy sauce', 'ratio' => 0.5, 'note' => 'Less funky and thinner. Add a pinch of salt.', 'contains' => ['soy', 'wheat', 'gluten']],
        ['name' => 'fish sauce', 'ratio' => 0.5, 'note' => 'Thinner than bagoong. Taste before adding more.', 'contains' => ['fish', 'seafood', 'anchovy']],
    ]],
    ['match' => ['oyster sauce'], 'options' => [
        ['name' => 'soy sauce', 'ratio' => 0.75, 'note' => 'Saltier and thinner. Add a pinch of sugar.', 'contains' => ['soy', 'wheat', 'gluten']],
    ]],
    ['match' => ['calamansi'], 'options' => [
        ['name' => 'lemon', 'ratio' => null, 'note' => 'Use the juice of about 1 lemon for every 3 to 4 calamansi.', 'contains' => ['citrus']],
        ['name' => 'lime', 'ratio' => null, 'note' => 'Use the juice of about 1 lime for every 3 to 4 calamansi.', 'contains' => ['citrus']],
    ]],
    ['match' => ['lemon'], 'exact' => true, 'options' => [
        ['name' => 'lime', 'ratio' => 1, 'note' => 'Same amount of juice.', 'contains' => ['citrus']],
        ['name' => 'calamansi', 'ratio' => null, 'note' => 'About 4 calamansi for 1 lemon, or 1 tablespoon of juice for every tablespoon of lemon juice.', 'contains' => ['citrus']],
    ]],
    ['match' => ['lime'], 'exact' => true, 'options' => [
        ['name' => 'lemon', 'ratio' => 1, 'note' => 'Same amount of juice.', 'contains' => ['citrus']],
        ['name' => 'calamansi', 'ratio' => null, 'note' => 'About 3 calamansi for 1 lime, or 1 tablespoon of juice for every tablespoon of lime juice.', 'contains' => ['citrus']],
    ]],
    ['match' => ['vinegar', 'suka'], 'options' => [
        ['name' => 'white vinegar', 'ratio' => 1, 'note' => 'Sharper than cane vinegar. Start with a little less.', 'contains' => []],
        ['name' => 'apple cider vinegar', 'ratio' => 1, 'note' => 'Slightly fruity and milder.', 'contains' => []],
        ['name' => 'lemon juice', 'ratio' => 1, 'note' => 'Brighter and fresher. Good for dipping sauces.', 'contains' => ['citrus']],
    ]],
    ['match' => ['coconut milk', 'gata'], 'options' => [
        ['name' => 'coconut cream', 'ratio' => 0.5, 'note' => 'Thicker. Use half, then add water until it flows like milk.', 'contains' => []],
        ['name' => 'evaporated milk', 'ratio' => 1, 'note' => 'Milder and not coconutty. Add a splash of water.', 'contains' => ['milk', 'dairy', 'lactose']],
    ]],
    ['match' => ['coconut cream', 'kakang gata'], 'options' => [
        ['name' => 'coconut milk', 'ratio' => 1.5, 'note' => 'Thinner. Simmer a little longer to thicken.', 'contains' => []],
        ['name' => 'evaporated milk', 'ratio' => 1, 'note' => 'Milder and not coconutty.', 'contains' => ['milk', 'dairy', 'lactose']],
    ]],
    ['match' => ['evaporated milk'], 'options' => [
        ['name' => 'fresh milk', 'ratio' => 1, 'note' => 'Thinner. Simmer a bit longer for a creamy sauce.', 'contains' => ['milk', 'dairy', 'lactose']],
        ['name' => 'coconut milk', 'free_of' => ['milk', 'dairy', 'lactose'], 'ratio' => 1, 'note' => 'Adds a coconut flavour.', 'contains' => []],
    ]],
    ['match' => ['milk'], 'exact' => true, 'options' => [
        ['name' => 'soy milk', 'free_of' => ['milk', 'dairy', 'lactose'], 'ratio' => 1, 'note' => 'Unsweetened works best in savoury dishes.', 'contains' => ['soy']],
        ['name' => 'oat milk', 'free_of' => ['milk', 'dairy', 'lactose'], 'ratio' => 1, 'note' => 'Same amount. Choose unsweetened.', 'contains' => ['oat']],
        ['name' => 'coconut milk', 'free_of' => ['milk', 'dairy', 'lactose'], 'ratio' => 1, 'note' => 'Richer and coconutty. Thin with a little water.', 'contains' => []],
    ]],
    ['match' => ['butter'], 'exact' => true, 'options' => [
        ['name' => 'margarine', 'ratio' => 1, 'note' => 'Same amount. Check the label: some margarine contains milk.', 'contains' => ['milk', 'dairy', 'lactose']],
        ['name' => 'cooking oil', 'ratio' => 0.75, 'note' => 'Use a little less than the butter amount.', 'contains' => []],
    ]],
    ['match' => ['cooking oil', 'vegetable oil'], 'options' => [
        ['name' => 'canola oil', 'ratio' => 1, 'note' => 'Same amount.', 'contains' => []],
        ['name' => 'coconut oil', 'ratio' => 1, 'note' => 'Same amount. Adds a light coconut flavour.', 'contains' => []],
    ]],
    ['match' => ['lard'], 'options' => [
        ['name' => 'cooking oil', 'ratio' => 1, 'note' => 'Same amount.', 'contains' => []],
    ]],
    ['match' => ['pork'], 'exclude' => ['and beans', 'bouillon', 'liver', 'rind', 'sauce', 'paste'], 'options' => [
        ['name' => 'chicken', 'ratio' => 1, 'note' => 'Leaner. Do not overcook.', 'contains' => ['chicken', 'poultry', 'meat']],
        ['name' => 'beef', 'ratio' => 1, 'note' => 'Needs a little longer to turn tender.', 'contains' => ['beef', 'red meat', 'meat']],
        ['name' => 'firm tofu', 'ratio' => 1, 'note' => 'Press it and cube it. Cooks much faster.', 'contains' => ['soy']],
    ]],
    ['match' => ['chicken'], 'exclude' => ['cube', 'cubes', 'bouillon', 'liver', 'egg', 'eggs', 'sauce', 'paste'], 'options' => [
        ['name' => 'pork', 'ratio' => 1, 'note' => 'Needs a little longer to cook through.', 'contains' => ['pork', 'red meat', 'meat']],
        ['name' => 'firm tofu', 'ratio' => 1, 'note' => 'Press it and cube it. Cooks much faster.', 'contains' => ['soy']],
        ['name' => 'fish fillet', 'ratio' => 1, 'note' => 'Cooks fast. Add it near the end.', 'contains' => ['fish', 'seafood', 'meat']],
    ]],
    ['match' => ['beef'], 'exclude' => ['corned', 'bouillon', 'liver'], 'options' => [
        ['name' => 'pork', 'ratio' => 1, 'note' => 'Milder. Cooks a little faster.', 'contains' => ['pork', 'red meat', 'meat']],
        ['name' => 'chicken', 'ratio' => 1, 'note' => 'Leaner. Cooks much faster.', 'contains' => ['chicken', 'poultry', 'meat']],
    ]],
    ['match' => ['shrimp', 'prawn'], 'exclude' => ['sauce', 'paste', 'cracker', 'crackers', 'chips'], 'options' => [
        ['name' => 'chicken', 'ratio' => 1, 'note' => 'Cut into small pieces. Cook through.', 'contains' => ['chicken', 'poultry', 'meat']],
        ['name' => 'firm tofu', 'ratio' => 1, 'note' => 'Press it and cube it.', 'contains' => ['soy']],
    ]],
    ['match' => ['egg'], 'exact' => true, 'options' => [
        ['name' => 'silken tofu', 'ratio' => null, 'note' => 'About 1/4 cup mashed per egg.', 'contains' => ['soy']],
        ['name' => 'flax egg', 'free_of' => ['egg'], 'ratio' => null, 'note' => 'Per egg: 1 tbsp ground flaxseed mixed with 3 tbsp water. Rest 5 minutes.', 'contains' => ['flax']],
    ]],
    ['match' => ['chicken broth', 'chicken stock'], 'options' => [
        ['name' => 'vegetable broth', 'ratio' => 1, 'note' => 'Same amount.', 'contains' => ['onion', 'garlic', 'celery', 'allium']],
        ['name' => 'water', 'ratio' => 1, 'note' => 'Add a little extra salt and any seasoning you like.', 'contains' => []],
    ]],
    ['match' => ['beef broth', 'beef stock'], 'options' => [
        ['name' => 'chicken broth', 'ratio' => 1, 'note' => 'Lighter in flavour.', 'contains' => ['chicken', 'poultry', 'meat']],
        ['name' => 'vegetable broth', 'ratio' => 1, 'note' => 'Same amount.', 'contains' => ['onion', 'garlic', 'celery', 'allium']],
    ]],
    ['match' => ['sugar'], 'exact' => true, 'options' => [
        ['name' => 'brown sugar', 'ratio' => 1, 'note' => 'Same amount. Slightly deeper flavour.', 'contains' => []],
        ['name' => 'honey', 'ratio' => 0.75, 'note' => 'Sweeter. Use a little less.', 'contains' => ['honey']],
    ]],
    ['match' => ['brown sugar'], 'options' => [
        ['name' => 'white sugar', 'ratio' => 1, 'note' => 'Same amount. Slightly less rich.', 'contains' => []],
    ]],
    ['match' => ['cornstarch'], 'options' => [
        ['name' => 'potato starch', 'ratio' => 1, 'note' => 'Same amount.', 'contains' => ['potato']],
        ['name' => 'flour', 'ratio' => 2, 'note' => 'Use double the amount.', 'contains' => ['wheat', 'gluten']],
    ]],
    ['match' => ['flour', 'all-purpose flour'], 'exclude' => ['tortilla', 'tortillas'], 'options' => [
        ['name' => 'rice flour', 'ratio' => 1, 'note' => 'Gives a denser, crisper result.', 'contains' => []],
    ]],
    ['match' => ['garlic'], 'exact' => true, 'options' => [
        ['name' => 'garlic powder', 'ratio' => null, 'note' => 'About 1/4 teaspoon per clove.', 'contains' => ['garlic', 'allium']],
    ]],
    ['match' => ['onion'], 'exact' => true, 'options' => [
        ['name' => 'shallots', 'ratio' => 1, 'note' => 'Milder and sweeter.', 'contains' => ['onion', 'allium']],
        ['name' => 'leeks', 'ratio' => 1, 'note' => 'Milder. Use the white part.', 'contains' => ['onion', 'allium']],
    ]],
    ['match' => ['ginger'], 'exact' => true, 'options' => [
        ['name' => 'ground ginger', 'ratio' => null, 'note' => 'About 1/4 teaspoon per tablespoon of fresh ginger.', 'contains' => []],
    ]],
    ['match' => ['tomato'], 'exact' => true, 'options' => [
        ['name' => 'tomato sauce', 'ratio' => 0.5, 'note' => 'Use half, and cook it down a little.', 'contains' => ['tomato']],
    ]],
    ['match' => ['potato'], 'exact' => true, 'options' => [
        ['name' => 'sweet potato', 'ratio' => 1, 'note' => 'Sweeter and softer. Cooks a little faster.', 'contains' => []],
    ]],
    ['match' => ['spinach', 'kangkong', 'pechay'], 'options' => [
        ['name' => 'kangkong', 'ratio' => 1, 'note' => 'Add the stems first, leaves at the end.', 'contains' => []],
        ['name' => 'pechay', 'ratio' => 1, 'note' => 'Slightly crunchier.', 'contains' => []],
        ['name' => 'malunggay leaves', 'ratio' => 1, 'note' => 'Add at the very end.', 'contains' => []],
    ]],
    ['match' => ['peanut'], 'exact' => true, 'options' => [
        ['name' => 'cashews', 'ratio' => 1, 'note' => 'Same amount.', 'contains' => ['cashew', 'tree nut', 'nuts']],
        ['name' => 'sunflower seeds', 'ratio' => 1, 'note' => 'Same amount. Toast lightly.', 'contains' => []],
    ]],
];
