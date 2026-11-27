/** Shape of an HttpErrorResponse as far as the pages care. */
export interface ApiErrorLike { status?: number; error?: { message?: string; errors?: Record<string, string[]> } | null }

/**
 * User-facing text for a failed API call.
 * - 4xx: the first validation message, else the API message (these are written for users).
 * - 5xx / network: the fallback, because server messages may contain internals (SQL, paths).
 */
export function apiErrorMessage(error: ApiErrorLike | null | undefined, fallback: string): string {
  const status = error?.status;
  // 0 = no response (offline/CORS). Errors without a status are not HTTP responses; use their message.
  if (status === 0 || (status !== undefined && status >= 500)) return fallback;
  const first = Object.values(error?.error?.errors || {})[0]?.[0];
  return first || error?.error?.message || fallback;
}
