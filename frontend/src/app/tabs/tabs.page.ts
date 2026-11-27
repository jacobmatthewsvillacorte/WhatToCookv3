import { Component } from '@angular/core';

/**
 * Tab shell. There is deliberately no shell toolbar: each tab screen shows one large title
 * (the iOS/Material large-title pattern for top-level tabs). A small "WhatToCook / Pantry"
 * bar above the page's own "Pantry" heading said the same thing twice.
 * The browser/screen-reader document title comes from each route's `title`
 * (app-routing.module.ts, tabs-routing.module.ts).
 */
@Component({
  selector: 'app-tabs',
  templateUrl: 'tabs.page.html',
  styleUrls: ['tabs.page.scss'],
  standalone: false,
})
export class TabsPage {}
