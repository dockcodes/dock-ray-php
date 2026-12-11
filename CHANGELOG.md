# CHANGELOG

## 1.6.0

- Dropped the abandoned `php-http/message-factory` package from the requirements
  (`composer audit` reported it). The SDK uses only PSR-17 factories;
  `psr/http-client` is now required explicitly.
- symfony/http-client older than 6.3 (PHP 7.4 and 8.0) cannot build its
  `HttplugClient` without that package. The SDK then sends events through
  Symfony's `Psr18Client` wrapped in `EmulatedHttpAsyncClient` (synchronous
  delivery, same timeout and proxy settings) instead of failing to find a client.

## 1.5.0 — 2026-10-14

- Added Drupal Composer inventory with the installed Drupal core version.

## 1.4.0

- Added opt-in production Composer inventory reporting, secure CLI/cron delivery,
  package exclusions and compatibility with DockRay vulnerability alerts.

- Lowered the requirement to PHP 7.4: no promoted or readonly properties,
  `match`, nullsafe calls, union types or PHP 8 string functions in the source.
  `Dock\Ray\Util\Compat` replaces `str_starts_with()`, `str_contains()` and
  `get_debug_type()` on PHP 7.4 with identical results.
- The Monolog handler supports Monolog 1, 2 and 3. `write()` is declared by
  `CompatibilityProcessingHandlerTrait` against whichever signature the
  installed Monolog uses; the handler itself implements `doWrite(array)`.
- HTTP client discovery no longer lets a half-installed client abort the
  request: every candidate is tried in isolation and a failing one falls
  through to the next. `HttplugClient` from symfony/http-client 5.4 throws
  while being autoloaded when `php-http/message-factory` is missing.
