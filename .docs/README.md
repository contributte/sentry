# Contributte Sentry

## Content

- [Setup](#setup)
- [Configuration](#configuration)
- [Privacy](#privacy)
- [Extra](#extra)
- [Usage](#usage)
- [Upgrade to Sentry SDK 5](#upgrade-to-sentry-sdk-5)
- [Examples](#examples)

## Setup

Install composer package.

```bash
composer require contributte/sentry
```

Register Nette extension.

```
extensions:
    sentry: Contributte\Sentry\DI\SentryExtension
```

## Configuration

Minimal configuration could look like this:

```neon
sentry:
    # Enabled only on production
    enable: %productionMode%

    # Client configuration
    client:
        dsn: "https://{KEY1}@{KEY2}.ingest.sentry.io/{KEY3}"
```

Full configuration could look like this:

```neon
sentry:
    # Enable / disable on local or producation
    enable: %productionMode%

    # Enable / disable build-in and Nette integrations
    integrations: true

    # Sentry logger configuration
    logger:
        # Capture messages [Debugger::log("this is error")]
        captureMessages: true

        # Capture levels [Debugger::log("this is error", "error")]
        captureLevels:
            # - debug
            # - info
            - warning
            - error
            - exception
            - critical

    # Sentry client configuration
    client:

        # Disable integrations in sentry.integrations if you want to override this list
        integrations: [
            # Sentry
            Sentry\Integration\EnvironmentIntegration()
            Sentry\Integration\ErrorListenerIntegration()
            Sentry\Integration\ExceptionListenerIntegration()
            Sentry\Integration\FatalErrorListenerIntegration()
            Sentry\Integration\FrameContextifierIntegration(null)
            Sentry\Integration\ModulesIntegration()
            Sentry\Integration\RequestIntegration(Contributte\Sentry\Integration\NetteRequestFetcher())
            Sentry\Integration\TransactionIntegration()
            # Nette
            Contributte\Sentry\Integration\NetteApplicationIntegration()
            Contributte\Sentry\Integration\NetteSecurityIntegration()
            Contributte\Sentry\Integration\NetteSessionIntegration()
            Contributte\Sentry\Integration\ExtraIntegration([
                # version: %appVersion%
            ])
            # Integration registered as a service
            # @myIntegration
        ]
        # Keep default SDK integrations (e.g. DedupeIntegration, which prevents duplicate events)
        default_integrations: true
        prefixes: [%appDir%]
        sample_rate: 1
        attach_stacktrace: true
        http_compression: true
        environment: local
        release: latest
        dsn: "https://{KEY1}@{KEY2}.ingest.sentry.io/{KEY3}"
        server_name: ::gethostname()
        # before_send: [@myService, beforeSend]
        tags: [
            # version: %appVersion%
        ]
        error_types: 32767 # E_ALL
        max_breadcrumbs: 100
        # before_breadcrumb: [@myService, beforeBreadcrumb]
        in_app_exclude: []
        # What data is collected automatically, see Privacy section
        data_collection:
            user_info: false
        max_value_length: 1024
        http_proxy: null
        capture_silenced_errors: false
        max_request_body_size: medium
        class_serializers: []
        traces_sample_rate: 1

    # The only way to customize client builder (class name, service reference or statement)
    clientBuilder:
        representationSerializer: @representationSerializer
        logger: Psr\Log\NullLogger()
        sdkIdentifier: foo
        sdkVersion: "1.0"
        transport: @transport
```

Service references (`@service`, `@Type`, `@service::method()`) are resolved by the DI container,
so they can be used anywhere in `client` options, e.g. for callables like `before_send`.
The Sentry client is registered as a non-autowired service `sentry.client`.

Integrations are validated during compilation, every item has to be an integration class name, service reference or statement
(an invalid item would make the SDK ignore all integrations). Instead of a list, `client.integrations` can be a callable,
which filters the SDK default integrations (e.g. removes `DedupeIntegration`). Then the integrations of this extension have to be disabled:

```neon
sentry:
    integrations: false
    client:
        integrations: Closure::fromCallable([@integrationsFilter, filter])
```

The extension requires Tracy extension (`Tracy\Bridges\Nette\TracyExtension`), its logger is used together with Sentry logger.
Invalid DSN (e.g. a typo in environment variable) throws an exception, use `dsn: false` or empty DSN to disable sending events.

> Sentry SDK 5 does not throw on invalid options anymore. An unknown option or a value of a wrong type is ignored
> and only reported to the SDK logger. Configure `clientBuilder.logger` during development to see these messages.

To log SDK messages to Tracy log files during development, pass the Tracy logger to the PSR-3 adapter explicitly.
Don't use it in production as is, the SDK logs debug and info messages on every request (e.g. installed integrations).

```neon
sentry:
    clientBuilder:
        logger: Tracy\Bridges\Psr\TracyToPsrLoggerAdapter(@tracy.logger)
```

Without the argument, the autowired logger is the `MultiLogger`, which sends SDK messages (with levels from `logger.captureLevels`)
to Sentry as well. Messages logged by the SDK while an event is being sent are never sent to Sentry again (to avoid infinite recursion).

See more about configuration under key `sentry` in [official documentation](https://docs.sentry.io/platforms/php/).

## Privacy

Sentry SDK 5 decides which data are collected automatically by the `data_collection` option
(the `send_default_pii` option has been removed). **The defaults collect more data than before**: user's IP address,
cookies, HTTP headers, query parameters and request bodies are collected and only values with sensitive names are replaced by `[Filtered]`.

To collect roughly the same data as `send_default_pii: false` in SDK 4, use this restrictive configuration:

```neon
sentry:
    client:
        data_collection:
            user_info: false
            cookies: [mode: "off"]  # quoted, off is boolean in NEON
            http_bodies: [incomingRequest]
            # SDK 4 filtered these headers, SDK 5 sends them (they contain client IP address behind a proxy)
            http_headers:
                request: [mode: denyList, terms: [x-forwarded-for, x-real-ip, forwarded]]
            gen_ai: [inputs: false, outputs: false]
            database_query_data: false
            queues: false
```

Integrations of this package respect the `data_collection` option or send potentially sensitive data only if you enable it explicitly:

- `NetteSecurityIntegration` sends user's username, e-mail and IP address only if `data_collection.user_info` is enabled. Identity data are sent only for keys listed in `identityKeys`. User ID and roles are always sent.
- `NetteApplicationIntegration` and `NetteApplicationMonitor` filter presenter parameters and URL like URL query parameters (`data_collection.url_query_params`), so values with sensitive names (e.g. `token`, `password`) are replaced by `[Filtered]`. Add your own terms to filter other parameters (e.g. `email`).
- `NetteSessionIntegration` sends only names of session sections. Session data and session ID are sent only with `sendData: true` and `sendId: true`.
- `ExtraIntegration` does not send environment variables (they often contain secrets), unless you enable the `env` preset.

## Extra

### Integrations

> Read about integrations in [official Sentry documentation](https://docs.sentry.io/platforms/php/integrations/).

Integrations are some kind of plugins for Sentry SDK. This package brings several integrations.

**NetteApplicationIntegration**

Add information about `nette/application` requests (presenter, method and parameters) to Sentry event.
Parameters are filtered according to `data_collection.url_query_params`.

```neon
sentry:
    client:
        integrations:
            - Contributte\Sentry\Integration\NetteApplicationIntegration()
```

**RequestIntegration with Nette request**

Request data (URL, headers, cookies, body, client IP address) are collected by the SDK `RequestIntegration`,
which is registered by default with `NetteRequestFetcher`. The fetcher converts the Nette HTTP request to a PSR-7 request
(e.g. with the client IP address resolved by Nette from trusted proxies), so the SDK options `max_request_body_size` and `data_collection` are respected.
The Nette request is used only if it was already created and the script handles an HTTP request (not in CLI),
otherwise the request is created from globals (as the SDK does). The request body is read only if it is collected.

Without argument, `NetteRequestFetcher` uses the request of the active client's container (the extension binds the container to the client),
so it works also when a container is created for every request (the SDK processes events of all clients by the `RequestIntegration` set up first in the process).

Values of sensitive cookies, headers and body fields are filtered, the client IP address (`REMOTE_ADDR`) is sent only when `data_collection.user_info` is enabled (it is enabled by default).
Proxy headers with client IP address (e.g. `X-Forwarded-For`, `X-Real-IP`) are sent regardless of `user_info`, filter them by
`data_collection.http_headers` (see [Privacy](#privacy)) or anonymize them by `NetteSecurityIntegration(anonymizeIp: true)`.

```neon
sentry:
    client:
        # Only if integrations of this extension are disabled (sentry › integrations: false)
        integrations:
            - Sentry\Integration\RequestIntegration(Contributte\Sentry\Integration\NetteRequestFetcher())

        # optionally filter custom headers
        data_collection:
            http_headers:
                request: [mode: denyList, terms: [x-api-key]]
```

**NetteSecurityIntegration**

Add information about `nette/security` logged user (id, username and roles) to Sentry event.

The username, e-mail and IP address are sent only when the SDK allows to collect user info
(`data_collection.user_info`, enabled by default in SDK 5). Identity data (`IIdentity::getData()`) may contain
sensitive values, so they are sent only for keys listed in the `identityKeys` option (and only when collecting user info is allowed).

If you want to send the IP address in anonymized form (IPv4 `/24`, IPv6 `/48`, e.g. `192.168.122.1` → `192.168.122.0`),
enable the `anonymizeIp` option. The anonymized IP address is then sent instead of the full one in every event
(also for anonymous users), even if collecting user info is disabled. IP addresses in the request data collected by
`RequestIntegration` (`REMOTE_ADDR` and proxy headers like `X-Forwarded-For`, `X-Real-IP` or `Forwarded`)
are anonymized as well, regardless of the order of integrations (also for errors raised before the Nette HTTP request is created).

```neon
sentry:
    client:
        integrations:
            - Contributte\Sentry\Integration\NetteSecurityIntegration()
            # or with anonymized IP address and selected identity data
            - Contributte\Sentry\Integration\NetteSecurityIntegration(anonymizeIp: true, identityKeys: [name, company])
```

**NetteSessionIntegration**

Add information about `nette/session` to Sentry event. By default only names of session sections are sent.
Session data and session ID (a credential, which allows to hijack the session) have to be enabled explicitly.

```neon
sentry:
    client:
        integrations:
            - Contributte\Sentry\Integration\NetteSessionIntegration()
            # or with session data and session ID
            - Contributte\Sentry\Integration\NetteSessionIntegration(sendData: true, sendId: true)
```

**ExtraIntegration**

Add extra data to Sentry event. Besides given data, peak memory usage (`memory` preset) is sent.
The `hostname` preset is deprecated and disabled by default, hostname is sent by the SDK as `server_name` attribute of the event (option `server_name`, shown as a tag in Sentry).
Environment variables (`env` preset) are not sent by default, because they often contain secrets.

```neon
sentry:
    client:
        integrations:
            - Contributte\Sentry\Integration\ExtraIntegration([
                version: %appVersion%
            ])
            # or with environment variables (registered as a service)
            - @extraIntegration

services:
    extraIntegration:
        factory: Contributte\Sentry\Integration\ExtraIntegration([version: %appVersion%])
        setup:
            - setPreset(env)
```

**IgnoreErrorIntegration**

Allow to ignore exceptions by message or event message. To ignore exceptions by class, use the SDK option `ignore_exceptions`,
the option `ignore_exception_instance` is deprecated. Unlike `ignore_exception_instance` (exact class match of the thrown exception),
`ignore_exceptions` ignores subclasses as well and checks also previous (wrapped) exceptions, values in form `/.../` are regular expressions matched against the class name.

```neon
sentry:
    client:
        ignore_exceptions:
            - App\Exception\FooException
            - App\Exception\BarException
        integrations:
            - Contributte\Sentry\Integration\IgnoreErrorIntegration([
                ignore_exception_regex: [
                    '/Deprecated (.*)/'
                ],
                ignore_message_regex: [
                    '/PHP Deprecated (.*)/'
                ],
            ])
```

Exception classes have to be fully qualified class names (`::class` is not supported in NEON).
Be careful with `"` and `'`. It does matter.

**S3UploadIntegration**

Upload **ladenka** (error file) to S3. URL is stored as `tracy_file` tag in Sentry.

The bluescreen contains sensitive data (environment, session, request data), so **use a private bucket**.
The upload runs synchronously during error handling, the `timeout` (in seconds) limits how long it may take.
The bluescreen is rendered to `Debugger::$logDirectory`, so the log directory has to be configured.
A failed upload never drops the Sentry event.

```neon
sentry:
    client:
        integrations:
            - Contributte\Sentry\Integration\S3UploadIntegration()

services:
    - Contributte\Sentry\Upload\S3Uploader(
        Contributte\Sentry\Upload\S3Signer(
          accessKey: secret
          secretKey: secret
          url: myorg.r2.cloudflarestorage.com / s3.eu-central-1.amazonaws.com
          bucket: mybucket
          region: auto
          prefix: null
        )
        timeout: 10
    )
```

### Performance

> Read about performance tracking in [official Sentry documentation](https://docs.sentry.io/platforms/php/performance/).

Performance monitors help you measure application spans.

**NetteApplicationMonitor**

Measure Nette Application lifecycle from request to shutdown.

```neon
services:
	- Contributte\Sentry\Performance\NetteApplicationMonitor

	application.application:
		setup:
			- @Contributte\Sentry\Performance\NetteApplicationMonitor::hook(@self, 'onRequest')
			- @Contributte\Sentry\Performance\NetteApplicationMonitor::hook(@self, 'onShutdown')
			# or
			- "$onRequest[]" = [@Contributte\Sentry\Performance\NetteApplicationMonitor, onRequest]
			- "$onShutdown[]" = [@Contributte\Sentry\Performance\NetteApplicationMonitor, onShutdown]
```

The transaction contains HTTP method, URL and presenter parameters (filtered according to `data_collection.url_query_params`)
and HTTP status code of the response (`Nette\Http\IResponse` is autowired), so the SDK discards transactions
with status codes from `trace_ignore_status_codes` option (by default `301`, `305`–`399` and `401`–`404`).

Don't forget to specify `traces_sample_rate` parameter, which means uniform sample rate for all transactions to a number between 0 and 1.
For example, to send 20% of transactions, set `traces_sample_rate` to `0.2`.

```neon
sentry:
        client:
                # Trace every transaction, recommended for testing/dev
                traces_sample_rate: 1
```

## Usage

Sentry is successfully integrated to your [Nette](https://nette.org) application and listen for any errors using [Tracy](https://tracy.nette.org).

Let's test it using this smelling code.

```php
<?php declare(strict_types=1);

namespace App;

use Nette\Application\UI\Presenter;

class HomePresenter extends Presenter
{

    public function actionDefault(): void
    {
        throw new \RuntimeException('This is example error');
    }

}
```

## Upgrade to Sentry SDK 5

This package requires `sentry/sentry` 5. Read the official [upgrade guide](https://github.com/getsentry/sentry-php/blob/master/UPGRADE-5.0.md) first, especially:

- `send_default_pii` has been removed and replaced by `data_collection`, whose defaults collect more data. See [Privacy](#privacy).
- `context_lines` has been replaced by `data_collection.frame_context_lines`, `enable_tracing` by `traces_sample_rate`.
- Invalid options are ignored silently instead of throwing an exception.
- `max_request_body_size: none` has been renamed to `never`. SDK 5 would ignore `none` and collect request bodies (`medium`), so this package throws an exception for invalid values.
- `DedupeIntegration` is a default integration now. Keep `default_integrations` enabled (default) to avoid duplicate events.

Breaking changes in this package:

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
- Integrations are validated: class names have to implement `Sentry\Integration\IntegrationInterface` (checked during compilation), services are checked when the client is created, `client.integrations` has to be an array or a callable.
- `IgnoreErrorIntegration` throws `Contributte\Sentry\Exception\LogicalException` for invalid options (previously exceptions of `symfony/options-resolver`).
- `NetteSecurityIntegration` sends username only if `data_collection.user_info` is enabled. With `anonymizeIp`, it attaches a user with anonymized IP address also to events of anonymous users.
- `NetteApplicationIntegration` and `NetteApplicationMonitor` filter presenter parameters and URL according to `data_collection.url_query_params`. `NetteApplicationMonitor` sets HTTP status code of the transaction, so transactions with ignored status codes (e.g. 404) are not sent.
- Integrations use only services, which are already created (e.g. `Nette\Application\Application`, `Nette\Http\Session`), they do not create them during error handling.

## Examples

There is example project [contributte/sentry-skeleton](https://github.com/contributte/sentry-skeleton).
