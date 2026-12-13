import { ExportService } from '../services/export.service';
import { ApiService } from '../services/api.service';
import { AuthService } from '../services/auth.service';
import { HouseholdContextService } from '../services/household-context.service';
import { MealHistoryPage } from './meal-history.page';

describe('MealHistoryPage export', () => {
  it('shows an error when the requested export cannot be saved', async () => {
    const api = {} as ApiService;
    const exports = jasmine.createSpyObj<ExportService>('ExportService', ['downloadText', 'downloadImage', 'downloadPdfLines']);
    exports.downloadText.and.returnValue(Promise.reject(new Error('device storage unavailable')));
    const page = new MealHistoryPage(api, {} as AuthService, {} as HouseholdContextService, exports);

    page.export('text');
    await Promise.resolve();

    expect(page.exportError).toBe('Could not export meal history. Please try again.');
  });
});
