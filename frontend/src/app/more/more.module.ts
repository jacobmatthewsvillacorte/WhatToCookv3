import { NgModule } from '@angular/core';
import { CommonModule } from '@angular/common';
import { IonicModule } from '@ionic/angular';
import { MorePageRoutingModule } from './more-routing.module';
import { MorePage } from './more.page';
import { StateComponent } from '../shared/state/state.component';
import { QuickNavComponent } from '../shared/quick-nav/quick-nav.component';
@NgModule({ imports: [StateComponent, QuickNavComponent, CommonModule, IonicModule, MorePageRoutingModule], declarations: [MorePage] })
export class MorePageModule {}
