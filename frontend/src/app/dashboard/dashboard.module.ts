import { IonicModule } from '@ionic/angular';
import { NgModule } from '@angular/core';
import { CommonModule } from '@angular/common';
import { FormsModule } from '@angular/forms';
import { DashboardPage } from './dashboard.page';

import { DashboardPageRoutingModule } from './dashboard-routing.module';
import { StateComponent } from '../shared/state/state.component';
import { HealthBadgeComponent } from '../shared/health-badge/health-badge.component';
import { CravingChipsComponent } from '../shared/craving-chips/craving-chips.component';
import { QuickNavComponent } from '../shared/quick-nav/quick-nav.component';

@NgModule({
  imports: [StateComponent, HealthBadgeComponent, CravingChipsComponent, QuickNavComponent,
    IonicModule,
    CommonModule,
    FormsModule,
    DashboardPageRoutingModule
  ],
  declarations: [DashboardPage]
})
export class DashboardPageModule {}
