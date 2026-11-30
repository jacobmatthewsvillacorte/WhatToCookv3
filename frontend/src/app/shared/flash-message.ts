/**
 * A one-shot message handed from one screen to the next ("Meal cooked…"). The previous approach, router
 * `state`, is unreliable here: during Ionic's ionViewWillEnter the browser's history.state is still the old
 * entry and the navigation object is not always available, so the confirmation never showed.
 */
let pending = '';

export function setFlashMessage(message: string): void { pending = message; }

/** Returns the pending message once, then clears it. */
export function takeFlashMessage(): string { const message = pending; pending = ''; return message; }
