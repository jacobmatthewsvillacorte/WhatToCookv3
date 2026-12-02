<?php

/**
 * How many dishes a meal needs and how much of each to cook (App\Services\MealStructurePlanner).
 *
 * The numbers are a starting point, NOT official data: the Pinggang Pinoy plate guide only gives proportions
 * (about half vegetables and fruit, a quarter to a third rice, a sixth to a quarter protein), not grams per meal.
 * Someone who knows (for example a nutritionist) can tune them here without touching any code.
 */
return [
    // Most dishes one meal slot can hold.
    'max_dishes' => 4,

    // Share of a person's portion each dish is cooked for, by dish kind and by how many dishes the meal has.
    // With 3 dishes for 4.5 adult portions: ulam 4.5 x 0.5 = 2.3 servings, not 4.5.
    'shares' => [
        'ulam' => [1 => 1.0, 2 => 0.65, 3 => 0.5, 4 => 0.4],
        'vegetable' => [1 => 0.75, 2 => 0.5, 3 => 0.4, 4 => 0.35],
        'soup' => [1 => 0.75, 2 => 0.5, 3 => 0.4, 4 => 0.35],
    ],

    // A dish with these words in its name is a soup (sabaw).
    'soup_words' => ['sinigang', 'tinola', 'nilaga', 'sopas', 'bulalo', 'sabaw', 'mami', 'molo', 'misua', 'batchoy', 'pochero', 'soup'],   // (rice porridges such as arroz caldo and lugaw, and thick stews, are not a sabaw side dish)

    // Dishes recommended for a meal by the number of adult portions eating, before the one-pot rule below.
    // [up to this many portions => dishes]
    'dishes_by_people' => [2 => 1, 7 => 2, PHP_INT_MAX => 3],

    // A "complete" dish (protein and vegetables in the one pot, like sinigang or tinola) needs one dish fewer,
    // but never fewer than this many for a big group.
    'complete_dish_minimum_for_big_groups' => 2,
    'big_group_from_people' => 8,

    // The meal-balance message only speaks up when a dish was set by hand outside this range of its suggested amount.
    'custom_amount_range' => [0.5, 1.6],
];
