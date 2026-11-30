<?php

/*
 * What to type into "USDA food record" for each approved ingredient.
 *
 * The admin form fills the search box with 'search' when an ingredient is chosen, and "Suggest USDA matches"
 * uses it too. USDA's search is keyword based, so a plain name like "whole peppercorns" finds salad dressing;
 * these phrases use USDA's own naming ("spices pepper black") so the right plain food ranks near the top.
 *
 * They are starting points, not guarantees: always glance at the result's name and kcal per 100 g.
 * 'tip' (optional) is shown under the box, mainly where USDA has no exact record and the hint is a stand-in.
 * Keys are lowercase ingredient names exactly as in the approved catalogue. Add a line when you add an ingredient;
 * a test fails if an approved catalogue ingredient has no hint.
 */
return [
    // dairy and eggs
    'cheese' => ['search' => 'cheese cheddar'],
    'eggs' => ['search' => 'egg whole raw fresh'],
    'butter' => ['search' => 'butter salted'],
    'milk' => ['search' => 'milk whole fluid'],
    'yogurt' => ['search' => 'yogurt plain whole milk'],

    // meat, fish
    'beef' => ['search' => 'beef chuck raw'],
    'beef chunks' => ['search' => 'beef chuck raw', 'tip' => 'Stew meat is usually chuck. Pick a "raw" record.'],
    'chicken' => ['search' => 'chicken broilers or fryers meat and skin raw'],
    'chicken breast' => ['search' => 'chicken broilers or fryers breast meat only raw'],
    'chicken thighs' => ['search' => 'chicken broilers or fryers thigh meat and skin raw', 'tip' => 'Avoid "skin" on its own: it is mostly fat. Choose "meat and skin" (or "meat only" if skinless).'],
    'oxtail' => ['search' => 'beef short ribs raw', 'tip' => 'USDA has no oxtail record. Short ribs is a rough stand-in.'],
    'pork' => ['search' => 'pork fresh shoulder raw'],
    'pork belly' => ['search' => 'pork fresh belly raw'],
    'shrimp' => ['search' => 'crustaceans shrimp raw'],
    'canned sardines' => ['search' => 'fish sardine Atlantic canned in oil'],
    'tuna' => ['search' => 'fish tuna light canned in water'],
    'canned tuna' => ['search' => 'fish tuna light canned in water'],
    'liver spread' => ['search' => 'pate liver'],

    // grains, noodles, starches
    'rice' => ['search' => 'rice white long-grain raw', 'tip' => 'Raw (dry) rice is about 360 kcal per 100 g; cooked is about 130. Match it to how the recipe lists the rice.'],
    'brown rice' => ['search' => 'rice brown long-grain raw'],
    'pasta' => ['search' => 'pasta dry enriched'],
    'bihon noodles' => ['search' => 'rice noodles dry'],
    'spicy canton' => ['search' => 'noodles egg dry', 'tip' => 'No exact record. Egg noodles is the closest plain food.'],
    'cornstarch' => ['search' => 'cornstarch'],
    'flour' => ['search' => 'wheat flour white all-purpose enriched'],
    'sugar' => ['search' => 'sugars granulated'],
    'potatoes' => ['search' => 'potatoes flesh and skin raw'],

    // vegetables, fruit, legumes
    'cabbage' => ['search' => 'cabbage raw'],
    'cucumber' => ['search' => 'cucumber with peel raw'],
    'bell pepper' => ['search' => 'peppers sweet red raw'],
    'carrots' => ['search' => 'carrots raw'],
    'onion' => ['search' => 'onions raw'],
    'pechay' => ['search' => 'cabbage chinese pak-choi raw'],
    'tomatoes' => ['search' => 'tomatoes red ripe raw'],
    'tomato' => ['search' => 'tomatoes red ripe raw'],
    'bell peppers' => ['search' => 'peppers sweet red raw'],
    'cauliflower' => ['search' => 'cauliflower raw'],
    'eggplant' => ['search' => 'eggplant raw'],
    'garlic' => ['search' => 'garlic raw'],
    'ginger' => ['search' => 'ginger root raw'],
    'green papaya' => ['search' => 'papayas raw', 'tip' => 'USDA lists ripe papaya; green papaya is a little lower in sugar. Close enough for an estimate.'],
    'kangkong' => ['search' => 'waterspinach raw'],
    'malunggay leaves' => ['search' => 'drumstick leaves raw', 'tip' => 'Malunggay (moringa) is called "drumstick leaves" in USDA.'],
    'dried taro leaves' => ['search' => 'taro leaves raw', 'tip' => 'USDA has raw taro leaves; dried ones are denser, so this undercounts a little.'],
    'banana blossom' => ['search' => 'banana', 'tip' => 'USDA has no banana blossom record. Pick the closest and treat the number as a rough estimate.'],
    'chili leaves' => ['search' => 'peppers hot chili green raw', 'tip' => 'No chili-leaf record. Leaves are very light, so the calories barely matter.'],
    'radish' => ['search' => 'radishes raw'],
    'snow peas' => ['search' => 'peas edible-podded raw'],
    'squash' => ['search' => 'squash winter raw'],
    'string beans' => ['search' => 'beans snap green raw'],
    'mung beans' => ['search' => 'mung beans mature seeds raw'],
    'peanut' => ['search' => 'peanuts raw'],
    'calamansi' => ['search' => 'limes raw', 'tip' => 'Calamansi is a small citrus; lime is the closest USDA record.'],
    'tamarind soup mix' => ['search' => 'tamarind raw', 'tip' => 'The mix also has other ingredients. Treat this as a rough estimate.'],

    // sauces, condiments, seasoning, oils
    'coconut milk' => ['search' => 'nuts coconut milk canned'],
    'annatto powder' => ['search' => 'spices paprika', 'tip' => 'USDA has no annatto record. Paprika is a rough stand-in; the amount is tiny, so calories barely change.'],
    'bagoong' => ['search' => 'sauce fish ready-to-serve', 'tip' => 'No bagoong record. Fish sauce is the closest; treat it as an estimate.'],
    'fish sauce' => ['search' => 'sauce fish ready-to-serve'],
    'shrimp paste' => ['search' => 'crustaceans shrimp raw', 'tip' => 'No shrimp paste record. Raw shrimp is a stand-in; the amount is small.'],
    'oyster sauce' => ['search' => 'sauce oyster ready-to-serve'],
    'soy sauce' => ['search' => 'soy sauce made from soy and wheat shoyu'],
    'tomato sauce' => ['search' => 'tomato products canned sauce'],
    'peanut butter' => ['search' => 'peanut butter smooth style'],
    'bay leaves' => ['search' => 'spices bay leaf'],
    'whole peppercorns' => ['search' => 'spices pepper black', 'tip' => 'Whole peppercorns are whole dried black pepper berries.'],
    'black pepper' => ['search' => 'spices pepper black'],
    'salt' => ['search' => 'salt table'],
    'oil' => ['search' => 'oil vegetable soybean refined', 'tip' => 'Use "coconut oil" instead if the recipe says coconut oil.'],
    'vinegar' => ['search' => 'vinegar distilled'],
    'white vinegar' => ['search' => 'vinegar distilled', 'tip' => 'Avoid "cider" unless the recipe uses apple cider vinegar.'],
    'siling labuyo' => ['search' => 'peppers hot chili red raw'],
    'chicken broth' => ['search' => 'soup chicken broth ready-to-serve'],
];
