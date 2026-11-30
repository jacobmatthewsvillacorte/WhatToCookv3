/** The wording and look of the pantry tag shown beside an ingredient. Words always carry the meaning, never colour alone. */
export interface PantryChip { label: string; tone: 'success' | 'warning' | 'danger' | 'neutral'; icon: string; }

export interface PantrySource {
  status: 'ready' | 'low_stock' | 'missing' | 'needs_review';
  is_staple?: boolean;
  missing_quantity?: number | null;
  unit?: string | null;
}

export function pantryChip(check?: PantrySource | null): PantryChip | null {
  if (!check) return null;
  const amount = (value?: number | null) => (value == null ? '' : String(Math.round(value * 100) / 100));
  switch (check.status) {
    case 'ready': return check.is_staple
      ? { label: 'Always have', tone: 'neutral', icon: 'infinite-outline' }
      : { label: 'In your pantry', tone: 'success', icon: 'checkmark-circle' };
    case 'low_stock': return {
      label: check.missing_quantity != null && check.missing_quantity > 0
        ? `Low: need ${[amount(check.missing_quantity), check.unit].filter(Boolean).join(' ')} more`
        : 'Not enough in your pantry',
      tone: 'warning', icon: 'alert-circle',
    };
    case 'missing': return { label: 'Not in your pantry', tone: 'danger', icon: 'close-circle' };
    case 'needs_review': return { label: 'Check the amount', tone: 'warning', icon: 'help-circle' };
  }
}
