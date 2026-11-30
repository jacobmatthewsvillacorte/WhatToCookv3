import { Component, OnDestroy } from '@angular/core';
import { ActivatedRoute, Router } from '@angular/router';
import { EMPTY, forkJoin, Observable, of, Subject, Subscription, timer } from 'rxjs';
import { catchError, distinctUntilChanged, map, switchMap } from 'rxjs/operators';
import { BarcodeFormat, BarcodeScanner } from '@capacitor-mlkit/barcode-scanning';
import { SpeechRecognition } from '@capacitor-community/speech-recognition';
import { TextRecognition } from '@capacitor-mlkit/text-recognition';
import { Camera, CameraResultType, CameraSource } from '@capacitor/camera';
import { Capacitor } from '@capacitor/core';
import { Filesystem } from '@capacitor/filesystem';
import { ApiService, Family, PantryInputCandidate, PantryItem } from '../services/api.service';
import { AuthService } from '../services/auth.service';
import { HouseholdContextService } from '../services/household-context.service';
import { PantryInputCacheService } from '../services/pantry-input-cache.service';
import { AlertController, ModalController, ToastController } from '@ionic/angular';
import { UseAmountModalComponent } from './use-amount-modal.component';
import { FreshnessReminderService } from '../services/freshness-reminder.service';
import { PantryChangeService } from '../services/pantry-change.service';
import { localDateString } from '../shared/dates';
import { apiErrorMessage } from '../shared/errors';

interface PantryForm { is_staple: boolean; name: string; quantity: string; unit: string; purchase_date: string; expiry_date: string; freshness_review_date: string; purchase_source: string; storage_type: string; freshness_condition: string; family_id: number | null; }
interface ParsedPantryDraft { name: string; quantity: string; unit: string; selected: boolean; }

/** A deliberately conservative client-only receipt parser. Every result remains editable. */
export function receiptCandidates(text: string): PantryInputCandidate[] {
  const ignored = /^(total|subtotal|change|cash|vat|date|receipt|discount|tender|balance)\b/i;
  return text.split(/\r?\n/).map(line => line.trim()).filter(line => line && !ignored.test(line)).map(line => {
    const withoutPrice = line.replace(/\s+(?:₱|php)?\s*[\d,.]+\s*$/i, '').trim();
    const match = withoutPrice.match(/^(\d+(?:\.\d+)?)\s*(?:x|pcs?\.?|pieces?)?\s+(.+)$/i);
    return { name: (match?.[2] || withoutPrice).replace(/\s{2,}/g, ' ').trim(), quantity: match?.[1] || '1', unit: 'pieces', purchase_source: 'unknown', storage_type: 'unknown' };
  }).filter(candidate => candidate.name.length > 1 && /[a-z]/i.test(candidate.name));
}

@Component({ selector: 'app-pantry', templateUrl: 'pantry.page.html', styleUrls: ['pantry.page.scss'], standalone: false })
export class PantryPage implements OnDestroy {
  personalItems: PantryItem[] = []; householdItems: PantryItem[] = []; families: Family[] = []; activeFamily?: Family; viewFamilyId: number | null = null; form: PantryForm = this.emptyForm(); editingId: number | null = null;
  message = ''; saving = false; processingInput = false; listening = false; receiptText = ''; voiceReviewTranscript = ''; receiptReviewText = ''; confirmingPantryAdd = false;
  drafts: ParsedPantryDraft[] = []; suggestedCandidates: PantryInputCandidate[] = []; rejectedCandidates: PantryInputCandidate[] = []; pendingSuggestion?: PantryInputCandidate; showAdvancedDetails = false; returnToMealId?: number;
  ingredientValidationError = '';
  showInventoryFilters = false;
  addPanelOpen = false;
  pantrySearch = '';
  selectedCategory = 'All';
  /** Starts true: the household lookup runs before the pantry request, and an empty list
   *  in that gap read as "Your pantry is empty". */
  loading = true;
  /** Set after the first successful load: later visits refresh quietly instead of showing a skeleton. */
  private hasLoaded = false;
  pantryLoadError = '';
  updatingFreshnessIds = new Set<number>();
  private hiddenInventoryKeys = new Set<string>();
  private requestedScope?: 'personal' | 'family'; private requestedFamilyId?: number;
  private pantryMutationVersion = 0;
  /** Items with a delete request in flight; blocks a second click (list card or edit form) from sending a duplicate DELETE. */
  readonly deletingIds = new Set<number>();
  private pantryLoadRequest = 0;
  private readonly pantryChangeSubscription: Subscription;
  private readonly ingredientValidationSubscription: Subscription;
  private readonly ingredientNameChanges = new Subject<string>();
  readonly commonUnits = ['pieces', 'pcs', 'cans', 'packs', 'bottles', 'boxes', 'kg', 'g', 'ml', 'litre', 'cup', 'tbsp', 'tsp', 'cloves', 'thumb', 'head', 'bunch'];
  private recognition: any; private voiceTranscript = ''; private stoppingVoice = false;
  constructor(private api: ApiService, private householdContext: HouseholdContextService, private auth: AuthService, private inputCache: PantryInputCacheService, private route: ActivatedRoute, private router: Router, private modalController: ModalController, private toastController: ToastController, private alerts: AlertController, private reminders: FreshnessReminderService, pantryChanges: PantryChangeService) {
    this.pantryChangeSubscription = pantryChanges.changes$.subscribe(change => this.applyPantryChange(change.items));
    this.ingredientValidationSubscription = this.ingredientNameChanges.pipe(
      map(name => name.trim()),
      distinctUntilChanged(),
      switchMap(name => name && !this.editingId
        ? timer(300).pipe(
          switchMap(() => this.api.resolveIngredient(name).pipe(
            map(candidate => ({ name, candidate, failed: false })),
            catchError(() => of({ name, candidate: undefined, failed: true })),
          )),
        )
        : EMPTY),
    ).subscribe(result => {
      if (result.name !== this.form.name.trim() || this.editingId) return;
      if (result.failed || !result.candidate) {
        this.ingredientValidationError = 'Could not check this ingredient. It will still be validated when you save.';
        return;
      }
      if (result.candidate.status === 'suggested') {
        this.pendingSuggestion = result.candidate;
      } else if (result.candidate.status === 'rejected') {
        this.ingredientValidationError = result.candidate.message || 'This is not a recognised food ingredient.';
      }
    });
  }
  ngOnDestroy(): void { this.pantryChangeSubscription.unsubscribe(); this.ingredientValidationSubscription.unsubscribe(); }
  ionViewWillLeave(): void { this.cancelIngredientValidation(); if (this.addPanelOpen) this.closeAddPanel(); }
  ionViewWillEnter() { this.readMealReturnContext(); if (this.addPanelOpen && this.form.name.trim() && !this.editingId) this.validateManualIngredient(); this.loadFamilies(); }
  loadPantryItems() {
    if (!this.api.hasToken) {
      this.loading = false;
      this.pantryLoadError = 'Your account session has expired. Please sign in again.';
      return;
    }
    this.loading = !this.hasLoaded;
    this.pantryLoadError = '';
    const requestId = ++this.pantryLoadRequest;
    const mutationVersion = this.pantryMutationVersion;
    this.api.pantry().subscribe({
      next: items => {
        if (requestId !== this.pantryLoadRequest) return;
        // Do not let a request begun before a confirmed purchase overwrite the
        // immediate update. Reload once with the newer pantry state instead.
        if (mutationVersion !== this.pantryMutationVersion) {
          this.loadPantryItems();
          return;
        }
        this.personalItems = items.filter(item => !item.family_id);
        this.householdItems = items.filter(item => !!item.family_id);
        this.refreshReminders();
        this.hasLoaded = true;
        this.loading = false;
      },
      error: () => {
        if (requestId !== this.pantryLoadRequest) return;
        if (mutationVersion !== this.pantryMutationVersion) {
          this.loadPantryItems();
          return;
        }
        this.pantryLoadError = 'Could not load your pantry. Check your connection and try again.';
        this.loading = false;
      },
    });
  }
  loadFamilies() { const userId = this.auth.user?.id; this.householdContext.refresh(userId).subscribe({ next: context => { this.families = context.families; const requestedFamily = this.requestedScope === 'family' ? this.families.find(family => family.id === this.requestedFamilyId) : undefined; if (requestedFamily && userId) this.householdContext.select(userId, requestedFamily); this.activeFamily = requestedFamily || context.activeFamily || undefined; this.viewFamilyId = this.activeFamily?.id || null; if (!this.editingId && !this.form.name.trim() && this.requestedScope) this.form.family_id = this.requestedScope === 'family' ? this.viewFamilyId : null; if (this.form.family_id !== null && !this.families.some(family => family.id === this.form.family_id)) this.form.family_id = this.viewFamilyId; this.loadPantryItems(); }, error: () => { this.families = []; this.activeFamily = undefined; this.viewFamilyId = null; this.message = 'Could not load your household. Showing your personal pantry only.'; this.loadPantryItems(); } }); }
  startAdd() { const familyId = this.form.family_id; this.cancelIngredientValidation(); this.editingId = null; this.confirmingPantryAdd = false; this.openSheet(); this.form = this.emptyForm(familyId); this.showAdvancedDetails = false; this.message = ''; }
  closeAddPanel(): void {
    // A backdrop tap must not leave the microphone recording with no Stop button on screen.
    if (this.listening) { this.listening = false; this.stoppingVoice = false; try { this.recognition?.abort?.(); } catch { /* already stopped */ } if (Capacitor.isNativePlatform()) SpeechRecognition.stop().catch(() => undefined); }
    this.cancelIngredientValidation(); this.addPanelOpen = false; this.confirmingPantryAdd = false; this.pendingSuggestion = undefined; this.drafts = []; this.voiceReviewTranscript = '';
    document.body.classList.remove('wtc-sheet-open');
    const target = this.sheetReturnFocus; this.sheetReturnFocus = undefined;
    if (target?.isConnected) setTimeout(() => target.focus(), 0);
  }

  // --- Sheet behaves as a modal dialog: focus moves in, Tab stays inside, Escape closes, tab bar is inert.
  private sheetReturnFocus?: HTMLElement;
  private openSheet(): void {
    if (!this.addPanelOpen) this.sheetReturnFocus = document.activeElement instanceof HTMLElement ? document.activeElement : undefined;
    this.addPanelOpen = true;
    document.body.classList.add('wtc-sheet-open');
    setTimeout(() => (document.getElementById('add-sheet-title') as HTMLElement | null)?.focus(), 50);
  }
  onSheetKeydown(event: KeyboardEvent): void {
    if (event.key === 'Escape') { event.preventDefault(); this.closeAddPanel(); return; }
    if (event.key !== 'Tab') return;
    const sheet = event.currentTarget as HTMLElement;
    const focusable = Array.from(sheet.querySelectorAll<HTMLElement>('button:not([disabled]), [href], input:not([disabled]), textarea:not([disabled]), ion-select:not([disabled]), ion-button:not([disabled]), ion-checkbox, [tabindex]:not([tabindex="-1"])'))
      .filter(element => element.offsetParent !== null);
    if (!focusable.length) return;
    const first = focusable[0], last = focusable[focusable.length - 1];
    const active = document.activeElement;
    // The title (tabindex=-1, focused on open) is not in the list: Shift+Tab from it must wrap too.
    const inList = !!active && focusable.includes(active as HTMLElement);
    if (event.shiftKey && (active === first || !inList)) { event.preventDefault(); last.focus(); }
    else if (!event.shiftKey && active === last) { event.preventDefault(); first.focus(); }
  }
  /** Bring the confirmation card (below the fold of the sheet) into view and announce it. */
  private revealConfirmation(): void {
    setTimeout(() => { const card = document.getElementById('pantry-confirmation'); card?.scrollIntoView({ behavior: 'smooth', block: 'center' }); (card?.querySelector('h3') as HTMLElement | null)?.focus(); }, 50);
  }
  adjustQuantity(change: number) { this.form.quantity = this.steppedQuantity(this.form.quantity, change); }
  adjustParsedQuantity(draft: ParsedPantryDraft, change: number): void { draft.quantity = this.steppedQuantity(draft.quantity, change); }
  /** +/- by one without rounding fractions up (0.5 - 1 stays 0.5; it used to become 1). */
  private steppedQuantity(value: string | number | undefined, change: number): string {
    const current = Number(value || 0);
    const next = current + change;
    return String(next > 0 ? Math.round(next * 1000) / 1000 : (current > 0 ? current : 1));
  }
  chooseUnit(unit: string) { this.form.unit = unit; }
  suggestUnit() { if (!this.form.unit) { const name = this.form.name.toLowerCase(); if (/\b(egg|eggs)\b/.test(name)) this.form.unit = 'pieces'; else if (/\b(can|tuna|sardines|coconut milk)\b/.test(name)) this.form.unit = 'cans'; } this.validateManualIngredient(); }
  validateManualIngredient() {
    this.pendingSuggestion = undefined;
    this.ingredientValidationError = '';
    this.ingredientNameChanges.next(this.form.name);
  }
  private cancelIngredientValidation(): void {
    this.pendingSuggestion = undefined;
    this.ingredientValidationError = '';
    this.ingredientNameChanges.next('');
  }
  confirmSuggestion() { if (!this.pendingSuggestion?.suggestion) return; this.form.name = this.pendingSuggestion.suggestion.canonical_name; if (!this.form.unit && this.pendingSuggestion.suggestion.default_units?.[0]) this.form.unit = this.pendingSuggestion.suggestion.default_units[0]; this.message = `Using ${this.form.name}.`; this.pendingSuggestion = undefined; }
  edit(item: PantryItem) { this.cancelIngredientValidation(); this.editingId = item.id; this.confirmingPantryAdd = false; this.openSheet(); this.form = { is_staple: !!item.is_staple, name: item.name, quantity: item.quantity || item.quantity_value?.toString() || '', unit: item.unit || '', purchase_date: this.dateOnly(item.purchase_date), expiry_date: this.dateOnly(item.expiry_date), freshness_review_date: this.dateOnly(item.freshness_review_date), purchase_source: item.purchase_source || 'unknown', storage_type: item.storage_type || 'unknown', freshness_condition: item.freshness_condition || 'unknown', family_id: item.family_id ?? null }; this.showAdvancedDetails = true; this.message = `Editing ${item.name}. Update the form below, then review and save.`; document.querySelector('ion-content')?.scrollToTop(250); }
  async scanBarcode() { try { const { supported } = await BarcodeScanner.isSupported(); if (!supported) { this.message = 'Barcode scanning is not supported on this device. Enter the item manually.'; return; } const { barcodes } = await BarcodeScanner.scan({ formats: [BarcodeFormat.Ean13, BarcodeFormat.Ean8, BarcodeFormat.UpcA, BarcodeFormat.UpcE] }); if (barcodes[0]?.displayValue) this.lookupBarcode(barcodes[0].displayValue); } catch { this.message = 'Camera scan was cancelled or permission was not granted.'; } }
  lookupBarcode(barcode: string) { const cached = this.inputCache.getBarcode(barcode); if (cached) { this.applyResult(cached); return; } this.processingInput = true; this.api.barcodeInput(barcode).subscribe({ next: result => { this.inputCache.putBarcode(barcode, result); this.applyResult(result); }, error: () => { this.message = 'Barcode captured, but product lookup failed. Enter the ingredient name, quantity, and unit for review.'; this.processingInput = false; } }); }
  async startVoice() { if (Capacitor.isNativePlatform()) return this.startNativeVoice(); this.startBrowserVoice(); }
  private async startNativeVoice() { try { const available = await SpeechRecognition.available(); if (!available.available) throw new Error('Speech recognition is not available on this device.'); let permission = await SpeechRecognition.checkPermissions(); if (permission.speechRecognition !== 'granted') permission = await SpeechRecognition.requestPermissions(); if (permission.speechRecognition !== 'granted') { this.message = 'Microphone permission was denied. Allow microphone access in Android settings and try again.'; return; } this.voiceTranscript = ''; this.voiceReviewTranscript = ''; this.listening = true; this.message = 'Speak your pantry items in the Android voice prompt.'; const result = await SpeechRecognition.start({ language: 'en-PH', maxResults: 3, partialResults: false, popup: true, prompt: 'Say your pantry items' }); this.voiceTranscript = result.matches?.join(' ').trim() || ''; this.listening = false; this.openVoiceReview(); } catch (error) { this.listening = false; const reason = error instanceof Error ? error.message : String(error || ''); this.message = /permission/i.test(reason) ? 'Microphone permission was denied. Allow microphone access in Android settings and try again.' : /no match|timeout/i.test(reason) ? 'No speech was detected. Tap Start voice and speak after the Android prompt appears.' : 'Voice recognition could not start. Make sure Google voice services are available, then try again.'; } }
  private startBrowserVoice() { const BrowserSpeech = (window as any).SpeechRecognition || (window as any).webkitSpeechRecognition; if (!BrowserSpeech) { this.message = 'Voice input is not supported in this browser. Enter the item manually.'; return; } const recognition = this.recognition = new BrowserSpeech(); this.voiceTranscript = ''; this.voiceReviewTranscript = ''; this.stoppingVoice = false; recognition.lang = 'en-PH'; recognition.interimResults = false; recognition.continuous = true; recognition.maxAlternatives = 1; this.listening = true; this.message = 'Recording… say one or more items, then tap Stop voice.'; recognition.onresult = (event: any) => { const transcript = Array.from(event.results).map((result: any) => result[0].transcript).join(' ').trim(); if (transcript) this.voiceTranscript = transcript; }; recognition.onerror = () => { this.listening = false; this.recognition = undefined; this.message = 'Voice recording could not start. Please try again.'; }; recognition.onend = () => { this.listening = false; if (this.recognition === recognition) this.recognition = undefined; if (this.stoppingVoice) { this.stoppingVoice = false; this.openVoiceReview(); } }; recognition.start(); }
  async stopVoice() { this.listening = false; this.message = 'Preparing your voice text for review…'; if (Capacitor.isNativePlatform()) { try { await SpeechRecognition.stop(); } finally { this.openVoiceReview(); } return; } if (!this.recognition) return; this.stoppingVoice = true; this.recognition.stop(); }
  confirmVoiceTranscript() { const transcript = this.voiceReviewTranscript.trim(); if (!transcript) { this.message = 'Enter or speak an item before confirming.'; return; } this.processingInput = true; this.message = 'Processing confirmed voice text…'; this.api.voiceInput(transcript).subscribe({ next: result => { this.voiceReviewTranscript = ''; this.applyResult(result); }, error: () => { this.message = 'Your voice text was not sent. Make sure Laravel is running, then try again.'; this.processingInput = false; } }); }
  discardVoiceTranscript() { this.voiceReviewTranscript = ''; this.voiceTranscript = ''; this.message = 'Voice text discarded.'; }
  private openVoiceReview() { if (!this.voiceTranscript.trim()) { this.message = 'No speech was captured. Check microphone permission, then try again and speak before stopping.'; return; } this.voiceReviewTranscript = this.voiceTranscript; this.message = 'Review and edit the captured voice text, then confirm to parse it.'; }
  async captureReceipt() { if (!Capacitor.isNativePlatform()) { this.message = 'Receipt OCR is available in the Android app. In a browser, paste receipt text below for review.'; return; } this.processingInput = true; try { const photo = await Camera.getPhoto({ quality: 90, resultType: CameraResultType.Uri, source: CameraSource.Camera, saveToGallery: false, correctOrientation: true }); if (!photo.path) throw new Error('No receipt image was captured.'); const result = await TextRecognition.processImage({ path: photo.path }); this.receiptReviewText = result.text.trim(); this.receiptText = this.receiptReviewText; this.message = this.receiptReviewText ? 'Receipt text is ready. Review it before creating item drafts.' : 'No receipt text was found. Enter it manually to continue.'; try { await Filesystem.deleteFile({ path: photo.path }); } catch { /* Camera cache is temporary; the app never persists the image. */ } } catch { this.message = 'Receipt capture or on-device text recognition was cancelled or unavailable.'; } finally { this.processingInput = false; } }
  reviewReceiptText() { const text = this.receiptReviewText.trim() || this.receiptText.trim(); if (!text) { this.message = 'Capture a receipt or enter receipt text before reviewing.'; return; } this.processingInput = true; this.api.receiptTextInput(text).subscribe({ next: result => { this.receiptText = text; this.receiptReviewText = text; this.applyResult(result); }, error: () => { this.processingInput = false; this.message = 'Receipt items could not be validated. Please try again.'; } }); }
  clearReceiptText() { this.receiptText = ''; this.receiptReviewText = ''; this.message = 'Receipt text cleared. No receipt image or text was uploaded.'; }
  private applyCandidates(candidates: PantryInputCandidate[], message: string) { this.applyResult({ message, candidates, accepted: candidates }); }
  private applyResult(result: { message: string; candidates: PantryInputCandidate[]; accepted?: PantryInputCandidate[]; suggested?: PantryInputCandidate[]; rejected?: PantryInputCandidate[] }) { const reviewable = [...(result.accepted || result.candidates || []), ...(result.suggested || [])]; this.drafts = reviewable.map(candidate => ({ name: candidate.suggestion?.canonical_name || candidate.ingredient?.canonical_name || candidate.name, quantity: candidate.quantity || '1', unit: candidate.unit || candidate.suggestion?.default_units?.[0] || candidate.ingredient?.default_units?.[0] || 'pieces', selected: true })); this.rejectedCandidates = [...(result.rejected || [])]; this.processingInput = false; this.message = this.drafts.length ? 'Check the detected items once, then add all selected items together.' : result.message; }
  dismissRejected() { this.rejectedCandidates = []; }
  confirmCandidateSuggestion(_candidate: PantryInputCandidate) { /* Suggestions are applied directly to the batch above. */ }
  addParsedItems() {
    const items = this.drafts.filter(item => item.selected);
    if (!items.length) { this.message = 'Select at least one recognised item to add.'; return; }
    // !(x > 0) also rejects NaN ("abc", "1/2" typed as text), which "x <= 0" let through.
    if (items.some(item => !item.name.trim() || !(Number(item.quantity) > 0) || !item.unit.trim())) { this.message = 'Each selected item needs a name, a positive number for quantity, and a unit.'; return; }
    this.saving = true;
    this.message = '';
    // One request per item: the ones that succeed are removed from the review list, the failed ones stay
    // with their reason. (All-or-nothing reporting left saved items in the list, so a retry duplicated them.)
    forkJoin(items.map(item => this.api.addPantry({ ...this.emptyForm(this.form.family_id), name: item.name.trim(), quantity: item.quantity, unit: item.unit.trim() }).pipe(
      map(() => ({ item, error: '' })),
      catchError(error => of({ item, error: apiErrorMessage(error, 'Could not add this item.') })),
    ))).subscribe(results => {
      this.saving = false;
      const added = results.filter(result => !result.error);
      const failed = results.filter(result => result.error);
      this.drafts = this.drafts.filter(draft => !added.some(result => result.item === draft));
      if (added.length) { this.showSavedToast(added.length); this.loadPantryItems(); }
      this.message = failed.length
        ? `${added.length} added. Not added: ${failed.map(result => `${result.item.name} (${result.error})`).join('; ')}. Fix ${failed.length === 1 ? 'it' : 'them'} and add again.`
        : `${added.length} pantry item${added.length === 1 ? '' : 's'} added.`;
    });
  }
  private async showSavedToast(count: number): Promise<void> { const toast = await this.toastController.create({ message: `${count} item${count === 1 ? '' : 's'} added to your pantry`, duration: 2600, position: 'top', color: 'success', icon: 'checkmark-circle-outline', buttons: [{ text: 'OK', role: 'cancel' }] }); await toast.present(); }
  private applyCandidate(candidate: PantryInputCandidate | undefined, message: string) { if (candidate) { this.form.name = candidate.name || this.form.name; this.form.quantity = candidate.quantity || this.form.quantity; this.form.unit = candidate.unit || this.form.unit; this.form.purchase_source = candidate.purchase_source || this.form.purchase_source; this.form.storage_type = candidate.storage_type || this.form.storage_type; } this.message = message; this.processingInput = false; }
  requestSavePantryItem() { if (!this.isCompletePantryForm()) { this.message = 'Enter an ingredient, a positive quantity, and a unit before reviewing.'; return; } this.message = ''; this.confirmingPantryAdd = true; this.revealConfirmation(); }
  cancelPantryConfirmation() { this.confirmingPantryAdd = false; }
  confirmSavePantryItem() { if (!this.isCompletePantryForm()) { this.confirmingPantryAdd = false; this.message = 'The pantry details changed. Review the ingredient, quantity, and unit again.'; return; } this.confirmingPantryAdd = false; this.saving = true; this.message = ''; const request = this.editingId ? this.api.updatePantry(this.editingId, this.form) : this.api.addPantry(this.form); request.subscribe({ next: () => { const familyId = this.form.family_id; this.editingId = null; this.form = this.emptyForm(familyId); this.closeAddPanel(); this.message = 'Pantry item saved.'; this.saving = false; this.loadPantryItems(); }, error: error => { this.message = apiErrorMessage(error, 'Could not save the pantry item.'); this.saving = false; } }); }
  pantryScopeLabel(): string { return this.form.family_id ? `${this.families.find(family => family.id === this.form.family_id)?.name || 'Selected family'} shared pantry` : 'My personal pantry'; }
  private isCompletePantryForm(): boolean { return !!this.form.name.trim() && Number(this.form.quantity) > 0 && !!this.form.unit.trim(); }
  shareWithActiveFamily(item: PantryItem) {
    if (!this.activeFamily) { this.message = 'Choose a family before sharing pantry stock.'; return; }
    if (!confirm(`Move ${item.name} to ${this.activeFamily.name}'s shared pantry? Family meal plans will then count it as available.`)) return;
    this.api.updatePantry(item.id, { family_id: this.activeFamily.id }).subscribe({
      next: () => { this.message = `${item.name} is now available to ${this.activeFamily!.name}'s meal plans.`; this.loadPantryItems(); },
      error: error => this.message = error?.error?.message || `Could not share ${item.name} with the family pantry.`,
    });
  }
  isDeleting(itemId: number | null | undefined): boolean { return itemId != null && this.deletingIds.has(itemId); }
  deletePantryItem(item: PantryItem) {
    if (this.deletingIds.has(item.id) || !confirm(`Delete ${item.name} from the pantry?`)) return;
    this.deletingIds.add(item.id);
    const done = (message: string) => {
      this.deletingIds.delete(item.id);
      // Deleting from the edit sheet closes it (it used to reopen a blank "Add ingredient" form).
      if (this.editingId === item.id) { this.editingId = null; this.closeAddPanel(); }
      this.message = message;
      this.loadPantryItems();
    };
    this.api.deletePantry(item.id).subscribe({
      next: () => done('Pantry item deleted.'),
      // 404 means it is already gone (for example deleted from another device or tab): same end result for the user.
      error: error => error?.status === 404
        ? (this.api.invalidatePantryCache(), done('Pantry item deleted.'))
        : (this.deletingIds.delete(item.id), this.message = 'Could not delete the pantry item.'),
    });
  }
  deleteEditingPantryItem(): void { const item = this.allPantryItems().find(pantryItem => pantryItem.id === this.editingId); if (item) this.deletePantryItem(item); }
  /** True while a "Remove all" is running, so a second tap cannot send duplicate deletes. */
  removingExpired = false;
  deleteExpiredItems(items: PantryItem[]) { const expired = this.expiredItems(items); if (this.removingExpired || !expired.length || !confirm(`Delete ${expired.length} expired pantry item${expired.length === 1 ? '' : 's'}? This cannot be undone.`)) return; this.removingExpired = true; forkJoin(expired.map(item => this.api.deletePantry(item.id))).subscribe({ next: () => { this.removingExpired = false; this.message = `${expired.length} expired pantry item${expired.length === 1 ? '' : 's'} deleted.`; this.loadPantryItems(); }, error: () => { this.removingExpired = false; this.message = 'Could not delete all expired pantry items. Please try again.'; this.loadPantryItems(); } }); }
  async recordFreshnessAction(item: PantryItem, action: 'still_fresh' | 'spoiled' | 'used' | 'discarded' | 'undo_used') { if (action === 'used') { const modal = await this.modalController.create({ component: UseAmountModalComponent, componentProps: { item }, initialBreakpoint: 0.62, breakpoints: [0, 0.62, 0.9] }); await modal.present(); const { data, role } = await modal.onDidDismiss<{ amount: number; reason: string }>(); if (role !== 'confirm' || !data) return; this.api.updateFreshness(item.id, 'used', data.amount, data.reason).subscribe({ next: ({ item: updated }) => { this.message = `${updated.name} updated.`; this.loadPantryItems(); }, error: error => this.message = apiErrorMessage(error, 'Could not record usage.') }); return; } this.updatingFreshnessIds.add(item.id); this.api.updateFreshness(item.id, action).subscribe({ next: ({ item: updated }) => { this.message = action === 'still_fresh' ? `${updated.name} is fresh until tomorrow.` : `${updated.name} updated.`; this.updatingFreshnessIds.delete(item.id); this.loadPantryItems(); }, error: error => { this.updatingFreshnessIds.delete(item.id); this.message = apiErrorMessage(error, 'Could not update freshness.'); } }); }
  canMarkStillFresh(item: PantryItem): boolean { if (!['fresh', 'review'].includes(item.freshness_status || 'fresh')) return false; if (!item.expiry_date) return !!item.freshness_review_date; return this.dateOnly(item.expiry_date) === this.todayDate(); }
  isExpired(item: PantryItem): boolean { return !!item.expiry_date && this.dateOnly(item.expiry_date) < this.todayDate(); }
  /** Staples are never bulk-removed as expired. */
  expiredItems(items: PantryItem[]): PantryItem[] { return items.filter(item => !item.is_staple && this.isExpired(item)); }
  isAttention(item: PantryItem): boolean { return item.freshness_status === 'review' || (!!item.freshness_review_date && new Date(item.freshness_review_date).getTime() <= Date.now()); }
  /** Icon that matches the food: a fish only for seafood (chicken used to show a fish). */
  itemIcon(item: PantryItem): string {
    const name = item.name.toLowerCase();
    if (/fish|tuna|bangus|tilapia|salmon|shrimp|prawn|squid|crab|galunggong/.test(name)) return 'fish-outline';
    if (/egg/.test(name)) return 'egg-outline';
    switch (this.itemCategory(item)) {
      case 'Protein': return 'restaurant-outline';
      case 'Produce': return 'leaf-outline';
      case 'Dairy': return 'cafe-outline';
      default: return 'basket-outline';
    }
  }

  itemCategory(item: PantryItem): string {
    const name = item.name.toLowerCase();
    if (/chicken|pork|beef|fish|tuna|shrimp|egg|meat/.test(name)) return 'Protein';
    if (/milk|cheese|butter|yogurt/.test(name)) return 'Dairy';
    if (/rice|bread|flour|pasta|noodle|oat/.test(name)) return 'Grains';
    if (/onion|garlic|tomato|potato|carrot|vegetable|pepper|cabbage|ginger/.test(name)) return 'Produce';
    return 'Pantry';
  }
  categoryCount(category: string): number { return this.allPantryItems().filter(item => category === 'All' || this.itemCategory(item) === category).length; }
  filteredItems(items: PantryItem[]): PantryItem[] {
    const query = this.pantrySearch.trim().toLowerCase();
    return items.filter(item => (this.selectedCategory === 'All' || this.itemCategory(item) === this.selectedCategory) && (!query || item.name.toLowerCase().includes(query)));
  }
  // Expired counts as the red state; a low quantity used to win and showed "Expired" in orange.
  /** Common Filipino pantry staples offered in "Set up staples" (names must exist in the ingredient catalogue). */
  readonly stapleChoices: Array<{ name: string; label: string; unit: string }> = [
    { name: 'salt', label: 'Salt', unit: 'g' }, { name: 'oil', label: 'Cooking oil', unit: 'ml' }, { name: 'garlic', label: 'Garlic', unit: 'cloves' },
    { name: 'onion', label: 'Onion', unit: 'pieces' }, { name: 'soy sauce', label: 'Soy sauce (toyo)', unit: 'tbsp' }, { name: 'fish sauce', label: 'Fish sauce (patis)', unit: 'tbsp' },
    { name: 'vinegar', label: 'Vinegar (suka)', unit: 'ml' }, { name: 'black pepper', label: 'Black pepper', unit: 'g' },
    { name: 'ginger', label: 'Ginger', unit: 'thumb' }, { name: 'bay leaves', label: 'Bay leaves', unit: 'pcs' },
  ];
  savingStaples = false;

  /** Staples in the pantry currently shown (personal or the selected household). */
  stapleItems(): PantryItem[] { return this.usableScopeItems().filter(item => item.is_staple); }
  /** Where staples are saved: the household you are viewing, else your personal pantry. */
  get stapleScopeLabel(): string { return this.activeFamily ? `${this.activeFamily.name} shared pantry` : 'your personal pantry'; }
  /** Usable (fresh / in review) lots in the pantry staples apply to. Used/spoiled lots never count. */
  private usableScopeItems(): PantryItem[] {
    return this.allPantryItems().filter(item => (item.family_id ?? null) === (this.viewFamilyId ?? null) && (!item.freshness_status || item.freshness_status === 'fresh' || item.freshness_status === 'review'));
  }

  /** Pick staples ("always have"): they count as in stock, never as missing, and are never used up. */
  async chooseStaples(): Promise<void> {
    if (this.savingStaples) return;
    const scopeItems = this.usableScopeItems();
    const lotsNamed = (name: string) => scopeItems.filter(item => item.name.toLowerCase() === name);
    const isStaple = (name: string) => lotsNamed(name).some(item => item.is_staple);
    let chosen: string[] | undefined;
    const alert = await this.alerts.create({
      header: 'Your staples',
      message: `Things you always have in ${this.stapleScopeLabel}. Recipes treat them as in stock, and cooking never uses them up.`,
      inputs: this.stapleChoices.map(choice => ({ type: 'checkbox' as const, label: choice.label, value: choice.name, checked: isStaple(choice.name) })),
      buttons: [{ text: 'Cancel', role: 'cancel' }, { text: 'Save', role: 'confirm', handler: (values: string[]) => { chosen = values; } }],
    });
    await alert.present(); await alert.onDidDismiss();
    if (!chosen) return;
    const requests: Observable<boolean>[] = [];
    this.stapleChoices.forEach(choice => {
      const wanted = chosen!.includes(choice.name);
      const lots = lotsNamed(choice.name);
      const flag = (item: PantryItem, value: boolean) => requests.push(this.api.updatePantry(item.id, { is_staple: value }).pipe(map(() => true), catchError(() => of(false))));
      if (!wanted) { lots.filter(item => item.is_staple).forEach(item => flag(item, false)); return; } // untick clears every staple lot
      if (lots.some(item => item.is_staple)) return;                                                     // already a staple
      if (lots.length) { flag(lots[0], true); return; }                                                 // flag a usable lot
      requests.push(this.api.addPantry({ ...this.emptyForm(this.viewFamilyId), name: choice.name, quantity: '1', unit: choice.unit, is_staple: true }).pipe(map(() => true), catchError(() => of(false))));
    });
    if (!requests.length) return;
    this.savingStaples = true;
    forkJoin(requests).subscribe(results => {
      this.savingStaples = false;
      const failed = results.filter(ok => !ok).length;
      this.message = failed ? `Saved staples, but ${failed} could not be updated. Try again.` : 'Staples saved. Recipes now count them as always in stock.';
      this.loadPantryItems();
    });
  }

  stockState(item: PantryItem): 'low' | 'expiring' | 'good' {
    if (item.is_staple && !this.isExpired(item)) return 'good'; if (this.isExpired(item) || this.isAttention(item) || item.freshness_status === 'spoiled') return 'expiring'; return this.isLowStock(item) ? 'low' : 'good'; }
  stockLabel(item: PantryItem): string { if (item.is_staple && !this.isExpired(item)) return 'Staple · always have'; if (item.freshness_status === 'discarded') return 'Discarded'; if (this.isExpired(item) || item.freshness_status === 'spoiled') return 'Expired'; const state = this.stockState(item); return state === 'expiring' ? 'Expiring soon' : state === 'low' ? 'Low stock' : 'In stock'; }
  allPantryItems(): PantryItem[] { return [...this.personalItems, ...this.householdItems]; }
  private isLowStock(item: PantryItem): boolean { return Number(item.quantity_value ?? item.quantity ?? 0) <= 1 && !this.isAttention(item); }
  inventoryGroups(): Array<{ title: string; items: PantryItem[]; shared: boolean; key: string }> { return [{ title: 'Your pantry', items: this.personalItems, shared: false, key: 'personal' }, ...this.families.map(family => ({ title: `${family.name} pantry`, items: this.householdItems.filter(item => item.family_id === family.id), shared: true, key: `family-${family.id}` }))]; }
  inventoryVisible(key: string): boolean { return !this.hiddenInventoryKeys.has(key); }
  toggleInventory(key: string): void { this.hiddenInventoryKeys.has(key) ? this.hiddenInventoryKeys.delete(key) : this.hiddenInventoryKeys.add(key); }
  returnToMeal(): void { if (this.returnToMealId) this.router.navigate(['/meal-details', this.returnToMealId]); }
  private applyPantryChange(items: PantryItem[]): void {
    if (!items.length) return;
    this.pantryMutationVersion++;
    const personalItems = items.filter(item => !item.family_id);
    const householdItems = items.filter(item => !!item.family_id);
    this.personalItems = this.mergePantryItems(this.personalItems, personalItems);
    this.householdItems = this.mergePantryItems(this.householdItems, householdItems);
    this.pantryLoadError = '';
    this.refreshReminders();
  }
  private mergePantryItems(current: PantryItem[], changes: PantryItem[]): PantryItem[] {
    const items = new Map(current.map(item => [item.id, item]));
    changes.forEach(item => items.set(item.id, item));
    return Array.from(items.values());
  }
  private readMealReturnContext(): void { const scope = this.route.snapshot.queryParamMap.get('scope'); this.requestedScope = scope === 'family' || scope === 'personal' ? scope : undefined; const familyId = Number(this.route.snapshot.queryParamMap.get('family_id')); this.requestedFamilyId = Number.isInteger(familyId) && familyId > 0 ? familyId : undefined; const mealId = Number(this.route.snapshot.queryParamMap.get('return_to_meal_id')); this.returnToMealId = Number.isInteger(mealId) && mealId > 0 ? mealId : undefined; }
  private emptyForm(familyId: number | null = null): PantryForm { return { is_staple: false, name: '', quantity: '1', unit: '', purchase_date: localDateString(), expiry_date: '', freshness_review_date: '', purchase_source: 'unknown', storage_type: 'unknown', freshness_condition: 'unknown', family_id: familyId }; }
  private dateOnly(value?: string): string { return value ? value.slice(0, 10) : ''; }
  private todayDate(): string { const today = new Date(); return `${today.getFullYear()}-${String(today.getMonth() + 1).padStart(2, '0')}-${String(today.getDate()).padStart(2, '0')}`; }
  private refreshReminders(): void { void this.reminders.schedule([...this.personalItems, ...this.householdItems]); }
}
