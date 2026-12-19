# Upgrade Guide

This document provides instructions for upgrading between versions of Contributte Sentry.

## Table of Contents

- [Upgrading from 0.5.x to 0.6.x](#upgrading-from-05x-to-06x)

---

## Upgrading from 0.5.x to 0.6.x

### Sentry SDK 5

This package requires `sentry/sentry` 5. Read the official [upgrade guide](https://github.com/getsentry/sentry-php/blob/master/UPGRADE-5.0.md) first, especially:

- `send_default_pii` has been removed and replaced by `data_collection`, whose defaults collect more data. See [Privacy](.docs/README.md#privacy).
- `context_lines` has been replaced by `data_collection.frame_context_lines`, `enable_tracing` by `traces_sample_rate`.
- Invalid options are ignored silently instead of throwing an exception.
- `max_request_body_size: none` has been renamed to `never`. SDK 5 would ignore `none` and collect request bodies (`medium`), so this package throws an exception for invalid values.
- `DedupeIntegration` is a default integration now. Keep `default_integrations` enabled (default) to avoid duplicate events.

### Breaking changes in this package

- `BaseIntegration::setup()` receives `Sentry\ClientInterface` instead of `Sentry\State\HubInterface`. Update your custom integrations:
  ```php
  public function setup(ClientInterface $client, Event $event, EventHint $hint): ?Event
  ```
- The default `RequestIntegration` sends the client IP address resolved by Nette (trusted proxies, `http › proxy`) instead of the raw `REMOTE_ADDR`.
- `NetteHttpIntegration` has been removed. The default `RequestIntegration` collects the Nette request via `NetteRequestFetcher` (use `data_collection.http_headers` instead of removed `pii_sanitize_headers` option). `NetteRequestFetcher` accepts the DI container as well (the request is used only if created and not in CLI).
- `NetteSecurityIntegration` sends identity data only for keys listed in `identityKeys`. The protected method `shouldCollectUserInfo()` has been removed (the SDK option `data_collection.user_info` is used).
- `NetteSessionIntegration` sends only names of session sections, use `sendData: true` and `sendId: true` for the previous behavior.
- `ExtraIntegration` does not send environment variables, use `setPreset('env')` for the previous behavior. The `hostname` preset is deprecated and disabled by default (hostname is sent by the SDK as `server_name`), previously it was controlled by the `env` preset.
- `IgnoreErrorIntegration` option `ignore_exception_instance` is deprecated, use the SDK option `ignore_exceptions` (it ignores also subclasses and events with the class in previous exceptions).
- `logger.captureLevels` replaces the default levels now (previously it was merged with them). List all levels you want to capture.
- `Sentry::register()` returns the created client and the client is registered as `sentry.client` service.
- `S3Signer` computes the request date for every signature, `S3Signer::doAuthorization()` receives the date as a new argument.
- Unused `Contributte\Sentry\Utils\Strings` class and `Regex::matchAll()` method have been removed.
- `S3Uploader` uses 10 seconds timeout by default (previously unlimited) and fails on HTTP error status codes.
- Invalid DSN throws `LogicalException` (SDK 5 would silently disable sending events), the same for invalid `max_request_body_size`.
- `clientBuilder` accepts only `representationSerializer`, `logger`, `sdkIdentifier`, `sdkVersion` and `transport` keys, `sdkIdentifier` and `sdkVersion` have to be strings.
- Integrations are validated: class names have to implement `Sentry\Integration\IntegrationInterface` (checked during compilation), services are checked when the client is created, `client.integrations` has to be an array or a callable.
- `IgnoreErrorIntegration` throws `Contributte\Sentry\Exception\LogicalException` for invalid options (previously exceptions of `symfony/options-resolver`).
- `NetteSecurityIntegration` sends username only if `data_collection.user_info` is enabled. With `anonymizeIp`, it attaches a user with anonymized IP address also to events of anonymous users.
- `NetteApplicationIntegration` and `NetteApplicationMonitor` filter presenter parameters and URL according to `data_collection.url_query_params`. `NetteApplicationMonitor` sets HTTP status code of the transaction, so transactions with ignored status codes (e.g. 404) are not sent.
- Integrations use only services, which are already created (e.g. `Nette\Application\Application`, `Nette\Http\Session`), they do not create them during error handling.
