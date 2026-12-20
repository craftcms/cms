---
paths:
  - 'resources/translations/**'
  - 'src/**'
  - 'resources/js/**'
  - 'resources/templates/**'
  - 'packages/craftcms-ui/**'
  - 'packages/craftcms-legacy/**'
  - 'yii2-adapter/**'
  - 'CHANGELOG.md'
  - 'CHANGELOG-WIP.md'
---

# Writing

This guide covers every piece of text Craft shows people: control panel labels, instructions, options, buttons, menu items, and messages, plus CLI output, release notes, docs, and support replies. It applies to people and agents alike. The examples come from `resources/translations/en/app.php` and `src/Http/ViewModels`, and they show what Craft 6 already does. Where existing strings disagree with each other, the guide follows what most of them do.

When this guide doesn't cover something, follow the [Google developer documentation style guide](https://developers.google.com/style). Where the two disagree, this guide wins.

## Voice

Craft sounds capable, helpful, and kind. In practice:

- Use the active voice and name who does what: “Craft deletes the draft”, not “The draft is deleted”.
- Say what the reader gets or needs to do, not what the feature is proud of.
- Use plain words. If a technical term is the right one, use it, and explain it the first time when the reader may not know it.
- Don’t talk down. Avoid “just”, “simply”, “easy”, and “obviously”. What’s simple for us may not be simple for the reader.
- Don’t sell. Leave out superlatives, competitor comparisons, and claims we can’t back up.
- Stay calm and specific when something goes wrong. Don’t blame the reader, and don’t joke at anyone’s expense.

## Audiences and contexts

| Context | Reader | Notes |
| --- | --- | --- |
| Control panel | Authors, admins, developers | Shortest form that’s still clear. Follow every section below. |
| CLI output | Developers | Same message rules as the control panel. Prompts end in “?”. Results are short past-tense sentences, such as “Applied 3 changes.” |
| Release notes | Developers upgrading | Follow the `changelog-entries` skill. |
| Docs and Knowledge Base | Developers and admins | Full sentences, task first. Refer to control panel locations as **Settings** → **Email**. |
| Blog, marketing, craftcms.com | Prospects and customers | Voice section applies most. Use “Craft CMS” on first mention. |
| Support, GitHub, forums | Customers | Thank people, including for duplicate reports. Name the exact files, paths, and commands you need from them. |

## Casing

Craft uses two cases. Title Case names a thing. Sentence case tells someone what something does or asks them to do something.

Use **Title Case** for:

- Field labels that are noun phrases: “Max Levels”, “Propagation Method”, “Default User Group”, “Entry URI Format”.
- Page titles, and headings that are only a subject: “Site Settings”, “Public Registration”.
- Table column headings: “Date Created”, “URL Format”.
- Proper nouns and product names, in every context.

Use **sentence case** for everything else:

- Lightswitch and checkbox labels: “Show the Slug field”, “Allow public registration”.
- Buttons and menu items: “Save draft”, “Create site”, “Delete group”, “Move to page…”.
- Options in selects, radio groups, and checkbox groups: “Translate for each site”, “Show them indefinitely”.
- Dialog titles: “Delete route” (see the dialog rules in `.github/instructions/a11y.instructions.md`).
- Instructions, tips, warnings, placeholders, notices, and error messages.
- Docs and blog headings that contain a verb or are a full sentence: “Build and manage your store”. A heading that’s a question ends in “?”.

In Title Case, lowercase articles (a, an, the), coordinating conjunctions (and, but, or, nor), and prepositions of four letters or fewer (in, of, on, to, for, from, with, into), unless they’re the first word: “Drafts in Review”, “Number of Columns”, “Find and Replace”.

Keep the case of placeholders’ values as they are. `t('Default {type} Placement', ['type' => t('Entry')])` passes a capitalized “Entry” because it fills a Title Case label; a sentence passes `t('entries')`.

## Labels and instructions

Write each field’s label for its control:

- **Text, number, select, and relation fields** get a noun phrase in Title Case that names the value: “Name”, “Handle”, “Max Authors”.
- **Lightswitches and lone checkboxes** get a sentence-case statement of what turning it on does. Start with a verb and leave off the period: “Enable versioning for entries in this section”, “Show field handles in edit forms”. Don’t phrase it as a question, and don’t phrase it negatively (“Don’t show…”), since off already means “don’t”.
- **Radio groups and button groups** get a noun phrase like other fields, with sentence-case options.

Instructions add what the label can’t say. Write them as a sentence that ends with a period. Existing strings use three patterns; pick the one that fits:

- A definition of the value: “The maximum number of levels this section can have.”
- A question the setting answers, for choices: “What type of section is this?”, “How should slugs be translated?”
- A statement of the effect, for lightswitches: “Drafts in this section must complete the selected workflow before they can be applied.”

Reuse the standard instructions for standard settings:

- Name: “What this {thing} will be called in the control panel.”
- Handle: “How you’ll refer to this {thing} in the templates.”
- Optional URI or template: “Leave blank if {things} don’t have URLs.”

Don’t repeat the label in the instructions. Put consequences such as data loss in the field’s `warning()`, not its instructions: “Changing this may result in data loss.”

Options in a list should be parallel in form: all nouns, or all short phrases. Placeholders show an example or the default, not instructions; end a “choose something” placeholder with an ellipsis: “Select…”.

## Buttons, menu items, and actions

Start with a verb, and name the object unless the surrounding UI already does: “Delete group”, “Add a row”, “Save and continue editing”. A dialog’s confirm button is the bare verb, because the dialog title names the object.

End a menu item or button with an ellipsis (“…”) when it opens a dialog or asks for more input before it acts: “Move to page…”, “Custom…”.

Use these verbs consistently:

| Verb | Use it to… | Examples |
| --- | --- | --- |
| New | open a form for a thing that doesn’t exist yet | “New site”, “New {type}” |
| Create | make the thing, usually the form’s submit button | “Create site”, “Create and add another” |
| Add | put a new or existing item into a list or container | “Add a row”, “Add to release” |
| Save | store changes to something that exists | “Save draft”, “Save {type}” |
| Apply | carry staged changes over to their target | “Apply YAML changes”, “Draft applied.” |
| Delete | destroy the thing (it may go to the trash) | “Delete release” |
| Remove | take a thing out of a container without destroying it | “Remove from release”, “Remove stage” |
| Discard | throw away unsaved changes | “Discard” |
| Choose | ask someone to make a decision | “Choose which sites this section should be available in.” |
| Select | pick items from a set, or a dropdown placeholder | “Select section”, “Select all” |

Don’t say “click”, since people also tap and use keyboards. Say “select”, “choose”, or “press”, or name the control: “Use the Save button.”

## Messages

**Success** notices name the thing and its new state, in past tense, ending with a period: “Entry type saved.”, “Workflow restarted.”, “Folder created.”

**Errors** say what didn’t happen and, when the reader can act on it, what to do next:

- Start failures with “Couldn’t”: “Couldn’t save the image.” Don’t use “Could not”, “Failed to”, or “Unable to” in new strings.
- Name the object: “Couldn’t delete “{name}”.”, not “Couldn’t delete.”
- Give the fix when there is one: “Release membership changed while deleting the draft. Try again.”
- Use “You can’t…” for actions the reader isn’t allowed to take: “You can’t disconnect {provider} because it’s the only way to sign in to your account.”
- Leave out “please”, “sorry”, “oops”, and exclamation points.

**Confirmations** ask the question directly and state the consequence in the message, under a dialog title that names the action: “Delete this release? Its unpublished drafts will be preserved.” Don’t start new messages with “Are you sure”.

**Empty states** say what’s missing: “No fields exist yet.”, “You don’t have any active drafts.”

**Progress** text is a present participle with an ellipsis character: “Searching…”, “Checking for updates…”.

## Translatable strings

Run every new string the control panel shows through `t()` (PHP and JS) or `|t` (Twig). A few existing strings, such as the visually hidden “, selected” in `disclosuremenu.twig`, aren’t translated yet. The English text is also the translation key in every `resources/translations/<lang>/` file. Changing a string’s English text drops its translations in every language until they’re redone, so don’t reword existing strings only for style. Load the `craft-translations` skill when adding or changing strings.

- Write each string as a whole sentence or label. Never build a sentence by joining translated fragments, because word order differs between languages.
- Name placeholders for what they hold: `{name}`, `{type}`, `{count}`. Use ICU formatting for numbers and plurals: `{num, number} {num, plural, =1{entry} other{entries}}`.
- Wrap names people entered in curly double quotes: “Couldn’t delete “{name}”.”
- Keep HTML in strings to the markup the sentence needs for meaning or accessibility, such as `<kbd>`, `<a>`, `<code>`, `<strong>`, and `<span class="visually-hidden">`. Don’t use it for layout or styling.

## Punctuation and formatting

- Use curly quotes and apostrophes (“ ” ‘ ’) in UI strings, release notes, and docs. Use straight quotes only in code.
- Use contractions: “can’t”, “don’t”, “it’s”, “you’ll”. Don’t use “cannot” in new strings.
- Use the serial comma: “sections, entry types, and fields”.
- Use the ellipsis character (…), not three periods.
- Labels, buttons, menu items, options, column headings, and headings get no ending punctuation. Instructions, messages, and notices that are sentences end with a period.
- In prose, write out one through nine, and use numerals for 10 and up. In the UI, always pass numbers through `{num, number}`.
- Mark keys with `<kbd>`: <kbd>Command</kbd>/<kbd>Ctrl</kbd> + <kbd>K</kbd>.
- In docs and Markdown, wrap filenames, paths, URLs, handles, and commands in backticks. Folder paths end with `/`; URLs don’t. Bold any word that appears literally in the control panel, and use → between steps: **Settings** → **Users**.
- Link the name of the thing, not “click here”.

## Vocabulary

### Names

| Use | Not |
| --- | --- |
| Craft CMS on first mention or next to other products, then Craft | CraftCMS, Craft 6 CMS |
| Craft Commerce, then Commerce once established | CraftCommerce |
| Craft Cloud, then Cloud once established | CraftCloud |
| Craft Console | Craft ID (its former name) |
| Pixel & Tonic, P&T | Pixel and Tonic (only where “&” isn’t allowed) |
| GitHub, WordPress, jQuery, Laravel, Twig | Github, Wordpress, JQuery |

Respect a third-party name’s own camel case (GitHub, jQuery). Write all-lowercase or all-caps names in normal Title Case (Htmx, Webpack), except acronyms (MCP, GraphQL, AI, URL).

### Proper nouns and common nouns

Capitalize these feature names: Dashboard, Debug Toolbar, Dev Mode, Image Editor, Live Preview, Matrix, Plugin Store, Ask AI. Capitalize field type names when naming the type (“a Plain Text field”, “Lightswitch”), and native fields when referring to the field itself (“the Slug field”, “the Post Date field”).

Write these in lowercase in running text: assets, volumes, filesystems, categories, category groups, channels, structures, singles, sections, entries, entry types, element types, fields, field layouts, global sets, sites, site groups, users, user groups, permissions, plugins, templates, drafts, revisions, releases, workflows, migrations, control panel, project config, maintenance mode, multi-site.

### Words

| Use | Not |
| --- | --- |
| control panel | CP, Control Panel, admin panel |
| sign in, sign out (verbs); sign-in (noun or adjective) | log in, login, log out, logout |
| email | e-mail, E-mail |
| two-step verification | 2FA, MFA, two-factor |
| folder | directory (in the UI and in docs for authors) |
| front end (noun), front-end (adjective); same for back end | frontend, front-end as a noun |
| filename, subfolder, website, web root, datacenter, ecommerce | file name, sub-folder, web site, webroot, data center, e-commerce |
| gray | grey |
| update (to a new minor or patch version) | upgrade |
| upgrade (to a new major version or a higher edition) | update |
| admin (a user with full access) | administrator, superuser |

### Control panel parts

Use these names when you refer to parts of the control panel in instructions, docs, release notes, and issues. The design team approved the first group: global navigation, nav items (not “tabs”), action menu, primary action button, primary action menu, context menu (the draft and revision menu), alert pane, condition builder, condition rule, and status icons. Existing strings and docs also use slideout, element index, source, card, and chip.

## Known inconsistencies

Existing strings break some of these rules. Fix them only when you’re already changing that string, or in a pass that also updates its translations:

- “Could not”, “Failed to”, and “Unable to” failures, which should start with “Couldn’t”.
- Duplicate strings that differ only in case, such as “Next page” and “Next Page”, “{type} per page” and “{type} Per Page”, “Maintenance mode” and “Maintenance Mode”.
- Three periods in “Loading ...” and “Add a site...”.
- “CP Navigation”, and “login” used as a noun or verb.
- Confirmation messages that start with “Are you sure”.
