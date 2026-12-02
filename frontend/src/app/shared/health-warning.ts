import { AlertController } from '@ionic/angular';

/**
 * The server answers "Cook now" with a 422 and code "health_warning" when the only problem is the diabetic /
 * low-sugar guideline (an allergy or diet is never a warning). This returns the reason to show, or null for any
 * other error. The cook can then choose to go ahead, which resends the request with acknowledge_health_warning.
 */
export function healthWarning(error: unknown): string | null {
  const response = error as { status?: number; error?: { code?: string; message?: string; errors?: Record<string, string[]> } } | null;
  if (response?.status !== 422 || response.error?.code !== 'health_warning') return null;
  return response.error.errors?.['recipe_id']?.[0] || response.error.message || 'This recipe may not suit a diabetic or low-sugar diner.';
}

/** A plain "are you sure" with the reason; true when the cook chooses to continue. */
export async function confirmHealthWarning(alerts: AlertController, message: string): Promise<boolean> {
  const alert = await alerts.create({
    header: 'Check before you cook',
    message: `${message} This is guidance, not medical advice. You can still cook it.`,
    buttons: [{ text: 'Not now', role: 'cancel' }, { text: 'Cook anyway', role: 'confirm' }],
  });
  await alert.present();
  const { role } = await alert.onDidDismiss();

  return role === 'confirm';
}
