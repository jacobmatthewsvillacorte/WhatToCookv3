import { NgModule } from '@angular/core';
import { PreloadAllModules, RouterModule, Routes } from '@angular/router';
import { AuthGuard } from './guards/auth.guard';

const routes: Routes = [
  {
    path: 'auth', title: 'Sign in · WhatToCook',
    loadChildren: () => import('./auth/auth.module').then(m => m.AuthPageModule)
  },
  {
    path: 'onboarding', title: 'Get started · WhatToCook',
    canActivate: [AuthGuard],
    loadChildren: () => import('./onboarding/onboarding.module').then(m => m.OnboardingPageModule)
  },
  {
    path: 'family', title: 'Family & members · WhatToCook',
    canActivate: [AuthGuard],
    loadChildren: () => import('./family/family.module').then(m => m.FamilyPageModule)
  },
  {
    path: 'profile', title: 'My profile · WhatToCook',
    canActivate: [AuthGuard],
    loadChildren: () => import('./profile/profile.module').then(m => m.ProfilePageModule)
  },
  {
    path: 'settings', title: 'Settings · WhatToCook',
    canActivate: [AuthGuard],
    loadChildren: () => import('./settings/settings.module').then(m => m.SettingsPageModule)
  },
  { path: 'shopping-list', title: 'Shopping list · WhatToCook', canActivate: [AuthGuard], loadChildren: () => import('./shopping-list/shopping-list.module').then(m => m.ShoppingListPageModule) },
  { path: 'meal-history', title: 'Meal history · WhatToCook', canActivate: [AuthGuard], loadChildren: () => import('./meal-history/meal-history.module').then(m => m.MealHistoryPageModule) },
  { path: 'favorites', title: 'Favorites · WhatToCook', canActivate: [AuthGuard], loadChildren: () => import('./favorites/favorites.module').then(m => m.FavoritesPageModule) },
  { path: 'recipes/:id', title: 'Recipe · WhatToCook', canActivate: [AuthGuard], loadChildren: () => import('./recipe-detail/recipe-detail.module').then(m => m.RecipeDetailPageModule) },
  { path: 'plan-setup', title: 'Plan meals · WhatToCook', canActivate: [AuthGuard], loadChildren: () => import('./plan-setup/plan-setup.module').then(m => m.PlanSetupPageModule) },
  { path: 'plan-review/:id', title: 'Review meal plan · WhatToCook', canActivate: [AuthGuard], loadChildren: () => import('./plan-review/plan-review.module').then(m => m.PlanReviewPageModule) },
  { path: 'meal-details/:id', title: 'Meal details · WhatToCook', canActivate: [AuthGuard], loadChildren: () => import('./meal-details/meal-details.module').then(m => m.MealDetailsPageModule) },
  { path: 'cooking/:id', title: 'Cooking · WhatToCook', canActivate: [AuthGuard], loadChildren: () => import('./cooking/cooking.module').then(m => m.CookingPageModule) },
  {
    path: '',
    canActivate: [AuthGuard],
    loadChildren: () => import('./tabs/tabs.module').then(m => m.TabsPageModule)
  }
];
@NgModule({
  imports: [
    RouterModule.forRoot(routes, { preloadingStrategy: PreloadAllModules })
  ],
  exports: [RouterModule]
})
export class AppRoutingModule {}
