// This file can be replaced during build by using the `fileReplacements` array.
// `ng build` replaces `environment.ts` with `environment.prod.ts`.
// The list of file replacements can be found in `angular.json`.

export const environment = {
  production: false,
  // Browser dev: same-origin '/api' is proxied by `ng serve` (proxy.conf.json) to Laravel on 127.0.0.1:8000.
  // Same origin means no CORS preflight per call, and no slow localhost -> IPv6 fallback on Windows.
  apiBaseUrl: '/api',
  // Android device: must be the PC's Wi-Fi IP (on the phone, "localhost" is the phone itself).
  // Start Laravel with: php artisan serve --host=0.0.0.0 --port=8000 (or ./dev.ps1 -Phone).
  androidApiBaseUrl: 'http://172.20.10.11:8000/api'
};
/*
 * For easier debugging in development mode, you can import the following file
 * to ignore zone related error stack frames such as `zone.run`, `zoneDelegate.invokeTask`.
 *
 * This import should be commented out in production mode because it will have a negative impact
 * on performance if an error is thrown.
 */
// import 'zone.js/plugins/zone-error';  // Included with Angular CLI.
