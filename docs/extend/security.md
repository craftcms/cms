# Handling Security

Someone will report a security vulnerability in your plugin. It’s not a question of “if”, but “when”, and you should be prepared to deal with it.

This covers the process we recommend, from publishing a security policy through public disclosure. It’s modeled on the way we handle reports for Craft and its first-party plugins, so the [Craft CMS security policy](https://github.com/craftcms/cms/security/policy) is a good companion reference. But you might adjust some of these to suit your specific needs.

::: tip
GitHub Security Advisories (GHSAs) are central to this process. [Craft Console](https://console.craftcms.com) treats your GHSAs as the source of truth for your plugin’s known vulnerabilities, and published GHSAs also feed the advisory databases that PHP developers rely on, like Packagist and `composer audit`.
:::

## Publish a Security Policy

Before you receive your first report, make sure researchers know how to reach you privately. A vulnerability reported in a public issue or forum thread is already disclosed, and you’ll be racing to release a fix.

### `SECURITY.md`

Add a `SECURITY.md` file to the root of your plugin’s repository. GitHub will display it as the repository’s **Security policy**, under the **Security** tab, and show it to anyone who goes to report a vulnerability.

::: tip
If you maintain several plugins under one GitHub organization, you can add `SECURITY.md` to the organization’s public `.github` repository, and it will be used as the default policy for every repository that doesn’t have its own.
:::

Your policy should cover:

- **How to report a vulnerability.** Point researchers to a private channel, and ask them not to open public issues.
- **What to include in a report.** Ask for the affected version, a clear description of the impact, and concrete reproduction steps.
- **What happens next.** Say roughly how soon reporters can expect a response, and how you’ll keep them informed.
- **Supported versions.** Tell people which major versions of your plugin still receive security fixes.
- **Severity.** Describe how you classify severity, and how quickly you recommend users update at each level.
- **Disclosure timeline.** Explain when advisories become public, and ask reporters not to disclose details before then.
- **Scope.** Note anything you don’t consider a vulnerability. For example, issues that require administrative access, or that live in Craft itself or a third-party library.
- **Credit and rewards.** Say whether reporters will be credited in the advisory, and whether you offer a bounty.

Here’s a starting point, but adapt it to your own needs:

```markdown
# Security Policy
 
## Reporting a Vulnerability
 
Please do not report security vulnerabilities in public issues.
 
Instead, use GitHub’s [private vulnerability reporting](https://github.com/acme/craft-widgets/security/advisories/new)
to send us a report. Include the plugin version, a description of the impact, and steps to reproduce the issue.
 
We’ll acknowledge your report within 3 business days and keep you updated as we work on a fix.
 
## Supported Versions
 
| Version | Supported |
| ------- | --------- |
| 3.x     | ✅        |
| 2.x     | Security fixes only |
| 1.x     | ❌        |
 
## Severity & Remediation
 
We classify vulnerabilities as critical, high, moderate, or low, and recommend updating within the following timeframes:
 
| Severity | Recommended update timing |
| -------- | ------------------------- |
| Critical | As soon as possible |
| High     | Within 30 days |
| Moderate | Within 90 days |
| Low      | At your convenience |
 
## Disclosure
 
Security advisories are published 30 days after the release that contains the fix.
Please do not disclose details of a vulnerability before its advisory is published.
 
## Scope
 
The following are not considered vulnerabilities:
 
- Issues that require an administrator account or `allowAdminChanges` to be enabled
- Vulnerabilities in Craft CMS or third-party libraries (please report those to their maintainers)
- Output from automated scanners without a demonstrated impact
```

### Enable Private Vulnerability Reporting

Having a policy and having a private channel are two separate things.

A convenient, secure way to have a private channel is with GitHub’s [private vulnerability reporting](https://docs.github.com/en/code-security/how-tos/report-and-fix-vulnerabilities/configure-vulnerability-reporting/configuring-private-vulnerability-reporting-for-a-repository).

In your repository’s **Settings**, open the **Advanced Security** screen and enable **Private vulnerability reporting**.

This adds a **Report a vulnerability** button to the repository’s **Security** tab. Reports submitted this way arrive as draft security advisories that only you (and the reporter) can see, which is exactly where you’ll want them for the rest of this process. If you can’t use GitHub’s reporting feature, publish a dedicated email address in your policy instead.

::: warning
GitHub notifies maintainers of new reports only if they’re watching the repository or subscribed to security alerts. Make sure whoever is responsible for security has notifications turned on!
:::

### Install the Craft Plugin Store GitHub app

Craft Console connects to your plugins’ repositories through the **Craft Plugin Store** GitHub app. It’s how Craft Console learns about your plugin’s releases and security advisories, and how it lists your repositories when you submit a new plugin. To install it, go to your organization’s **Settings** → **Plugin Store** page in Craft Console, and click **Install** under **Plugin Repositories**. Then choose the repositories it should have access to on GitHub.

The app asks for read access to your repositories’ metadata and security advisories, and read and write access to their contents. With it, Craft Console can:

- Import new releases as soon as you push their tags.
- Start your [Create Release workflow](plugin-store.md#automating-github-releases) once a release is imported. GitHub requires write access to contents for that. Craft Console doesn’t use it to change your repositories.
- Read your draft advisories, so it can tell Craft users about a vulnerability as soon as its fix is released, rather than waiting until the advisory is published. (See [Draft Advisories in Craft Console](#draft-advisories-in-craft-console).)

::: tip
If your plugins were submitted through the older **GitHub (legacy)** connection, Craft Console removes the webhook that connection added to each repository once the app has access to it. You can disconnect the legacy connection after that.
:::

## Triage the Report

### Verify the Issue

Assume nothing until you’ve reproduced the issue yourself. Many reports today are generated (in whole or in part) by AI tools, and they can be confidently wrong. They may describe code paths that don’t exist, misread how Craft’s permissions work, or treat intended behavior as a flaw. They generally don’t have the context of how a typical Craft installation works.

Try to reproduce the issue on a fresh Craft installation, running the latest release of your plugin. If you can’t, ask the reporter for clarification or a more detailed set of steps.

AI tools can be useful on your side, too. They’re good at tracing a reported entry point through your code, checking whether user input actually reaches a sensitive sink, and drafting a minimal reproduction. Just treat their conclusions the same way you’d treat the report - as a lead to verify, not a verdict.

::: tip
Not every valid report is a vulnerability. If a report requires an attacker to already have administrative access, or describes something outside the scope defined in your policy, it’s reasonable to thank the reporter and close it. Craft’s own list of [non-qualifying vulnerabilities](https://github.com/craftcms/cms/security/policy#non-qualifying-vulnerabilities) is a helpful reference.
:::

### Look for Related Issues

A report describes _one_ way in. Once you understand the underlying flaw, look for other places it could be exploited:

- Other controller actions, GraphQL resolvers, MCP resolvers, console commands, or queue jobs that use the same pattern
- Other templates that output the same kind of data without escaping it
- Other queries that build conditions from user input the same way

Fixing every path at once means you only go through this process once, and you won’t hand anyone a map to the variants when your advisory is published. AI tools are well-suited to this kind of sweep as well.

### Assess the Severity

Decide for yourself how severe the issue is. Reporters tend to overstate severity, whether to raise the profile of their findings or because they don’t know what an attacker would need in practice.

Consider:

- **Who can exploit it?** An anonymous visitor? Any logged-in user? Only users with specific permissions, or administrators?
- **What do they gain?** Code execution and full database access are very different from a self-XSS in a settings field.
- **What else has to be true?** Is the vulnerable feature enabled by default? Does it require Dev Mode, a particular configuration, or user interaction?

When you create your advisory, GitHub can calculate a severity from a CVSS vector, which forces you to think through each of these questions. You can use the result, or override it with your own judgment. Craft’s [severity levels](https://github.com/craftcms/cms/security/policy#severity--remediation) are a good model for what each level should mean to your users.

### Determine Affected Versions

Work out which releases contain the vulnerability. Is it just the most recent release, or has it been there since 1.0? Use `git blame` or `git bisect` to find where the vulnerable code was introduced.

This matters more than it might seem:

- Your users need to know whether they’re affected.
- You need to decide which major versions to patch, based on the supported versions listed in your policy.
- Package managers use your advisory’s version range to flag and block vulnerable installs. (More on this [below](#where-advisories-go).)

## Fix the Vulnerability

### Keep the Fix Private

::: danger
Do not push a security fix to a public branch until you are ready to release it.
:::

Automated tools watch public repositories for security-related commits, and they are very good at turning a fix into a working exploit. Once your fix is public, you should assume the vulnerability is effectively disclosed, whether or not you’ve tagged a release.

You have a couple of options for working in private:

- **Use a temporary private fork.** From your draft advisory, click **Start a temporary private fork**. GitHub creates a private copy of your repository where you (and any collaborators you add to the advisory, including the reporter) can work on a fix and open pull requests against it.
- **Maintain your own private mirror.** Keep a private copy of your public repository, do the work there, and merge it into your public repository right before you release.

Either way, keep a few things in mind:

- GitHub doesn’t allow CI or other integrations to access temporary private forks, so run your tests locally.
- Publishing an advisory deletes its temporary private fork. Make sure your changes are merged before you publish!
- Commit messages, branch names, and pull request titles are public once merged. Keep them neutral (“Sanitize widget handles” rather than “Fix SQL injection in widget controller”).

### Write and Verify the Fix

Once you have a fix, confirm it works:

* Run the original reproduction steps, and confirm they no longer succeed.
* Run the same check against any related paths you found while [looking for variants](#look-for-related-issues).
* Add regression tests where you can.
* Ask the reporter to verify the fix. They know their exploit better than anyone, and will often try to get around your patch.

If you support more than one major version, backport the fix to each supported branch, and plan to release them all at the same time. Releasing a patch for one version while another remains vulnerable gives attackers a diff to work from.

## Create an Advisory

If you haven’t already, create a draft advisory from the **Security** tab of your repository (**Advisories** → **New draft security advisory**). Reports submitted through private vulnerability reporting are already drafts. Accept the report, and edit it from there.

Fill in the affected product details carefully:

- **Ecosystem:** Composer
- **Package name:** Your plugin’s package name, exactly as it appears in `composer.json` (e.g. `acme/craft-widgets`)
- **Affected versions:** A Composer-style range, like `>= 2.0.0, < 2.4.3`
- **Patched versions:** The release(s) containing the fix, like `2.4.3`

Add a separate entry for each major version you’re patching. Choose a severity (or enter a CVSS vector), select the relevant [CWE](https://cwe.mitre.org/), and credit the reporter.

### Writing the Description

An advisory is for the people who run your plugin, not for attackers. It should give site owners enough information to decide whether they’re affected and how urgently they need to update, and nothing more.

Do include:

- The type of vulnerability (e.g., SQL injection, stored XSS, authorization bypass)
- Which feature or area of the plugin is affected
- What an attacker needs in order to exploit it (anonymous access, a particular permission, a non-default setting)
- The patched versions, and any workaround for sites that can’t update immediately

Don’t include:

- A proof of concept, exploit payload, or step-by-step reproduction
- Specific endpoints, parameter names, or code snippets that pinpoint the vulnerable code

For example:

```markdown
### Impact
 
Users with permission to edit widgets could execute arbitrary SQL queries via
the widget settings screen.
 
### Patches
 
This has been fixed in Widgets 2.4.3 and 3.1.1.
 
### Workarounds
 
Revoke the “Edit widgets” permission from untrusted users until you can update.
```

## Release the Fix

When your fix is ready, merge it into your public repository, tag your releases, and publish them, all in one sitting.

In your [changelog](changelogs-and-updates.md), note each fix along with its severity and GHSA ID. Link the severity to the definitions in your own security policy, but leave the GHSA ID **unlinked** for now. The advisory is still a draft, so a link would lead to a 404 page.

Mentioning the GHSA ID also tells Craft Console it can share some details about the draft advisory with Craft users. (See [Draft Advisories in Craft Console](#draft-advisories-in-craft-console).)

```markdown
## 2.4.3 - 2026-01-12
 
- Fixed a bug where widget titles weren’t trimmed.
- Fixed a [critical-severity](https://github.com/acme/craft-widgets/security/policy#severity--remediation) SQL injection vulnerability. (GHSA-vr5f-x4ch-vcpx)
- Fixed [high-severity](https://github.com/acme/craft-widgets/security/policy#severity--remediation) RCE vulnerabilities. (GHSA-2x6c-x5p4-57vh, GHSA-cw7v-hc5h-6346)
- Fixed a [moderate-severity](https://github.com/acme/craft-widgets/security/policy#severity--remediation) XSS vulnerability. (GHSA-7fqm-fjh5-w782)
```

### Draft Advisories in Craft Console

Through the [Craft Plugin Store GitHub app](#install-the-craft-plugin-store-github-app), Craft Console checks your repository’s advisories, including drafts, every 15 minutes and whenever you publish a GitHub release.

Craft Console keeps draft advisories to itself until one of their patched releases’ notes in your changelog mentions their GHSA ID. Once that happens, it treats the mention as your go-ahead to share some details about it with Craft users, even though the advisory is still a draft.

| Shown | Not shown |
| ----- | --------- |
| GHSA ID (unlinked) | Description |
| Title | CVE ID |
| Severity | CWEs |
| Affected versions | |
| Patched versions | |

These details appear wherever Craft Console reports security advisories, including:

- Plugin changelogs on the [Plugin Store](https://plugins.craftcms.com) website and in the control panel
- Security notices on the Craft Console Dashboard, and on license and Craft Cloud project pages

If the advisory is critical, Craft Console also marks its patched releases as critical updates, and emails people who’ve opted into critical advisory notifications.

The advisory’s title is shown publicly, so keep it relatively vague. “SQL injection in widget settings” is fine; “SQL injection via the `handle` param of `widgets/save`” gives too much away.

If you close a draft advisory, Craft Console stops showing it.

## Disclose the Vulnerability

Once the disclosure window defined in your policy has passed (Craft uses 30 days after the release that contains the fix), it’s time to make the details public:

1. If you’ve decided you need one, request a CVE (see [below](#requesting-a-cve)).
1. Publish the advisory from its GitHub page. Craft Console will start linking to it, and show its full details.
1. Update your changelog so the GHSA IDs link to the published advisories:

    ```markdown
    - Fixed a [critical-severity](https://github.com/acme/craft-widgets/security/policy#severity--remediation) SQL injection vulnerability. ([GHSA-vr5f-x4ch-vcpx](https://github.com/acme/craft-widgets/security/advisories/GHSA-vr5f-x4ch-vcpx))
    ```

The disclosure window gives site owners time to update before details are public. It doesn’t guarantee secrecy, though. As noted above, assume determined attackers can work out the vulnerability in your fix as soon as it’s released.

### Where Advisories Go

Publishing a repository advisory adds it to the [GitHub Advisory Database](https://github.com/advisories). From there, it reaches:

- **Craft Console**, which uses your published advisories (and [disclosed drafts](#draft-advisories-in-craft-console)) as the source of truth for your plugin’s known vulnerabilities
- **Packagist**, which imports advisories from the GitHub Advisory Database (alongside the community-maintained [FriendsOfPHP database](https://github.com/FriendsOfPHP/security-advisories)) and serves them through its [security advisories API](https://packagist.org/security-advisories)
- **Composer**, which uses that API to report vulnerable packages with `composer audit`
- **Dependabot**, which alerts projects that depend on an affected version
- **[OSV.dev](https://osv.dev/)**, which aggregates advisories in the Open Source Vulnerability format, used by many third-party scanners
- **[Roave Security Advisories](https://github.com/Roave/SecurityAdvisories)**, which developers install to prevent vulnerable versions from being installed at all

::: warning
Because GHSAs are consumed by so many external services, getting your affected version range and severity correct is critical from the outset. As of Composer 2.9, `composer update` and `composer require` block package versions with known security advisories by default. If your advisory’s affected version range is too broad, you will prevent people from installing releases that aren’t actually vulnerable. Double-check your ranges and severity before publishing, and make sure every affected major version has a patched release available.
:::

### Requesting a CVE

A [CVE](https://www.cve.org/) is a unique, globally recognized identifier for a vulnerability. GitHub is a CVE Numbering Authority, so you can request one directly from your draft advisory by clicking **Request CVE**. Requesting a CVE doesn’t make your advisory public. GitHub reserves the identifier and publishes the CVE record when you publish the advisory.

Things to consider when deciding whether to request a CVE:

- **Was there an actual security boundary violation?** The bug should be exploitable in a way that negatively affects confidentiality, integrity, availability, or violates an explicit/implicit security policy.
- **Does a released version contain a reproducible flaw** that lets an attacker violate a security property users could reasonably expect, even if the flaw is low severity and you’ve already patched it?

Just because a reporter asks for a CVE doesn’t mean one should be assigned.

Benefits of a CVE include:

- **Wider reach.** Many security scanners, vulnerability management platforms, and compliance tools are keyed on CVE IDs, and won’t flag issues that only have a GHSA ID.
- **One shared identifier.** The same vulnerability might be listed in several databases. A CVE lets everyone refer to it unambiguously.
- **Control of the narrative.** When you request the CVE yourself, your advisory is the authoritative description. Otherwise, a reporter may request one from another authority, with their own description and severity.

Remember that a CVE is a tracking number, not a mark against your plugin.

### You got this

Handling a security report well is mostly a matter of preparation. If your policy is published, private reporting is enabled, and you already know how you’ll fix and disclose an issue, a report becomes routine work rather than a scramble.

The goal at every step is the same, though. To get a verified fix into users’ hands before attackers can use the vulnerability, and give site owners clear, accurate information so they can decide how quickly to act.

Every report you handle carefully helps keep the whole Craft ecosystem safer and more trustworthy. If a report turns out to involve Craft itself rather than your plugin, send it to us via [https://craftcms.com/security](https://craftcms.com/security) or to security@craftcms.com so we can work on it together.
