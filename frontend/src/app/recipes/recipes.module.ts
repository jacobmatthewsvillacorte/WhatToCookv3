import { IonicModule } from '@ionic/angular';
import { NgModule } from '@angular/core';
import { CommonModule } from '@angular/common';
import { FormsModule } from '@angular/forms';
import { RecipesPage } from './recipes.page';

import { RecipesPageRoutingModule } from './recipes-routing.module';
import { StateComponent } from '../shared/state/state.component';
import { HealthBadgeComponent } from '../shared/health-badge/health-badge.component';
import { CravingChipsComponent } from '../shared/craving-chips/craving-chips.component';

@NgModule({
  imports: [StateComponent, HealthBadgeComponent, CravingChipsComponent,
    IonicModule,
    CommonModule,
    FormsModule,
    RecipesPageRoutingModule
  ],
  declarations: [RecipesPage]
})
export class RecipesPageModule {}
