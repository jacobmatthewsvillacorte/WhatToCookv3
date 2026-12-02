import { CommonModule } from '@angular/common';
import { NgModule } from '@angular/core';
import { FormsModule } from '@angular/forms';
import { IonicModule } from '@ionic/angular';
import { MealDetailsPageRoutingModule } from './meal-details-routing.module';
import { MealDetailsPage } from './meal-details.page';
import { SwapIdeasComponent } from '../shared/swap-ideas/swap-ideas.component';

@NgModule({
  imports: [CommonModule, FormsModule, IonicModule, MealDetailsPageRoutingModule, SwapIdeasComponent],
  declarations: [MealDetailsPage],
})
export class MealDetailsPageModule {}
