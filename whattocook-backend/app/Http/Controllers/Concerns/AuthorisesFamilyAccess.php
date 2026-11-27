<?php

namespace App\Http\Controllers\Concerns;

use App\Models\FamilyMember;
use Illuminate\Http\Request;
use Illuminate\Validation\ValidationException;

/**
 * The single definition of "may this caller act for this family?".
 * Family scope is allowed only for an *accepted* member; anything else is 403.
 * Personal scope (null family) always passes. See docs/12-api-reference.md.
 */
trait AuthorisesFamilyAccess
{
    protected function canUseFamily(Request $request, ?int $familyId): void
    {
        if ($familyId !== null) {
            abort_unless(
                FamilyMember::where(['family_id' => $familyId, 'user_id' => $request->user()->id, 'status' => 'accepted'])->exists(),
                403,
            );
        }
    }

    /**
     * Rows keep the scope they were created in. Moving a pantry item, shopping item or meal
     * between personal and household (or between households) is not an edit: it would hand
     * one person's row to another scope, so it is rejected. Create a new row instead.
     */
    protected function rejectScopeChange(Request $request, ?int $currentFamilyId): void
    {
        if (! $request->exists('family_id')) {
            return;
        }
        $requested = $request->input('family_id');
        $requested = ($requested === null || $requested === '') ? null : (is_numeric($requested) ? (int) $requested : $requested);
        if ($requested !== $currentFamilyId) {
            throw ValidationException::withMessages(['family_id' => ['This item belongs to another list. Create a new one in the household you want instead of moving it.']]);
        }
    }

    protected function isHouseholdOwner(Request $request, ?int $familyId): bool
    {
        return $familyId !== null && FamilyMember::where([
            'family_id' => $familyId, 'user_id' => $request->user()->id, 'status' => 'accepted', 'role' => 'owner',
        ])->exists();
    }
}
