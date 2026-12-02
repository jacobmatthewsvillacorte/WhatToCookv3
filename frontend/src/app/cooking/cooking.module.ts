import { CommonModule } from '@angular/common';
import { NgModule } from '@angular/core';
import { IonicModule } from '@ionic/angular';
import { FormsModule } from '@angular/forms';
import { CookingPageRoutingModule } from './cooking-routing.module';
import { CookingPage } from './cooking.page';
import { StateComponent } from '../shared/state/state.component';
import { SwapIdeasComponent } from '../shared/swap-ideas/swap-ideas.component';

@NgModule({ imports: [StateComponent, SwapIdeasComponent, CommonModule, FormsModule, IonicModule, CookingPageRoutingModule], declarations: [CookingPage] })
export class CookingPageModule {}
