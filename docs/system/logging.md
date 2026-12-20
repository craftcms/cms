# Logging

Craft’s application logs can help you confirm expected behavior and investigate issues.
If you’ve ever encountered a cryptic error page on a live site and wondered what actually went wrong, the logs will have the complete story.

<!-- more -->

This page touches on just a handful of the underlying logger’s features and behaviors.
You can find more technical information in Laravel’s [logging documentation](laravel:logging).

## Finding and Reading Log Files

By default, logs are written to files to the `storage/logs/` directory and [rotated](#log-rotation) daily.
Their filenames will typically follow a format like this:

```
laravel-[Y-m-d].log
```

::: tip
In previous versions of Craft, logs were separated by application mode, so `storage/logs/` would contain separately-rotated `web-*`, `console-*`, and `queue-*` files.
:::

Messages have a consistent structure:

```
[2026-12-03 10:28:52] local.INFO: Request received. {"environment":"local","userId":1,"sessionId":"SAHskqicKS5fzt3eOIDVFuCnHWxMjSdMpHePXFaW"} 
```

| Part | Example | Description
|----- | ------- | -----------
| Timestamp | `[2026-12-03 10:28:52]` | Precise time that the log was created.
| Channel + Level | `local.INFO` | Type of request involved (`web`, `console`, `queue`), and log level (`DEBUG`, `INFO`, `WARNING`, `ERROR`, …).
| Message | `Request received.` | Description explicitly passed to the logger.
| Context | `{"memory":913536}` | Additional parameters that were captured along with the message.

Session and environment variables are printed after the last log line for the request, preceded by a `Request context:` message.

### What Gets Logged?

The types of messages you’ll find in a log file depend on the current environment, allowed logging level(s), installed plugins, and a host of other factors.

#### Levels

Log volume generally increases as level (or “severity”) decreases—there are _a ton_ of debugging messages emitted in development environments, but when only warnings and errors are logged in a live environment, you may go long periods of time without a single message.

Levels are a great way to summarize the substance of logs:

- **Error:** Something happened that interfered with Craft’s expected behavior. Usually logged in the process of handling an exception.
- **Warning:** Craft encountered an unusual (but recoverable) circumstance. Warnings often point to abuse, misuse, or misconfiguration.
- **Info:** Messages emitted during normal operation. Oftentimes, these messages will correspond to things like failed validation, and include specifics that aren’t otherwise communicated to users.
- **Debug:** Extraneous data that is likely only useful when actively investigating an issue with a feature or plugin.

#### Exceptions

Uncaught exceptions are always logged.
Exceptions can occur for all sorts of reasons, and will often use a specific class to reflect the nature of the issue.
Those that extend <yii2:yii\base\UserException> are considered safe to display to a user, and will render this default view (or one matching your <config5:errorTemplatePrefix>):

![Default presentation of a 404 HTTP Exception](../images/exception-404.png)

For security, other exceptions are hidden from the front-end, and only available by examining logs.
When `APP_DEBUG` is _on_, a stack trace will be output just after the exception’s message; otherwise, the stack trace is encoded as JSON and appended to the log message.

### Logs in Different Environments

You can set up different log channels and drivers for each environment, and switch between them with an environment variable.
The default `logging.php` config file selects the active channel by reading a `LOG_CHANNEL` variable, but you are free to use whatever logic is appropriate:

```php
return [
    'default' => env('APP_ENV', 'production') ? 'papertrail' : 'file',

    'channels' => [
        'papertrail' => [
            'driver' => 'monolog',
            // ...
        ],

        'file' => [
            'driver' => 'daily',
            'path' => storage_path('logs/laravel.log'),
            // ...
        ],
    ]
];
```

If you need to aggregate logs across many instances of a server, you may wish to switch to `syslog` and `stderr` drivers.
Review Laravel’s [supported drivers](laravel:logging#available-channel-drivers) for more information.

### Tools

Log files are just plain text, but their growth can gradually become a problem for some programs. Let’s look at a few ways to monitor logs for new messages.

#### Command Line

Use [Laravel’s `pail` command](laravel:logging#tailing-log-messages-using-pail) to stream logs to your terminal:

```bash
ddev artisan pail
```

UNIX provides the lower-level `tail` command for monitoring files:

```bash
tail -f storage/logs/laravel-*.log
```

This will output new logs as they’re written, and will continue to work even as files are rotated—but it is inherently limited to file-based logging.
You can clear any old output with <kbd>Ctrl</kbd>/<kbd>Command</kbd> + <kbd>K</kbd>.

To hunt for specific messages, pipe the output through [`grep`](https://linux.die.net/man/1/grep):

```bash
tail -f storage/logs/laravel-*.log | grep "keyword" -C 10
```

The `-C` flag preserves a few lines on either side of a message that matches.
Some characters have special meaning in `grep`, and may need to be escaped.

#### Console

MacOS comes with a utility called [Console](https://support.apple.com/guide/console/welcome/mac), designed for log processing.
When opening a file, it will automatically watch for new messages and can filter them by search terms.

#### Log Drains

Some platforms will have built-in support for aggregating logs and “draining” them to first- and third-party tools.
In these situations, the expectation is generally that logs are sent to `stdout` and `stderr`.

Docker operates in a similar way, making output streams available to the host via `docker logs --follow my-container-name`.

### Sensitive Information

To prevent leaking secrets into logs, Craft automatically redacts sensitive-looking input, like `password`, `token`, and `key`.
The final output ends up looking like this:

```
{"body":{"newPassword":"••••••••"}}
```

::: danger
Craft does _not_ attempt to redact the message content or context.
It is your responsibility to prevent sensitive information from being explicitly logged, say, via interpolation in a message, or from a serialized model passed as context.
:::

### Log Rotation

The rotation policy is determined by the chosen Laravel driver.
By default, logs are grouped by date (using the `daily` driver) and retained for 14 days.
There is no specific size limit on individual files.

For high-traffic environments, file-based logs may grow rapidly.
Consider a [streaming driver](#syslog-and-stderr), which can be aggregated by the operating system.

## Customizing Logs

Laravel gives you fine-grained control over when and where logs are captured.
Publish the logging config file with this command:

```bash
php artisan config:publish logging
```

Open `config/logging.php` in an editor, and adjust as-needed.
With or without the config file published, you can set a handful of options directly, with environment variables, like the `LOG_LEVEL` (the minimum level written to log files) or `LOG_DAILY_DAYS` (the number of days to retain logs).

### Formatting

Refer to Laravel’s documentation on [formatters](laravel:logging#monolog-formatters) to learn about customizing the structure of individual log messages.

### `syslog` and `stderr`

Streaming drivers are useful in load-balanced environments and servers with ephemeral filesystems, where log output is aggregated from multiple sources, or the sources themselves are not directly accessible.

Despite its name, Laravel’s `stderr` channel sends _all_ configured log levels to `php://stderr`, which can then be redirected by the process manager.
This destination is important!
Streaming logs to `php://stdout` can result in jumbled output in console applications.

## Logging Your Own Events

You can [log your own messages](laravel:logging#writing-log-messages) from anywhere.
Methods are available on the `Illuminate\Support\Facades\Log;` facade for different severity levels:

- `Log::error($message)` — something has gone wrong, used to indicate that something didn’t function properly
- `Log::warning($message)` — messages that indicate something problematic or unexpected, even though the app continued to work
- `Log::notice($message)` — acceptable (but notable) behavior
- `Log::info($message)` — standard level for informative contextual details
- `Log::debug($message)` — non-essential information that can be used for debugging issues

Additional levels are available in the [syslog](https://www.ietf.org/proceedings/76/RFCs/rfc5424.txt) specification, but typically not used by the application:

- `Log::emergency($message)`
- `Log::alert($message)`
- `Log::critical($message)`

Logged messages must include body:

```php
use Illuminate\Support\Facades\Log;

Log::info('My first log message!');
```

You may pass additional context to a message…

```php
Log::info('Service provider `{sp}` booting!', ['sp' => self::class]);

# -> [2026-12-03 11:01:23] local.INFO: Service provider `App\Providers\AppServiceProvider` booting! {"sp":"App\\Providers\\AppServiceProvider"} 

```

…or register it for inclusion with subsequent messages in the request:

```php
Log::withContext(['lottery' => Lottery::odds(1, 100)->choose()]);

# -> [2026-12-03 13:06:42] local.INFO: Request received. {"lottery":false,"environment":"local","userId":1,"sessionId":"SAHskqicKS5fzt3eOIDVFuCnHWxMjSdMpHePXFaW"} 
```

Messages do not need to be strings; anything that can be serialized as JSON can be logged.
