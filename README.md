<p align="center">
  <a href="https://perfbase.com">
    <img src="https://cdn.perfbase.com/img/logo-full.svg" alt="Perfbase" width="300">
  </a>
</p>

<h3 align="center">Perfbase for Yii 2</h3>
<p align="center">
  Yii 2 integration for <a href="https://perfbase.com">Perfbase</a>.
</p>

<p align="center">
  <a href="https://packagist.org/packages/perfbase/yii2"><img src="https://img.shields.io/packagist/v/perfbase/yii2" alt="Packagist Version"></a>
  <a href="https://github.com/perfbaseorg/yii2/blob/main/LICENSE.txt"><img src="https://img.shields.io/packagist/l/perfbase/yii2" alt="License"></a>
  <a href="https://github.com/perfbaseorg/yii2/actions/workflows/ci.yml"><img src="https://img.shields.io/github/actions/workflow/status/perfbaseorg/yii2/ci.yml?branch=main" alt="CI"></a>
  <img src="https://img.shields.io/badge/php-7.4%2B-blue" alt="PHP Version">
  <img src="https://img.shields.io/badge/yii-2.x-blue" alt="Yii Version">
</p>

This package is a thin adapter over [`perfbase/php-sdk`](https://packagist.org/packages/perfbase/php-sdk). Framework wiring lives here; transport and extension access stay in the shared SDK.

## Scope

v1 supports:

- HTTP request profiling
- Console command profiling
- Sending each trace at once, or in bulk through the database or files

v1 does not support:

- Queue profiling
- Scheduler-specific profiling
- Yii-specific profiler panels

## Requirements

- PHP `>=7.4 <8.7`
- Yii2 `^2.0.45` (tested with 2.0.45 and 2.0.55)
- `perfbase/php-sdk` `^1.11`
- The Perfbase PHP extension installed for the target PHP runtime

## Installation

```bash
composer require perfbase/yii2
```

Register the component and bootstrap it in your application config:

```php
return [
    'bootstrap' => ['perfbase'],
    'components' => [
        'perfbase' => [
            'class' => \Perfbase\Yii2\PerfbaseComponent::class,
            'enabled' => true,
            'api_key' => getenv('PERFBASE_API_KEY') ?: '',
            'sample_rate' => 0.1,
            'app_version' => '1.0.0',
        ],
    ],
];
```

The same component can be registered in web and console app configs.

## Configuration

```php
[
    'enabled' => false,
    'debug' => false,
    'log_errors' => true,
    'api_key' => '',
    'api_url' => 'https://ingress.perfbase.cloud',
    'sample_rate' => 0.1,
    'profile_http_status_codes' => [...range(200, 299), ...range(500, 599)],
    'timeout' => 10,
    'proxy' => null,
    'flags' => \Perfbase\SDK\FeatureFlags::DefaultFlags,
    'app_version' => '',
    'sending' => [
        'mode' => 'sync', // sync, database or file
        'max_megabytes' => 100,
        'max_age_hours' => 24,
        'database' => ['connection' => 'db', 'table' => '{{%perfbase_traces}}'],
        'file' => ['path' => '@runtime/perfbase'],
    ],
    'include' => [
        'http' => ['*'],
        'console' => ['*'],
    ],
    'exclude' => [
        'http' => [],
        'console' => ['queue/listen', 'queue/run', 'serve', 'serve/*'],
    ],
]
```

Notes:

- Values may be strings, as read from environment variables: `'true'` / `'false'` /
  `'1'` / `'0'` for booleans, digit strings for `timeout` and `flags`, and empty
  strings for "not set" (`proxy`, `api_url`, `app_version`)
- if `exclude` is set without a `console` key, the default console excludes still apply

- `sample_rate` must be numeric between `0.0` and `1.0`
- `profile_http_status_codes` defaults to `[...range(200, 299), ...range(500, 599)]`. Add codes such as `404` if you want to keep them, or set it to `[]` to disable HTTP trace submission entirely.
- `environment` is derived from `YII_ENV`, otherwise `production`
- `app_version` is application-defined

## Sending

| `sending.mode` | What happens | Choose it when |
| --- | --- | --- |
| `sync` (default) | Each trace is sent when its request or command ends | You want no setup and can spare the upload time |
| `database` | The trace is saved as one row; `php yii perfbase/sync` sends rows in bulk | Requests should wait for one database insert, not for an upload, or you have several servers |
| `file` | The trace is saved as one file in `@runtime/perfbase`; `php yii perfbase/sync` sends them | Requests should wait for one local file write only, and you want no database writes |

```php
'perfbase' => [
    // ...
    'sending' => ['mode' => getenv('PERFBASE_SENDING') ?: 'sync'],
],
```

Settings you leave out keep their defaults. The console application needs the
component too, in `bootstrap` and with the same `sending` settings as the web
application: put it in the configuration that both use.

For `database`, create the table:

```bash
php yii migrate
```

In this mode the component adds its migration to `yii migrate`. It creates
`{{%perfbase_traces}}` on `sending.database.connection`, `db` unless you name
another.

Then send from cron, every minute:

```cron
* * * * * php /path/to/your/app/yii perfbase/sync --interactive=0 > /dev/null 2>&1
```

- `php yii perfbase/sync --dry-run` shows how much is waiting, and where.
- `php yii perfbase/clear` deletes what is waiting. It asks first; `--force` does not, and without a terminal nothing is deleted unless you give it.
- `php yii perfbase/show` prints the newest waiting trace. See [Show what is sent](#show-what-is-sent).
- With `file`, only the owner can read the folder, so run cron as the same user as your app. Each server has its own folder and needs its own cron entry.
- With `file`, both applications must use the same folder. In the advanced project template `@runtime` differs between `frontend`, `backend` and `console`: set `sending.file.path` to one folder, such as `@common/runtime/perfbase`. It must be outside the web folder.
- With `database`, a connection of its own (a second `yii\db\Connection` component) keeps traces out of your app's transactions. In a transaction of your app's, a trace is committed or rolled back with it.
- `sync` never touches the database, the cache or the file system.

### Limits

- Buffer full (100 MB): new traces are dropped, with at most one log line per hour. The size is kept in your `cache` component for 10 seconds, so it can run slightly over.
- Trace older than 24 hours: deleted unsent, and the number is logged.
- Ingest unreachable, key refused or monthly limit reached: everything waits for the next run, and `perfbase/sync` exits with 1.
- A trace the ingest will never accept (too large or malformed): deleted and logged.
- One upload may take 60 seconds; `timeout` only limits how long connecting may take.
- A run sends at most 100 traces or 16 MB per request and stops after 50 seconds. Two runs at once do not send a trace twice.
- A run that is killed loses nothing; its traces are free again after 2 minutes. A trace the ingest had already accepted may then be sent twice.
- A trace that cannot be saved is dropped and logged; your request is not affected.

Messages of this part go to `Yii::warning()` with the category `perfbase`.

## Show what is sent

`perfbase/show` prints a trace in readable form and sends nothing: its attributes, calls, queries, messages and server details.

```bash
php yii perfbase/show --run="orders/import --limit=5"   # run a command and print its trace
php yii perfbase/show   # the newest trace that waits (database or file)
```

`--run` really runs the command. It ignores the sample rate, but not your `include` and `exclude` lists. It needs an extension that has `perfbase_decode()`.

## Feature Flags

`flags` is passed to the Perfbase extension. The default,
`FeatureFlags::DefaultFlags`, enables everything except per-function CPU time,
memory allocation tracking and the list of running programs
(`TrackProcessList`).
`TrackHost`, a description of the server, is on. `0` (`FeatureFlags::AllFlags`)
enables every feature except the opt-in flags `UsePreciseClock`, `TrackCpuTime`
and `TrackProcessList`.

Available flags (combine with `|`): `UsePreciseClock`, `TrackCpuTime`,
`TrackMemoryAllocation`, `TrackExceptions`, `TrackFileCompilation`, `TrackPdo`,
`TrackMongodb`, `TrackElasticsearch`, `TrackCaches`, `TrackHttp`, `TrackMail`,
`TrackFileOperations`, `TrackProc`, `TrackProcessList`, `TrackErrors`,
`TrackMagicMethods`, `TrackOpcache`, `TrackStreams` (PHP 8.6+), `TrackHost`.

```php
'flags' => \Perfbase\SDK\FeatureFlags::DefaultFlags | \Perfbase\SDK\FeatureFlags::TrackCpuTime,
```

## HTTP Profiling

HTTP profiling is attached through Yii2 application events:

- `EVENT_BEFORE_ACTION` creates and starts the HTTP lifecycle
- `EVENT_AFTER_REQUEST` finalizes and submits
- Yii2 error-handler state is consulted during finalization; the `exception` attribute holds the exception class name, never its message

Attributes include:

- `source=http`
- `action`
- `http_method`
- `http_url`
- `http_status_code`
- `user_ip`
- `user_agent`
- `user_id` when the application instantiated the `user` component during the request and an identity is logged in
- `hostname`
- `environment`
- `app_version`
- `php_version`

Behavior details:

- action naming prefers stable route/controller identifiers and never contains the query string
- `http_url` is the full request URL including the query string (see below)
- the profiler never instantiates the `user` component or auto-renews the identity itself, so it does not open sessions or run cookie-login queries
- HTTP traces are only submitted when the response status code is in `profile_http_status_codes`
- profiling is skipped when filters fail or the extension is unavailable

## URL and Privacy Behavior

`http_url` keeps the query string, because it often identifies the operation
(`/index.php?r=site/page`), but the values of credential-looking parameters are
replaced with `REDACTED` by the PHP SDK's `UrlSanitizer`: names such as `token`,
`access_token`, `password`, `api_key`, `signature`, `nonce`, `PHPSESSID` and
`email`. User info and fragments are dropped.

```text
https://example.com/ajax.php?method=example&token=secret
```

becomes:

```text
https://example.com/ajax.php?method=example&token=REDACTED
```

## Console Profiling

Console profiling is attached through the same application-level event strategy:

- `EVENT_BEFORE_ACTION` creates and starts the console lifecycle
- `EVENT_AFTER_REQUEST` finalizes and submits
- the Yii2 error handler is consulted when present; the `exception` attribute holds the exception class name, never its message

Console attributes include:

- `source=console`
- `action`
- `exit_code` when Yii2 exposes one through the response object

Exit code handling is intentionally best-effort and non-invasive.

The console span name is `cli`; the command route (`controller/action`) is in
the `action` attribute. Earlier releases named this span `artisan`.

Long-running commands are excluded by default, because each would keep a single
trace open for the life of the process:

- yii2-queue workers `queue/listen` and `queue/run`. Queue commands are matched as
  `queue/<action>` whatever ID the queue component is registered under
  (`mail-queue/listen` matches too).
- the built-in development server, `serve`.

Add any other daemons of your own to `exclude.console`. Removing an entry from
`exclude.console` opts that command back in.

## Filters

Supported contexts:

- `http`
- `console`

Supported filter styles:

- `*`
- `.*`
- glob patterns such as `site/*`
- regex patterns such as `/^GET \/api\//`

Example:

```php
'include' => [
    'http' => ['site/*', '/^GET \\/api\\//'],
    'console' => ['cache/*', 'migrate'],
],
'exclude' => [
    'http' => ['debug/*'],
    'console' => ['queue/listen', 'queue/run', 'serve', 'serve/*', 'help'],
],
```

## Error Handling

The adapter fails open by design:

- invalid SDK configuration becomes a no-op
- missing extension becomes a no-op
- submit failures, including exceptions thrown by the SDK while submitting, do not break the Yii application
- the trace is cleared when a profile stops, also after a failed upload, so it is not carried into the next one
- the extension holds one trace per process: a profile started while another is running (for example a console application run inside a web request) is recorded as part of the outer trace

Behavior:

- `debug=false`: swallow and optionally log errors
- `debug=true`: rethrow adapter/runtime errors

## Runtime Architecture

Primary entry points:

- [`PerfbaseComponent.php`](src/PerfbaseComponent.php)
- [`PerfbaseBootstrap.php`](src/PerfbaseBootstrap.php)
- lifecycle classes in [`src/Lifecycle`](src/Lifecycle)
- support helpers in [`src/Support`](src/Support)

With `sync` sending the SDK uploads each trace. The other modes keep traces in [`src/Buffer`](src/Buffer), and `perfbase/sync` uploads them in bulk.

## Development

Verify locally with:

```bash
composer install
composer run test
composer run phpstan
```

Yii 2.0.x depends on `bower-asset/*` packages that are only published on
asset-packagist. Without that repository Composer falls back to the unreleased
`2.2.x-dev` branch, so add it before installing:

```bash
composer config repositories.asset-packagist composer https://asset-packagist.org
```

## Limitations

- Queue jobs are not profiled individually, and queue worker commands are excluded by default
- No profiler toolbar or Yii-specific UI
- Exit code capture for console commands depends on what the Yii 2 response object exposes

## Documentation

Full documentation is available at [perfbase.com/docs](https://perfbase.com/docs).

- **Docs**: [perfbase.com/docs](https://perfbase.com/docs)
- **Issues**: [github.com/perfbaseorg/yii2/issues](https://github.com/perfbaseorg/yii2/issues)
- **Support**: [support@perfbase.com](mailto:support@perfbase.com)

## License

Apache-2.0. See [LICENSE.txt](LICENSE.txt).
