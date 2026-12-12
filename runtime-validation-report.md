# Runtime Validation Report

**Generated**: 2026-12-10T22:19:20+08:00
**Target**: C:\Users\HP\www\WhatToCookv3

## Summary

| Step | Status | Exit Code | Details |
|------|--------|-----------|---------|
| Docker capability | Fallback | 1 | Docker command exists but the daemon is not responding |
| Node.js capability | PASS | 0 | Node.js v24.18.1 available |
| Playwright browser setup | PASS | 0 | Chromium for Playwright installed |
| Laravel startup | PASS | 0 | `/up` returned HTTP 200 on port 8001 |
| Laravel integration tests | PASS | 0 | 125 tests passed, 701 assertions |
| Angular lint | PASS | 0 | All files passed linting |
| Angular unit tests | PASS | 0 | 61 tests passed |
| Angular production build | PASS | 0 | Production build completed with a CI HTTPS API URL |
| Playwright E2E tests | PASS | 0 | 4 tests passed |

**Overall**: PASS

## Legacy Test Migration

No legacy Playwright or Cypress assets were present. No rewrite or reuse decision was required.

## Test Evidence

- Laravel: `php artisan test` — 125 passed
- Angular: `npm run lint` — passed
- Angular: `npm run test:ci` — 61 passed
- Angular: `npm run build` with `WHATTOCOOK_API_BASE_URL=https://api.example.test/api` — passed
- Playwright: `npm run test:e2e` — 4 passed
- Playwright report: `frontend/playwright-report/index.html`
- Playwright failure traces are under `frontend/test-results/`

## Verdict

```text
environment:
  docker: UNAVAILABLE — Get-Command found Docker, but docker info reported that the daemon was not responding
  node: AVAILABLE — v24.18.1
  playwright: AVAILABLE — Chromium browser installation completed with exit code 0
  infra-tier: FALLBACK(embedded/in-memory) — Docker unavailable; Laravel tests used the SQLite in-memory test configuration
  browser-tier: PRIMARY(Playwright) — Node.js and Chromium were available
startup: PASS — php artisan serve --host=127.0.0.1 --port=8001, /up returned HTTP 200
integration: PASS — exit_code: 0, passed: 125, failed: 0, skipped: 0, scope: Laravel PHPUnit suite with SQLite
e2e: PASS — exit_code: 0, passed: 4, failed: 0, flows: auth failure and registration, protected-route guard, dashboard, pantry write/read-back/cleanup
overall: PASS — all available primary and fallback tiers passed
```

## Known Gaps

- Docker-backed infrastructure was not exercised because the Docker daemon was unavailable. The backend suite ran with SQLite in-memory infrastructure, so PostgreSQL/MySQL-specific behavior was not validated.
- Playwright was run against the local Angular development server and Laravel SQLite-backed database.
- One Angular template warning remains: [meal-details.page.html](frontend/src/app/meal-details/meal-details.page.html:92) uses an unnecessary optional chain.
- The production build used `https://api.example.test/api` as a CI artifact URL, not a deployed API hostname.
