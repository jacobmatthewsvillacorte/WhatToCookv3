import { NgModule } from '@angular/core';
import { CommonModule } from '@angular/common';
import { FormsModule } from '@angular/forms';
import { IonicModule } from '@ionic/angular';
import { RecipeDetailPageRoutingModule } from './recipe-detail-routing.module';
import { RecipeDetailPage } from './recipe-detail.page';
import { StateComponent } from '../shared/state/state.component';
import { HealthBadgeComponent } from '../shared/health-badge/health-badge.component';
import { SwapIdeasComponent } from '../shared/swap-ideas/swap-ideas.component';
@NgModule({ imports: [StateComponent, HealthBadgeComponent, SwapIdeasComponent,CommonModule, FormsModule, IonicModule, RecipeDetailPageRoutingModule], declarations: [RecipeDetailPage] }) export class RecipeDetailPageModule {}
