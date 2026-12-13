// This file can be replaced during build by using the `fileReplacements` array.
// `ng build` replaces `environment.ts` with `environment.prod.ts`.
// The list of file replacements can be found in `angular.json`.

const defaultAndroidApiBaseUrl = 'http://10.0.2.2:8001/api';
const androidApiBaseUrl = typeof localStorage === 'undefined'
  ? defaultAndroidApiBaseUrl
  : localStorage.getItem('whattocook_android_api_base_url')?.trim() || defaultAndroidApiBaseUrl;

export const environment = {
  production: false,
  // Browser dev: same-origin '/api' is proxied by `ng serve` (proxy.conf.json) to Laravel on 127.0.0.1:8001.
  // Same origin means no CORS preflight per call, and no slow localhost -> IPv6 fallback on Windows.
  apiBaseUrl: '/api',
  // Android emulator default; physical-device overrides are documented in docs/01-setup-run-test.md.
  androidApiBaseUrl
};
/*
 * For easier debugging in development mode, you can import the following file
 * to ignore zone related error stack frames such as `zone.run`, `zoneDelegate.invokeTask`.
 *
 * This import should be commented out in production mode because it will have a negative impact
 * on performance if an error is thrown.
 */
// import 'zone.js/plugins/zone-error';  // Included with Angular CLI.
