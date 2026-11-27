import { NgModule } from '@angular/core';
import { RouterModule, Routes } from '@angular/router';
import { TabsPage } from './tabs.page';

const routes: Routes = [
  {
    path: 'tabs',
    component: TabsPage,
    children: [
      {
        path: 'dashboard', title: 'Home · WhatToCook',
        loadChildren: () => import('../dashboard/dashboard.module').then(m => m.DashboardPageModule)
      },
      {
        path: 'pantry', title: 'Pantry · WhatToCook',
        loadChildren: () => import('../pantry/pantry.module').then(m => m.PantryPageModule)
      },
      {
        path: 'recipes', title: 'Recipes · WhatToCook',
        loadChildren: () => import('../recipes/recipes.module').then(m => m.RecipesPageModule)
      },
      {
        path: 'meal-plan', title: 'Meal plan · WhatToCook',
        loadChildren: () => import('../meal-plan/meal-plan.module').then(m => m.MealPlanPageModule)
      },
      {
        path: 'more', title: 'More · WhatToCook',
        loadChildren: () => import('../more/more.module').then(m => m.MorePageModule)
      },
      {
        path: '',
        redirectTo: '/tabs/dashboard',
        pathMatch: 'full'
      }
    ]
  },
  {
    path: '',
    redirectTo: '/tabs/dashboard',
    pathMatch: 'full'
  }
];

@NgModule({
  imports: [RouterModule.forChild(routes)],
})
export class TabsPageRoutingModule {}
