# Email

Craft sends email in response to some user actions, like account activation, email verification, password resets, and testing [email settings](#settings).
All Craft editions are capable of sending emails, but system messages are only customizable in **Pro**.

<!-- more -->

::: warning
This page does not discuss changes introduced by the new **Notifications** configuration tool.
In Craft 6.x, administrators can choose how the system routes each registered type of notification… via email, or other channels.
:::

Plugins may send email under other circumstances, either by registering a global [system message](#system-messages), or using [their own management tools](#other-messages).

## System Messages <badge type="edition" vertical="middle" text="Pro" title="Craft Pro only" />

You can view and edit the built-in (and plugin-provided) email messages by navigating to <Journey path="Utilities, System Messages" />.

<BrowserShot
    url="https://my-craft-project.ddev.site/admin/utilities/system-messages"
    :link="false"
    caption="Viewing system messages in the utilities section of the control panel. Customizing system messages is limited to Craft Pro.">
<img src="../images/system-messages.png" alt="System messages">
</BrowserShot>

Click on any message to open a modal and edit its subject and body.

::: tip
Running a [multi-site](sites.md) installation?
You can customize system messages on a per-_language_ basis using the menu in the upper-right corner of the message editor modal.
Craft only displays options for the “locale IDs” used by one or more sites.

[Mail settings](#settings), on the other hand, are customizable per-_site_.

Within the [subject or message body](#twig), you can apply further customizations based on the recipient’s [affiliated site](user-management.md#affiliated-site).
:::

### Twig

The body of each system message is evaluated as a Twig template, then parsed as [Github-flavored Markdown](https://github.github.com/gfm/).
Subject lines can also include Twig, but are not parsed as Markdown.

<See path="../development/twig.md" description="Get to know Twig, Craft’s template engine." />

The default templates include some basic output tags that take advantage of the [variables](#variables) Craft provides:

```twig
Hey {{user.friendlyName|e}},

Thanks for creating an account with {{systemName}}! To activate your account, click the following link:

<{{link}}>

If you were not expecting this email, just ignore it.
```

When the [enableTwigSandbox](../configure.md#twig-sandbox) setting is enabled, Craft uses a special Twig “sandbox” environment to load and render system messages.
Features and APIs available in this mode can be configured via `twig-sandbox.php`.

#### Variables

Each system message (and subject line) is provided some special, context-specific variables, in addition to those available in normal Twig environments.

All Messages
: These variables are available across all system messages:
: - `emailKey`: Handle or “key” of the message being sent—usually a `snake_case` version of its name, below.
: - `fromEmail`: Email address being used in the message’s `From:` header.
: - `replyToEmail`: Email address being used in the message’s `ReplyTo:` header. Same as `fromEmail`, unless it was explicitly set in [settings](#settings), or was overridden prior to sending.
: - `fromName`: Display name that was used to build the `From:` header. Reflects the **Sender Name** in [settings](#settings), unless it was overridden prior to sending.
: - `language`: Language that the current message was defined for. This may agree with the site in use when the message was triggered, or the user’s preferred language.

Account Activation
: - `user`: The Craft [user](../reference/element-types/users.md) element a message is being sent to.
: - `link`: A tokenized activation URL.

Email Verification
: - `user`: The Craft [user](../reference/element-types/users.md) element a message is being sent to.
: - `link`: A tokenized verification URL.

Password Reset
: - `user`: The Craft [user](../reference/element-types/users.md) element a message is being sent to.
: - `link`: A tokenized password reset URL.

::: warning
When outputting user-provided values (like a username, email, or [address](../reference/element-types/addresses.md)), always use the [escape](https://twig.symfony.com/doc/3.x/filters/escape.html) filter.
You can see the shorter version (`|e`) in use in the template, above.
:::

Keep in mind that users may have different amounts of profile data populated when they register or reset their password.
Include default or alternate text when the desired text may not be available:

```twig
{# Output a comma before the user’s name, or jump right to a punctuation mark: #}
Hello{{ user.fullName is not empty ? ", #{user.fullName}" : null }}!
```

#### URLs

You may output element URLs just as you would in a front-end template.
However, if you are linking to an arbitrary path, use the appropriate URL helper function, in Twig:

```twig
{# Forces a site URL: #}
{{ siteUrl('dashboard') }}

{# Forces a control panel URL: #}
{{ cpUrl('myaccount')}}
```

Using the context-agnostic `url()` function may generate incorrect URLs that reflect _how an email was triggered_ rather than _the kind of access the recipient has_.
For example, a user requesting a password reset link from the front-end will get the proper site URL, but the same email sent by an administrator from the control panel may be prefixed with the `cpTrigger`.
When Craft provides a URL in one of the predefined [variables](#variables), it uses the appropriate context: a control panel URL for users with access, or a site URL for those without.

#### Language

In addition to having site-specific messages, emails sent to a Craft user can use the [`t` filter](../reference/twig/filters.md#translate-or-t) to localize strings based on their preferred language. Read more about [static translations](sites.md#static-message-translations) in the **Sites** documentation.

::: tip
Plugins may register messages that are not sent to Craft users—in these cases (where we don’t know the recipient’s desired language), the current site’s language will be used.
:::

#### Image Transforms

Craft generates transforms for images used within emails prior to sending them.
This ensures that URLs included in an email won’t point to an incorrect transform if it is requested at a later date.

## Other Messages

Plugins may create and send email messages outside of [system messages](#system-messages).
For example, [Commerce](/commerce/5.x/README.md) provides a [user-configurable suite of messages](/commerce/5.x/system/emails.md) and status-based triggers, rather than defining messages in the global space.
Craft’s mailer sends from the **System Email Address**, unless overridden by a plugin.

::: tip
If you are unsure where an email is sent from (or how to edit it), check the system messages utility, then consult the documentation for any installed plugins.
:::

## Settings

Visit <Journey path="Settings, Email" /> to configure how Craft sends email.
The [Mailer](#mailer) setting determines which Laravel driver is used.

### Sender

All email will appear to be sent “from” the address and name specify in **System Address** and **Sender Name**.
You may also set a **Reply-To Address** if the system address is not a real or monitored inbox.

### HTML Template

If you wish to customize your emails’ structure or appearance, consider creating a template in your `templates/` directory and selecting it, here.

This template is handled a bit differently than the normal Twig “layout” scheme—the body of the email is [processed](#twig) first, then passed to the template as a `body` variable:

```twig{18}
<!DOCTYPE html>
<html lang="en">
  <head>
    <style>
      /* Custom styles! */
    </style>
  </head>
  <body>
    <div class="email-wrapper">
      <div class="email-header">
        <img
          class="email-logo"
          src="{{ siteUrl('assets/images/email/logo.png') }}"
          width="140"
          alt="{{ siteName }}">
      </div>
      <div class="email-body">
        {{ body }}
      </div>
      <div class="email-footer">
        ©{{ now.format('Y') }}, <a href="{{ siteUrl }}">{{ siteName }}</a>
      </div>
    </div>
  </body>
</html>
```

Otherwise, this is a regular Twig environment, so all the filters, functions, global variables, tags, and tests are available to you—including element queries!

### Site Overrides

Multi-site projects provide a means to override the **System Email Address**, **Reply-To Address**, **Sender Name**, and **HTML Email Template** on a site-by-site basis.
Like the fields above, overrides accept environment variables that are resolved at runtime.
When a value is not populated for a site, the global setting is used.

Craft uses site-specific settings when sending email to users with an [affiliated site](user-management.md#affiliated-site).

### Mailer

[Mail drivers](laravel:mail) are configured in Laravel’s `config/mail.php` file.
Run `php artisan config:publish mail` to copy the stub into your project, and adjust the settings as needed.

By default, Craft uses the driver designated by `config('mail.default')`, which in turn references a `MAIL_MAILER` environment variable.
You can select another driver by key in the **Mailer** menu, or use a different environment variable.
Choose _Default_ to keep the mailer in sync with Laravel.

DDEV environments come configured to use their local Mailpit service (via the SMTP driver), meaning you can immediately try out features that rely on outbound mail.
You can replace the SMTP credentials with another provider (or switch drivers, entirely) in production.

::: tip
For the most reliable delivery, consider using one of the third-party transactional email drivers, like Postmark, Amazon SES, Mailgun, or Sendgrid.
These drivers all communicate with an API over HTTP instead of SMTP, and ultimately use their own, trusted origin to send email.
In some situations, this is essential, as many <abbr title="Internet Service Provider">ISP</abbr>s and network maintainers will throttle or completely block outbound SMTP traffic.

These services often require non-invasive adjustments to your DNS records for proof-of-ownership and security.
:::

### Development + Testing

To test whether your project can send email, visit <Journey path="Settings, Email" /> and press **Test** at the bottom of the form.
From the command line, you can also run `php craft mailer:test`.

::: warning
Craft only knows as much about delivery as the current driver can provide.
For example, an adapter that calls a third-party HTTP API considers a send “successful” if the request completed nominally; therefore, a test may appear successful at first blush, but be undeliverable for an unrelated reason.
:::
