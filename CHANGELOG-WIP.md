# Release Notes for Craft CMS 6.0 (WIP)

### Control Panel
- Added a command palette, opened from the search button in the global header or with <kbd>Command</kbd>/<kbd>Ctrl</kbd> + <kbd>K</kbd>. It finds fields, tabs, and Matrix blocks on the current page, control panel pages and settings, entries, assets, users, and releases, and runs actions such as creating entries and settings, publishing releases, clearing caches, and changing preferences, with the same permission checks as the screens they stand in for. It also searches the Craft CMS documentation, and lists recently visited pages when nothing has been typed. ([#20081](https://github.com/craftcms/cms/pull/20081))
- Added a global footer to the control panel, with the global navigation’s Collapse/Expand button, Craft’s version and edition (which open the About Craft CMS menu), Dev Mode and Maintenance Mode badges, minimized AI chats, and Ask AI. ([#21226](https://github.com/craftcms/cms/pull/21226))
- Control panel pages’ content panes now scroll on their own, between the global header and footer, and content footers stay at the bottom of the pane on pages with little content. ([#21226](https://github.com/craftcms/cms/pull/21226))
- Added Ask AI, an AI assistant chat on every control panel screen, opened from the “Ask AI” button in the global footer, with <kbd>Command</kbd>/<kbd>Ctrl</kbd> + <kbd>I</kbd> (pressed again right away to close it), or from the command palette, and shown as a details panel in element editor slideouts, Live Preview, and the editor in release previews. It answers with Craft’s MCP tools as the signed-in user, works with the element being edited, shows elements, settings, and fields in its replies, asks questions with answers to choose from, and proposes changes that users review and apply to the form. MCP tools that change anything need the user’s approval, and chats are saved for each user. Users can add fields, elements, and other items to a message as context, or mention them by typing `@` or `{`. ([#20109](https://github.com/craftcms/cms/pull/20109), [#20718](https://github.com/craftcms/cms/pull/20718), [#21226](https://github.com/craftcms/cms/pull/21226))
- Links to fields, such as those in Ask AI’s replies, now open the tab or details panel the field is in. ([#20109](https://github.com/craftcms/cms/pull/20109))
- Readable text, such as Ask AI’s replies, now styles task lists and inline code. ([#20109](https://github.com/craftcms/cms/pull/20109))
- Modified fields on drafts and revisions now have a “Compare changes” action, which shows how the field’s value differs from the current entry or the previous revision. Matrix fields that show their entries as cards or in an index show them as cards, with the edited and new ones marked, and each card can be opened in a new tab. ([#8135](https://github.com/craftcms/cms/discussions/8135), [#20307](https://github.com/craftcms/cms/pull/20307))
- Entries now have a Compare screen, at `compare/{id}`, which shows two versions side by side: a draft and the current entry, two revisions, the user’s unsaved changes and the entry as it’s saved, or the entry in two sites. Two separate entries can be compared too, at `compare/{fromId}/{toId}`, from element indexes’ “Compare” action, which is offered when two elements with the same field layout are selected, with the heading “Compare [entry] with [entry]” and each side’s own version menu. It’s opened from the Versions panel (formerly “Revisions”), which has a compare button beside each draft and revision, from the Sites panel, from the “Compare changes” item atop the editor’s action menu, and from the “Showing your unsaved changes” notice. The two versions are shown as editor panes with their fields lined up in their tabs, including sidebar tabs, and changed fields are marked on the side that made the change, or on both when neither did. Selecting a tab on either side selects it on both. Either version, or both, can be edited in place when the user can save it, with autosave and its own Save button, unless it’s a revision, and fields are marked as they’re edited. Arrow buttons between the panes copy a field’s value from one version into the other, with an “Undo” option. Each pane has a menu for choosing another version or another site, for whichever differs between the two panes, and a button between them swaps the two sides. On narrow screens, each field’s two versions are stacked, marked A and B. Between sites, translatable fields are marked when their values differ, and fields that aren’t translated aren’t. Nested and related elements, such as Matrix entries and relations, keep each version’s own order, with faint lines connecting the elements that moved, which are highlighted when either end is hovered or focused, and that follow the element when it’s reordered on the editable side. “Compare changes” draws the same lines. ([#20384](https://github.com/craftcms/cms/pull/20384), [#20474](https://github.com/craftcms/cms/pull/20474))
- Removed the “Copy value from site” field action. Field values can be copied between sites from the Compare screen instead. ([#20384](https://github.com/craftcms/cms/pull/20384))
- Fields whose values can be copied between versions on the Compare screen, such as text, number, date, option, relation, Link, Table, and Color fields, now have a “Copy value” action while they have a value, which copies the field’s value to the clipboard and shows a preview of it, such as the related elements’ chips, the table’s first rows, the selected options with their icons and colors, a color’s swatch, the icon, or color-coded JSON and Markdown. Other apps get it as text, with tables as rows that spreadsheets split into cells, links as their URLs (linked from their labels in apps that take rich text), amounts with their currency, and dates as the user’s locale writes them. Fields that can take the copied value then have a “Paste value” action, which fills them with it. Values are only pasted into fields that could have been given them by hand, such as text within the field’s length limit and without line breaks for single-line fields, or options the field has, and relations only into the same field, such as on another entry. Pressing <kbd>Ctrl</kbd>/<kbd>Command</kbd> + <kbd>V</kbd> within a field that takes the value, outside its text inputs, pastes it too, as long as the clipboard still holds what was copied. ([#20449](https://github.com/craftcms/cms/pull/20449))
- Element cards can now be cover cards, where the thumbnail image fills the card, with the header and content laid over it on a blurred bar, backing, or scrim that keeps them legible over any image: white on black, or black on white over light images. Cover cards’ attribute previews are limited to one line. Card view designers have a new “Thumb Style” setting, with “Normal”, “Cover”, and “Auto” options, which defaults to “Auto” for asset volumes. Other element types’ cards can be covered too, when their thumbnail is an asset’s image, such as a user’s photo, or an image from the first of their “Thumb Sources” that has a thumbnail, including fields within Content Blocks and related elements’ own thumbnails. Only images from assets can cover a card. With “Auto”, images smaller than 480×360, narrower than 3:4, wider than 2:1, or possibly transparent keep the normal card. ([#20148](https://github.com/craftcms/cms/pull/20148), [#20152](https://github.com/craftcms/cms/pull/20152), [#20181](https://github.com/craftcms/cms/pull/20181))
- Element cards whose header has no label, such as asset cards, now show just their checkbox and action button over the card, without a header bar, and cards whose header has nothing in it no longer show one at all. Entry cards keep their header bar, with their entry type’s label and icon. ([#20148](https://github.com/craftcms/cms/pull/20148))
- Plain links to control panel pages, such as those in elements’ metadata and other server-rendered HTML, now open with Inertia rather than reloading the page. ([#20118](https://github.com/craftcms/cms/pull/20118))
- Most control panel confirmations and name prompts now appear in control panel dialogs, rather than the browser’s. ([#21704](https://github.com/craftcms/cms/pull/21704), [#21705](https://github.com/craftcms/cms/pull/21705), [#21706](https://github.com/craftcms/cms/pull/21706))
- Added a “Theme” user preference, with “Light”, “Dark”, and “System” options. “System” is the default. Pages shown to logged-out users, such as the login page, use the theme of the last user who signed in on the browser, or “System” if nobody has. ([#19966](https://github.com/craftcms/cms/pull/19966))
- Added a control panel notification center.
- Added flyout menus to the global control panel nav, for accessing sub-pages of non-selected sections. ([#19648](https://github.com/craftcms/cms/pull/19648))
- Added Settings → System → CP Navigation, where administrators can customize the control panel’s navigation: reorder items and move them between sections, rename them, change their icons, hide them, and add sections and links, such as links straight to a single’s entry, which can be limited to users who match a condition. ([#20247](https://github.com/craftcms/cms/pull/20247))
- User groups can now have their own control panel navigations, which build on the default navigation and save only what they change, so changes to the default carry through to them. People in more than one group get the first of their groups’ navigations, in the order administrators put them in. (Craft Pro and Enterprise only.) ([#20247](https://github.com/craftcms/cms/pull/20247))
- Added Settings → System → Dashboard, where administrators can set up the default dashboard and user groups’ dashboards. ([#8119](https://github.com/craftcms/cms/discussions/8119), [#8536](https://github.com/craftcms/cms/discussions/8536), [#21221](https://github.com/craftcms/cms/pull/21221))
- Dashboards can now have tabs. ([#9475](https://github.com/craftcms/cms/discussions/9475), [#16726](https://github.com/craftcms/cms/discussions/16726), [#21221](https://github.com/craftcms/cms/pull/21221))
- Dashboard settings now open in a sidebar. ([#16726](https://github.com/craftcms/cms/discussions/16726), [#21221](https://github.com/craftcms/cms/pull/21221))
- Added the Markdown dashboard widget, which administrators can add in Settings → System → Dashboard. ([#21221](https://github.com/craftcms/cms/pull/21221))
- Singles now have entry sources of their own, under a “Singles” heading, which can be put on any page or under any heading like other sections’ sources, and open the single’s entry. The shared “Singles” source has been removed. When upgrading, an enabled “Singles” source is replaced with a custom “Singles” source with “Section Type” and “Viewable” conditions, configured the same way and shown to the user groups that can view a single (Craft Pro and Enterprise), and existing singles’ own sources are added disabled, on a “Singles” page before the other pages, which is also listed before the other entry pages in a saved default control panel navigation. Entries, Link, and Markdown fields limited to the “Singles” source are limited to the custom source instead, and control panel navigation customizations of the “Singles” item carry over to it. Until a single’s own source is enabled, its entry is shown on the custom source’s page. Sources that were saved before they could be put on pages are put on the “Entries” page. Sources for singles created afterward are enabled. ([#20701](https://github.com/craftcms/cms/pull/20701))
- Added the “Section Type” entry condition rule. ([#20701](https://github.com/craftcms/cms/pull/20701))
- Entry sources that haven’t been placed in the Customize Sources modal yet, such as new sections’, are now put on the first page that has an enabled source, rather than the first page. ([#20701](https://github.com/craftcms/cms/pull/20701))
- Breadcrumbs no longer name a page’s source after the page itself when it’s the page’s only source, such as “Team › Team”. ([#20701](https://github.com/craftcms/cms/pull/20701))
- Singles now have just their page as a breadcrumb, or none when their source is the page’s only source, rather than a “Singles” crumb. ([#20701](https://github.com/craftcms/cms/pull/20701))
- Breadcrumbs that don’t fit now collapse into a menu, keeping the first and last crumbs for as long as there’s room, rather than overflowing. ([#20908](https://github.com/craftcms/cms/pull/20908))
- `php craft entrify/global-set` now puts the converted single’s entry source on a “Globals” page. ([#20701](https://github.com/craftcms/cms/pull/20701))
- Control panel success, notice, and error messages are now shown newest first, and can be swiped away. Errors and messages with actions stay until dismissed.
- Admin table links and create actions can now open in a slideout with a custom width, via the `slideoutWidth` link option and new `slideout` and `slideoutWidth` arguments on `CraftCms\Cms\Ui\Nodes\Table::createAction()`.
- Double-clicking an admin table row now opens its link's slideout, if it has one.
- Sortable checkbox selects, such as “Card Attributes”, “Table Columns”, and “Default Table Columns”, now list only the selected options, with an “Add item” menu for the rest. ([#20001](https://github.com/craftcms/cms/pull/20001), [#20036](https://github.com/craftcms/cms/pull/20036))
- Slideouts can now be resized horizontally, and remember their width. ([#19978](https://github.com/craftcms/cms/pull/19978))
- Element selector, Customize Sources, stack trace, and element deletion modals now remember the size they were resized to. ([#21045](https://github.com/craftcms/cms/discussions/21045), [#21067](https://github.com/craftcms/cms/pull/21067))
- Deleting configuration in the control panel now lists where it’s used and what the deletion affects. ([#21104](https://github.com/craftcms/cms/pull/21104), [#21141](https://github.com/craftcms/cms/pull/21141), [#21229](https://github.com/craftcms/cms/pull/21229))
- Soft-deleting elements no longer asks for a second confirmation after the deletion blockers modal. ([#21104](https://github.com/craftcms/cms/pull/21104), [#21141](https://github.com/craftcms/cms/pull/21141))
- Content within black cards, chips, and badges, such as buttons, badges, and links, is now styled as in the dark theme.
- Card view designers now preview users with a sample user’s name, default avatar, and active status.
- Control panel error pages are now standalone pages with their own styles, so they still draw when the control panel’s assets can’t load. Front-end errors use them too when the site has no error template of its own, without the link to the control panel’s Dashboard. ([#19931](https://github.com/craftcms/cms/pull/19931))
- The global nav now groups Entries and Assets under a “Content” heading, and Users, GraphQL, Utilities, Settings, and Plugin Store under an “Administration” heading. ([#19903](https://github.com/craftcms/cms/pull/19903))
- The Plugin Store is now part of the control panel rather than a standalone app, with the store’s categories in the secondary nav, plugin pages whose Overview, Reviews, Editions, and Changelog tabs each have their own URL, and a cart that opens in a dialog from the store’s toolbar.
- Plugins in the Plugin Store whose latest compatible release requires or suggests `craftcms/yii2-adapter` now show a “Requires the Yii2 adapter” notice, and installing them also installs the adapter, unless `composer.json` already requires it.
- The Plugin Store’s changelogs and the Updates utility now show the security advisories each release fixes, with a badge that names their highest severity and opens a list of them. ([#21361](https://github.com/craftcms/cms/pull/21361))
- Dates are now shown in the calendar of the user’s formatting locale, such as the Persian calendar for Persian or the Buddhist calendar for Thai. Named and ICU date formats in Twig, such as `|date('short')`, follow the site locale’s calendar too. ([#8741](https://github.com/craftcms/cms/discussions/8741), [#20085](https://github.com/craftcms/cms/pull/20085))
- Element editor slideouts now have the full Save menu, including “Save and continue editing”. ([#19748](https://github.com/craftcms/cms/pull/19748), [#19854](https://github.com/craftcms/cms/pull/19854))
- Entry selection modals’ “New entry” button now relates the new entry once it’s saved, rather than selecting it in the modal, and offers a choice of entry type when there’s more than one. ([#20598](https://github.com/craftcms/cms/issues/20598), [#20652](https://github.com/craftcms/cms/pull/20652))
- The control panel now uses the Inter typeface, bundled with Craft, rather than the operating system’s UI font, so it looks the same on every platform. Languages whose scripts Inter doesn’t cover, such as Arabic, Hebrew, Thai, Chinese, Japanese, and Korean, still use the system font for those characters.
- Control panel text is now drawn with grayscale antialiasing on macOS, figures in tables and times line up in columns, shadows have a cool tint that matches the interface, and keyboard shortcuts share one keycap style. ([#20544](https://github.com/craftcms/cms/pull/20544))
- Refreshed the control panel’s styling, including modals, buttons, form inputs, editable tables, chips, Matrix blocks, status badges, and file and folder icons. ([#19942](https://github.com/craftcms/cms/pull/19942), [#20008](https://github.com/craftcms/cms/pull/20008), [#20085](https://github.com/craftcms/cms/pull/20085))
- Updated the control panel’s icons to Font Awesome 7. Parts of some icons now extend a little beyond their icon’s box, rather than being clipped. ([#20520](https://github.com/craftcms/cms/pull/20520))
- Icons that Font Awesome 7 renamed, such as `user-large`, `film-simple`, and `grid-horizontal` (now `user`, `film`, and `grip`), no longer show when referenced by their Font Awesome 6 names, including in Icon field values, entry type and option icons, and plugins’ icon names. ([#20520](https://github.com/craftcms/cms/pull/20520))
- “Pending” statuses are now blue rather than orange, and “Edited” badges and modified-field indicators are now violet rather than blue. ([#20258](https://github.com/craftcms/cms/pull/20258))
- Link and Email field values in element indexes and cards now stay on one line, cut off with an ellipsis, after a button that shows the full address with options to open or copy it. Hovering over the link shows the same details. ([#20123](https://github.com/craftcms/cms/pull/20123))
- Element index tables now right-align Number, Money, and Range field columns, and assets’ File Size, Image Width, and Image Height columns, along with their headers, so the digits of their values line up. Number fields with the “None” preview format, which suit years and codes, stay left-aligned. ([#20782](https://github.com/craftcms/cms/pull/20782))
- The “View Mode” (Matrix, relation, Addresses, and Content Block fields), “Thumb Style”, “Section Type”, and image transforms’ “Mode” settings now show their options as joined, illustrated buttons, with each option’s label inside the button, below its illustration, and the selected option’s illustration drawn in blue. When there isn’t room for them in one row, they wrap as separate buttons. ([#20233](https://github.com/craftcms/cms/pull/20233), [#20285](https://github.com/craftcms/cms/pull/20285))
- Dashboard widgets, such as Recent Entries and My Drafts, now update when elements are saved, in the same browser tab or another one. ([#20485](https://github.com/craftcms/cms/pull/20485))
- Dashboard widgets can now be given a color, like entry types, from the dashboard’s Widget Settings menu. Widgets are gray unless given another color, now drawn like gray cards elsewhere in the control panel, with a filled header bar, and “No color” draws a widget with no fill of its own, like an uncolored element card.
- Added the “About Craft CMS” dashboard widget, which shows Craft’s version and edition, any trials of Craft or plugins that are installed with a link to buy them, and, for users who can update Craft, whether updates are available. It replaces the Updates widget, including on existing dashboards. The command palette’s new “About Craft CMS” action shows the same, as does a menu opened from Craft’s edition, which the global header now shows, marked with a dot while there are updates or trials to act on. ([#20802](https://github.com/craftcms/cms/pull/20802))
- Dashboard widgets’ titles now sit above a hairline at the top of each widget, and widget settings have their Save and Cancel buttons in a footer.
- Recent Entries widgets now have an “Entry Criteria” setting, like custom entry sources, in place of their “Site” and “Section” settings. Existing widgets’ site and section selections carry over as criteria rules.
- Recent Entries widgets now have a “Widget Title” setting, and show each entry’s thumbnail, its section, and its authors’ avatars.
- My Drafts widgets now show each draft’s thumbnail, section, and draft name, and leave out drafts in sections the user can no longer view.
- Double-clicking an entry’s thumbnail in a Recent Entries or My Drafts widget now opens the entry in a slideout.
- Feed widgets, such as Craft News, now show each item’s summary and image.
- New Users widgets now show the total number of new users in their date range, above a sparkline of new users per day, which gets taller as the widget gets wider.
- Craft Support widgets are now a list of links to the documentation, Knowledge Base, Craft Support, GitHub bug reports and feature requests, Discord, and Craft Partners, plus an “Ask AI” button when the AI assistant is available. Support requests are now sent from craftcms.com/contact, rather than a form in the widget.
- Quick Post widgets now show a large button in their entry type’s icon and color, and are titled “New {Section} Entry” by default.
- Fields in slideouts, the details pane, and dashboard widget settings are now 16px apart, rather than 24px. Fields in the main content pane of full-page forms are still 24px apart.
- Field layout designers’ content tabs now say “Move forward” and “Move backward” rather than “Move to the left” and “Move to the right”, so the labels read the same in every writing direction, and sidebar tabs say “Move up” and “Move down”. ([#21284](https://github.com/craftcms/cms/pull/21284))
- The System Report utility now shows when Laravel’s scheduler last ran. ([#21296](https://github.com/craftcms/cms/pull/21296))
- Fixed a bug where control panel validation errors emphasized words that happened to match the field label. ([#21409](https://github.com/craftcms/cms/pull/21409))
- Fixed a bug where HTML tags in control panel alerts lost their inline styles. ([#21665](https://github.com/craftcms/cms/pull/21665))

### Workflows
- Added publishing workflows, which control when drafts may be applied to entries. Workflows are configured from Settings → Workflows and assigned to sections. (Craft Pro and Enterprise only.) ([#19667](https://github.com/craftcms/cms/pull/19667))
- Changes to enabled entries in sections with a workflow are now saved as drafts, which must be submitted for review and approved by each workflow stage before they can be applied. ([#19667](https://github.com/craftcms/cms/pull/19667))
- Added a “Workflow” element details tab, for submitting drafts for review, reviewing them, and viewing workflow activity history. ([#19667](https://github.com/craftcms/cms/pull/19667))
- Added the “User Review” workflow stage type, which supports per-group approval requirements, carried-over approvals, change requests, and email notifications for reviewers. ([#19667](https://github.com/craftcms/cms/pull/19667))
- Added releases, which group saved drafts of entries and other top-level elements so they can be scheduled and published together, atomically. A release’s drafts can be stepped through in a Live Preview–style view, opened from the release screen’s Preview button, with warnings on any drafts that are blocking the release, and edited beside their preview. Drafts in a release can be queried with the `releaseId` element query param and GraphQL argument, and the “Query for releases” GraphQL schema permission adds `releases` and `release` queries.

### Elements
- Added Markdown comments to element activity timelines, with support for editing, removing, structured user mentions, syntax-highlighted code blocks, and email notifications.
- Clicking anywhere on an element index table row or card (other than an interactive control) now selects it. ([#19351](https://github.com/craftcms/cms/pull/19351))
- Element index table rows now have a light fill when hovered. ([#20645](https://github.com/craftcms/cms/pull/20645))
- Element index selections now carry across pages, and bulk actions apply to all of them. Selections are cleared when the search, status, filters, source, or site change. ([#10295](https://github.com/craftcms/cms/discussions/10295), [#20262](https://github.com/craftcms/cms/pull/20262))
- Selecting every result on an element index page now shows a banner under the header that offers to select all of the index’s results, on every page. Bulk actions apply to them all, other than any deselected afterwards. The page controls now stay in the element index footer while elements are selected. ([#10295](https://github.com/craftcms/cms/discussions/10295), [#11833](https://github.com/craftcms/cms/discussions/11833), [#20262](https://github.com/craftcms/cms/pull/20262))
- Bulk element actions on more than 100 elements now run from a queue job. Actions that can’t, such as downloads and duplicating with descendants, are hidden once more than 100 elements are selected. ([#11833](https://github.com/craftcms/cms/discussions/11833), [#20262](https://github.com/craftcms/cms/pull/20262))
- Element index View menus now have a “Thumb Size” setting in table, structure, and thumbnail views, with “Small”, “Medium”, and “Large” options, plus “XL” and “2XL” in thumbnail view. Each view remembers its own size, and chips take a size to suit their thumbnails. ([#20083](https://github.com/craftcms/cms/discussions/20083), [#20124](https://github.com/craftcms/cms/pull/20124))
- Element indexes now show placeholders while their results load, rather than a spinner. Placeholders match the view mode and thumbnail size the results will be shown at, and the source’s card thumbnail style and alignment. ([#20199](https://github.com/craftcms/cms/pull/20199), [#20142](https://github.com/craftcms/cms/issues/20142))
- Thumbnail views in element indexes and relational fields now show each element as a chip, with its thumbnail above its label. ([#20083](https://github.com/craftcms/cms/discussions/20083), [#20124](https://github.com/craftcms/cms/pull/20124))
- Element index sources can now show a count of their elements in the control panel nav, via a new “Show count” setting in the “Customize sources” modal. Entries, assets, and users support it.
- Apps can now manage their own Eloquent models as elements in the control panel, with an element index and nav item, an element editor, permissions or model policies, search, activity history, relation fields, and Twig element queries. Elements are kept in sync with their models in both directions, and the models and their tables are left unchanged. ([#19971](https://github.com/craftcms/cms/pull/19971))
- Element editor slideouts now have a “Preview” button, which opens Live Preview with the slideout’s editor beside the preview. ([#14298](https://github.com/craftcms/cms/discussions/14298), [#19964](https://github.com/craftcms/cms/pull/19964))
- Live Preview no longer flickers when it reloads. The updated page loads behind the current one and is swapped in once it’s ready, keeping the scroll position. ([#19964](https://github.com/craftcms/cms/pull/19964))
- Live Preview now fades between device sizes, rather than re-laying out the previewed page throughout the animation. ([#19964](https://github.com/craftcms/cms/pull/19964))
- Live Preview now reloads once after a run of quick edits, rather than after every autosave. ([#19964](https://github.com/craftcms/cms/pull/19964))
- Live Preview no longer uses iFrame Resizer. The previewed page always scrolls within its iframe.
- Live Preview’s editor is now docked to the right of the preview, with the element’s details panels beside it. Slideouts opened from the editor now cover it as nested views, with a Back button.
- `edit/{id}` control panel URLs now return a 404 error, rather than a 500 error, for elements that don’t have their own edit page, such as addresses and content blocks, and a 404 error, rather than a 400 error, for elements that don’t exist. ([#20698](https://github.com/craftcms/cms/pull/20698))
- United Kingdom administrative areas (counties) now come from `commerceguys/addressing`, and are stored by their ISO codes rather than their names. Existing UK addresses are migrated automatically, and Administrative Area condition rules that reference county names are normalized to the new codes. ([#19488](https://github.com/craftcms/cms/pull/19488))
- Fixed a bug where eager-loading users’ addresses included addresses from their Addresses fields. ([#21564](https://github.com/craftcms/cms/pull/21564))
- Fixed a bug where inline-edited drafts’ validation errors weren’t shown on their element index rows. ([#21685](https://github.com/craftcms/cms/pull/21685))
- Fixed an error that occurred when saving inline-edited elements that failed validation on attributes that weren’t edited. ([#21685](https://github.com/craftcms/cms/pull/21685))
- Fixed a bug where the control panel edit URLs of nested entries edited in a draft opened the live entries. ([#21695](https://github.com/craftcms/cms/pull/21695))

#### Entries
- Added support for disabling Matrix entries for individual sites. ([#19686](https://github.com/craftcms/cms/pull/19686))
- Added the “Show the Post Date field” and “Show the Expiry Date field” entry type settings. Single and nested entries now have Post Date and Expiry Date fields too, unless their entry type hides them. ([#17675](https://github.com/craftcms/cms/pull/17675))
- Added support for controller actions and named Laravel routes in section and Matrix site settings, via a single “Route To” setting in place of Craft 5’s template setting, which suggests the app’s named routes and controller actions as well as templates. ([#19762](https://github.com/craftcms/cms/pull/19762), [#19942](https://github.com/craftcms/cms/pull/19942))
- Collapsed Matrix blocks are now remembered per site, like their enabled status. ([#20119](https://github.com/craftcms/cms/pull/20119))
- Nested entry cards in revisions now have a violet “modified” bar when the entry was edited or added in that revision, as they already did in drafts.
- Fixed a bug where entries moved by `craft:entry-types:merge` kept the deleted entry type’s field layout ID, so they weren’t counted when deleting a field. ([#21474](https://github.com/craftcms/cms/pull/21474))
- Fixed a bug where the `field` entry query param, and the `field` GraphQL argument, returned entries outside any field when no field had the given handle, rather than no entries. ([#21511](https://github.com/craftcms/cms/pull/21511))
- Fixed an error that occurred when moving an entry to a section that didn’t support the entry’s primary site. ([#21686](https://github.com/craftcms/cms/pull/21686))
- Fixed a bug where moving a disabled, pending, or expired entry in a structure didn’t update its URI in other sites. ([#22081](https://github.com/craftcms/cms/pull/22081))

### Assets
- Assets in more than one site can be compared between sites from the Sites panel, on the Compare screen, where field values can be copied from one site to the other. ([#20384](https://github.com/craftcms/cms/pull/20384))
- Added background uploads in the Assets index, which continue during control panel navigation, with persistent progress, retry, cancellation, and filename-conflict controls.
- Images uploaded from the Assets index that look like copies of images that are already in the same volume, even resized or recompressed, now wait within their upload notification, which shows the existing images’ chips and offers to keep the upload or compare it with the existing images, where it can be discarded or replace one of them. ([#20113](https://github.com/craftcms/cms/pull/20113), [#21151](https://github.com/craftcms/cms/pull/21151), [#21159](https://github.com/craftcms/cms/pull/21159))
- Added Undo/Redo support and a “Revert to original” button to the image editor. ([#19600](https://github.com/craftcms/cms/pull/19600))
- The image editor now asks for confirmation in a dialog before discarding unsaved changes when it’s closed or reset to the original. ([#20466](https://github.com/craftcms/cms/pull/20466))
- Image thumbnails and previews in the control panel now show a blurred placeholder based on the image’s colors while they load. ([#19750](https://github.com/craftcms/cms/pull/19750))
- Asset previews now have “Download” and “Close” buttons, and text file previews have a “Copy” button. Image previews’ focal point toggle is now a “Focal Point” toggle button beside them, rather than a button laid over the image that only appeared on hover. ([#20229](https://github.com/craftcms/cms/pull/20229))
- Added the `assets.trashDisk` config setting. When it’s set, soft-deleting an asset moves its file to that disk, and restoring the asset moves it back. Otherwise, soft-deleting an asset deletes its file, and the asset can’t be restored, unless it was deleted along with its volume. ([#8745](https://github.com/craftcms/cms/discussions/8745), [#20093](https://github.com/craftcms/cms/pull/20093))
- Images now keep the metadata embedded in their files when they’re uploaded, replaced, or indexed, such as their title, description, alt text, creator, copyright notice, keywords, date taken, camera, and location. Uploaded images are titled from it, and given alt text in each site’s language when the file has alt text in several, embedded keywords and descriptions are searchable, and asset edit pages’ Info panels show it along with the image’s type, its main colors, and a map of where it was taken. ([#20103](https://github.com/craftcms/cms/pull/20103))
- Asset indexes can now show “Image Type”, “Colors”, “Creator”, “Credit”, “Copyright”, “Date Taken”, “Camera”, and “Embedded Keywords” columns and card attributes. Asset indexes’ “Location” column and card attribute, which show an asset’s folder, are now “Folder”. ([#20103](https://github.com/craftcms/cms/pull/20103))
- Images uploaded straight to a remote filesystem, such as an S3 bucket, are no longer downloaded to be sampled, and uploads staged on an S3 disk are copied into their volume within S3 when the disks share credentials and an endpoint. ([#20103](https://github.com/craftcms/cms/pull/20103))
- Asset conditions, such as for index filters and Assets fields’ sources, now have an “Orientation” rule, which filters images by whether they’re landscape, portrait, or square. Images whose width and height differ by up to 2% count as square. ([#20114](https://github.com/craftcms/cms/pull/20114))
- Assets fields’ selector modals now list Temporary Uploads after the field’s restricted location, including when it’s a subfolder. ([#20521](https://github.com/craftcms/cms/pull/20521))
- Removed Craft-managed filesystems and their control panel settings. Volumes now reference Laravel filesystem disks configured in `config/filesystems.php`, and each defines whether its assets have public URLs. Existing filesystem references are migrated to matching disks automatically, with an actionable error if a disk isn’t configured, which suggests an equivalent disk for Local, Amazon S3, Google Cloud Storage, Azure Blob Storage, DigitalOcean Spaces, Linode Object Storage, and Cloudflare R2 filesystems. ([#19650](https://github.com/craftcms/cms/pull/19650), [#20471](https://github.com/craftcms/cms/pull/20471))
- Volumes’ `fs` project config key and database column have been renamed to `disk`. Existing volumes are updated when upgrading, and project config that still uses `fs` can still be applied.
- Added asset transformers, which are set with the `assets` config setting’s `defaultTransformer()` and `addTransformer()`. Each has a name, a `driver` such as `craft`, and that driver’s settings. Volumes now have an “Asset Transformer” setting, which chooses a transformer and accepts an environment variable. Volumes without one use the setting’s `defaultTransformer`, and otherwise `craft`. ([#20906](https://github.com/craftcms/cms/pull/20906))
- The `craft` asset transformer’s settings are set with `addTransformer('craft', [...])` in the `assets` config setting. Its `outputDisk` setting chooses the disk transforms are stored on, at its root rather than below the volume’s subpath. To store transforms below a path, set it to a `scoped` disk. Transforms have public URLs when their volume does, built by the disk they’re stored on. Volumes’ “Transform Filesystem” and “Transform Subpath” settings aren’t carried over, so after upgrading from Craft 5, transforms are stored on each volume’s own disk unless `outputDisk` is set, and the Yii2 Loose Ends utility lists volumes that had a separate transform filesystem. Upgrading also clears the transform index, so transforms are generated again as they’re requested. Transform files generated by Craft 5 aren’t reused or deleted. ([#20906](https://github.com/craftcms/cms/pull/20906))
- Image transform URLs generated by the `craft` asset transformer are now always revved, regardless of the `revAssetUrls` config setting. ([#19464](https://github.com/craftcms/cms/pull/19464))
- Moved the `generateTransformsBeforePageLoad` config setting into the `craft` asset transformer’s settings. ([#20906](https://github.com/craftcms/cms/pull/20906))
- Added support for the libvips image driver via the optional `intervention/image-driver-vips` package.
- Added BMP, HEIC, ICO, JPEG 2000, and TIFF image transform formats, when supported by the active image driver.
- Added the `assets.uploadSessionDisk` config setting, which determines the disk used to stage upload sessions. ([#19650](https://github.com/craftcms/cms/pull/19650))
- Renamed the `tempAssetUploadFs` config setting to `assets.tempUploadDisk`, which now references a Laravel filesystem disk. ([#19650](https://github.com/craftcms/cms/pull/19650))
- Image assets now have [BlurHash](https://blurha.sh) strings, available via `asset.blurhash` in templates. ([#19755](https://github.com/craftcms/cms/pull/19755))
- `<img>` tags returned by `asset.getImg()` now have a blurred placeholder as their background, unless the image has transparent regions. ([#19750](https://github.com/craftcms/cms/pull/19750))
- Added the `blurhash`, `analysis`, and `placeholderDataUrl` fields to assets in GraphQL queries. `analysis` holds what was found in an image, such as its colors, embedded metadata, and type. ([#19740](https://github.com/craftcms/cms/pull/19740), [#19750](https://github.com/craftcms/cms/pull/19750), [#19755](https://github.com/craftcms/cms/pull/19755), [#20103](https://github.com/craftcms/cms/pull/20103))
- Images can now be queried by orientation via the `orientation` asset query param and GraphQL argument, and image assets’ orientations are available via `asset.orientation` in templates and the `orientation` GraphQL field. ([#20114](https://github.com/craftcms/cms/pull/20114))
- Removed asset indexing’s “Cache remote images” option and the `--cacheRemoteImages` CLI option. Remote image sources are no longer resized or kept between requests; transforms and image editing download originals as needed and delete the local copies afterward. ([#20983](https://github.com/craftcms/cms/pull/20983))
- Fixed a bug where the JSON response after saving an asset volume could return the wrong `fieldLayoutId`. ([#21407](https://github.com/craftcms/cms/pull/21407))
- Fixed errors that occurred when showing icons for files without an extension or with an invalid one. ([#21499](https://github.com/craftcms/cms/pull/21499))

#### Users & Auth
- Users can now connect their accounts to one or more Laravel Socialite providers, which are listed on the login page. ([#19202](https://github.com/craftcms/cms/pull/19202))
- Added the `security.authGuard` and `security.authPasswordBroker` config settings, allowing Craft authentication to use a dedicated Laravel guard, provider, and password broker. ([#19598](https://github.com/craftcms/cms/issues/19598))
- The `loginPath` config setting is now `false` by default.
- Personal access tokens created on the **My Account** → **Tokens** screen are now Laravel Passport tokens.
- Users who are required to set up two-step verification can no longer call controller actions, other than those needed to sign in, set up two-step verification, or log out, until they do. ([#21225](https://github.com/craftcms/cms/pull/21225))
- Users are now sent an email when their account gets locked due to too many failed login attempts. ([#21594](https://github.com/craftcms/cms/discussions/21594), [#21628](https://github.com/craftcms/cms/pull/21628))
- Resetting a password now unlocks the account, even when `cooldownDuration` is `0`. ([#21594](https://github.com/craftcms/cms/discussions/21594), [#21628](https://github.com/craftcms/cms/pull/21628))
- Fixed an error that occurred when saving a user with a photo that wasn’t an image. ([#21708](https://github.com/craftcms/cms/pull/21708))
- Fixed an error that occurred when saving a user with a base64-encoded photo whose filename had no extension. ([#21708](https://github.com/craftcms/cms/pull/21708))

### Conditions
- Text condition rules now have a “does not contain” operator. ([#21940](https://github.com/craftcms/cms/discussions/21940), [#21944](https://github.com/craftcms/cms/pull/21944))
- Text condition rules now have “does not begin with” and “does not end with” operators. ([#16276](https://github.com/craftcms/cms/pull/16276), [#22264](https://github.com/craftcms/cms/pull/22264))
- Condition rules’ operator menus are now only as wide as the selected operator. ([#22264](https://github.com/craftcms/cms/pull/22264))
- Added support for nested condition groups. ([#19587](https://github.com/craftcms/cms/pull/19587))
- Saved element conditions, such as custom sources’ and Recent Entries widgets’ criteria, now load faster on sites with many custom fields. Their rules are checked without loading every field layout, unless they’re rules for fields.

### Fields & Field Layouts
- Added sidebar field layout tabs, whose fields are shown in element edit forms’ details sidebar. ([#20005](https://github.com/craftcms/cms/pull/20005))
- Field layout tabs can now have icons. ([#20005](https://github.com/craftcms/cms/pull/20005))
- Heading field layout elements now have a “Collapsible” setting, which lets authors collapse everything up to the next heading or horizontal rule. ([#14016](https://github.com/craftcms/cms/discussions/14016), [#22336](https://github.com/craftcms/cms/pull/22336))
- Added a new core Markdown field type. ([#18960](https://github.com/craftcms/cms/pull/18960))
- Added a “Selectable {Type} Condition” setting to Link and Markdown fields’ Entry and Asset link types. ([#19622](https://github.com/craftcms/cms/pull/19622))
- Added a “Default Row Values” setting to Table fields. ([#3621](https://github.com/craftcms/cms/issues/3621))
- Table field columns are now configured with cell settings forms rather than JSON option inputs.
- Table fields now have a “Link” column type, with the same settings as Link fields. Link cells return `CraftCms\Cms\Field\Data\LinkData` objects, and Table fields now track the elements they link to. ([#16009](https://github.com/craftcms/cms/discussions/16009), [#19998](https://github.com/craftcms/cms/pull/19998))
- Table fields now have “Entries”, “Assets”, and “Users” column types, with the same selection settings as the corresponding relation fields. Relation cells return element queries, and their relations are stored like relation fields’, so `relatedTo` finds them, element merges update them, and replacing a deleted element replaces it in them. ([#19343](https://github.com/craftcms/cms/discussions/19343))
- Link fields now track the elements they link to as references rather than relations. `relatedTo` and `notRelatedTo` element query params match references when their `field` criteria names a reference-tracking field, such as a Link, Markdown, or Table field, including fields within Matrix entries such as `myMatrix.myLinkField`, and `field` can be set to `*` to match relations and references from any field. ([#20764](https://github.com/craftcms/cms/issues/20764))
- Table field column settings now open in a slideout. ([#19998](https://github.com/craftcms/cms/pull/19998))
- Table fields’ Lightswitch, Checkbox, and Dropdown columns now take values pasted from a spreadsheet, and spreadsheet cells containing line breaks or tabs are pasted into a single cell.
- Table cell validation errors now name the column. ([#19998](https://github.com/craftcms/cms/pull/19998))
- Table columns with invalid settings are now flagged in the Table field’s settings, and link setting validation errors in Link, Markdown, and Table fields now name the setting. ([#19998](https://github.com/craftcms/cms/pull/19998))
- Added support for configuring field layout field instruction positions.
- Field layout elements’ widths can now be set to thirds in the field layout designer. ([#22334](https://github.com/craftcms/cms/pull/22334))
- Field layouts with a card view designer now show it and the content tab designer in “Content” and “Appearance” tabs, with Generated Fields in the Content tab. ([#20001](https://github.com/craftcms/cms/pull/20001)), ([#20003](https://github.com/craftcms/cms/pull/20003))
- Generated fields and entry title formats now show dates in their site’s locale, the way element cards show them, when their template outputs a date directly, such as `{postDate}` or a Date field’s `{startDate}`. Entry types’ UI label formats now show those dates the same way, in the user’s locale. Filters still get the date, so `{startDate|date('Y')}` works as before. Generated fields are now also rendered in their site’s language, like entry title formats. ([#20467](https://github.com/craftcms/cms/pull/20467), [#20526](https://github.com/craftcms/cms/pull/20526), [#20527](https://github.com/craftcms/cms/pull/20527))
- Entry type and volume settings pages now have “Settings”, “Content”, and “Appearance” tabs, so the field layout and card appearance no longer sit below the general settings. ([#20214](https://github.com/craftcms/cms/discussions/20214), [#20658](https://github.com/craftcms/cms/pull/20658))
- Entry types’ Icon and Color settings are now in the Appearance tab, above Card Attributes. ([#20001](https://github.com/craftcms/cms/pull/20001), [#20658](https://github.com/craftcms/cms/pull/20658))
- Card view designers’ previews now reflect the owner’s color, icon, and name, such as an entry type’s, as they’re edited. ([#20001](https://github.com/craftcms/cms/pull/20001))
- Entry type and user group descriptions, fields’ default instructions, tips, and warnings, and field layout elements’ instructions, tips, and warnings now have Markdown inputs. ([#20001](https://github.com/craftcms/cms/pull/20001))
- Removed the “Show unpermitted entries” setting from Entries and Link fields, in favor of the “Viewable” condition rule in the “Selectable Entries Condition” setting. ([#19611](https://github.com/craftcms/cms/pull/19611), [#19622](https://github.com/craftcms/cms/pull/19622))
- Removed the “Show unpermitted files” and “Allowed File Types” settings from Assets and Link fields, in favor of “Viewable” and “File Type” condition rules in the “Selectable Assets Condition” setting. ([#19611](https://github.com/craftcms/cms/pull/19611), [#19622](https://github.com/craftcms/cms/pull/19622))
- Card view designers’ “Thumbnail Source” setting is now “Thumb Sources”, where several fields can be chosen and ordered. Chips and cards show the thumbnail from the first one that has one. ([#20156](https://github.com/craftcms/cms/discussions/20156), [#20181](https://github.com/craftcms/cms/pull/20181))
- Entry types with an icon can now use it as a thumb source, by choosing “Entry type icon” in their “Thumb Sources” setting. The icon is shown faintly, in the entry type’s color if it has one, and sits beside the card’s content even when “Thumb Style” is set to “Cover”. ([#20208](https://github.com/craftcms/cms/discussions/20208), [#20227](https://github.com/craftcms/cms/pull/20227))
- Relational fields now have a “Paste” button when the clipboard holds elements they could relate.
- Copied elements are now put on the system clipboard as their titles, and links to their URLs in apps that take rich text, like copied relational field values. The “Copied” notification now matches copied field values’, with the elements’ chips side by side, and copying elements replaces a copied field value, and the reverse. Pressing <kbd>Ctrl</kbd>/<kbd>Command</kbd> + <kbd>V</kbd> within a relational or nested element field that can take the copied elements pastes them, as long as the clipboard still holds what was copied. ([#20449](https://github.com/craftcms/cms/pull/20449))
- Relational fields now have a “Thumb Size” setting, like element index View menus, with “Small”, “Medium”, and “Large” options for the List and Inline list view modes, plus “XL” and “2XL” for the Thumbs view mode. ([#20257](https://github.com/craftcms/cms/pull/20257))
- Required Dropdown fields without a default option now show “Select…” until an option is chosen, rather than the first option. Set a default option to keep the previous behavior. ([#21152](https://github.com/craftcms/cms/issues/21152), [#21154](https://github.com/craftcms/cms/pull/21154))
- Fixed a bug where saving an unchanged field could write settings that didn’t match project config. ([#21408](https://github.com/craftcms/cms/pull/21408))
- Link fields can now be eager-loaded, and fetch the linked elements of all elements from the same query together. ([#20150](https://github.com/craftcms/cms/issues/20150), [#20841](https://github.com/craftcms/cms/pull/20841))
- Fixed an error that occurred on PHP 8.5 when loading Number fields with settings outside PHP’s integer range. ([#22123](https://github.com/craftcms/cms/pull/22123))
- Fixed errors that could occur when editing or sorting entries after changing a field’s type or removing a link type. ([#22253](https://github.com/craftcms/cms/pull/22253))
- Fixed a bug where changing a Dropdown field to Radio Buttons turned option group headings into options with blank values. ([#22247](https://github.com/craftcms/cms/pull/22247))

### Mail
- Removed legacy `projectConfig.email` mail settings and mail transport adapter configuration in favor of Laravel's `mail` config and drivers.
- With the Yii adapter installed, email is still sent through the mail transport adapter saved in the project config, including ones provided by plugins such as Mailgun and Postmark, until a Laravel mailer is selected in Settings → Email, set with `MAIL_MAILER`, or made the default in `config/mail.php`. It’s available as the `craft-transport` mailer, and is listed in the Yii2 Loose Ends utility while it’s in use. ([#20502](https://github.com/craftcms/cms/pull/20502))
- With the Yii adapter installed, `Craft::$app->mailer` now sends email from the sender in Settings → Email by default, rather than Laravel’s `mail.from` config. ([#20504](https://github.com/craftcms/cms/pull/20504))
- Fixed a bug where system messages sent to several users in one request or queue job were all in the first recipient’s language. ([#21263](https://github.com/craftcms/cms/issues/21263), [#21265](https://github.com/craftcms/cms/pull/21265))

### Accessibility
- Links to other sites now show an external-link icon and tell screen readers that they open in a new window. ([#20306](https://github.com/craftcms/cms/pull/20306))
- Improved the accessibility of the control panel, including element indexes, element edit screens, and the login page. ([#19025](https://github.com/craftcms/cms/pull/19025), [#19520](https://github.com/craftcms/cms/pull/19520), [#19699](https://github.com/craftcms/cms/pull/19699), [#19749](https://github.com/craftcms/cms/pull/19749), [#19785](https://github.com/craftcms/cms/pull/19785))
- Added a “Skip to messages” link, and errors are now announced to screen readers immediately.
- Action menu buttons no longer announce a menu pop-up.
- Menu buttons without text or a label, such as the arrow half of split Save buttons on plugin screens, are now named “More actions” for screen readers. ([#20576](https://github.com/craftcms/cms/pull/20576))
- The current user’s own First Name and Last Name fields, and the Full Name, First Name, Last Name, and Organization fields of their own addresses, now have `autocomplete` tokens, so browsers and password managers can fill them in. ([#20407](https://github.com/craftcms/cms/pull/20407))
- Dashboard widgets’ column counts and field layout elements’ widths are now changed from a larger slider in a popover, opened by a button that shows the current size, so they meet the minimum target size for pointer and touch input. ([#20681](https://github.com/craftcms/cms/pull/20681))
- Editable tables now stack their cells when they’re narrower than 400px, with each cell’s column heading above its input. ([#21678](https://github.com/craftcms/cms/pull/21678))
- Element cards shown in a grid now shrink to fit narrow screens, such as at 400% zoom. ([#22451](https://github.com/craftcms/cms/pull/22451))

### Administration

#### AI
- Added Settings → Extend → Connections, where administrators choose the providers and models that plugins’ AI features use. Providers come from the `ai.providers` config, with keys set through environment variables. AI features stay off until a provider is chosen. ([#20006](https://github.com/craftcms/cms/pull/20006))
- Added the “AI assistant” and “Generate chat titles” AI tasks, and the “Use the AI assistant” user permission. Ask AI is available to users with the permission, once the “AI assistant” task has a provider. ([#20109](https://github.com/craftcms/cms/pull/20109))
- Added AI guidance: instructions the AI assistant and MCP clients follow when they work with content. Guidance for every site and for each site is edited in the new “AI Guidance & Skills” utility, and users can add their own on their account’s “AI Assistant” screen. ([#20109](https://github.com/craftcms/cms/pull/20109))
- Added AI assistant skills: instructions for kinds of tasks, which are managed in the “AI Guidance & Skills” utility. The assistant follows a skill when a request matches it, or when the user chooses it by typing `/` in the chat. ([#20109](https://github.com/craftcms/cms/pull/20109))
- Added image analysis AI tasks: “Generate alt text”, “Generate titles”, “Detect focal points”, “Tag images”, and “Classify images”. Images are analyzed by the tasks that are set up when they’re uploaded or replaced, or when asset indexing finds a new or changed file, filling in only what they’re missing. Alt text that’s missing in some of an image’s sites is written as a translation of the alt text it already has. ([#20103](https://github.com/craftcms/cms/pull/20103))
- Added the “Analyze images” asset action, and an “Analyze images” option to the Asset Indexes utility and `index-assets` commands, which queue images to be analyzed. ([#20103](https://github.com/craftcms/cms/pull/20103))
- Alternative Text fields now have a “Generate alt text” action, which fills in suggested alt text for editors to review before saving. ([#20103](https://github.com/craftcms/cms/pull/20103))
- Assets can now be filtered by what kind of image they are, as found by the “Classify images” AI task, with the “Image Type” asset condition rule. ([#20103](https://github.com/craftcms/cms/pull/20103))

#### MCP
- Dynamic OAuth client registration is now rate limited by the `oauth-registration` rate limiter, rather than the `registrationRateLimit` and `registrationRateLimitDuration` OAuth config settings. ([#20303](https://github.com/craftcms/cms/pull/20303))
- Added the `guidance_get`, `skills_list`, and `skills_get` MCP tools, which return the AI guidance and skills. ([#20109](https://github.com/craftcms/cms/pull/20109))
- Added the `guidance_update`, `skills_create`, `skills_update`, and `skills_delete` MCP tools, which save the AI guidance for the sites the user can edit and manage skills, for users who can use the AI Guidance & Skills utility. ([#20109](https://github.com/craftcms/cms/pull/20109))
- Added the `guidance_update_personal` MCP tool, which saves the user’s own AI guidance. ([#20109](https://github.com/craftcms/cms/pull/20109))
- Added the `sitemaps_get` and `sitemaps_update` MCP tools for reading and updating Settings → Sitemaps as an administrator.
- Added the `element_sources_get`, `element_sources_save`, and `condition_schema` MCP tools, for managing element index sidebars and looking up the rules conditions accept. ([#21112](https://github.com/craftcms/cms/pull/21112))
- The MCP server’s configuration tools can now manage control panel navigations, via the `cp-navigations` configuration type, which reads and writes each navigation as the tree the navigation builder edits. ([#20247](https://github.com/craftcms/cms/pull/20247))
- Replaced the `assets_upload_url` MCP tool with `assets_upload_prepare`. Its uploads go to action URLs on `APP_URL`, authorized by a token returned for each upload, so stdio clients can upload files the server can’t read, such as files on the host of a container it runs in. Its `fieldId` and `elementId` arguments upload files to an Assets field’s default upload location. ([#20493](https://github.com/craftcms/cms/pull/20493))
- Added the `assets_view` and `assets_download_url` MCP tools, which return scaled images of assets and single-use download URLs. ([#21252](https://github.com/craftcms/cms/pull/21252))
- Added the `serverInstructions` MCP config setting, which adds site guidance to the instructions MCP clients receive when they connect. ([#21175](https://github.com/craftcms/cms/discussions/21175), [#21270](https://github.com/craftcms/cms/pull/21270))
- The `configuration_delete` and `elements_delete` MCP tools now return the control panel’s deletion blockers, and require an `acknowledgement` before deleting. ([#21230](https://github.com/craftcms/cms/pull/21230))
- Added the `transferContentTo` and `replaceRelationsWith` arguments to the `elements_delete` MCP tool. ([#21230](https://github.com/craftcms/cms/pull/21230))
- The `configuration_*` MCP tools now accept a `scope` argument. ([#21228](https://github.com/craftcms/cms/pull/21228))
- `craft\base\McpOutputFieldInterface` has been replaced by `CraftCms\Cms\Field\Contracts\McpOutputFieldInterface`.
- Updated `mcp/sdk` to 0.10. Its classes have moved to the `Mcp\Server`, `Mcp\Client`, and `Mcp\Schema` namespaces, and plugins’ MCP capabilities should update their imports, such as `Mcp\Server\Capability\Attribute\McpTool` and `Mcp\Server\Exception\ToolCallException`. The 0.9 class names still work, but are deprecated. ([#21836](https://github.com/craftcms/cms/pull/21836))

#### Markdown Responses
- Added the `markdownResponses` config setting for serving Markdown versions of front-end pages, configured with `CraftCms\Cms\Config\MarkdownResponsesConfig`. When enabled, `.md` URLs return pages as Markdown, with `index.md` for the home page. Requests with an `Accept: text/markdown` header receive Markdown at the page’s URL. Craft redirects user agents matching `detectViaUserAgents` to the `.md` URL, advertises it on HTML responses with a `Link` header, and caches converted Markdown for guests until it expires or an element on the page changes. The “Markdown responses” option in Utilities → Clear Caches clears the cache, and templates can return their own Markdown by setting a `text/markdown` content type.
- Added the `|markdownUrl` Twig filter, which returns a page’s `.md` URL, or `null` when `.md` URLs are disabled.
- Added `CraftCms\Cms\MarkdownResponses\MarkdownConverters`. Plugins can register HTML-to-Markdown converter drivers with its `extend()` method.
- Added the `CraftCms\Cms\MarkdownResponses\Events\MarkdownConverting` and `MarkdownConverted` events.

#### General
- Added Settings → Sitemaps, where administrators can enable or disable XML sitemaps, set the number of URLs per page, exclude sections or plugin sources, include volumes, and filter channel and structure entries or volume assets with a condition. Craft builds sitemaps as a logged-out visitor, so the condition doesn’t offer rules that depend on the current user, such as “Viewable”.
- Sites and entry types now have a “Structured Data” tab for JSON-LD settings. A site’s tab sets the organization or person that publishes it, with its name, logo, and profile links. An entry type’s tab sets the schema.org type of its entries, which defaults to `Article`, and maps its fields to that type’s properties. It lists each type’s most common properties first and leaves out properties that are already mapped, and a new mapping starts with `description` and `image`. Article entry types can also publish their authors’ names, which is off by default.
- GraphQL is now managed from Settings → GraphQL, which has the API’s status, its endpoint, the public schema’s settings, and the other schemas. ([#20958](https://github.com/craftcms/cms/discussions/20958), [#21744](https://github.com/craftcms/cms/pull/21744))
- The GraphQL API is now disabled by default. Upgraded sites keep it enabled if they have a private schema or an enabled public schema, unless `enableGql` was `false`. ([#20958](https://github.com/craftcms/cms/discussions/20958), [#21744](https://github.com/craftcms/cms/pull/21744))
- Routes in Settings → Routes can now point to controller actions, from a “Route the request to” setting that suggests the app’s controller actions as well as templates. ([#21353](https://github.com/craftcms/cms/pull/21353))
- Settings → Routes now has a plain-text URI input, which suggests tokens after a `{` is typed. ([#21353](https://github.com/craftcms/cms/pull/21353))
- Replaced Craft’s system status with Laravel maintenance mode, including an admin-only Maintenance Mode control in General Settings.
- Added support for Markdown-based custom Dashboard widgets in the application's `resources/widgets/` directory. ([#19319](https://github.com/craftcms/cms/pull/19319))
- Added support for SQLite databases, including backups and restores. ([#18803](https://github.com/craftcms/cms/pull/18803), [#19149](https://github.com/craftcms/cms/pull/19149))
- Added support for configuring the system time zone during installation, from the web installer’s “Time Zone” field or the `craft:install` command’s `--timezone` option. The web installer defaults to the time zone in the project config, or the browser’s time zone. ([#18794](https://github.com/craftcms/cms/pull/18794))
- Added the Yii2 Loose Ends utility, which the Yii adapter registers. It lists what in the project still depends on the adapter, including configuration, content, project code that has run the adapter’s compatibility features, and plugins and packages that require or suggest it, along with any updates that no longer need it. Items can be fixed in place, updated, or copied as a prompt for an AI agent, and once nothing is left, the utility lists the steps to uninstall the adapter. ([#20501](https://github.com/craftcms/cms/pull/20501))
- Added the `autoEagerLoadElements` config setting (`true` by default), which determines whether element queries should be automatically lazy eager-loaded. ([#19637](https://github.com/craftcms/cms/pull/19637))
- Added the `cp.iconPath` and `cp.logoPath` config settings, which replace the control panel icon and login logo uploads in General Settings. SVG files are rendered inline, so they can adapt to the selected light or dark theme, such as with the `light-dark()` CSS function. With the Yii adapter installed, previously uploaded images are still used until the settings are set. ([#20647](https://github.com/craftcms/cms/issues/20647))
- Added the `gql` config setting, which holds the GraphQL API’s settings as a `CraftCms\Cms\Config\GqlConfig` object. It replaces the `enableGraphqlIntrospection`, `enableGraphqlCaching`, `setGraphqlDatesToSystemTimeZone`, `gqlTypePrefix`, `prefixGqlRootTypes`, `lazyGqlTypes`, `maxGraphqlBatchSize`, `maxGraphqlComplexity`, `maxGraphqlDepth`, and `maxGraphqlResults` config settings, which are now `gql.enableIntrospection`, `gql.enableCaching`, `gql.setDatesToSystemTimeZone`, `gql.typePrefix`, `gql.prefixRootTypes`, `gql.lazyTypes`, `gql.maxBatchSize`, `gql.maxComplexity`, `gql.maxDepth`, and `gql.maxResults`. The old settings and their environment variables still work, and log a deprecation warning.
- Added the `images`, `backups`, and `queue` config settings, which hold image, database backup, and queue settings as `CraftCms\Cms\Config\ImagesConfig`, `BackupsConfig`, and `QueueConfig` objects. They replace these config settings, which still work and log a deprecation warning:
  - `imageDriver`, `defaultImageQuality`, `imageEditorRatios`, `optimizeImageFilesize`, `preserveCmykColorspace`, `preserveExifData`, `preserveImageColorProfiles`, `rotateImagesOnUploadByExifData`, `transformGifs`, `transformSvgs`, `upscaleImages`, and `brokenImagePath`, which are now `images.driver`, `images.defaultQuality`, `images.editorRatios`, `images.optimizeFilesize`, `images.preserveCmykColorspace`, `images.preserveExifData`, `images.preserveColorProfiles`, `images.rotateOnUploadByExifData`, `images.transformGifs`, `images.transformSvgs`, `images.upscale`, and `images.brokenPath`.
  - `backupOnUpdate`, `backupCommand`, `backupCommandFormat`, `restoreCommand`, and `maxBackups`, which are now `backups.onUpdate`, `backups.command`, `backups.commandFormat`, `backups.restoreCommand`, and `backups.max`.
  - `runQueueAutomatically`, which is now `queue.runAutomatically`.
- Added the `assets` config setting, which holds asset settings as a `CraftCms\Cms\Config\AssetsConfig` object. It replaces the `allowedFileExtensions`, `extraAllowedFileExtensions`, `extraFileKinds`, `convertFilenamesToAscii`, `filenameWordSeparator`, `revAssetUrls`, `sanitizeSvgUploads`, `sanitizeCpImageUploads`, and `maxUploadFileSize` config settings, which are now `assets.revUrls` for `revAssetUrls` and `assets.{setting}` for the rest. The old settings and their environment variables still work, and log a deprecation warning.
- Added the `templates` and `slugs` config settings, which hold template and slug settings as `CraftCms\Cms\Config\TemplatesConfig` and `SlugsConfig` objects. They replace these config settings, which still work and log a deprecation warning:
  - `defaultTemplateExtensions`, `indexTemplateFilenames`, `partialTemplatesPath`, `privateTemplateTrigger`, and `enableTemplateCaching`, which are now `templates.defaultExtensions`, `templates.indexFilenames`, `templates.partialsPath`, `templates.privateTrigger`, and `templates.enableCaching`.
  - `allowUppercaseInSlug`, `limitAutoSlugsToAscii`, `slugWordSeparator`, and `maxSlugIncrement`, which are now `slugs.allowUppercase`, `slugs.limitAutoToAscii`, `slugs.wordSeparator`, and `slugs.maxIncrement`.
- Added the `routing`, `security`, `users`, and `garbageCollection` config settings, which hold routing, security, user, and garbage collection settings as `CraftCms\Cms\Config\RoutingConfig`, `SecurityConfig`, `UsersConfig`, and `GarbageCollectionConfig` objects. They replace these config settings, which still work and log a deprecation warning:
  - `actionTrigger`, `activateAccountSuccessPath`, `addTrailingSlashesToUrls`, `baseCpUrl`, `cpTrigger`, `invalidUserTokenPath`, `loginPath`, `logoutPath`, `pageTrigger`, `postCpLoginRedirect`, `postLoginRedirect`, `postLogoutRedirect`, `setPasswordPath`, `setPasswordRequestPath`, `setPasswordSuccessPath`, `siteToken`, `tokenParam`, `useSslOnTokenizedUrls`, `verifyEmailPath`, and `verifyEmailSuccessPath`, which are now `routing.actionTrigger`, `routing.activateAccountSuccessPath`, `routing.addTrailingSlashesToUrls`, `routing.baseCpUrl`, `routing.cpTrigger`, `routing.invalidUserTokenPath`, `routing.loginPath`, `routing.logoutPath`, `routing.pageTrigger`, `routing.postCpLoginRedirect`, `routing.postLoginRedirect`, `routing.postLogoutRedirect`, `routing.setPasswordPath`, `routing.setPasswordRequestPath`, `routing.setPasswordSuccessPath`, `routing.siteToken`, `routing.tokenParam`, `routing.useSslOnTokenizedUrls`, `routing.verifyEmailPath`, and `routing.verifyEmailSuccessPath`.
  - `cooldownDuration`, `defaultRateLimit`, `defaultRateLimitDuration`, `defaultTokenDuration`, `disable2fa`, `invalidLoginWindowDuration`, `maxInvalidLogins`, `preventUserEnumeration`, `previewTokenDuration`, `rememberUsernameDuration`, `statefulDomains`, and `storeUserIps`, which are now `security.cooldownDuration`, `security.defaultRateLimit`, `security.defaultRateLimitDuration`, `security.defaultTokenDuration`, `security.disable2fa`, `security.invalidLoginWindowDuration`, `security.maxInvalidLogins`, `security.preventUserEnumeration`, `security.previewTokenDuration`, `security.rememberUsernameDuration`, `security.statefulDomains`, and `security.storeUserIps`.
  - `autoLoginAfterAccountActivation`, `deferPublicRegistrationPassword`, `extraLastNamePrefixes`, `extraNameSalutations`, `extraNameSuffixes`, `showFirstAndLastNameFields`, and `useEmailAsUsername`, which are now `users.autoLoginAfterAccountActivation`, `users.deferPublicRegistrationPassword`, `users.extraLastNamePrefixes`, `users.extraNameSalutations`, `users.extraNameSuffixes`, `users.showFirstAndLastNameFields`, and `users.useEmailAsUsername`.
  - `purgePendingUsersDuration`, `purgeUnsavedDraftsDuration`, and `softDeleteDuration`, which are now `garbageCollection.purgePendingUsersDuration`, `garbageCollection.purgeUnsavedDraftsDuration`, and `garbageCollection.softDeleteDuration`.
- Added the `cp` config setting, which holds control panel settings as a `CraftCms\Cms\Config\CpConfig` object. It replaces the `accessibilityDefaults`, `cpHeadTags`, `defaultCpLanguage`, `defaultCpLocale`, `disabledUtilities`, and `systemTemplateCss` config settings, which are now `cp.accessibilityDefaults`, `cp.headTags`, `cp.defaultLanguage`, `cp.defaultLocale`, `cp.disabledUtilities`, and `cp.systemTemplateCss`. The old settings and their environment variables still work, and log a deprecation warning.
- Deprecated `CraftCms\Cms\Config\GeneralConfig::getAuthGuard()`, `getAuthPasswordBroker()`, `getPasswordConfirmationKey()`, `getActivateAccountSuccessPath()`, `getVerifyEmailPath()`, `getVerifyEmailSuccessPath()`, `getInvalidUserTokenPath()`, `getLoginPath()`, `getLogoutPath()`, `getPostCpLoginRedirect()`, `getPostLoginRedirect()`, `getPostLogoutRedirect()`, `getSetPasswordPath()`, `getSetPasswordRequestPath()`, `getSetPasswordSuccessPath()`, `getPageTrigger()`, and `getPageTriggerParam()`. The same methods on `CraftCms\Cms\Config\SecurityConfig` and `RoutingConfig` should be used instead.
- Deprecated `CraftCms\Cms\Config\GeneralConfig::getTempAssetUploadDisk()`, `getUploadSessionDisk()`, and `getTrashedAssetDisk()`. `CraftCms\Cms\Config\AssetsConfig::getTempUploadDisk()`, `getUploadSessionDisk()`, and `getTrashDisk()` should be used instead.
- Deprecated `CraftCms\Cms\Config\GeneralConfig::getBackupOnUpdate()` and the `IMAGE_DRIVER_*` constants. `CraftCms\Cms\Config\BackupsConfig::shouldBackUpOnUpdate()` and `CraftCms\Cms\Config\ImagesConfig::DRIVER_*` should be used instead.
- Added the `templates.compiledPath` config setting. ([#18861](https://github.com/craftcms/cms/pull/18861))
- Config settings that hold config objects, such as `mcp` and `anchors`, can now have their individual settings set with `CRAFT_{SETTING}_{NESTED_SETTING}` environment variables, such as `CRAFT_MCP_INSTRUCTIONS`. They override the same settings from whole-object variables such as `CRAFT_MCP`. ([#20783](https://github.com/craftcms/cms/pull/20783))
- The `assets.maxUploadFileSize` config setting now throws an exception for values that aren’t a number of bytes or a whole number followed by `K`, `M`, or `G`, such as `1.5M` or `2 MB`. ([#21707](https://github.com/craftcms/cms/pull/21707))
- Environment variable and alias settings fields now show suggestions after typing `$` or `@`.
- Terminal commands shown in the control panel and console output for the current environment now run Craft commands through Artisan with their full `craft:` names, such as `php artisan craft:update:info`, and use the local development environment’s wrappers: `ddev artisan` and `ddev composer` in DDEV, and `valet php artisan` and `valet composer` for Laravel Valet sites isolated to a PHP version. This includes the Plugin Store’s installation instructions, which no longer have separate “Shell” and “DDEV” tabs, and the OAuth signing key instructions on the **Settings** → **MCP** and **My Account** → **Tokens** screens. ([#20492](https://github.com/craftcms/cms/pull/20492), [#20677](https://github.com/craftcms/cms/pull/20677), [#20700](https://github.com/craftcms/cms/pull/20700), [#20702](https://github.com/craftcms/cms/pull/20702))
- The “Addresses” settings nav item is now listed under “Content”, and “Globals”, “Categories”, and “Tags” are now listed under a new “Deprecated” heading, if those concepts are supported for the project. ([#19670](https://github.com/craftcms/cms/pull/19670))
- The System Messages utility now shows each message in a card, and edits messages in a slideout with a Markdown editor. Typing `{{` in a message’s subject or body suggests the Twig variables it can use. ([#19946](https://github.com/craftcms/cms/pull/19946))
- Removed the `isSystemLive` config setting. Laravel maintenance mode should be used instead. With the Yii adapter installed, the deprecated `craft:on` and `craft:off` commands still work, and run `up` and `down`.
- Removed the `allowedGraphqlOrigins`, `disableGraphqlTransformDirective`, `enableBasicHttpAuth`, `enableTwigSandbox`, `maxCachedCloudImageSize`, `omitScriptNameInUrls`, `pathParam`, `permissionsPolicyHeader`, `previewIframeResizerOptions`, `purgeStaleUserSessionDuration`, `requireMatchingUserAgentForSession`, `requireUserAgentAndIpForSession`, `useFileLocks`, `useIframeResizer`, and `usePathInfo` config settings, which no longer have any effect.
- Craft 5 config settings that were deprecated or removed are still accepted when the Yii adapter is installed, including from array-based general configs and environment variables, and are listed in the Yii2 Loose Ends utility when they’re set.
- Removed the `@web` alias. It’s still defined when the Yii adapter is installed, and the Yii2 Loose Ends utility lists sites whose base URL uses it. ([#20989](https://github.com/craftcms/cms/issues/20989))
- Fixed a bug where `craft:entry-types:merge` deleted the entry type when both handles named the same one. ([#21477](https://github.com/craftcms/cms/pull/21477))

### Development

#### Routing & URLs
- Added automatic XML sitemaps at `sitemap.xml`, with a shared index per host and per-site, paginated sitemaps for each section with URLs and, once included, each volume with public URLs. Craft serves sitemaps only as a fallback when nothing else handles the URL, skips them when disabled or when `disallowRobots` or `headlessMode` is enabled, and exposes them to headless front ends through the `sitemap` GraphQL query (“Query for XML sitemaps”). Sitemap responses can be cached by CDNs for an hour.
- Logging out now requires a CSRF-protected POST request. ([#19252](https://github.com/craftcms/cms/pull/19252))
- Base site URLs, including `url('')`, `siteUrl('')`, and homepage URLs, now respect the `addTrailingSlashesToUrls` config setting, so they no longer end with a trailing slash by default. The `siteUrl` Twig variable still always ends with a trailing slash. ([#19723](https://github.com/craftcms/cms/pull/19723))
- Updated paginated requests to resolve the current page from the configured `pageTrigger` query parameter rather than path-style pagination segments.
- Craft no longer supports routes defined in a `routes.php` config file. Register routes using [Laravel's routing](https://laravel.com/docs/12.x/routing) instead. With the Yii adapter installed, site routes in `config/craft/routes.php` still work, but are deprecated.
- Routes outside the `craft` middleware group can now use `Route::allowDuringMaintenance()` to stay reachable during maintenance mode. ([#20095](https://github.com/craftcms/cms/pull/20095))
- Added the `allowDuring2faSetup()` route macro. ([#21225](https://github.com/craftcms/cms/pull/21225))
- Requests to Craft’s site routes no longer start a session or send `laravel_session` and `XSRF-TOKEN` cookies for visitors without one, unless something writes to the session or puts its CSRF token in the response. Responses that don't need a session can then be stored by shared caches, such as CDNs. Requests that arrive with a session cookie start the session as before. For visitors without a session, `back()` and `url()->previous()` rely on the `Referer` header, so sites should send a `Referrer-Policy` such as `same-origin` or `strict-origin-when-cross-origin` (the browser default), not `no-referrer`. Responses that save or refresh a session get no-cache headers, and the `CraftCms\Cms\Http\Events\LazySessionSaved` event reports why. ([#20953](https://github.com/craftcms/cms/pull/20953))
- Added `Route::withLazySession()`, which gives any route, such as a plugin’s or the host app’s own, the same lazy session as Craft’s site routes. Middleware that reads the session must come after `StartSession` in the middleware priority list, as lazy routes run their session middleware at that position rather than at its place in the `web` group. A `StartSession` subclass in the `web` group is still used.
- Responses to token and site token requests now have no-cache headers. ([#20953](https://github.com/craftcms/cms/pull/20953))
- Craft’s no-cache headers are now `Cache-Control: no-store, private`. ([#21848](https://github.com/craftcms/cms/pull/21848))
- Control panel and action responses now keep the cache headers they set. Successful control panel responses that set none are sent with `no-store, private`, and file downloads that set none keep Symfony’s `public`. ([#21032](https://github.com/craftcms/cms/pull/21032), [#21841](https://github.com/craftcms/cms/pull/21841))

#### Templates
- `{% cache %}` tags and cached GraphQL results now refresh when an entry they could include goes live or expires, without a scheduled job. ([#978](https://github.com/craftcms/cms/issues/978), [#9170](https://github.com/craftcms/cms/discussions/9170), [#11743](https://github.com/craftcms/cms/issues/11743), [#16038](https://github.com/craftcms/cms/issues/16038))
- Twig pages, and Blade pages whose layout prints `@craftHead`, now get a JSON-LD graph in their `<head>`. It describes the site’s publisher, the site, the page, the page’s breadcrumb trail, and the entry as its entry type’s schema.org type, filled from its mapped fields. The breadcrumb trail runs from the homepage, through the entry’s structure ancestors or the elements its URI starts with, to the entry.
- Added the `jsonLd` Twig global and `JsonLd` facade. Templates change the page’s graph with `add()`, `merge()`, `remove()`, `disable()`, and `use()`, and `{% cache %}` tags replay those calls. Craft adds the graph to the `<head>` of Twig pages and of Blade pages whose layout prints `@craftHead`, and `breadcrumbs()` returns the breadcrumb trail for templates that show it.
- Added the `og` Twig global and `Og` facade, for a page’s Open Graph and X card tags. Templates set values with `set()`, `tag()`, and `fromElement()`, which reads the entry type’s mapped fields, and `{% cache %}` tags replay those calls. Craft adds the tags to the `<head>` of pages that set any.
- Added the `images.shareTransform` config setting, which sets the transform for Open Graph and X card images. It defaults to a 1200×630 crop.
- It’s now possible to load Blade views within Twig templates. ([#19148](https://github.com/craftcms/cms/pull/19148))
- Craft now registers several Blade directives, bringing near feature parity with Twig templating. ([#19148](https://github.com/craftcms/cms/pull/19148))
- Improved Twig attribute access on Eloquent models to resolve missing and null attributes, casts, accessors, and relations through Eloquent property access, while preserving explicit method calls. ([#20165](https://github.com/craftcms/cms/pull/20165))
- Added the `fonts()` Twig function, which outputs the preload tags and `@font-face` styles for fonts bundled by Vite, like Blade’s `@fonts` directive. ([#20666](https://github.com/craftcms/cms/issues/20666), [#20667](https://github.com/craftcms/cms/pull/20667))
- Added the `craftCommand()` Twig function for control panel templates, which returns a Craft console command as it should be run for the current environment, such as `ddev artisan craft:update:info`. ([#20492](https://github.com/craftcms/cms/pull/20492), [#20677](https://github.com/craftcms/cms/pull/20677))
- Elements no longer include custom field values when iterated over. ([#19004](https://github.com/craftcms/cms/issues/19004))
- Element queries’ `orderBy()`, `select()`, and `groupBy()` now quote strings as column names, except `rand()` and `random()`, which use the database’s random function on MySQL, PostgreSQL, and SQLite alike. Any other SQL expression must be passed with `expression()` in Twig or `DB::raw()` in PHP; strings containing `(` throw an exception explaining this. ([#20190](https://github.com/craftcms/cms/pull/20190))
- Element save requests no longer enable the element when no status is posted. Craft 5 resolved the status as `enabled ?? (setEnabled ? true : null)`, so a POST carrying none of `enabled`, `setEnabled`, or `enabledForSite` force-enabled the element, and posting `setEnabled=0` was how a request opted out of that. A posted status now decides on its own, and a save that doesn’t carry one leaves the element’s status untouched — which is what lets partial/delta saves keep a disabled element disabled. The `setEnabled` param has nothing left to suppress and is ignored.
- Updated Twig `{% paginate %}` queries to use Laravel paginators and generate query-string pagination URLs based on the `pageTrigger` general config setting.
- Added the `|hexdec` Twig filter, which converts a hexadecimal string to a decimal number. It replaces the Hexdec plugin, which can be uninstalled.
- Added the `|anchors` Twig filter and `@anchors` GraphQL directive, which add linkable anchors to HTML headings, and the `anchors` config setting. They replace the Anchors plugin, which keeps working with the Yii adapter installed. To switch to core, uninstall the plugin, then remove its `craftcms/anchors` package. With the Yii adapter installed, the plugin’s `config/craft/anchors.php` file and `craft\anchors\Plugin::getInstance()->parser` API keep working afterward, but are deprecated.
- Added `|sanitize` Twig filter for sanitizing HTML with `CraftCms\Cms\Support\Facades\HtmlSanitizers`.
- Renamed the `|money` Twig filter’s `formatLocale` argument to `locale`.
- Dates can now be output and passed to filters such as `|date` within the Twig sandbox.
- Templates can now choose white or black text for legibility over an image or one of its edges, with `asset.analysis.colors.textColor()`, which also gives the text’s contrast ratio. ([#20103](https://github.com/craftcms/cms/pull/20103))
- Added `ResponseHeaders.cacheControl`, which sets the response’s cache directives with Symfony’s `Response` method names, such as `setSharedMaxAge()` and `setStaleWhileRevalidate()`. ([#20953](https://github.com/craftcms/cms/pull/20953))
- `{% expires %}` and Craft’s no-cache headers no longer send the legacy `Expires` and `Pragma` headers. ([#20953](https://github.com/craftcms/cms/pull/20953))
- Responses containing the session’s CSRF token now have no-cache headers, and `csrfInput()` no longer sets them itself. ([#20953](https://github.com/craftcms/cms/pull/20953))
- Front-end forms no longer need CSRF tokens. POST requests that browsers mark with a `Sec-Fetch-Site: same-origin` header are accepted without one, as are requests without `Sec-Fetch-Site` whose `Origin` header matches the site’s scheme and host, such as from plain-HTTP local dev sites like `http://my-site.test`. ([#20429](https://github.com/craftcms/cms/pull/20429))
- Pages that print a CSRF token save the visitor’s session and are marked `no-cache`, so shared caches can’t store them. To make them cacheable, enable origin-only request forgery checks with `$middleware->preventRequestForgery(originOnly: true)`, and `csrfInput()` prints nothing. Requests from clients that send neither `Sec-Fetch-Site` nor `Origin` then get a 403 response. Sites can also remove `csrfInput()` from their own templates. ([#20429](https://github.com/craftcms/cms/pull/20429))
- Plugins that render forms should keep using `csrfInput()` rather than `csrf_field()`, so their forms follow the site’s request forgery settings. ([#20429](https://github.com/craftcms/cms/pull/20429))
- `csrfInput()` no longer accepts an `async` option or tag attributes. ([#20429](https://github.com/craftcms/cms/pull/20429))
- Limited `max-age`, `s-maxage`, and `Expires` on Craft GET and HEAD responses to the earliest cache dependency expiry, including the expiry of nested template caches. ([#21032](https://github.com/craftcms/cms/pull/21032))
- Separated global `{% cache %}` blocks in the control panel from those on the front end. ([#21032](https://github.com/craftcms/cms/pull/21032))
- Craft now fires `CraftCms\Cms\Cache\Events\CacheTagsInvalidated` whenever it invalidates cache tags: element tags when elements change, and custom tags invalidated with `CacheInvalidator::invalidateTags()`, the Caches utility or `craft:invalidate-tags`. Cache integrations purge the responses tagged with them. ([#21032](https://github.com/craftcms/cms/pull/21032))
- Craft now marks responses on Craft’s and plugins’ routes `no-cache` when the `craft` driver generates a temporary transform URL. Generate the URL inside the `{% cache %}` block that uses it so Craft skips caching the block too. To avoid temporary URLs, set `generateTransformsBeforePageLoad` to `true`. ([#21032](https://github.com/craftcms/cms/pull/21032))

#### GraphQL
- The GraphQL API is now served from its endpoint, `/graphql` by default, rather than `actions/graphql/api`. Upgraded sites get the endpoint from a custom route to the GraphQL API, if they have one. ([#20958](https://github.com/craftcms/cms/discussions/20958), [#21744](https://github.com/craftcms/cms/pull/21744))
- The GraphQL API now only accepts OAuth access tokens when “Enable authenticated access” is enabled in Settings → GraphQL. Upgraded sites have it enabled if they keep the GraphQL API enabled and a user group has authenticated GraphQL access. ([#20958](https://github.com/craftcms/cms/discussions/20958), [#21744](https://github.com/craftcms/cms/pull/21744))
- Added the `hasUrls` field to volumes in GraphQL queries.
- The `level` GraphQL argument is now a `[QueryArgument]`, so it accepts the same values as the `level` element query param, such as `">= 2"` or `[1, 2]`. Queries that pass it from an `Int` variable must declare the variable as `[QueryArgument]`. ([#20209](https://github.com/craftcms/cms/pull/20209))
- The `ref` GraphQL argument is now only available for entries, categories, and global sets, the element types it narrows results for. ([#21515](https://github.com/craftcms/cms/pull/21515))
- Address queries in GraphQL now accept the `addressLine1`, `addressLine2`, `addressLine3`, `dependentLocality`, `field`, `fieldId`, `firstName`, `fullName`, `lastName`, `locality`, `organization`, `organizationTaxId`, `postalCode`, `primaryOwnerId`, and `sortingCode` arguments, like the matching address query params. ([#20251](https://github.com/craftcms/cms/pull/20251))
- Added the `canonicalId`, `canonicalUid`, `draftId`, `draftName`, `draftNotes`, `fieldId`, `isDraft`, `isUnpublishedDraft`, `ownerId`, and `sortOrder` fields to addresses, and the `sortOrder` field to content blocks, in GraphQL queries. ([#20251](https://github.com/craftcms/cms/pull/20251))
- Element query argument descriptions in GraphQL, and the `elements_*` MCP tools’ query criteria descriptions, now name the element type, such as “the entries’ statuses”, rather than referring to “elements”. ([#20250](https://github.com/craftcms/cms/pull/20250))
- GraphQL mutations now return an error when new Matrix entries aren’t listed in `sortOrder`, rather than ignoring them, and each Matrix entry input can only specify one entry type. ([#19965](https://github.com/craftcms/cms/pull/19965))
- Added the `save_Address` and `deleteAddress` GraphQL mutations, which let authenticated users add, update, and delete their own addresses, as well as the addresses of users they can edit. ([#20390](https://github.com/craftcms/cms/pull/20390))
- Fixed a bug where rebuilding the project config could disable the public GraphQL token. ([#21498](https://github.com/craftcms/cms/pull/21498))

#### Debugging
- Removed support for the Debug Toolbar. [Laravel Debugbar](https://laraveldebugbar.com) can be used instead. ([#18812](https://github.com/craftcms/cms/pull/18812))
- Added “Elements” and “Deprecations” panels to Laravel Debugbar. ([#18897](https://github.com/craftcms/cms/pull/18897))
- Twig’s deprecation warnings are now logged by the deprecator, along with Twig extensions, token parsers, and nodes that won’t be compatible with Twig 4. ([#21114](https://github.com/craftcms/cms/pull/21114))

#### Migrations
- Craft and Yii's migrations have been removed in favor of [Laravel migrations](https://laravel.com/docs/12.x/migrations).
- The `php craft fields:merge` and `php craft entry-types:merge` commands will now generate Laravel migrations.
- Craft detects pending migrations from its migration files, and no longer has a schema version. Plugins’ pending migrations are detected the same way, so plugins no longer need to raise their schema version. ([#21739](https://github.com/craftcms/cms/pull/21739))
- Added `CraftCms\Cms\Database\Migration::changeProjectConfig()`, for migrations that change the project config. ([#21739](https://github.com/craftcms/cms/pull/21739))
- Added `CraftCms\Cms\Database\Migration::archiveTableIfExists()`, the native equivalent of `craft\db\Migration::archiveTableIfExists()`. It also renames the archived table’s indexes and PostgreSQL sequence, and drops its foreign keys on MySQL, so install migrations can create the table again. Archived names are kept within the database’s identifier length limit, including the table prefix.

#### Deprecations
- Deprecated the `enableGql` config setting. The GraphQL API is enabled from Settings → GraphQL instead. ([#20958](https://github.com/craftcms/cms/discussions/20958), [#21744](https://github.com/craftcms/cms/pull/21744))
- Deprecated support for categories, global sets, and tags. ([#18009](https://github.com/craftcms/cms/pull/18009))
- Deprecated setting general config settings with `CRAFT_` environment variables. They should be set in `config/craft/general.php` instead, with `env()`. ([#21018](https://github.com/craftcms/cms/pull/21018))
- Deprecated the `elevatedSessionDuration` general config setting. The `auth.password_timeout` config value should be used instead. To disable password confirmation (elevated sessions), you now set this value to `-1` instead of `0`.
  - Elevated sessions now work through [Laravel's password confirmation](https://laravel.com/docs/12.x/authentication#password-confirmation) system.
- Deprecated the `errorTemplatePrefix` general config setting. Error templates now go in an `errors/` folder within the site templates, such as `errors/404.twig`, `errors/_404.twig`, or `errors/404.blade.php`, with `errors/offline` and `errors/error` as fallbacks, and a site’s own template folder takes precedence, such as `resources/views/siteHandle/errors/404.twig`. ([#20448](https://github.com/craftcms/cms/pull/20448))
- Deprecated the `testToEmailAddress` general config setting. `Illuminate\Support\Facades\Mail::alwaysTo()` should be used instead.
- Deprecated the `blowfishHashCost` general config setting in favor of Laravel's `hashing.bcrypt.rounds` config or the `BCRYPT_ROUNDS` environment variable.
- Deprecated the `csrfTokenName`, `enableCsrfCookie`, and `enableCsrfProtection` general config settings. ([#18806](https://github.com/craftcms/cms/pull/18806))
- Deprecated the `defaultCookieDomain`, `phpSessionName`, `sameSiteCookieValue`, `useSecureCookies`, and `userSessionDuration` general config settings. Laravel’s `session` config should be used instead.
- Deprecated the `rememberedUserSessionDuration` and `verificationCodeDuration` general config settings. Laravel’s `auth.guards.craft.remember` and `auth.passwords.craft.expire` config values should be used instead.
- Deprecated the `ipHeaders`, `secureHeaders`, `secureProtocolHeaders`, and `trustedHosts` general config settings. [Laravel’s trusted proxies](https://laravel.com/docs/13.x/requests#configuring-trusted-proxies) should be configured instead.
- Deprecated the `devMode` and `securityKey` general config settings. Laravel’s `app.debug` and `app.key` config values should be used instead.
- Deprecated the `asyncCsrfInputs` general config setting. It no longer has any effect, as front-end forms don’t need CSRF inputs. ([#20429](https://github.com/craftcms/cms/pull/20429))
- Deprecated the `allowSimilarTags` general config setting, along with tags.
- Deprecated the `buildId` and `sendContentLengthHeader` general config settings. They only affect asset bundles and template responses that go through the Yii adapter.
- Deprecated the `defaultFileMode` general config setting. It only affects files written through the Yii adapter. A local disk’s `permissions` config should be used instead.
- Deprecated the `rasterizeSvgThumbs` general config setting. It no longer has any effect.
- Deprecated `craft.app.config.general` in Twig. `app.config.craft.general` should be used instead.
- Deprecated the `{% expires %}` Twig tag in favor of `ResponseHeaders.cacheControl`. ([#21782](https://github.com/craftcms/cms/pull/21782))
- Deprecated `craft.app.userPermissions`. `craft.userPermissions` should be used instead.
- Deprecated `asset.setTransform()`. `asset.transform()` should be used instead. With the Yii adapter installed, `setTransform()` still works on assets returned by Assets fields and asset queries, but the transform only applies to the asset’s URL, not its width, height, or `getImg()` output. ([#20191](https://github.com/craftcms/cms/pull/20191))

### System
- Removed the bundled Composer executable. Package installation, updates, and removal now require Composer 2.2.0 or later in the server’s `PATH`, and are disabled when it’s unavailable.
- Craft no longer changes its behavior based on the `CRAFT_EPHEMERAL` environment variable. Temporary files now follow Laravel’s storage path, and automatic project config YAML writes and asset publishing no longer depend on it. `craft\helpers\App::isEphemeral()` is deprecated. Sites that set it on a read-only filesystem should turn off automatic project config YAML writes with `writeYamlAutomatically(false)`, and serve legacy resources that were published at build time. The `CRAFT_LICENSE_KEY` license key can now be set as an environment variable, not only a PHP constant. ([#20547](https://github.com/craftcms/cms/pull/20547))
- The database table prefix is now set with the `DB_PREFIX` environment variable. When `craftcms/yii2-adapter` is installed, Craft 5’s `CRAFT_DB_TABLE_PREFIX` and `DB_TABLE_PREFIX` environment variables are still applied, with a trailing underscore. ([#20192](https://github.com/craftcms/cms/pull/20192))
- Replaced `pixelandtonic/imagine` with `intervention/image` for image manipulation.
- Craft now supports Guzzle 8. ([#21381](https://github.com/craftcms/cms/discussions/21381), [#21444](https://github.com/craftcms/cms/pull/21444))
- Image assets now store color data sampled from their file when it’s uploaded, replaced, or indexed, including the image’s dominant color, a grid of the average colors of its regions, its main colors and how much of the image each covers, and how light its regions are. Control panel uploads sample it in the browser. ([#19740](https://github.com/craftcms/cms/pull/19740), [#19750](https://github.com/craftcms/cms/pull/19750), [#20103](https://github.com/craftcms/cms/pull/20103))
- Control panel resources are now provided by a `craftcms/cms-assets` package. ([#19162](https://github.com/craftcms/cms/pull/19162))
- Craft now supports Laravel Octane, on Swoole and RoadRunner. Requests served by the same worker no longer share state such as live preview drafts, control panel assets, translated element type names, view namespaces, or routes from the project config, and changes made by other workers or commands, such as to the project config, are picked up by the next request. ([#20641](https://github.com/craftcms/cms/pull/20641))
- Added the `craft:update-element-statuses` command. ([#9170](https://github.com/craftcms/cms/discussions/9170), [#21096](https://github.com/craftcms/cms/pull/21096))
- Entries’ `getStatus()` and the `craft:update-statuses` command now consider “now” to be the end of the current minute, as entry queries do. ([#21096](https://github.com/craftcms/cms/pull/21096))
- Deprecated the `staticStatuses` config setting. Laravel’s scheduler should be run instead. ([#21096](https://github.com/craftcms/cms/pull/21096))
- Deprecated the `craft:update-statuses` command, along with the `staticStatuses` config setting. ([#21096](https://github.com/craftcms/cms/pull/21096))
- Garbage collection now runs daily while Laravel’s scheduler is running, rather than randomly during requests. ([#21168](https://github.com/craftcms/cms/pull/21168))
- Two-factor authentication recovery codes are now encrypted at rest. ([#19252](https://github.com/craftcms/cms/pull/19252))
- When `preventUserEnumeration` is enabled, failed logins, password reset requests, and passkey login failures that don’t identify a user now take a random 1–2 seconds in total, regardless of whether an email was sent. ([#21594](https://github.com/craftcms/cms/discussions/21594), [#21628](https://github.com/craftcms/cms/pull/21628))
- Improved the performance of wildcard, exact, and excluded search terms on PostgreSQL. Craft now adds a trigram index to the search index when the `pg_trgm` extension is installed or can be installed, database backups include the extension, and database restores install it first. ([#21609](https://github.com/craftcms/cms/pull/21609))
- Fixed a bug where multi-instance fields’ search keywords were indexed per field rather than per instance, so searching by one instance’s handle could match other instances’ values. ([#13991](https://github.com/craftcms/cms/pull/13991))
- The Project Config utility’s “Discard changes” action and the config sync’s “Use the loaded project config” option now show an error when the project config YAML files can’t be written, rather than failing with a server error. ([#20547](https://github.com/craftcms/cms/pull/20547))
- Fixed a bug where aborting an update after a failed database backup left the system in maintenance mode. ([#20547](https://github.com/craftcms/cms/pull/20547))
- Fixed a bug where restoring an element cleared the search keywords of its Matrix fields and other fields with nested elements. ([#21471](https://github.com/craftcms/cms/pull/21471))
- Fixed a bug where PostgreSQL database restores could report success after a SQL error, leaving the database partly restored. ([#21907](https://github.com/craftcms/cms/pull/21907))
- Fixed a bug where UUID keys in project config YAML files weren’t sorted alphabetically. ([#12710](https://github.com/craftcms/cms/issues/12710))

### Extensibility
- Updated jQuery to 4. jQuery Migrate is loaded with it and restores the APIs jQuery 4 removed, logging a warning when they’re used. ([#21569](https://github.com/craftcms/cms/pull/21569))
- Added `CraftCms\Cms\Element\ElementStatuses` and `CraftCms\Cms\Element\Events\ElementStatusChanged`. ([#9394](https://github.com/craftcms/cms/discussions/9394), [#10858](https://github.com/craftcms/cms/discussions/10858), [#21096](https://github.com/craftcms/cms/pull/21096))
- Added the `craft-slide-picker-button` component, a button that shows a value as a small copy of a slide picker’s segments and opens a full-size `craft-slide-picker` in a popover, for slide pickers in dense rows. Its tooltip shows the value and is its label, so it’s named by the value, such as “3 columns”, and described by its `item-label`, such as “Recent Entries”. Its `slider-label` labels the slider in the popover. Its `value-unit`, such as `% width`, is shown and announced after the value. ([#20681](https://github.com/craftcms/cms/pull/20681))
- Added `CraftCms\Cms\Field\Field::tableAttributeAlignment()`, and element types’ table attributes can now set `align` to `end` to right-align their element index columns. ([#20782](https://github.com/craftcms/cms/pull/20782))

#### Plugins
- Added `CraftCms\Cms\Sitemap\SitemapSources`, `CraftCms\Cms\Sitemap\Contracts\SitemapSourceInterface`, `CraftCms\Cms\Sitemap\Contracts\ElementSitemapSourceInterface`, and `CraftCms\Cms\Sitemap\Sources\ElementSitemapSource` so plugins can register custom sitemap sources, with optional element criteria on Settings → Sitemaps.
- Added `CraftCms\Cms\Sitemap\Events\SitemapRendering` and `CraftCms\Cms\Sitemap\Events\SitemapUrlResolving` events for replacing a sitemap response or modifying and excluding individual URLs.
- Added `CraftCms\Cms\Element\Conditions\ElementCondition::$excludedRuleTypes` to hide specific rule types from the condition builder.
- Added `CraftCms\Cms\JsonLd\Events\SchemaGraphResolving`, for changing a page’s JSON-LD graph.
- Added `CraftCms\Cms\JsonLd\Vocabulary`, for checking schema.org types and their properties.
- Added `CraftCms\Cms\OpenGraph\Events\OpenGraphTagsRendering`, for changing a page’s Open Graph and X card tags.
- Added `CraftCms\Cms\PageMeta\Events\BreadcrumbsResolving`, for changing a page’s breadcrumb trail.
- Added `CraftCms\Cms\PageMeta\CallRecorders`, for page state that `{% cache %}` tags replay.
- Added `CraftCms\Cms\View\Events\PagePlaceholdersReplacing`.
- Added `CraftCms\Cms\Utility\Utility::contentMaxWidth()`, which utilities can override to cap their page’s content at the control panel’s readable width and center it, as the System Messages and Yii2 Loose Ends utilities now do.
- Added `CraftCms\Cms\Element\ElementLocks`. ([#21424](https://github.com/craftcms/cms/discussions/21424), [#21720](https://github.com/craftcms/cms/pull/21720))
- Added `CraftCms\Cms\Field\Assets::getUploadVolume()`. ([#21151](https://github.com/craftcms/cms/pull/21151))
- Any element type’s elements can be shown on the Compare screen, by linking to the `craft.cp.elements.compare` route. Each side gets a site menu when the element type is localized and a version menu when it supports drafts or revisions, listing only the sites and versions the user can view; with neither, it shows the element’s UI label. Each side can be edited when the user can save it. Two separate elements can be compared by linking to the `craft.cp.elements.compare-elements` route, and element indexes have a “Compare” action for them. ([#20384](https://github.com/craftcms/cms/pull/20384), [#20474](https://github.com/craftcms/cms/pull/20474))
- Added the `appearance` property to `craft-radio-group`, and `CraftCms\Cms\Cp\Components\RadioGroup::appearance()`. `buttons` and `button-group` draw its radios as separate or joined buttons, and `cards` and `card-group` as separate or joined cards, with each radio’s icon drawn large above its label. Added the `icon` slot to `craft-radio`, shown before its label. Options wrap when they don’t fit in one row, and a joined group comes apart as it wraps. `Choice` options and `CraftCms\Cms\Cp\Components\Radio` with a `thumbnail` use this automatically. A thumbnail can be inline `svg` markup colored with the `--c-illustration-*` tokens, so it follows the theme and its outlines turn blue when selected; `CraftCms\Cms\Cp\Cp::illustration()` inlines one from `resources/public`. ([#20233](https://github.com/craftcms/cms/pull/20233), [#20285](https://github.com/craftcms/cms/pull/20285))
- Plugins can add asset transform drivers with `CraftCms\Cms\Asset\AssetTransformers::extend()`, which volumes can then choose. Drivers implement `CraftCms\Cms\Asset\Contracts\AssetTransformDriver`, and their `extend()` callbacks receive the container and the config of the transformer being built. Several transformers can use the same driver with different settings. ([#20906](https://github.com/craftcms/cms/pull/20906))
- Added `CraftCms\Cms\Element\Contracts\ElementActionInterface::supportsQueue()`, which determines whether an element action can be performed on more than `CraftCms\Cms\Element\ElementActions::SYNC_LIMIT` elements from a queue job. `CraftCms\Cms\Element\Actions\ElementAction` returns `true` unless the action is a download. ([#20262](https://github.com/craftcms/cms/pull/20262))
- Added the `craft:ui-value-change` DOM event and `Cp.$ui.active()` for plugins to observe canonical values from Craft 6 UI-rendered fields. ([#19920](https://github.com/craftcms/cms/discussions/19920))
- Added `CraftCms\Cms\Ui\Controls\Control::valueScope()`, and `Cp.$ui.registerValueAcceptor()` and `Cp.$ui.registerValuePreview()`, which let UI controls limit which copied field values they take, and draw the previews of values copied from them. ([#20449](https://github.com/craftcms/cms/pull/20449))
- Links to control panel pages in plugins’ server-rendered HTML now open with Inertia. Pages that aren’t Inertia pages still load in full, after an Inertia request. Links to files or other responses that aren’t HTML need `download` or `data-inertia="false"`, on the link or an element around it, as Inertia can’t open them. ([#20118](https://github.com/craftcms/cms/pull/20118))
- Plugins shouldn’t define `extra.laravel.providers` in `composer.json`. ([#19263](https://github.com/craftcms/cms/pull/19263))
- Added support for defining standard plugin settings pages with the control panel UI system, via `CraftCms\Cms\Plugin\Plugin::settingsUi()`. ([#19439](https://github.com/craftcms/cms/pull/19439))
- Added support for plugins to register Laravel scheduled tasks that run via `php artisan schedule:run`.
- Added events that caches and CDN integrations can use to purge stale content. Events dispatched after commit aren’t dispatched at all for rolled-back changes.
  - `CraftCms\Cms\Asset\Events\AssetFileChanged` is dispatched after commit when an existing asset’s file is replaced, moved, deleted, or restored from the trash, with its previous volume and path. Its `urls()` method returns the URL the file was served from, or is served from again once restored.
  - `CraftCms\Cms\Image\Events\DeletingTransformedImage` has the transform file’s disk and the URL it was served from, and its `urls()` method returns that URL with and without its query string.
  - `CraftCms\Cms\Asset\Events\FolderRenamed` is dispatched after commit with the folder’s previous path, and its `prefixes()` method returns the URLs its files and their transforms were served under.
  - `CraftCms\Cms\Element\Events\ElementSlugAndUriUpdated` has the element’s previous URI and a `urls()` method.
- Plugins and applications can add tasks to `php artisan craft:up` with `CraftCms\Cms\Console\Commands\UpCommand::add()`, passing a label and an Artisan command name or a closure. Tasks run after Craft’s own, in the order they were added, and a failing task fails the command without stopping the tasks after it. Tasks’ output is shown below their task line, and closures can type-hint `Illuminate\Console\View\Components\Factory` to show warnings and other messages.
- Added support for custom publishing workflow stage types. ([#19667](https://github.com/craftcms/cms/pull/19667))
- Plugins can register their element types, field types, link types, widgets, utilities, GraphQL types, queries, mutations, and directives, and site template roots, via `CraftCms\Cms\Plugin\Plugin` properties such as `$elementTypes` and `$fieldTypes`, or with the `register()` methods of registries such as `CraftCms\Cms\Field\FieldTypes`. ([#19270](https://github.com/craftcms/cms/pull/19270), [#19307](https://github.com/craftcms/cms/pull/19307))
- Plugin settings are now persisted based on the settings model’s public properties, via `CraftCms\Cms\Plugin\PluginSettings::configData()`. Settings stored in private properties with getter and setter methods must be redeclared as public properties, or included by overriding `configData()`.
- Plugins’ control panel nav items can now be shown as groups, by calling `group(true)` on the item returned by `getCpNavItem()` and passing its items to `subnav()`. ([#19903](https://github.com/craftcms/cms/pull/19903))
- Added `CraftCms\Cms\Element\EmbeddedElementIndex`, for embedding an element index that lists elements matching fixed criteria, such as a customer’s orders, in a control panel UI screen without an owner element. Its elements can be exported, and selected for element actions and edited inline unless `readOnly()` is called. Its `uiNode()` returns a `CraftCms\Cms\Ui\Nodes\ElementIndex` node, and the custom fields of the element type’s field layouts are available as columns, sort options, and filters, or those of the saved field layouts passed to its `fieldLayouts()` method.
- Plugin bundles can now import the control panel’s components and composables from the `@craftcms/cp` import-map module, including `ElementIndexPage`, `ElementEditor`, `AdminTable`, and `useCraftTable`. ([#19912](https://github.com/craftcms/cms/issues/19912))
- Added `HtmlFragmentRenderer`, `MetadataDetails`, `ScreenPanel`, `ActivityTimeline`, `ElementActionMenu`, `openUiModal()`, and `useInertiaUiRenderer()` to the `@craftcms/cp` import-map module, for plugin pages that build their own screens. `ScreenPanel`’s default slot receives an `active` prop, which is true while its panel is open. ([#20570](https://github.com/craftcms/cms/pull/20570))
- Added `CraftCms\Cms\Element\Contracts\ElementInterface::supportsSourceBadgeCounts()`, `sourceSupportsBadgeCount()`, and `sourceBadgeCount()`, and the `defaultBadgeCount` source key, for element types whose sources can show a count of their elements.
- Added `CraftCms\Cms\Cp\Data\ActionItem::$badgeLabel`.
- Added the `max` property to `<craft-badge-indicator>`, which sets the largest count shown before it’s shortened to “99+”. Set it to `Infinity` to show the whole count.
- Added the `thumbSize` config option to `CraftCms\Cms\Cp\Html\ElementHtml::chipHtml()` and `elementChipHtml()`, which sizes a chip’s thumbnail independently of the chip (`sm`, `md`, `lg`, `xl`, or `2xl`), and a `medium` chip size (`ElementHtml::CHIP_SIZE_MEDIUM`). Chips without a `size` take the one that suits their thumbnail. ([#20083](https://github.com/craftcms/cms/discussions/20083), [#20124](https://github.com/craftcms/cms/pull/20124))
- Plugins can now make their element types available through the `elements_*` MCP tools.
- Added `CraftCms\Cms\Mcp\Configuration\ConfigurationTypeInterface` and `ConfigurationTypeRegistry`, for adding configuration types to the `configuration_*` MCP tools. ([#21228](https://github.com/craftcms/cms/pull/21228))
- `CraftCms\Cms\Mcp\Elements\BaseElementAdapter` now handles drafts for element types that support them. ([#21228](https://github.com/craftcms/cms/pull/21228))
- Added `CraftCms\Cms\Element\Queries\Attributes\ElementQueryParam`, which element query setters can use to describe their params. Described params are included in the `elements_*` MCP tools’ query criteria, and GraphQL argument classes can build arguments from them with `CraftCms\Cms\Gql\Arguments\Arguments::queryParamArguments()`. Element argument classes that override `CraftCms\Cms\Gql\Arguments\ElementArguments::elementType()` get arguments for their element type’s query params automatically, unless `CraftCms\Cms\Gql\Attributes\Gql` excludes them. ([#20209](https://github.com/craftcms/cms/pull/20209), [#20255](https://github.com/craftcms/cms/pull/20255))
- Added `CraftCms\Cms\Element\Attributes\ElementProperty`, which element properties, setters, and getters can use to describe the values they accept and return. The `elements_*` MCP tools’ create and update attributes, GraphQL mutation arguments, and GraphQL element interface fields are built from them, and element mutation argument classes that override `CraftCms\Cms\Gql\Arguments\ElementMutationArguments::elementType()` get arguments for their element type’s writable properties automatically, unless `CraftCms\Cms\Gql\Attributes\Gql` excludes them. ([#20216](https://github.com/craftcms/cms/pull/20216), [#20218](https://github.com/craftcms/cms/pull/20218), [#20255](https://github.com/craftcms/cms/pull/20255))
- Added `CraftCms\Cms\Gql\Attributes\Gql`, which controls how GraphQL exposes element query params and element properties. Params become query arguments, readable properties become element interface fields, and writable properties become mutation arguments, with no list to update, unless `#[Gql(exclude: true)]` keeps them out. A gate closure decides which element types and schemas get each one. Element interface classes that override `CraftCms\Cms\Gql\Interfaces\Element::elementType()` get fields for their element type’s readable properties automatically. ([#20255](https://github.com/craftcms/cms/pull/20255))
- Element types whose `hasRevisions()` method returns `true` now get revisions when they’re saved, like entries. They can override `CraftCms\Cms\Element\Concerns\Revisionable::initialRevisionCreatorId()` to choose who an element’s first revision is credited to. ([#20577](https://github.com/craftcms/cms/pull/20577))
- Added `CraftCms\Cms\Element\Contracts\ElementInterface::supportsRevisions()` and `hasStructures()`, and `CraftCms\Cms\Element\Enums\ElementCapability`. Element properties and query params can require a capability with `requires:`, so GraphQL and the `elements_*` MCP tools only expose them for element types that have drafts, revisions, or structures. Both return `false` by default, like `hasDrafts()`, so element types that support revisions or structures should override them. ([#20254](https://github.com/craftcms/cms/pull/20254), [#20255](https://github.com/craftcms/cms/pull/20255))
- Added `CraftCms\Cms\Element\Queries\Attributes\ElementQueryParam::forElementType()`. `CraftCms\Cms\Element\Attributes\ElementProperty::readable()` now leaves out properties that require a capability the element type lacks. ([#20254](https://github.com/craftcms/cms/pull/20254))
- GraphQL element argument classes no longer have `getDraftArguments()`, `getRevisionArguments()`, or `getStatusArguments()` methods. Draft, revision, status, and structure arguments now depend on the element type that `elementType()` returns and on the schema. Legacy argument classes that extend `craft\gql\base\ElementArguments` or `craft\gql\base\StructureElementArguments` keep their Craft 5 behavior. ([#20255](https://github.com/craftcms/cms/pull/20255))
- Added `CraftCms\Cms\Mcp\Attributes\Mcp`, which controls whether the `elements_*` MCP tools accept an element property when creating or updating elements, and adds guidance to the description of an element property or query param. Writable properties that an element type declares are accepted automatically. ([#20255](https://github.com/craftcms/cms/pull/20255))
- Plugins can offer Passport scopes for personal access tokens on the Tokens screen by registering a `CraftCms\Cms\Auth\PersonalAccessTokens\ScopeGroup` with `CraftCms\Cms\Auth\PersonalAccessTokens\PersonalAccessTokens::registerScopeGroup()`. Registered scopes are added to `Passport::tokensCan()`.
- Plugins can offer their APIs to OAuth clients, with discovery metadata, dynamic client registration, and access levels that users choose when they authorize a client, by registering a `CraftCms\Cms\Auth\OAuthServer\OAuthResource` with `CraftCms\Cms\Auth\OAuthServer\OAuthResources`. ([#20231](https://github.com/craftcms/cms/pull/20231))
- GraphQL schema components can support requests made with access tokens via an `authenticated` key on their config, set to `true` or a closure that’s passed the user and returns whether the component is available to them. ([#20231](https://github.com/craftcms/cms/pull/20231))
- Action menu items added via `craft\base\Element::EVENT_DEFINE_ACTION_MENU_ITEMS`, or by plugin element types’ `safeActionMenuItems()` and `destructiveActionMenuItems()` overrides, are only shown in the Inertia element editor and element chips if they define a `url` or `action`. ([#19783](https://github.com/craftcms/cms/pull/19783))
- Plugins can no longer register custom Craft filesystem types. Filesystem types registered through `craft\base\Fs` remain supported for legacy plugins via the Yii adapter. ([#19650](https://github.com/craftcms/cms/pull/19650))
- The `list-flip`, `list-tree-flip`, `share-flip`, `sidebar-nav-flip`, and `sidebar-nav-flip-light` icons are now drawn by mirroring the `list`, `list-tree`, `share`, `sidebar-nav`, and `sidebar-nav-light` icons, so paths to them, such as the deprecated `@appicons/listrtl.svg` alias, no longer point to a file. They still show when referenced by name. ([#20520](https://github.com/craftcms/cms/pull/20520))
- `Garnish.uiLayerManager.registerShortcut()` now accepts `description` and `group` keys on its shortcut definition, which list the shortcut in the command palette’s “Keyboard shortcuts” view. ([#20263](https://github.com/craftcms/cms/pull/20263))
- Element type indexes shown with `CraftCms\Cms\Http\Controllers\Elements\ElementTypeIndexController` can open their “New” button’s route in a new tab, with an external link icon, by setting the `newElementExternal` route default to `true`, for elements that are created outside the control panel. ([#20735](https://github.com/craftcms/cms/pull/20735))
- Added the `assertCpMessage()`, `assertNoCpMessages()`, and `cpMessages()` `Illuminate\Testing\TestResponse` macros, for testing the control panel messages a response delivers. ([#21161](https://github.com/craftcms/cms/pull/21161))

##### Added
- Added `CraftCms\Cms\Cache\CacheDependencyCollector` for collecting cache dependencies and `CraftCms\Cms\Cache\CacheInvalidator` for invalidating caches by tag. Custom tags, such as `my-plugin:nav`, added inside `{% cache %}` blocks are added again on cache hits. Craft doesn’t send tags itself; cache integrations such as `craftcms/http-cache` do. ([#21032](https://github.com/craftcms/cms/pull/21032))
- Added `CraftCms\Cms\Cache\Events\CacheTagsInvalidated`. ([#21032](https://github.com/craftcms/cms/pull/21032))
- Added `CraftCms\Cms\Http\ResponseCacheability`, for reading the response’s cache tags and expiry date and checking whether a shared cache may store it. ([#21032](https://github.com/craftcms/cms/pull/21032))
- Added `CraftCms\Cms\Http\Middleware\PreventResponseCachingByDefault`. ([#21841](https://github.com/craftcms/cms/pull/21841))
- Added `CraftCms\Cms\Http\Middleware\CollectCacheDependencies`. ([#21032](https://github.com/craftcms/cms/pull/21032))
- The base `CraftCms\Cms\Plugin\Plugin` class is now a [Laravel ServiceProvider](https://laravel.com/docs/12.x/providers) which provides a new way to register components for your plugins.

##### Deprecations
- Deprecated `craft\base\Batchable`. `CraftCms\Cms\Queue\Contracts\Batchable` should be used instead. ([#21164](https://github.com/craftcms/cms/pull/21164))
- Deprecated `craft\base\PluginInterface`. `CraftCms\Cms\Plugin\Contracts\PluginInterface` should be used instead.
- Deprecated `craft\base\PluginTrait`.
- Deprecated `craft\base\PluginTrait::$schemaVersion`, `CraftCms\Cms\Plugin\Plugin::$schemaVersion`, and `CraftCms\Cms\Plugin\Contracts\PluginInterface::$schemaVersion`. Craft detects plugins’ pending migrations from their migration files. ([#21739](https://github.com/craftcms/cms/pull/21739))
- Deprecated `craft\base\Plugin`. `CraftCms\Cms\Plugin\Plugin` should be used instead.
- Deprecated `craft\base\Plugin::getVersion()` and `setVersion()`. The `$version` property should be used instead, since Craft 6 plugins don’t have these methods. ([#19850](https://github.com/craftcms/cms/pull/19850))
- Deprecated `craft\errors\InvalidLicenseKeyException`. `CraftCms\Cms\Plugin\Exceptions\InvalidLicenseKeyException` should be used instead.
- Deprecated `craft\errors\InvalidPluginException`. `CraftCms\Cms\Plugin\Exceptions\InvalidPluginException` should be used instead.
- Deprecated `craft\errors\InvalidSubpathException`. `CraftCms\Cms\Filesystem\Exceptions\InvalidSubpathException` should be used instead.
- Deprecated `craft\services\Plugins`. `CraftCms\Cms\Plugin\Plugins` should be used instead.

##### Controllers
- Removed `craft\controllers\PluginsController`. Use `CraftCms\Cms\Http\Controllers\PluginsController` instead.

##### Commands
- Removed `craft\console\controllers\PluginController` in favor of:
  - `CraftCms\Cms\Plugin\Commands\DisableCommand` -> `php craft plugin:disable`
  - `CraftCms\Cms\Plugin\Commands\EnableCommand` -> `php craft plugin:enable`
  - `CraftCms\Cms\Plugin\Commands\InstallCommand` -> `php craft plugin:install`
  - `CraftCms\Cms\Plugin\Commands\UninstallCommand` -> `php craft plugin:uninstall`
  - `CraftCms\Cms\Plugin\Commands\ListCommand` -> `php craft plugin:list`

##### Events
- Deprecated `craft\events\PluginEvent` in favor of the following new events:
  - `craft\base\Plugin::EVENT_BEFORE_SAVE_SETTINGS` => `CraftCms\Cms\Component\Events\ComponentEvent`
  - `craft\base\Plugin::EVENT_AFTER_SAVE_SETTINGS` => `CraftCms\Cms\Component\Events\ComponentEvent`
  - `craft\services\Plugins::EVENT_BEFORE_DISABLE_PLUGIN` => `CraftCms\Cms\Plugin\Events\PluginDisabling`;
  - `craft\services\Plugins::EVENT_BEFORE_ENABLE_PLUGIN` => `CraftCms\Cms\Plugin\Events\PluginEnabling`;
  - `craft\services\Plugins::EVENT_BEFORE_INSTALL_PLUGIN` => `CraftCms\Cms\Plugin\Events\PluginInstalling`;
  - `craft\services\Plugins::EVENT_BEFORE_LOAD_PLUGINS` => `CraftCms\Cms\Plugin\Events\PluginsLoading`;
  - `craft\services\Plugins::EVENT_BEFORE_SAVE_PLUGIN_SETTINGS` => `CraftCms\Cms\Plugin\Events\SavingPluginSettings`;
  - `craft\services\Plugins::EVENT_BEFORE_UNINSTALL_PLUGIN` => `CraftCms\Cms\Plugin\Events\PluginUninstalling`;
  - `craft\services\Plugins::EVENT_AFTER_DISABLE_PLUGIN` => `CraftCms\Cms\Plugin\Events\PluginDisabled`;
  - `craft\services\Plugins::EVENT_AFTER_ENABLE_PLUGIN` => `CraftCms\Cms\Plugin\Events\PluginEnabled`;
  - `craft\services\Plugins::EVENT_AFTER_INSTALL_PLUGIN` => `CraftCms\Cms\Plugin\Events\PluginInstalled`;
  - `craft\services\Plugins::EVENT_AFTER_LOAD_PLUGINS` => `app()->booted(fn() => …)`;
  - `craft\services\Plugins::EVENT_AFTER_SAVE_PLUGIN_SETTINGS` => `CraftCms\Cms\Plugin\Events\PluginSettingsSaved`;
  - `craft\services\Plugins::EVENT_AFTER_UNINSTALL_PLUGIN` => `CraftCms\Cms\Plugin\Events\PluginUninstalled`;

#### Field Layouts & Forms
- Added `CraftCms\Cms\FieldLayout\FieldLayoutComponent::settingsUi()`.
- Added `CraftCms\Cms\FieldLayout\FieldLayoutComponent::settingsNodes()`.
- Added `CraftCms\Cms\FieldLayout\FieldLayoutComponent::conditionalSettingsNodes()`.
- Added `CraftCms\Cms\Ui\Nodes\Action`.
- Added `CraftCms\Cms\Ui\Nodes\Field::actions()`.
- Added `CraftCms\Cms\Ui\Controls\Checkbox`.
- Added `CraftCms\Cms\Ui\Controls\FieldSelect`.
- Added `CraftCms\Cms\Ui\Controls\ConditionBuilder::fieldLayouts()`.
- Added `CraftCms\Cms\Ui\Nodes\Outlet`, a place in a form that content rendered elsewhere can move to. ([#20658](https://github.com/craftcms/cms/pull/20658))
- Added `CraftCms\Cms\Ui\Controls\FieldLayoutDesigner::cardViewDesignerOutlet()`, which moves a field layout designer’s card view designer into an `Outlet`, so a form can show it in a tab of its own. ([#20658](https://github.com/craftcms/cms/pull/20658))
- Added `CraftCms\Cms\Ui\Controls\Choice::autocomplete()`, which sets a select’s `autocomplete` attribute. ([#20407](https://github.com/craftcms/cms/pull/20407))
- Added `CraftCms\Cms\Cp\Components\Field::actions()`.
- Added `CraftCms\Cms\FieldLayout\Events\FieldLayoutElementControlResolving`, which is fired when a field layout field has no UI control of its own, so a listener can provide one. ([#20508](https://github.com/craftcms/cms/pull/20508))
- Added `CraftCms\Cms\Cp\Components\ElementSelect` and `CraftCms\Cms\Cp\Components\SelectRich`, available as the `element-select` and `select-rich` `ui()` components. ([#20275](https://github.com/craftcms/cms/pull/20275))
- Added `CraftCms\Cms\Field\BaseRelationField::elementSelectHtml()`, which renders relation fields’ editable inputs. ([#20275](https://github.com/craftcms/cms/pull/20275))
- The `_includes/forms.twig` macros and the `_includes/forms/*.twig` templates are now provided by `craftcms/yii2-adapter`. Core templates render form controls with `ui()` components instead. ([#20275](https://github.com/craftcms/cms/pull/20275))
- Relation fields’ `$inputTemplate` and `$settingsTemplate` properties are now only supported by relation fields that extend `craft\fields\BaseRelationField` through the Yii adapter. Other relation fields should override `elementSelectHtml()` instead. ([#20275](https://github.com/craftcms/cms/pull/20275))
- Field layout elements that implement Craft 5’s `inputHtml()` or `formHtml()` rather than `uiControl()` or `uiNode()` are still shown in element edit screens when the Yii adapter is installed. ([#20508](https://github.com/craftcms/cms/pull/20508))
- Added `CraftCms\Cms\Cp\FormFields::fieldSelectHtml()`.
- Added the `actions` slot to `<craft-field>`.
- Added the `swatch-only` property to `<craft-select-color>`, which shows the selected color’s swatch alone, on a field drawn like a plain button.
- Added the `<craft-checkbox-select>` web component, which replaces checkbox selects and sortable checkbox selects. It has an “All” option, independent `sortable` and `presentation="add-menu"` options, and an `options` property along with `addOption()`, `updateOption()`, and `removeOption()` methods for changing its options at runtime. ([#20036](https://github.com/craftcms/cms/pull/20036))
- Added the `presentation` option to the `forms.checkboxSelect` and `forms.checkboxSelectField` macros and `Craft.ui.createCheckboxSelect()`. Set it to `checkboxes` to make a sortable checkbox select list every option rather than an “Add item” menu. ([#20036](https://github.com/craftcms/cms/pull/20036))
- While a checkbox select's “All” option is checked, its other options are now left checked but unnamed, rather than disabled. ([#20036](https://github.com/craftcms/cms/pull/20036))
- The `storageKey` checkbox select option no longer has any effect. The order of a sortable checkbox select's options is posted with its value. ([#20036](https://github.com/craftcms/cms/pull/20036))
- Added `CraftCms\Cms\FieldLayout\FieldLayout::$thumbSources` and `thumbSources()`, and the `thumbSources` field layout config key, which replaces `thumbFieldKey`. ([#20156](https://github.com/craftcms/cms/discussions/20156), [#20181](https://github.com/craftcms/cms/pull/20181))
- Added `CraftCms\Cms\Element\Data\Thumb`, `CraftCms\Cms\Element\Contracts\ElementInterface::getThumb()`, `CraftCms\Cms\FieldLayout\FieldLayout::getThumbForElement()`, `CraftCms\Cms\FieldLayout\LayoutElements\BaseField::thumb()`, `CraftCms\Cms\Field\BaseRelationField::getThumb()`, and `CraftCms\Cms\Asset\Elements\Asset::canCoverCard()`. Element types with their own thumbnails can override the protected `thumb()` method, and native layout fields can override `thumb()`, so their thumbnails are known without being rendered. ([#20181](https://github.com/craftcms/cms/pull/20181))
- Deprecated `CraftCms\Cms\FieldLayout\FieldLayout::$thumbFieldKey`. `$thumbSources` should be used instead. ([#20156](https://github.com/craftcms/cms/discussions/20156), [#20181](https://github.com/craftcms/cms/pull/20181))
- Deprecated the `labelExtra` field config option. `actions` should be used instead.
- Removed `craft\base\FieldLayoutComponent::getSettingsHtml()`, `settingsHtml()`, and `conditionalSettingsHtml()`.

##### Added
- Added `CraftCms\Cms\FieldLayout\FieldLayoutServiceProvider`.
- Added `CraftCms\Cms\FieldLayout\Concerns\HasFieldLayout` trait.

##### Deprecations
- Deprecated `craft\models\FieldLayout`. `CraftCms\Cms\FieldLayout\FieldLayout` should be used instead.
- Deprecated `craft\models\FieldLayoutTab`. `CraftCms\Cms\FieldLayout\FieldLayoutTab` should be used instead.
- Deprecated `craft\base\FieldLayoutComponent`. `CraftCms\Cms\FieldLayout\FieldLayoutComponent` should be used instead.
- Deprecated `craft\base\FieldLayoutElement`. `CraftCms\Cms\FieldLayout\FieldLayoutElement` should be used instead.
- Deprecated `craft\base\FieldLayoutProviderInterface`. `CraftCms\Cms\FieldLayout\Contracts\FieldLayoutProviderInterface` should be used instead.
- Deprecated `craft\records\FieldLayout`. `CraftCms\Cms\FieldLayout\Models\FieldLayout` should be used instead.
- Deprecated `craft\fieldlayoutelements\BaseField`. `CraftCms\Cms\FieldLayout\LayoutElements\BaseField` should be used instead.
- Deprecated `craft\fieldlayoutelements\BaseNativeField`. `CraftCms\Cms\FieldLayout\LayoutElements\BaseNativeField` should be used instead.
- Deprecated `craft\fieldlayoutelements\BaseUiElement`. `CraftCms\Cms\FieldLayout\LayoutElements\BaseUiElement` should be used instead.
- Deprecated `craft\fieldlayoutelements\CustomField`. `CraftCms\Cms\FieldLayout\LayoutElements\CustomField` should be used instead.
- Deprecated `craft\fieldlayoutelements\Heading`. `CraftCms\Cms\FieldLayout\LayoutElements\Heading` should be used instead.
- Deprecated `craft\fieldlayoutelements\HorizontalRule`. `CraftCms\Cms\FieldLayout\LayoutElements\HorizontalRule` should be used instead.
- Deprecated `craft\fieldlayoutelements\Html`. `CraftCms\Cms\FieldLayout\LayoutElements\Html` should be used instead.
- Deprecated `craft\fieldlayoutelements\LineBreak`. `CraftCms\Cms\FieldLayout\LayoutElements\LineBreak` should be used instead.
- Deprecated `craft\fieldlayoutelements\Markdown`. `CraftCms\Cms\FieldLayout\LayoutElements\Markdown` should be used instead.
- Deprecated `craft\fieldlayoutelements\Template`. `CraftCms\Cms\FieldLayout\LayoutElements\Template` should be used instead.
- Deprecated `craft\fieldlayoutelements\TextField`. `CraftCms\Cms\FieldLayout\LayoutElements\TextField` should be used instead.
- Deprecated `craft\fieldlayoutelements\TextareaField`. `CraftCms\Cms\FieldLayout\LayoutElements\TextareaField` should be used instead.
- Deprecated `craft\fieldlayoutelements\Tip`. `CraftCms\Cms\FieldLayout\LayoutElements\Tip` should be used instead.
- Deprecated `craft\fieldlayoutelements\TitleField`. `CraftCms\Cms\FieldLayout\LayoutElements\TitleField` should be used instead.
- Deprecated `craft\fieldlayoutelements\FullNameField`. `CraftCms\Cms\FieldLayout\LayoutElements\FullNameField` should be used instead.
- Deprecated `craft\fieldlayoutelements\addresses\AddressField`. `CraftCms\Cms\FieldLayout\LayoutElements\Addresses\AddressField` should be used instead.
- Deprecated `craft\fieldlayoutelements\addresses\CountryCodeField`. `CraftCms\Cms\FieldLayout\LayoutElements\Addresses\CountryCodeField` should be used instead.
- Deprecated `craft\fieldlayoutelements\addresses\LabelField`. `CraftCms\Cms\FieldLayout\LayoutElements\Addresses\LabelField` should be used instead.
- Deprecated `craft\fieldlayoutelements\addresses\LatLongField`. `CraftCms\Cms\FieldLayout\LayoutElements\Addresses\LatLongField` should be used instead.
- Deprecated `craft\fieldlayoutelements\addresses\OrganizationField`. `CraftCms\Cms\FieldLayout\LayoutElements\Addresses\OrganizationField` should be used instead.
- Deprecated `craft\fieldlayoutelements\addresses\OrganizationTaxIdField`. `CraftCms\Cms\FieldLayout\LayoutElements\Addresses\OrganizationTaxIdField` should be used instead.
- Deprecated `craft\fieldlayoutelements\assets\AssetTitleField`. `CraftCms\Cms\FieldLayout\LayoutElements\Assets\AssetTitleField` should be used instead.
- Deprecated `craft\fieldlayoutelements\assets\AltField`. `CraftCms\Cms\FieldLayout\LayoutElements\Assets\AltField` should be used instead.
- Deprecated `craft\fieldlayoutelements\entries\EntryTitleField`. `CraftCms\Cms\FieldLayout\LayoutElements\Entries\EntryTitleField` should be used instead.
- Deprecated `craft\fieldlayoutelements\users\UsernameField`. `CraftCms\Cms\FieldLayout\LayoutElements\Users\UsernameField` should be used instead.
- Deprecated `craft\fieldlayoutelements\users\FullNameField`. `CraftCms\Cms\FieldLayout\LayoutElements\Users\FullNameField` should be used instead.
- Deprecated `craft\fieldlayoutelements\users\EmailField`. `CraftCms\Cms\FieldLayout\LayoutElements\Users\EmailField` should be used instead.
- Deprecated `craft\fieldlayoutelements\users\AffiliatedSiteField`. `CraftCms\Cms\FieldLayout\LayoutElements\Users\AffiliatedSiteField` should be used instead.
- Deprecated `craft\fieldlayoutelements\users\PhotoField`. `CraftCms\Cms\FieldLayout\LayoutElements\Users\PhotoField` should be used instead.
- Deprecated `craft\events\CreateFieldLayoutFormEvent`. `CraftCms\Cms\FieldLayout\Events\FieldLayoutUiResolving` should be used instead.
- `craft\models\FieldLayoutForm` and `craft\models\FieldLayoutFormTab` are now provided by the Yii adapter. Field layouts now render through the renderer-neutral control panel UI system.
- Deprecated `craft\events\DefineFieldLayoutCustomFieldsEvent`. `CraftCms\Cms\FieldLayout\Events\FieldLayoutCustomFieldsResolving` should be used instead.
- Deprecated `craft\events\DefineFieldLayoutElementsEvent`. `CraftCms\Cms\FieldLayout\Events\FieldLayoutUIElementsResolving` should be used instead.
- Deprecated `craft\events\DefineFieldLayoutFieldsEvent`. `CraftCms\Cms\FieldLayout\NativeFields` should be used instead.
- Deprecated `craft\events\DefineShowFieldLayoutComponentInFormEvent`. `CraftCms\Cms\FieldLayout\Events\FieldLayoutComponentShowInFormResolving` should be used instead.
- Deprecated `craft\events\DefineFieldActionsEvent`. `CraftCms\Cms\FieldLayout\Events\FieldLayoutComponentActionMenuItemsResolving` should be used instead.

#### Helpers
- Added `CraftCms\Cms\Support\Arr`.
- Added `CraftCms\Cms\Support\DateTimeHelper`.
- Added `CraftCms\Cms\Support\File`.
- Added `CraftCms\Cms\Support\Facades\Path`.
- Added `CraftCms\Cms\Support\Facades\Markdown`.
- Added `CraftCms\Cms\Support\Path`.
- Added `CraftCms\Cms\Support\Str`.
- Added `CraftCms\Cms\Support\Url`.
- Added `CraftCms\Cms\action_url()`, `CraftCms\Cms\cp_url()`, and `CraftCms\Cms\site_url()` helper functions.
- Added `CraftCms\Cms\Support\HtmlSanitizer\HtmlSanitizerManager::config()`, which returns the `Symfony\Component\HtmlSanitizer\HtmlSanitizerConfig` for a sanitizer defined as an array, so it can be extended. ([#20328](https://github.com/craftcms/cms/pull/20328))
- `craft\services\Elements::stopCollectingCacheInfo()` no longer sets the returned duration to the `cacheDuration` config setting if a duration wasn’t explicitly declared. ([#16796](https://github.com/craftcms/cms/pull/16796))
- Deprecated `craft\helpers\ArrayHelper`. `CraftCms\Cms\Support\Arr` should be used instead.
- Deprecated `craft\helpers\ConfigHelper`. `CraftCms\Cms\Support\Config` should be used instead.
- Deprecated `craft\helpers\DateTimeHelper`. `CraftCms\Cms\Support\DateTimeHelper` should be used instead.
- Deprecated `craft\helpers\Diff`. `CraftCms\Cms\Support\Diff` should be used instead.
- Deprecated `craft\helpers\ElementHelper`. `CraftCms\Cms\Element\ElementHelper` should be used for core element helper APIs, `CraftCms\Cms\Element\ElementSources` for source lookup, `CraftCms\Cms\Element\ElementAttributeRenderer` for attribute rendering, `CraftCms\Cms\Element\Drafts` for provisional draft helpers, `CraftCms\Cms\Field\Enums\TranslationMethod` for translation helpers, and `Illuminate\Support\Facades\Context` with `CraftCms\Cms\Element\Drafts::CONTEXT_PREVIEW_USER_ID` for preview-user context.
- Deprecated `craft\helpers\Html`. `CraftCms\Cms\Support\Html` should be used instead.
- Deprecated `craft\helpers\HtmlPurifier`. `CraftCms\Cms\Support\Facades\HtmlSanitizers` should be used for HTML sanitization, and `CraftCms\Cms\Support\Str` should be used for UTF-8 cleanup instead.
- Deprecated `craft\helpers\HtmlPurifier::process()`. `CraftCms\Cms\Support\Facades\HtmlSanitizers::sanitize()` should be used instead.
- Deprecated `craft\helpers\HtmlPurifier::cleanUtf8()`.
- Deprecated `craft\helpers\HtmlPurifier::convertToUtf8()`. `CraftCms\Cms\Support\Str::convertToUtf8()` should be used instead.
- Deprecated `craft\helpers\HtmlPurifier::configure()`. `CraftCms\Cms\Support\Facades\HtmlSanitizers::defaults()` or a custom sanitizer registration should be used instead.
- Deprecated `config/craft/htmlpurifier/*.json` sanitizer config files. Sanitizers should be registered as Symfony-style array config files in `config/craft/sanitizers/`, or on `CraftCms\Cms\Support\Facades\HtmlSanitizers` instead.
- Deprecated `craft\services\Path`. `CraftCms\Cms\Support\Path` should be used instead.
- Deprecated `craft\helpers\Session`. `Illuminate\Support\Facades\Session` should be used instead.
- Deprecated `craft\helpers\Sequence`. `CraftCms\Cms\Support\Sequence` should be used instead.
- Deprecated `craft\helpers\StringHelper`. `CraftCms\Cms\Support\Str` should be used instead.
- `CraftCms\Cms\Support\Str::random()` returns uppercase and lowercase letters and digits by default, unlike `craft\helpers\StringHelper::randomString()`, which returns lowercase letters. Pass `extendedChars: false` to `Str::random()` for lowercase letters only. ([#20865](https://github.com/craftcms/cms/pull/20865))
- Deprecated `Craft::$app->getConfig()->getGeneral()`. `CraftCms\Cms\Config\GeneralConfig` should be used instead. This can be used through dependency injection or through `app(CraftCms\Cms\Config\GeneralConfig::class)`.
- Deprecated `craft\helpers\App::env()`, `CraftCms\Cms\Support\Env::get()` should be used instead.
- Deprecated `craft\markdown\Markdown`, `craft\markdown\GithubMarkdown`, `craft\markdown\MarkdownExtra`, and `craft\markdown\PreEncodedMarkdown`. `CraftCms\Cms\Support\Facades\Markdown` should be used instead.
- Deprecated `craft\helpers\DateRange`. `CraftCms\Cms\Shared\Enums\DateRangeType` and `CraftCms\Cms\Shared\Enums\DateRangePeriod` should be used instead.
- Deprecated `craft\helpers\Cp`. One of the following classes should be used instead:
  - `CraftCms\Cms\Cp\Alerts`
  - `CraftCms\Cms\Cp\FormFields`
  - `CraftCms\Cms\Cp\Html\ContentHtml`
  - `CraftCms\Cms\Cp\Html\ElementHtml`
  - `CraftCms\Cms\Cp\Html\MenuHtml`
  - `CraftCms\Cms\Cp\Html\PreviewHtml`
  - `CraftCms\Cms\Cp\Html\StatusHtml`
  - `CraftCms\Cms\Cp\Icons`
  - `CraftCms\Cms\Cp\RequestedSite`
- Deprecated `craft\helpers\Json`. `CraftCms\Cms\Support\Json` should be used instead.
- Deprecated `craft\enums\Color`. `CraftCms\Cms\Shared\Enums\Color` should be used instead.
- Deprecated `craft\enums\AttributeStatus`. `CraftCms\Cms\Element\Enums\AttributeStatus` should be used instead.
- Deprecated `craft\enums\CmsEdition`. `CraftCms\Cms\Edition` should be used instead.
- Deprecated `craft\enums\ElementIndexViewMode`. `CraftCms\Cms\Element\Enums\ElementIndexViewMode` should be used instead.
- Deprecated `craft\enums\LicenseKeyStatus`. `CraftCms\Cms\Shared\Enums\LicenseKeyStatus` should be used instead.
- Deprecated `craft\enums\MenuItemType`. `CraftCms\Cms\Element\Enums\MenuItemType` should be used instead.
- Deprecated `craft\enums\PropagationMethod`. `CraftCms\Cms\Element\Enums\PropagationMethod` should be used instead.
- Deprecated `craft\enums\TimePeriod`. `CraftCms\Cms\Shared\Enums\TimePeriod` should be used instead.
- Deprecated `craft\services\Gc`. `CraftCms\Cms\GarbageCollection\GarbageCollection` should be used instead.
- Deprecated `craft\nameparsing\CustomLanguage`. `CraftCms\Cms\Shared\Nameparser\CustomLanguage` should be used instead.
- Deprecated `craft\helpers\App`. The following classes/methods should be used instead:
  - #### General helpers
  - `App:devMode()` -> `app()->hasDebugModeEnabled()`
  - `App:parseBooleanEnv()` --> `\CraftCms\Cms\Support\Env::parseBoolean()`
  - `App:normalizeValue()` --> `\CraftCms\Cms\normalizeValue()`
  - `App:maxPowerCaptain()` --> `\CraftCms\Cms\maxPowerCaptain()`
  - `App:silence()` --> `\CraftCms\Cms\silence()`
  - `App:backtrace()` --> `\CraftCms\Cms\backtraceAsString()`
  - #### Env
  - `App:env()` --> `\CraftCms\Cms\Support\Env::get()`
  - `App:parseEnv()` --> `\CraftCms\Cms\Support\Env::parse()`
  - #### PHP
  - `App:phpVersion()` --> `\CraftCms\Cms\Support\PHP::version()`
  - `App:extensionVersion()` --> `\CraftCms\Cms\Support\PHP::extensionVersion()`
  - `App:phpConfigValueAsBool()` --> `\CraftCms\Cms\Support\PHP::configValueAsBool()`
  - `App:phpConfigValueInBytes()` --> `\CraftCms\Cms\Support\PHP::configValueInBytes()`
  - `App:phpSizeToBytes()` --> `\CraftCms\Cms\Support\PHP::sizeToBytes()`
  - `App:phpConfigValueAsPaths()` --> `\CraftCms\Cms\Support\PHP::configValueAsPaths()`
  - `App:normalizePhpPaths()` --> `\CraftCms\Cms\Support\PHP::normalizePaths()`
  - `App:isPathAllowed()` --> `\CraftCms\Cms\Support\PHP::isPathAllowed()`
  - `App:phpExecutable()` --> `\CraftCms\Cms\Support\PHP::executable()`
  - `App:testIniSet()` --> `\CraftCms\Cms\Support\PHP::testIniSet()`
  - `App:checkForValidIconv()` --> `\CraftCms\Cms\Support\PHP::checkForValidIconv()`
  - `App:supportsIdn()` --> `\CraftCms\Cms\Support\PHP::supportsIdn()`
  - #### License
  - `App:licenseKey()` --> `app(\CraftCms\Cms\License\License::class)->key()`
  - `App:licensingIssues()` --> `app(\CraftCms\Cms\License\License::class)->issues()`
  - `App:licenseShunCookieName()` --> `app(\CraftCms\Cms\License\License::class)->shunCookieName()`
  - `App:licensingIssuesHash()` --> `app(\CraftCms\Cms\License\License::class)->issuesHash()`
  - #### Terminal commands
  - `App:isDdev()` --> `app(\CraftCms\Cms\Console\TerminalCommands::class)->environment() === 'ddev'`
  - `App:craftCommand()` --> `app(\CraftCms\Cms\Console\TerminalCommands::class)->craft()`
  - `App:composerCommand()` --> `app(\CraftCms\Cms\Console\TerminalCommands::class)->composer()`
  -
- Deprecated `Craft::createGuzzleClient()`. `Illuminate\Support\Facades\Http::create()` should be used instead.
- Deprecated `craft\helpers\FileHelper`. `CraftCms\Cms\Support\File` should be used instead.
- Deprecated `craft\helpers\UrlHelper`. `CraftCms\Cms\Support\Url` should be used instead.
- Removed `craft\services\Composer`. `CraftCms\Cms\Support\Composer` should be used instead.
- Removed `craft\services\Api`. `CraftCms\Cms\Support\Api` should be used instead.
- Removed `craft\helpers\Api`. `CraftCms\Cms\Support\Api` should be used instead.

#### Deprecator
- Added `CraftCms\Cms\Support\Facades\Deprecator`.
- Added `CraftCms\Cms\Deprecator\Commands\ClearDeprecationsCommand`.
- Removed `craft\console\controllers\ClearDeprecationsController.php`.
- Deprecated `craft\services\Deprecator`. `CraftCms\Cms\Deprecator\Deprecator` should be used instead.
- Deprecated `craft\models\DeprecationError`. `CraftCms\Cms\Deprecator\Models\DeprecationError` should be used instead.
- Deprecated `craft\errors\DeprecationException`. `CraftCms\Cms\Deprecator\Exceptions\DeprecationException` should be used instead.

#### Console commands
- Added `CraftCms\Cms\Console\TerminalCommands`, which returns Craft, Artisan, and Composer commands as they should be run for the current environment, such as `ddev artisan craft:update:info` in DDEV. ([#20492](https://github.com/craftcms/cms/pull/20492), [#20677](https://github.com/craftcms/cms/pull/20677))
- Added `php craft twig:cache` - Precompile Twig views
- Added `php craft twig:clear` - Clear precompiled Twig views
- `craft\console\controllers\ProjectConfigController::actionCheck()` has been replaced by `php craft project-config:check`.
- Removed the `setup:cloud` command (`setup/cloud`). To prepare a project for Craft Cloud, run `composer require craftcms/cloud` and then `php craft cloud:setup`.
- `craft\console\controllers\EnvController` has been removed in favor of the classes below:
  - `CraftCms\Cms\Console\Commands\Env\EnvRemoveCommand` => `php craft env:remove`
  - `CraftCms\Cms\Console\Commands\Env\EnvSetCommand` => `php craft env:set`
  - `CraftCms\Cms\Console\Commands\Env\EnvShowCommand` => `php craft env:show`
- `craft\console\controllers\IndexAssetsController` has been removed in favor of the classes below:
  - `CraftCms\Cms\Asset\Commands\CleanupAssetIndexesCommand` => `php craft index-assets:cleanup`
  - `CraftCms\Cms\Asset\Commands\IndexAllAssetsCommand` => `php craft index-assets:all`
  - `CraftCms\Cms\Asset\Commands\IndexOneAssetCommand` => `php craft index-assets:one`
- `craft\console\controllers\BaseSystemStatusController`, `craft\console\controllers\OnController`, and `craft\console\controllers\OffController` have been removed in favor of Laravel’s `php craft up` and `php craft down` commands. With the Yii adapter installed, these deprecated classes provide the old commands:
  - `CraftCms\Yii2Adapter\Console\OnCommand` => `php craft craft:on`
  - `CraftCms\Yii2Adapter\Console\OffCommand` => `php craft craft:off`
- `craft\console\controllers\ElementsController` has been removed in favor of the classes below:
  - `CraftCms\Cms\Element\Commands\DeleteCommand` => `php craft elements:delete`
  - `CraftCms\Cms\Element\Commands\DeleteAllOfTypeCommand` => `php craft elements:delete-all-of-type`
  - `CraftCms\Cms\Element\Commands\RestoreCommand` => `php craft elements:restore`
- `craft\console\controllers\UpdateStatusesController` has been removed in favor of the class below:
  - `CraftCms\Cms\Entry\Commands\UpdateStatusesCommand` => `php craft update-statuses`
- `craft\console\controllers\utils\FixElementUidsController` has been removed in favor of the class below:
  - `CraftCms\Cms\Console\Commands\Utils\FixElementUidsCommand` => `php craft utils:fix-element-uids`
- `craft\console\controllers\utils\FixFieldLayoutUidsController` has been removed in favor of the class below:
  - `CraftCms\Cms\Console\Commands\Utils\FixFieldLayoutUidsCommand` => `php craft utils:fix-field-layout-uids`
- `craft\console\controllers\utils\PruneOrphanedEntriesController` has been removed in favor of the class below:
  - `CraftCms\Cms\Console\Commands\Utils\PruneOrphanedEntriesCommand` => `php craft utils:prune-orphaned-entries`
- `craft\console\controllers\utils\PruneProvisionalDraftsController` has been removed in favor of the class below:
  - `CraftCms\Cms\Console\Commands\Utils\PruneProvisionalDraftsCommand` => `php craft utils:prune-provisional-drafts`
- `craft\console\controllers\utils\PruneRevisionsController` has been removed in favor of the class below:
  - `CraftCms\Cms\Console\Commands\Utils\PruneRevisionsCommand` => `php craft utils:prune-revisions`
- `craft\console\controllers\utils\RepairController::actionProjectConfig()` has been removed in favor of the class below:
  - `CraftCms\Cms\ProjectConfig\Commands\RepairCommand` => `php craft project-config:repair`
- Added the `--force` option to `craft:sections:create` and `craft:sections:delete`. ([#21247](https://github.com/craftcms/cms/pull/21247))
- `craft:users:create` (`users/create`) no longer sends activation emails when run non-interactively, unless `--send-activation-email` is passed. It outputs an activation URL instead. ([#21469](https://github.com/craftcms/cms/pull/21469))
- Fixed a bug where `craft:resave:entries --queue` ignored `--propagate-to` and `--set-enabled-for-site`. ([#21710](https://github.com/craftcms/cms/pull/21710))

#### Mutex
Craft's Mutex classes have been deprecated. [Laravel's atomic locking](https://laravel.com/docs/12.x/cache#atomic-locks) should be used instead.

- Deprecated `craft\mutex\Mutex`
- Deprecated `craft\mutex\MutexTrait`
- Deprecated `Craft::$app->getMutex()`
- Added `CraftCms\Cms\Database\Claim`, which lets one worker at a time claim a database row. Another worker can take over a claim once it’s older than the claim’s TTL. ([#20792](https://github.com/craftcms/cms/pull/20792))

#### Components
- Deprecated `craft\base\ComponentInterface`. `CraftCms\Cms\Component\Contracts\ComponentInterface` should be used instead.
- Deprecated `craft\base\ConfigurableComponentInterface`. `CraftCms\Cms\Component\Contracts\ConfigurableComponentInterface` should be used instead.
- Deprecated `craft\base\SavableComponentInterface`. `CraftCms\Cms\Component\Contracts\SavableComponentInterface` should be used instead.
- Added `CraftCms\Cms\Component\Component` base class, replacing Yii2's `BaseObject`/`Component` with config hydration, magic getters/setters, and `Arrayable` support.
- Added `CraftCms\Cms\Component\Exceptions\InvalidCallException`, replacing `yii\base\InvalidCallException`.
- Added `CraftCms\Cms\Component\Exceptions\UnknownPropertyException`, replacing `yii\base\UnknownPropertyException`.

#### Dashboard & Widgets

- Added `CraftCms\Cms\Dashboard\Contracts\WidgetInterface::$color`, `CraftCms\Cms\Dashboard\Dashboard::changeWidgetColor()`, and the `dashboard/change-widget-color` action.
- Added `CraftCms\Cms\Dashboard\Widgets\RecentEntries::getCondition()` and `setCondition()`, replacing `$siteId` and `$section`.
- Added `CraftCms\Cms\Dashboard\Widgets\RecentEntries::$customTitle`.
- Added `CraftCms\Cms\Component\Contracts\ProjectConfigCompatible`. Only widgets that implement it can be added to the dashboards set up in Settings → System → Dashboard. ([#21221](https://github.com/craftcms/cms/pull/21221))
- Added `CraftCms\Cms\Dashboard\Widgets\Widget::isProjectConfigOnly()`. ([#21221](https://github.com/craftcms/cms/pull/21221))
- Removed the `dashboard/send-support-request` action.
- Added `EntryList`, `AvatarStack`, `TileContent`, `WidgetTile`, `SparklineStat`, `WidgetHeaderActions`, `useWidgetHeader()`, `useWidgetColor()`, and `isTintedColor()` to `@craftcms/cp`, for building plugins’ dashboard widgets from the same pieces as Craft’s own.

##### Controllers
- Removed `craft\controllers\DashboardController`. The following controllers now implement this functionality:
  - `CraftCms\Cms\Http\Controllers\Dashboard\DashboardController`
  - `CraftCms\Cms\Http\Controllers\Dashboard\WidgetsController`
  - `CraftCms\Cms\Http\Controllers\Dashboard\Widgets\FeedController`

##### Deprecations
- Deprecated `Craft::$app->getDashboard()`. `app(\CraftCms\Cms\Dashboard\Dashboard::class)` should be used instead.
- Deprecated `craft\services\Dashboard`. `CraftCms\Cms\Dashboard\Dashboard` should be used instead.
- Deprecated `craft\base\Widget`. `CraftCms\Cms\Dashboard\Widgets\Widget` should be used instead.
- Deprecated `craft\base\WidgetInterface`. `CraftCms\Cms\Dashboard\Contracts\WidgetInterface` should be used instead.
- Deprecated `craft\base\WidgetTrait`.
- Deprecated `craft\widgets\CraftSupport`. `CraftCms\Cms\Dashboard\Widgets\CraftSupport` should be used instead.
- Deprecated `craft\widgets\Feed`. `CraftCms\Cms\Dashboard\Widgets\Feed` should be used instead.
- Deprecated `craft\widgets\MissingWidget`. `CraftCms\Cms\Dashboard\Widgets\MissingWidget` should be used instead.
- Deprecated `craft\widgets\MyDrafts`. `CraftCms\Cms\Dashboard\Widgets\MyDrafts` should be used instead.
- Deprecated `craft\widgets\NewUsers`. `CraftCms\Cms\Dashboard\Widgets\NewUsers` should be used instead.
- Deprecated `craft\widgets\QuickPost`. `CraftCms\Cms\Dashboard\Widgets\QuickPost` should be used instead.
- Deprecated `craft\widgets\RecentEntries`. `CraftCms\Cms\Dashboard\Widgets\RecentEntries` should be used instead.
- Deprecated `craft\widgets\Updates`. `CraftCms\Cms\Dashboard\Widgets\AboutCraft`, which replaced the Updates widget, should be used instead.
- Deprecated `craft\records\Widget`. `CraftCms\Cms\Dashboard\Models\Widget` should be used instead.

##### Events
- Deprecated `craft\services\Dashboard::EVENT_REGISTER_WIDGET_TYPES`. `CraftCms\Cms\Dashboard\WidgetTypes::register()` should be used instead.
- Deprecated `craft\events\WidgetEvent` in favor of the following new events:
  - `craft\services\Dashboard::EVENT_BEFORE_SAVE_WIDGET` => `CraftCms\Cms\Dashboard\Events\WidgetSaving`
  - `craft\services\Dashboard::EVENT_AFTER_SAVE_WIDGET` => `CraftCms\Cms\Dashboard\Events\WidgetSaved`
  - `craft\services\Dashboard::EVENT_BEFORE_DELETE_WIDGET` => `CraftCms\Cms\Dashboard\Events\WidgetDeleting`
  - `craft\services\Dashboard::EVENT_AFTER_DELETE_WIDGET` => `CraftCms\Cms\Dashboard\Events\WidgetDeleted`

#### Addresses
- Added `CraftCms\Cms\Support\Facades\Addresses`.
- `CraftCms\Cms\Address\Addresses::getUsedFields()` and `getUsedSubdivisionFields()` remove duplicate fields added by event handlers. ([#19488](https://github.com/craftcms/cms/pull/19488))

#### AI
- Added `CraftCms\Cms\Ai\Task` and `CraftCms\Cms\Ai\AiTasks`, for registering AI tasks. ([#20006](https://github.com/craftcms/cms/pull/20006))
- Added `CraftCms\Cms\Ai\Task::optionalCapabilities()` and `CraftCms\Cms\Ai\Ai::supports()`, for AI tasks that use model capabilities, such as vision, when their model has them. ([#20109](https://github.com/craftcms/cms/pull/20109))
- Added `CraftCms\Cms\Ai\ModelImages`, which prepares asset images for AI models. ([#20109](https://github.com/craftcms/cms/pull/20109))
- Added `CraftCms\Cms\Ai\Contracts\AssistantContextTypeInterface` and `CraftCms\Cms\Ai\AssistantContextTypes`, for adding context types to Ask AI. ([#20109](https://github.com/craftcms/cms/pull/20109))
- Added `CraftCms\Cms\Support\Facades\Ai`, which plugins use to run `laravel/ai` agents and requests with the provider and model administrators choose for each task. ([#20006](https://github.com/craftcms/cms/pull/20006))
- Added `CraftCms\Cms\Ai\Events\TaskRunning`, `TaskCompleted`, and `TaskFailed`, which plugins can use to track AI usage and failures, and cancel requests. ([#20006](https://github.com/craftcms/cms/pull/20006))

#### Assets
- Added `CraftCms\Cms\Asset\AssetsHelper`.
- Added `CraftCms\Cms\Support\Facades\Assets`.
- Added `CraftCms\Cms\Support\Facades\AssetIndexer` facade.
- Added `CraftCms\Cms\Support\Facades\Folders`.
- Added `CraftCms\Cms\Asset\Enums\ImageOrientation` and `CraftCms\Cms\Asset\Conditions\OrientationConditionRule`. ([#20114](https://github.com/craftcms/cms/pull/20114))
- Deprecated `craft\helpers\Assets`. `CraftCms\Cms\Asset\AssetsHelper` should be used instead.
- Deprecated `craft\services\Assets`. `CraftCms\Cms\Asset\Assets` and `CraftCms\Cms\Asset\Folders` should be used instead.
- Deprecated `\craft\records\Asset`. `\CraftCms\Cms\Asset\Models\Asset` should be used instead.
- Deprecated `\craft\records\AssetIndexData`. `\CraftCms\Cms\Asset\Models\AssetIndexData` should be used instead.
- Deprecated `\craft\records\AssetIndexingSession`. `\CraftCms\Cms\Asset\Models\AssetIndexingSession` should be used instead.
- Deprecated `\craft\records\Volume`. `\CraftCms\Cms\Asset\Models\Volume` should be used instead.
- Deprecated `\craft\records\VolumeFolder`. `\CraftCms\Cms\Asset\Models\VolumeFolder` should be used instead.
- Deprecated `craft\services\AssetIndexer`. `CraftCms\Cms\Asset\AssetIndexer` should be used instead.
- Deprecated `craft\models\AssetIndexData`. `CraftCms\Cms\Asset\Models\AssetIndexData` should be used instead.
- Deprecated `craft\models\AssetIndexingSession`. `CraftCms\Cms\Asset\Models\AssetIndexingSession` should be used instead.
- Deprecated `craft\errors\AssetException`. `CraftCms\Cms\Asset\Exceptions\AssetException` should be used instead.
- Deprecated `craft\errors\AssetDisallowedExtensionException`. `CraftCms\Cms\Asset\Exceptions\AssetDisallowedExtensionException` should be used instead.
- Deprecated `craft\errors\AssetNotIndexableException`. `CraftCms\Cms\Asset\Exceptions\AssetNotIndexableException` should be used instead.
- Deprecated `craft\errors\FileException`. `CraftCms\Cms\Asset\Exceptions\FileException` should be used instead.
- Deprecated `craft\errors\ImageException`. `CraftCms\Cms\Asset\Exceptions\ImageException` should be used instead.
- Deprecated `craft\errors\ImageTransformException`. `CraftCms\Cms\Asset\Exceptions\ImageTransformException` should be used instead.
- Deprecated `craft\errors\MissingAssetException`. `CraftCms\Cms\Asset\Exceptions\MissingAssetException` should be used instead.
- Deprecated `craft\errors\MissingVolumeFolderException`. `CraftCms\Cms\Asset\Exceptions\MissingVolumeFolderException` should be used instead.
- Deprecated `craft\errors\VolumeException`. `CraftCms\Cms\Asset\Exceptions\VolumeException` should be used instead.
- Deprecated `craft\models\Volume::getFsHandle()` and `setFsHandle()`, and volumes’ `fsHandle` property and `fs` config key. `getDisk()`, `setDisk()`, and `disk` should be used instead.
- Removed `craft\controllers\AssetIndexesController`. `CraftCms\Cms\Http\Controllers\Utilities\AssetIndexesController` should be used instead.

##### Events
- Added `CraftCms\Cms\Asset\AssetFileKinds`. ([#19270](https://github.com/craftcms/cms/pull/19270))
- Added `CraftCms\Cms\Asset\Events\SetAssetFilename`.
- Added `CraftCms\Cms\Asset\Events\FolderActionsResolving`, which lets plugins add actions for the folder on screen to the assets index, in a menu beside “Upload files”, and to asset selection modals, beside “Upload files”. ([#20689](https://github.com/craftcms/cms/issues/20689), [#20692](https://github.com/craftcms/cms/pull/20692))
- Deprecated `craft\events\SetAssetFilenameEvent`. `CraftCms\Cms\Asset\Events\SetAssetFilename` should be used instead.
- Deprecated `craft\events\RegisterAssetFileKindsEvent`. `CraftCms\Cms\Asset\AssetFileKinds::register()` should be used instead. ([#19270](https://github.com/craftcms/cms/pull/19270))
- Deprecated `craft\events\ReplaceAssetEvent` in favor of the following new events:
  - `craft\services\Assets::EVENT_BEFORE_REPLACE_ASSET` => `CraftCms\Cms\Asset\Events\AssetReplacing`
  - `craft\services\Assets::EVENT_AFTER_REPLACE_ASSET` => `CraftCms\Cms\Asset\Events\AssetReplaced`
- Deprecated `craft\events\DefineAssetThumbUrlEvent`. `CraftCms\Cms\Asset\Events\ThumbUrlResolving` should be used instead.
- Deprecated `craft\events\AssetPreviewEvent`. `CraftCms\Cms\Asset\Events\PreviewHandlerResolving` should be used instead.

#### Auth
- Refactored the authentication system to use Laravel's authentication system.
- Added `CraftCms\Cms\Auth\Events\SettingPassword`.
- Added `CraftCms\Cms\User\Notifications\ResetPasswordNotification`.
- Deprecated `craft\services\Auth`. `CraftCms\Cms\Auth\AuthMethods` and `CraftCms\Cms\Auth\Passkeys\Passkeys` should be used instead.
- Deprecated `craft\web\User`. `auth()->user()` or `CraftCms\Cms\User\Elements\User` methods should be used instead.
- Deprecated `craft\events\AuthenticateUserEvent`. `CraftCms\Cms\Auth\Events\UserAuthenticating` should be used instead.
- Deprecated `\craft\records\Authenticator`. `\CraftCms\Cms\Auth\Models\Authenticator` should be used instead.
- Deprecated `\craft\records\RecoveryCodes`. `\CraftCms\Cms\Auth\Models\RecoveryCodes` should be used instead.
- Deprecated `\craft\records\SsoIdentity`. `\CraftCms\Cms\Auth\Models\SsoIdentity` should be used instead.
- Deprecated `\craft\records\WebAuthn`. `\CraftCms\Cms\Auth\Models\WebAuthn` should be used instead.
- Deprecated `craft\behaviors\SessionBehavior::authorize`. `CraftCms\Cms\Auth\SessionAuth::authorize` should be used instead.
- Deprecated `craft\behaviors\SessionBehavior::deauthorize`. `CraftCms\Cms\Auth\SessionAuth::deauthorize` should be used instead.
- Deprecated `craft\behaviors\SessionBehavior::checkAuthorization`. `CraftCms\Cms\Auth\SessionAuth::checkAuthorization` should be used instead.
- Deprecated `craft\services\Users::isVerificationCodeValidForUser()`. `Password::broker()->tokenExists($user, $code)` should be used instead.
- Removed `craft\controllers\AuthController`. The following controllers now implement this functionality:
  - `CraftCms\Cms\Http\Controllers\Users\AuthMethodController`
  - `CraftCms\Cms\Http\Controllers\Users\PasskeysController`
  - `CraftCms\Cms\Http\Controllers\Users\RecoveryCodesController`
- Removed `verificationCode` and `verificationCodeIssuedDate` columns on the `users` table in favor of the `password_reset_tokens` table.

##### Authorization
Craft 6 now uses [Laravel's authorization system](https://laravel.com/docs/12.x/authorization) for element authorization checks.

###### Added
- Added `CraftCms\Cms\Auth\Events\ElementAuthorizing` event for customizing element authorization.
- Added `CraftCms\Cms\Element\Policies\ElementPolicy` base policy for element authorization.
- Added element-specific authorization policies:
  - `CraftCms\Cms\Address\Policies\AddressPolicy`
  - `CraftCms\Cms\Asset\Policies\AssetPolicy`
  - `CraftCms\Cms\Entry\Policies\EntryPolicy`
  - `CraftCms\Cms\User\Policies\UserPolicy`
  - `CraftCms\Cms\Field\Policies\ContentBlockPolicy`

##### Passkeys
- Added `CraftCms\Cms\Auth\Passkeys\Passkeys`.
- Deprecated `craft\services\Auth` passkey methods. The following should be used instead:
  - `Auth::hasPasskeys()` -> `app(Passkeys::class)->hasPasskeys()`
  - `Auth::getPasskeys()` -> `app(Passkeys::class)->getPasskeys()`
  - `Auth::getPasskeyCreationOptions()` -> `app(Passkeys::class)->getPasskeyCreationOptions()`
  - `Auth::verifyPasskeyCreationResponse()` -> `app(Passkeys::class)->verifyPasskeyCreationResponse()`
  - `Auth::getPasskeyRequestOptions()` -> `app(Passkeys::class)->getPasskeyRequestOptions()`
  - `Auth::verifyPasskey()` -> `app(Passkeys::class)->verifyPasskey()`
  - `Auth::deletePasskey()` -> `app(Passkeys::class)->deletePasskey()`
- Deprecated `craft\auth\passkeys\CredentialRepository`. `CraftCms\Cms\Auth\Passkeys\CredentialRepository` should be used instead.
- Deprecated `craft\auth\passkeys\WebauthnServer`. `CraftCms\Cms\Auth\Passkeys\WebauthnServer` should be used instead.

#### Conditions

##### Added
- Added `CraftCms\Cms\Support\Facades\Conditions`.

##### Controllers
- Removed `craft\controllers\ConditionsController`. `CraftCms\Cms\Http\Controllers\ConditionsController` should be used instead.

###### Service
- Deprecated `craft\services\Conditions`. `CraftCms\Cms\Condition\Conditions` should be used instead.

###### Base Conditions
- Deprecated `craft\base\conditions\ConditionInterface`. `CraftCms\Cms\Condition\Contracts\ConditionInterface` should be used instead.
- Deprecated `craft\base\conditions\ConditionRuleInterface`. `CraftCms\Cms\Condition\Contracts\ConditionRuleInterface` should be used instead.
- Deprecated `craft\base\conditions\BaseCondition`. `CraftCms\Cms\Condition\BaseCondition` should be used instead.
- Deprecated `craft\base\conditions\BaseConditionRule`. `CraftCms\Cms\Condition\BaseConditionRule` should be used instead.
- Deprecated `craft\base\conditions\BaseTextConditionRule`. `CraftCms\Cms\Condition\BaseTextConditionRule` should be used instead.
- Deprecated `craft\base\conditions\BaseNumberConditionRule`. `CraftCms\Cms\Condition\BaseNumberConditionRule` should be used instead.
- Deprecated `craft\base\conditions\BaseSelectConditionRule`. `CraftCms\Cms\Condition\BaseSelectConditionRule` should be used instead.
- Deprecated `craft\base\conditions\BaseMultiSelectConditionRule`. `CraftCms\Cms\Condition\BaseMultiSelectConditionRule` should be used instead.
- Deprecated `craft\base\conditions\BaseLightswitchConditionRule`. `CraftCms\Cms\Condition\BaseLightswitchConditionRule` should be used instead.
- Deprecated `craft\base\conditions\BaseDateRangeConditionRule`. `CraftCms\Cms\Condition\BaseDateRangeConditionRule` should be used instead.
- Deprecated `craft\base\conditions\BaseElementSelectConditionRule`. `CraftCms\Cms\Condition\BaseElementSelectConditionRule` should be used instead.

###### Elements
- Added `CraftCms\Cms\Element\Eloquent\EloquentElement`, a base class for element types that represent an app’s Eloquent models, and `CraftCms\Cms\Element\Eloquent\EloquentElements::register()`. ([#19971](https://github.com/craftcms/cms/pull/19971))
- Added `CraftCms\Cms\Element\Eloquent\EloquentElementsField`, a base class for field types that relate elements to an Eloquent element type’s elements. ([#19971](https://github.com/craftcms/cms/pull/19971))
- Added the `craft:eloquent-elements:sync` command, which creates elements for existing rows of registered Eloquent element types’ models. ([#19971](https://github.com/craftcms/cms/pull/19971))
- Deprecated `craft\elements\conditions\ElementCondition`. `CraftCms\Cms\Element\Conditions\ElementCondition` should be used instead.
- Deprecated `craft\elements\conditions\ElementConditionInterface`. `CraftCms\Cms\Element\Conditions\Contracts\ElementConditionInterface` should be used instead.
- Deprecated `craft\elements\conditions\ElementConditionRuleInterface`. `CraftCms\Cms\Element\Conditions\Contracts\ElementConditionRuleInterface` should be used instead.
- Deprecated `craft\elements\conditions\HintableConditionRuleTrait`. `CraftCms\Cms\Element\Conditions\HintableConditionRuleTrait` should be used instead.
- Deprecated `craft\elements\conditions\TitleConditionRule`. `CraftCms\Cms\Element\Conditions\TitleConditionRule` should be used instead.
- Deprecated `craft\elements\conditions\SlugConditionRule`. `CraftCms\Cms\Element\Conditions\SlugConditionRule` should be used instead.
- Deprecated `craft\elements\conditions\UriConditionRule`. `CraftCms\Cms\Element\Conditions\UriConditionRule` should be used instead.
- Deprecated `craft\elements\conditions\IdConditionRule`. `CraftCms\Cms\Element\Conditions\IdConditionRule` should be used instead.
- Deprecated `craft\elements\conditions\StatusConditionRule`. `CraftCms\Cms\Element\Conditions\StatusConditionRule` should be used instead.
- Deprecated `craft\elements\conditions\HasUrlConditionRule`. `CraftCms\Cms\Element\Conditions\HasUrlConditionRule` should be used instead.
- Deprecated `craft\elements\conditions\HasDescendantsRule`. `CraftCms\Cms\Element\Conditions\HasDescendantsRule` should be used instead.
- Deprecated `craft\elements\conditions\LevelConditionRule`. `CraftCms\Cms\Element\Conditions\LevelConditionRule` should be used instead.
- Deprecated `craft\elements\conditions\DateCreatedConditionRule`. `CraftCms\Cms\Element\Conditions\DateCreatedConditionRule` should be used instead.
- Deprecated `craft\elements\conditions\DateUpdatedConditionRule`. `CraftCms\Cms\Element\Conditions\DateUpdatedConditionRule` should be used instead.
- Deprecated `craft\elements\conditions\SiteConditionRule`. `CraftCms\Cms\Element\Conditions\SiteConditionRule` should be used instead.
- Deprecated `craft\elements\conditions\SiteGroupConditionRule`. `CraftCms\Cms\Element\Conditions\SiteGroupConditionRule` should be used instead.
- Deprecated `craft\elements\conditions\LanguageConditionRule`. `CraftCms\Cms\Element\Conditions\LanguageConditionRule` should be used instead.
- Deprecated `craft\elements\conditions\RelatedToConditionRule`. `CraftCms\Cms\Element\Conditions\RelatedToConditionRule` should be used instead.
- Deprecated `craft\elements\conditions\NotRelatedToConditionRule`. `CraftCms\Cms\Element\Conditions\NotRelatedToConditionRule` should be used instead.

###### Entries
- Deprecated `craft\elements\conditions\entries\EntryCondition`. `CraftCms\Cms\Entry\Conditions\EntryCondition` should be used instead.
- Deprecated `craft\elements\conditions\entries\PostDateConditionRule`. `CraftCms\Cms\Entry\Conditions\PostDateConditionRule` should be used instead.
- Deprecated `craft\elements\conditions\entries\ExpiryDateConditionRule`. `CraftCms\Cms\Entry\Conditions\ExpiryDateConditionRule` should be used instead.
- Deprecated `craft\elements\conditions\entries\SectionConditionRule`. `CraftCms\Cms\Entry\Conditions\SectionConditionRule` should be used instead.
- Deprecated `craft\elements\conditions\entries\TypeConditionRule`. `CraftCms\Cms\Entry\Conditions\TypeConditionRule` should be used instead.
- Deprecated `craft\elements\conditions\entries\AuthorConditionRule`. `CraftCms\Cms\Entry\Conditions\AuthorConditionRule` should be used instead.
- Deprecated `craft\elements\conditions\entries\AuthorGroupConditionRule`. `CraftCms\Cms\Entry\Conditions\AuthorGroupConditionRule` should be used instead.
- Deprecated `craft\elements\conditions\entries\ViewableConditionRule`. `CraftCms\Cms\Entry\Conditions\ViewableConditionRule` should be used instead.
- Deprecated `craft\elements\conditions\entries\SavableConditionRule`. `CraftCms\Cms\Entry\Conditions\SavableConditionRule` should be used instead.
- Deprecated `craft\elements\conditions\entries\FieldConditionRule`. `CraftCms\Cms\Entry\Conditions\FieldConditionRule` should be used instead.

###### Users
- Deprecated `craft\elements\conditions\users\UserCondition`. `CraftCms\Cms\User\Conditions\UserCondition` should be used instead.
- Deprecated `craft\elements\conditions\users\UsernameConditionRule`. `CraftCms\Cms\User\Conditions\UsernameConditionRule` should be used instead.
- Deprecated `craft\elements\conditions\users\EmailConditionRule`. `CraftCms\Cms\User\Conditions\EmailConditionRule` should be used instead.
- Deprecated `craft\elements\conditions\users\FirstNameConditionRule`. `CraftCms\Cms\User\Conditions\FirstNameConditionRule` should be used instead.
- Deprecated `craft\elements\conditions\users\LastNameConditionRule`. `CraftCms\Cms\User\Conditions\LastNameConditionRule` should be used instead.
- Deprecated `craft\elements\conditions\users\GroupConditionRule`. `CraftCms\Cms\User\Conditions\GroupConditionRule` should be used instead.
- Deprecated `craft\elements\conditions\users\AdminConditionRule`. `CraftCms\Cms\User\Conditions\AdminConditionRule` should be used instead.
- Deprecated `craft\elements\conditions\users\CredentialedConditionRule`. `CraftCms\Cms\User\Conditions\CredentialedConditionRule` should be used instead.
- Deprecated `craft\elements\conditions\users\LastLoginDateConditionRule`. `CraftCms\Cms\User\Conditions\LastLoginDateConditionRule` should be used instead.
- Deprecated `craft\elements\conditions\users\AffiliatedSiteConditionRule`. `CraftCms\Cms\User\Conditions\AffiliatedSiteConditionRule` should be used instead.

###### Assets
- Deprecated `craft\elements\conditions\assets\AssetCondition`. `CraftCms\Cms\Asset\Conditions\AssetCondition` should be used instead.
- Deprecated `craft\elements\conditions\assets\VolumeConditionRule`. `CraftCms\Cms\Asset\Conditions\VolumeConditionRule` should be used instead.
- Deprecated `craft\elements\conditions\assets\FilenameConditionRule`. `CraftCms\Cms\Asset\Conditions\FilenameConditionRule` should be used instead.
- Deprecated `craft\elements\conditions\assets\FileTypeConditionRule`. `CraftCms\Cms\Asset\Conditions\FileTypeConditionRule` should be used instead.
- Deprecated `craft\elements\conditions\assets\FileSizeConditionRule`. `CraftCms\Cms\Asset\Conditions\FileSizeConditionRule` should be used instead.
- Deprecated `craft\elements\conditions\assets\HeightConditionRule`. `CraftCms\Cms\Asset\Conditions\HeightConditionRule` should be used instead.
- Deprecated `craft\elements\conditions\assets\WidthConditionRule`. `CraftCms\Cms\Asset\Conditions\WidthConditionRule` should be used instead.
- Deprecated `craft\elements\conditions\assets\DateModifiedConditionRule`. `CraftCms\Cms\Asset\Conditions\DateModifiedConditionRule` should be used instead.
- Deprecated `craft\elements\conditions\assets\HasAltConditionRule`. `CraftCms\Cms\Asset\Conditions\HasAltConditionRule` should be used instead.
- Deprecated `craft\elements\conditions\assets\UploaderConditionRule`. `CraftCms\Cms\Asset\Conditions\UploaderConditionRule` should be used instead.
- Deprecated `craft\elements\conditions\assets\SavableConditionRule`. `CraftCms\Cms\Asset\Conditions\SavableConditionRule` should be used instead.
- Deprecated `craft\elements\conditions\assets\ViewableConditionRule`. `CraftCms\Cms\Asset\Conditions\ViewableConditionRule` should be used instead.

###### Addresses
- Deprecated `craft\elements\conditions\addresses\AddressCondition`. `CraftCms\Cms\Address\Conditions\AddressCondition` should be used instead.
- Deprecated `craft\elements\conditions\addresses\FullNameConditionRule`. `CraftCms\Cms\Address\Conditions\FullNameConditionRule` should be used instead.
- Deprecated `craft\elements\conditions\addresses\OrganizationConditionRule`. `CraftCms\Cms\Address\Conditions\OrganizationConditionRule` should be used instead.
- Deprecated `craft\elements\conditions\addresses\OrganizationTaxIdConditionRule`. `CraftCms\Cms\Address\Conditions\OrganizationTaxIdConditionRule` should be used instead.
- Deprecated `craft\elements\conditions\addresses\LocalityConditionRule`. `CraftCms\Cms\Address\Conditions\LocalityConditionRule` should be used instead.
- Deprecated `craft\elements\conditions\addresses\DependentLocalityConditionRule`. `CraftCms\Cms\Address\Conditions\DependentLocalityConditionRule` should be used instead.
- Deprecated `craft\elements\conditions\addresses\PostalCodeConditionRule`. `CraftCms\Cms\Address\Conditions\PostalCodeConditionRule` should be used instead.
- Deprecated `craft\elements\conditions\addresses\SortingCodeConditionRule`. `CraftCms\Cms\Address\Conditions\SortingCodeConditionRule` should be used instead.
- Deprecated `craft\elements\conditions\addresses\CountryConditionRule`. `CraftCms\Cms\Address\Conditions\CountryConditionRule` should be used instead.
- Deprecated `craft\elements\conditions\addresses\AdministrativeAreaConditionRule`. `CraftCms\Cms\Address\Conditions\AdministrativeAreaConditionRule` should be used instead.
- Deprecated `craft\elements\conditions\addresses\AddressLine1ConditionRule`. `CraftCms\Cms\Address\Conditions\AddressLine1ConditionRule` should be used instead.
- Deprecated `craft\elements\conditions\addresses\AddressLine2ConditionRule`. `CraftCms\Cms\Address\Conditions\AddressLine2ConditionRule` should be used instead.
- Deprecated `craft\elements\conditions\addresses\AddressLine3ConditionRule`. `CraftCms\Cms\Address\Conditions\AddressLine3ConditionRule` should be used instead.
- Deprecated `craft\elements\conditions\addresses\FieldConditionRule`. `CraftCms\Cms\Address\Conditions\FieldConditionRule` should be used instead.

###### Fields
- Deprecated `craft\fields\conditions\FieldConditionRuleInterface`. `CraftCms\Cms\Field\Conditions\Contracts\FieldConditionRuleInterface` should be used instead.
- Deprecated `craft\fields\conditions\FieldConditionRuleTrait`. `CraftCms\Cms\Field\Conditions\FieldConditionRuleTrait` should be used instead.
- Deprecated `craft\fields\conditions\GeneratedFieldConditionRule`. `CraftCms\Cms\Field\Conditions\GeneratedFieldConditionRule` should be used instead.
- Deprecated `craft\fields\conditions\TextFieldConditionRule`. `CraftCms\Cms\Field\Conditions\TextFieldConditionRule` should be used instead.
- Deprecated `craft\fields\conditions\NumberFieldConditionRule`. `CraftCms\Cms\Field\Conditions\NumberFieldConditionRule` should be used instead.
- Deprecated `craft\fields\conditions\MoneyFieldConditionRule`. `CraftCms\Cms\Field\Conditions\MoneyFieldConditionRule` should be used instead.
- Deprecated `craft\fields\conditions\OptionsFieldConditionRule`. `CraftCms\Cms\Field\Conditions\OptionsFieldConditionRule` should be used instead.
- Deprecated `craft\fields\conditions\RelationalFieldConditionRule`. `CraftCms\Cms\Field\Conditions\RelationalFieldConditionRule` should be used instead.
- Deprecated `craft\fields\conditions\LightswitchFieldConditionRule`. `CraftCms\Cms\Field\Conditions\LightswitchFieldConditionRule` should be used instead.
- Deprecated `craft\fields\conditions\EmptyFieldConditionRule`. `CraftCms\Cms\Field\Conditions\EmptyFieldConditionRule` should be used instead.
- Deprecated `craft\fields\conditions\DateFieldConditionRule`. `CraftCms\Cms\Field\Conditions\DateFieldConditionRule` should be used instead.
- Deprecated `craft\fields\conditions\CountryFieldConditionRule`. `CraftCms\Cms\Field\Conditions\CountryFieldConditionRule` should be used instead.
- Deprecated `craft\fields\conditions\LinkFieldConditionRule`. `CraftCms\Cms\Field\Conditions\LinkFieldConditionRule` should be used instead.

###### Events
- Deprecated `craft\events\RegisterConditionRulesEvent`. `CraftCms\Cms\Condition\Events\ConditionRulesResolving` should be used instead.

#### Control Panel
- Added `Cp.$assistant`, with `addContext()`, `removeContext()`, `getContext()`, `registerContextSource()`, and `registerTextExpander()` methods, for adding items to Ask AI’s context, its “Add context” menu, and text expanders in its message box. ([#20109](https://github.com/craftcms/cms/pull/20109))
- Added `CraftCms\Cms\Cp\CommandPalette\CommandPaletteItem`, `PageRegistry`, `ActionRegistry`, and `SearchProviderRegistry`, which plugins can use to add pages, actions, and search providers to the command palette, and `CraftCms\Cms\Cp\CommandPalette\Contracts\SearchProvider` and `CraftCms\Cms\Cp\CommandPalette\SearchProviders\ElementSearchProvider`, for searching custom content or element types. ([#20081](https://github.com/craftcms/cms/pull/20081))
- Added `CraftCms\Cms\DeletionBlocker\BlockerRegistry` and `SubjectTypeRegistry`, for adding deletion blockers to configuration that’s deleted in the control panel. ([#21104](https://github.com/craftcms/cms/pull/21104), [#21141](https://github.com/craftcms/cms/pull/21141))
- Added `CommandPalette` to the `@craftcms/cp` import-map module, with `open()`, `close()`, `registerActions()`, `registerProvider()`, and `registerView()` methods, for opening the command palette and adding page actions, client-side search providers, and views to it. A page’s own action menus are listed as command palette actions when they’re within an element with a `data-command-palette-actions` attribute. ([#20081](https://github.com/craftcms/cms/pull/20081))
- Added `EmbeddedElementIndex` to the `@craftcms/cp` import-map module, for embedding an element index in a plugin’s screens, such as a list of a customer’s orders. It takes `elementType`, `criteria`, and optional `storageKey` and `readOnly` props, and links each element to its edit page. Its elements can be exported, and selected for element actions and edited inline unless it’s read-only. The `element-selector-modals/body` action now accepts `readOnly`, which lists elements without selecting them, linking each to its edit page. ([#20516](https://github.com/craftcms/cms/pull/20516))
- Added a renderer-neutral control panel UI system with shared PHP and Vue rendering, extensible Nodes and Controls, nested and refreshable scopes, changed-only submission, and integration with configurable component settings, fields, and field layouts. ([#19384](https://github.com/craftcms/cms/pull/19384))
- Removed the `assets/upload` and `assets/replace-file` multipart endpoints and legacy uploader events and overrides, in favor of upload sessions. ([#19604](https://github.com/craftcms/cms/pull/19604))
- Removed HTMX from the control panel. Plugins that rely on it should bundle it themselves. ([#19836](https://github.com/craftcms/cms/pull/19836))
- Control panel screens from plugins that haven’t been updated for Craft 6 now render inside the control panel shell, with their tabs, assets, and JavaScript intact, and their element index screens use the new element index, with the element type’s sources in the secondary nav.
- Element edit page additional buttons from `getAdditionalButtons()`, `craft\base\Element::EVENT_DEFINE_ADDITIONAL_BUTTONS`, and `additionalButtonsHtml()` are now shown in the element editor’s footer when the Yii adapter is installed. ([#19910](https://github.com/craftcms/cms/issues/19910))
- The control panel no longer loads Fabric.js. `craft\web\assets\fabric\FabricAsset` is now deprecated and doesn’t register Fabric.js, so plugins that rely on it should bundle it themselves. ([#20085](https://github.com/craftcms/cms/pull/20085))
- `craft\web\assets\prismjs\PrismJsAsset` no longer registers the `Prism` shim. Plugins that rely on Prism should bundle it themselves, or use `Craft.highlighter` instead. ([#20088](https://github.com/craftcms/cms/pull/20088))
- `craft\web\assets\pluginstore\PluginStoreAsset` is now deprecated and does nothing.
- The control panel no longer loads iFrame Resizer. `craft\web\assets\iframeresizer\IframeResizerAsset` and `craft\web\assets\iframeresizer\ContentWindowAsset` are now deprecated and don’t register it, so plugins that rely on it should bundle it themselves. `@craftcms/webpack` no longer treats `iframe-resizer` as an external.
- Removed the `plugin-store/craft-data` and `plugin-store/save-plugin-license-keys` actions.
- Removed `Craft.previewIframeResizerOptions`.
- `Craft.highlighter` now highlights Apache, CSS, Dockerfile, `.env`, GraphQL, HTTP, JSX, Nginx, SQL, TOML, TSX, Twig, TypeScript, and Vue code. ([#20245](https://github.com/craftcms/cms/pull/20245))
- Deprecated `Craft.AssetImageEditor`. `Craft.openAssetImageEditor()` should be used instead. Constructing it now opens the image editor dialog, and only its `onSave` setting is supported. ([#20085](https://github.com/craftcms/cms/pull/20085))
- `Craft.createElementEditor()` now opens the element editor in a Vue slideout on control panel pages that have them, rather than in the legacy `Craft.ElementEditorSlideout`. ([#20085](https://github.com/craftcms/cms/pull/20085))
- `Craft.PreviewFileModal` and `Craft.CpModal` are now built on `<craft-dialog>` rather than `Garnish.Modal`. ([#20085](https://github.com/craftcms/cms/pull/20085))
- Removed `Craft.AuthManager`, `Craft.cp.authManager`, and `Craft.UserPhotoInput`. `craft\web\assets\userphoto\UserPhotoAsset` is now deprecated and does nothing. ([#20085](https://github.com/craftcms/cms/pull/20085))
- Removed the `users/login-modal` action and the `_special/login-modal` template, and the `assets/image-editor` action now returns the image editor dialog’s settings, rather than the editor’s HTML. ([#20085](https://github.com/craftcms/cms/pull/20085))
- Removed the `400`, `403`, `404`, `500`, `503`, `error`, `_special/emailtaken`, `_special/licensing-issues`, `_special/login`, and `_special/updater` control panel templates. Control panel error pages are now rendered from a Blade view, and the other pages with Inertia. ([#19931](https://github.com/craftcms/cms/pull/19931))
- The `elements/recent-activity` and `queue/get-job-info` actions no longer extend the session, and the `dontExtendSession` parameter is no longer used. ([#20086](https://github.com/craftcms/cms/pull/20086))
- The control panel no longer loads the `XRegExp` library by default. Plugins that require it can register `craft\web\assets\xregexp\XregexpAsset`. ([#19621](https://github.com/craftcms/cms/pull/19621))
- The global `axios` is now only loaded in the control panel when `craftcms/yii2-adapter` is installed. `Craft.sendActionRequest()` or `actionClient` from `@craftcms/ui` should be used instead.
- `Craft.sendActionRequest()` and `Craft.sendApiRequest()` no longer use axios. Their errors still pass `axios.isAxiosError()` and `axios.isCancel()` checks.
- Added `createHttpClient()`, `http`, `isHttpError()`, and `isCancel()` to `@craftcms/ui`.
- Added `Craft.isCancel()`.
- Added the `<craft-link>` web component, which shows a link on one line with a details button, and the `--c-link-max-width` CSS custom property, which caps its width. ([#20123](https://github.com/craftcms/cms/pull/20123))
- Added the `appearance` property to `<craft-tabs>`, and `CraftCms\Cms\Cp\Components\Tabs::appearance()`. `line` is the default; `fill` sets the tabs on a quiet track with the selected one raised out of it.
- Added `formatDate()`, `formatCurrency()`, and `formattingLocale()` to `@craftcms/ui`, which format dates and amounts of money in the user’s formatting locale.
- Added the `.cp-prose` and `.cp-group-heading` CSS classes, for long-form text and group headings in control panel screens. A table in `.cp-prose` scrolls sideways when it’s wrapped in a `.cp-prose-table` element.
- Added the `page-header` layout slot, a row atop the screen’s panel that spans the secondary nav and the content.
- Added `getActivePreview()`, `getPreviews()`, `refreshPreviews()`, `onPreviewEvent()`, and `watchPreviews()` to `@craftcms/cp`, for working with Live Preview. Its events are named in kebab-case: `before-open`, `open`, `before-close`, `close`, `switch-target`, `before-update-iframe`, `after-update-iframe`, `after-save-draft`, and `drag`. ([#19964](https://github.com/craftcms/cms/pull/19964))
- Added the `craft:refresh-previews` window event, which refreshes any open Live Preview, for code that can’t import `@craftcms/cp`. ([#19964](https://github.com/craftcms/cms/pull/19964))
- Deprecated the `cancelToken` request option for `Craft.sendActionRequest()` and `Craft.sendApiRequest()`. `signal` should be used instead.
- `Craft.Preview` is now only available when `craftcms/yii2-adapter` is installed, as a shim over Live Preview that fires Craft 5’s event names. Its `elementEditor` only has `getPreviewToken()`. Constructing it no longer creates a preview; `open()` goes to the element’s standalone preview page instead. `getActivePreview()` from `@craftcms/cp` should be used instead. ([#19964](https://github.com/craftcms/cms/pull/19964), [#20494](https://github.com/craftcms/cms/pull/20494))
- Removed the `Craft.Accordion` and `Craft.EnvVarGenerator` control panel JavaScript classes. ([#19323](https://github.com/craftcms/cms/pull/19323))
- Removed the classic (pre-3.2) `Craft.LivePreview` control panel JavaScript class, which Craft hasn’t used since 3.2. ([#19964](https://github.com/craftcms/cms/pull/19964))
- Removed the `Craft.ImageUpload` control panel JavaScript class.
- `Craft.AssetImageEditor`, `Craft.charts`, `Craft.GroupedEntryTypeManager`, `Craft.RecoveryCodesSetup`, `Craft.SortableCheckboxSelect`, `Craft.TagSelectInput`, and `Craft.Uploaders` are now provided by the Yii2 adapter.
- The legacy element index is now rendered only by the Yii2 adapter, through the `elementIndex()` Twig function and `craft\helpers\Cp::elementIndexHtml()`. Templates that extend `_layouts/elementindex` always get the Vue element index.
- The legacy element index JavaScript is now provided by the Yii2 adapter: `Craft.createElementIndex()`, `Craft.registerElementIndexClass()`, `Craft.BaseElementIndex`, `Craft.BaseElementIndexView` and its subclasses, `Craft.AssetIndex`, `Craft.CategoryIndex`, `Craft.EntryIndex`, `Craft.UserIndex`, `Craft.Structure`, `Craft.StructureDrag`, `Craft.ProgressBar`, `Craft.ElementTableSorter`, `Craft.IntervalManager`, `Craft.PromptHandler`, and `Craft.openCustomizeSourcesModal()`.
- `Craft.AdminTable` and `Craft.DataTableSorter` are now provided by the Yii2 adapter.
- `Craft.ui` and `Craft.EditableTable` are now provided by the Yii2 adapter.
- `Craft.publishableSections` is now provided by the Yii2 adapter. `Craft.creatableSections` should be used instead, whose sections list each entry type once under `entryTypes`, and have `entryTypeIdsBySite` rather than `entryTypesBySite`. ([#20704](https://github.com/craftcms/cms/pull/20704))
- `Craft.CpScreenSlideout`, `Craft.ElementActionTrigger`, `Craft.Tabs`, and `Craft.createElementEditor()` are now provided by the Yii2 adapter. `Craft.Tabs`’ `selectTab` and `deselectTab` events now include the tab element as `tab`.
- The control panel no longer loads jQuery, Garnish, jQuery Touch Events, or Velocity. The Yii2 adapter still loads them for plugins, along with `Craft.js`. Asset bundles that use jQuery should depend on `craft\web\assets\jquery\JqueryAsset` rather than relying on `craft\web\assets\cp\CpAsset` to load it.
- Server-rendered menus (the `disclosureMenu()` Twig function, screen action and context menus, and breadcrumb menus) now render as `<craft-action-menu>`. With the Yii2 adapter installed, they keep the legacy disclosure menu markup. Without it, items’ `liAttributes` and groups’ `headingTag`, `headingAttributes`, `listAttributes`, and `padded` settings no longer apply, and menus with `withButton: false` get a default button unless an `invoker` is passed.
- Element select inputs now boot through `<craft-element-select-input>`, `<craft-entry-select-input>`, and `<craft-asset-select-input>` rather than inline JavaScript. `Craft.BaseElementSelectInput`, `Craft.EntrySelectInput`, and `Craft.AssetSelectInput` are now provided by the Yii2 adapter, and a relation field’s custom `$inputJsClass` is booted by name via the element’s `input-class` attribute.
- `Craft.Slideout`, `Craft.Grid`, `Craft.PreviewFileModal`, `Craft.ElementDeletionManager`, and the `Craft.charts` classes now store plain elements (`container`, `items`, etc.) instead of jQuery collections, and no longer have `$container`, `$items`, `$outerContainer`, `$shade`, `$chart`, or other `$`-prefixed properties. `Craft.Grid` reads its items’ column spans from their `data-colspan` attributes rather than jQuery data.
- `Craft.ElementEditor` and `Craft.ElementEditorSlideout` are now provided by the Yii2 adapter. Core’s element editors, slideouts included, all use the Vue editor.
- `Craft.CP` and `Craft.cp` are now provided by the Yii2 adapter. Control panel messages, the element clipboard and screen reader announcements no longer use them. `showNotice()`, `showSuccess()`, `showError()`, `copyElements()` and `announce()` are exported from `@craftcms/cp`.
- The legacy `Craft` helpers (`Craft.t()`, `Craft.sendActionRequest()`, `Craft.getUrl()`, `Craft.initUiElements()` and the rest of `Craft.js`), its jQuery plugins (`$.fn.disclosureMenu()`, `$.fn.menubtn()`, `$.fn.formsubmit()`…) and `Craft.queue` are now provided by the Yii2 adapter. Core uses `@craftcms/cp` and `@craftcms/ui` modules instead.
- Removed the `Craft.FocalPoint` and `Craft.Updater` control panel JavaScript classes. The image preview now starts itself from its markup, and the updater is an Inertia page.
- `craft\web\assets\focalpoint\FocalPointAsset` now does nothing.
- Added `AuthChallengeForm`, `AssetSelectorController`, `ElementSelectorController`, `Uploads`, `createElementSelectorModal`, `highlighter`, and `registerElementSelectorController` to the `@craftcms/cp` import-map module. Control panel plugin code should import them from there; they’re no longer `Craft.*` globals, except `Craft.createElementSelectorModal` and `Craft.highlighter`, which the Yii2 adapter still provides.
- Added `t()`, `escapeHtml()`, `appendHeadHtml()`, `appendBodyHtml()`, `appendElementHtml()`, `actionClient`, `http`, `getUrl()`, `getCpUrl()`, `getActionUrl()`, `cpConfig()`, `openSlideout()`, `createElementEditor()`, `addActionsToChip()`, `loadElementThumbs()`, `openAssetImageEditor()`, and `Uploader` to the `@craftcms/cp` import-map module, replacing the `Craft.*` globals of the same names. Importing them from there keeps a plugin bundle on the control panel’s own instances rather than bundling second copies.
- The control panel's import map now publishes `@craftcms/garnish`, so plugin bundles can import its drag-and-drop, modals and menus rather than relying on the Yii2 adapter's `window.Garnish`.
- `Garnish.$scrollContainer` is now the content pane, rather than the window, from the `lg` breakpoint up. ([#21226](https://github.com/craftcms/cms/pull/21226))
- The control panel's import map now publishes `@inertiajs/vue3`, so a plugin's `router`, `usePage()`, `useForm()` and `Link` use the page the control panel mounted. Plugin bundles should leave it out of their build, along with `vue`, `@craftcms/cp` and `@craftcms/garnish`.
- Added `registerPage()`, `registerComponent()`, `registerElementDetailsPanel()`, `onBooting()`, `onBooted()`, `Assistant`, and `UiValues` to the `@craftcms/cp` import-map module, for adding a plugin's Inertia pages, components, element details panels, and AI assistant context from its own bundle. They do what `Cp.$inertia`, `Cp.$components`, `Cp.$elementDetailsPanels`, `Cp.booting()`, `Cp.booted()`, `Cp.$assistant`, and `Cp.$ui` do, with types. A guide to building control panel UI in a plugin is in Storybook, under **Plugins**.
- Added more of the control panel's helpers to the `@craftcms/cp` import-map module: `isHttpError()`, `isCancel()`, `HttpError`, and `HttpCancelledError`; `useFetch()`, `usePost()`, and `useActionClient()`; `formatDate()`, `formatNumber()`, `formatCurrency()`, and `formattingLocale()`; `toHandle()`, `toUriFormat()`, `toEnvVar()`, `asciiString()`, and `useInputGenerator()`; `useCraftData()`; `useSettingsSave()`; `useStorage()`, `useLocalStorage()`, and `useSessionStorage()`; `registerShortcut()`, `useShortcut()`, `commandShortcut()`, and `usesCommandKey()`; `broadcast()` and `onBroadcast()`; `useCpBreakpoints()`, `isRtl()`, and `startSide()`; `trapFocus()`, `focusableWithin()`, and `focusReturnFor()`; `serializeFormInputs()`, `serializeFormInputsAsObject()`, `isVisible()`, and `showCopyTextPrompt()`; `getSiteUrl()` and `elementTypeName()`; `ControllerElement` and `defineElement()`; and the types for action menus, options, sites, user groups, and form actions.
- Added `CpLink`, `CpContainer`, `Modal`, `ModalForm`, `FormActions`, `ErrorSummary`, `FieldTip`, `InlineFlash`, `CalloutReadOnly`, `PlaceholderShape`, `CodeHighlight`, `SlideoutButton`, `HtmlFragmentRenderer`, `Select`, `CheckboxGroup`, `Combobox`, `IconPicker`, and `PaginationControls` components to the `@craftcms/cp` import-map module, along with `messageTargetHeaders()` and the `ModalProps`, `ModalWidth`, `HtmlFragment`, `OpenSlideoutOptions`, and `SlideoutSaveResult` types. Each has a page in Storybook.
- Added `DataTable`, `ElementList`, `ElementChips`, and `BulkActionsBar` components to the `@craftcms/cp` import-map module, along with `useSelectable()`, `useTableRowSelection()`, `useElementList()`, `onElementChanged()`, and `refreshElementInstances()`, and the types they take.
- Added `CraftCms\Cms\Cp\Html\ElementHtml::presentation()`, which returns the data `ElementList` and `ElementChips` draw an element from.
- Added `inputName()`, `openUiModal()`, and the `UiControlPayload`, `UiNodePayload`, `UiPayload`, `UiValue`, `UiChange`, `UiChangeKind`, `UiModalOptions`, and `UiFormResponse` types to the `@craftcms/cp` import-map module, for plugins' own UI Controls and Nodes and for server-built forms shown in a modal.
- Added `useIsSlideout()`, `useScreenContext()`, `useScreenPageProps()`, `useSlideoutControl()`, and `useDetailsPanels()` to the `@craftcms/cp` import-map module, for plugin pages that also open in slideouts, closing those slideouts, and opening and closing details panels.
- Added the `TypePicker` component and the `TypePickerOption` type to the `@craftcms/cp` import-map module.
- Added the `AreaChart` component and the `ChartData`, `ChartColumn`, `ChartColumnType`, and `ChartScale` types to the `@craftcms/cp` import-map module, for drawing the data `CraftCms\Cms\Dashboard\Chart::get()` returns.
- `craft\web\assets\cp\CpAsset` no longer registers `Craft.js`, so front-end pages that register it no longer get `Craft.ui`, `Craft.cp`, or the other `Craft.*` globals. The Yii2 adapter’s `CraftCms\Yii2Adapter\View\LegacyAssets\CraftJsAsset` registers them, and depends on `CpAsset` itself.
- Deprecated the `Craft.LightSwitch`, `Craft.InfoIcon`, `Craft.ColorInput`, `Craft.PasswordInput`, `Craft.IconPicker`, `Craft.SlidePicker`, `Craft.SlideRuleInput`, and `Craft.Tooltip` control panel JavaScript classes, along with the `.infoicon` jQuery plugin. The corresponding `@craftcms/ui` web components should be used instead. 
- Deprecated the `Craft.SortableCheckboxSelect` control panel JavaScript class. `<craft-checkbox-select>` should be used instead. ([#20036](https://github.com/craftcms/cms/pull/20036))
- Control panel elements with a `data-icon` attribute, such as those in plugins’ templates and scripts, now show the matching SVG icon via `<craft-icon>` when `craftcms/yii2-adapter` is installed, since the legacy icon font is no longer loaded. Core control panel markup uses `<craft-icon>` instead. ([#20179](https://github.com/craftcms/cms/pull/20179))
- Added `CraftCms\Cms\Cp\CustomNavigations`, `CraftCms\Cms\Cp\NavCustomizer`, and `CraftCms\Cms\Cp\Data\NavNode`, for reading and applying control panel navigation customizations. ([#20247](https://github.com/craftcms/cms/pull/20247))
- Added `CraftCms\Cms\Cp\Navigation::getBaseTree()` and `getBaseTreeForGroup()`, which return the control panel navigation before any customization. ([#20247](https://github.com/craftcms/cms/pull/20247))
- The control panel nav now selects subnav items by their URL, so the `selectedSubnavItem` template variable no longer has any effect, and `craft\web\CpScreenResponseBehavior::selectedSubnavItem()` is deprecated. ([#22052](https://github.com/craftcms/cms/issues/22052), [#22062](https://github.com/craftcms/cms/pull/22062), [#22067](https://github.com/craftcms/cms/pull/22067))
- Added the `aligned` admin table appearance (`CraftCms\Cms\Cp\Enums\TableAppearance::Aligned`), which keeps a table’s outer cells’ content flush with its edges. ([#20247](https://github.com/craftcms/cms/pull/20247))
- Admin table rows can now set `_reorderable` to `false` to stay in place without a drag handle. ([#20247](https://github.com/craftcms/cms/pull/20247))

#### Drafts
- Deprecated `craft\services\Drafts`. `CraftCms\Cms\Element\Drafts` should be used instead.
- Deprecated `craft\events\DraftEvent`. One of the events extending `CraftCms\Cms\Element\Events\DraftEvent` should be used instead.
- Deprecated `craft\behaviors\DraftBehavior`. `CraftCms\Cms\Element\Concerns\Draftable` should be used instead.

#### Elements
- Added `CraftCms\Cms\Element\ElementCaches` and `CraftCms\Cms\Support\Facades\ElementCaches`.
  - Deprecated `craft\services\Elements::getIsCollectingCacheInfo()`. `CraftCms\Cms\Cache\CacheDependencyCollector::isCollecting()` should be used instead.
  - Deprecated `craft\services\Elements::startCollectingCacheInfo()`. `CraftCms\Cms\Cache\CacheDependencyCollector::start()` should be used instead.
  - Deprecated `craft\services\Elements::collectCacheTags()`. `CraftCms\Cms\Cache\CacheDependencyCollector::addTags()` should be used instead.
  - Deprecated `craft\services\Elements::setCacheExpiryDate()`. `CraftCms\Cms\Cache\CacheDependencyCollector::addExpiryDate()` should be used instead.
  - Deprecated `craft\services\Elements::collectCacheInfoForElement()`. `CraftCms\Cms\Cache\CacheDependencyCollector::addElement()` should be used instead.
  - Deprecated `craft\services\Elements::stopCollectingCacheInfo()`. `CraftCms\Cms\Cache\CacheDependencyCollector::stop()` should be used instead.
  - Deprecated `craft\services\Elements::invalidateAllCaches()`. `CraftCms\Cms\Element\ElementCaches::invalidateAll()` should be used instead.
  - Deprecated `craft\services\Elements::invalidateCachesForElementType()`. `CraftCms\Cms\Element\ElementCaches::invalidateForElementType()` should be used instead.
  - Deprecated `craft\services\Elements::invalidateCachesForElement()`. `CraftCms\Cms\Element\ElementCaches::invalidateForElement()` should be used instead.
- Added `CraftCms\Cms\Element\BulkOp\BulkOps`, `CraftCms\Cms\Element\BulkOp\BulkOpDeferrals`, and `CraftCms\Cms\Support\Facades\BulkOps`.
  - Deprecated `craft\services\Elements::getBulkOpKeys()`. `CraftCms\Cms\Element\BulkOp\BulkOps::activeKeys()` should be used instead.
  - Deprecated `craft\services\Elements::beginBulkOp()`. `CraftCms\Cms\Element\BulkOp\BulkOps::start()` should be used instead.
  - Deprecated `craft\services\Elements::resumeBulkOp()`. `CraftCms\Cms\Element\BulkOp\BulkOps::resume()` should be used instead.
  - Deprecated `craft\services\Elements::endBulkOp()`. `CraftCms\Cms\Element\BulkOp\BulkOps::end()` should be used instead.
  - Deprecated `craft\services\Elements::trackElementInBulkOps()`. `CraftCms\Cms\Element\BulkOp\BulkOps::trackElement()` should be used instead.
  - Deprecated `craft\services\Elements::ensureBulkOp()`. `CraftCms\Cms\Element\BulkOp\BulkOps::ensure()` should be used instead.
  - Deprecated `craft\events\BulkOpEvent::defer()`. `CraftCms\Cms\Element\BulkOp\BulkOps::defer()` should be used instead.
- Added `CraftCms\Cms\Element\ElementActivity`, `CraftCms\Cms\Element\Data\ElementActivity`, `CraftCms\Cms\Element\Enums\ElementActivityType`, and `CraftCms\Cms\Support\Facades\ElementActivity`.
  - Deprecated `craft\services\Elements::getRecentActivity()`. `CraftCms\Cms\Element\ElementActivity::getRecentActivity()` should be used instead.
  - Deprecated `craft\services\Elements::trackActivity()`. `CraftCms\Cms\Element\ElementActivity::trackActivity()` should be used instead.
- Added `CraftCms\Cms\Element\Actions\ElementAction`, `CraftCms\Cms\Element\ElementActions`, `CraftCms\Cms\Element\Contracts\DeleteActionInterface`, `CraftCms\Cms\Element\Contracts\ElementActionInterface`, `CraftCms\Cms\Element\Events\ElementActionPerformed`, `CraftCms\Cms\Element\Events\ElementActionPerforming`, `CraftCms\Cms\Http\Controllers\Elements\PerformElementActionController`, and `CraftCms\Cms\Support\Facades\ElementActions`.
- Added Laravel-native element action classes under `CraftCms\Cms\Element\Actions`, `CraftCms\Cms\Asset\Actions`, and `CraftCms\Cms\User\Actions`.
- Added `CraftCms\Cms\Element\Actions\ClientAction`, for element actions the control panel performs in the browser by dispatching a window event. Element types’ `defineActions()` and `CraftCms\Cms\Element\Events\ElementActionsResolving` handlers can return them alongside element actions. A client action’s `selectionCount` limits it to that many selected elements, as `ClientAction::compare()` takes two. ([#20272](https://github.com/craftcms/cms/pull/20272), [#20474](https://github.com/craftcms/cms/pull/20474))
- Added `CraftCms\Cms\Element\ElementExporters`, `CraftCms\Cms\Element\Contracts\ElementExporterInterface`, `CraftCms\Cms\Element\Exporters\ElementExporter`, `CraftCms\Cms\Http\Controllers\Elements\ElementIndex\ExportElementIndexController`, and `CraftCms\Cms\Support\Facades\ElementExporters`.
- Added Laravel-native element exporter classes under `CraftCms\Cms\Element\Exporters`.
- Deprecated `craft\errors\InvalidTypeException`. `CraftCms\Cms\Element\Exceptions\InvalidTypeException` should be used instead.
- Deprecated `craft\errors\UnsupportedSiteException`. `CraftCms\Cms\Element\Exceptions\UnsupportedSiteException` should be used instead.
- Deprecated `craft\base\ElementAction`, `craft\base\ElementActionInterface`, `craft\elements\actions\DeleteActionInterface`, and the legacy `craft\elements\actions\*` classes. The corresponding `CraftCms\Cms\Element\Actions\*`, `CraftCms\Cms\Asset\Actions\*`, and `CraftCms\Cms\User\Actions\*` classes should be used instead.
- Deprecated `craft\base\ElementExporter`, `craft\base\ElementExporterInterface`, and the legacy `craft\elements\exporters\*` classes. The corresponding `CraftCms\Cms\Element\Exporters\*` classes should be used instead.
- Removed the element action classes that only had client-side behavior, including the legacy `craft\elements\actions\Copy`, `Edit`, `View`, `PreviewAsset`, `CopyUrl`, `CopyReferenceTag`, `DownloadAssetFile`, `EditImage`, `MoveAssets`, `RenameFile`, `ReplaceFile`, `ShowInFolder`, `MoveToSection`, `NewChild`, `NewSiblingBefore`, and `NewSiblingAfter` classes. `CraftCms\Cms\Element\Actions\ClientAction` objects should be used instead. ([#20272](https://github.com/craftcms/cms/pull/20272))
- Fixed a bug where soft-deleted elements’ `trashed` property remained `false` until they were reloaded. ([#21700](https://github.com/craftcms/cms/pull/21700))

##### Validation
Craft 6 introduces a new validation system that uses Laravel's Validator instead of Yii2's model validation.

###### Added
- Added `CraftCms\Cms\Validation\Contracts\Validatable` interface for classes that support Laravel-style validation.
- Added `CraftCms\Cms\Validation\Ruleset` abstract class for defining validation rules, messages, and preparation logic.
- Added `CraftCms\Cms\Validation\Concerns\Validates` trait for simple validation support.
- Added `CraftCms\Cms\Element\Validation\ElementRules` abstract class for defining element-specific validation rules.
- Added `CraftCms\Cms\Validation\Events\ValidationRulesResolving` event for plugins to modify element validation rules.
- Added `CraftCms\Cms\Element\Validation\Rules\ElementUriRule` for validating element URIs.
- Added element-specific ruleset classes:
  - `CraftCms\Cms\Address\Validation\AddressRules`
  - `CraftCms\Cms\Asset\Validation\AssetRules`
  - `CraftCms\Cms\Entry\Validation\EntryRules`
  - `CraftCms\Cms\User\Validation\UserRules`
  - `CraftCms\Cms\Field\Elements\ContentBlockRules`
- Added `CraftCms\Cms\Asset\Validation\Rules\AssetLocationRule` for validating asset locations.
- Added `CraftCms\Cms\User\Validation\Rules\UserPasswordRule` for validating user passwords.
- Added `CraftCms\Cms\User\Validation\Rules\UsernameRule` for validating usernames.
- Added `CraftCms\Cms\Validation\Rules\UniqueCaseInsensitiveRule` for case-insensitive unique validation.
- Added `CraftCms\Cms\Validation\Rules\DisallowMb4` for disallowing 4-byte UTF-8 characters.
- Added `CraftCms\Cms\Validation\Rules\MoneyRule` for validating money values.

###### Changed
- `FieldInterface::getElementValidationRules()` has been replaced by `FieldInterface::getElementRules()` which returns rules in Laravel's validation format.
- Added `FieldInterface::prepareForElementValidation()` for preparing field values before validation.
- Validation rules are now defined as Laravel-style arrays (e.g., `['required', 'string', 'max:255']`).

###### Deprecations
- Deprecated `craft\base\Model::hasErrors()`. Use `->errors()->has($attribute)` or `->errors()->isNotEmpty()` instead.
- Deprecated `craft\base\Model::getErrors()`. Use `->errors()->get($attribute)` or `->errors()->getMessages()` instead.
- Deprecated `craft\base\Model::addErrors()`. Use `->errors()->add($attribute, $message)` instead.
- Deprecated `craft\base\Model::clearErrors()`. Use `->errors()->forget()` instead.
- Deprecated `\craft\records\ContentBlock`. `\CraftCms\Cms\Field\Models\ContentBlock` should be used instead.
- Deprecated `\craft\records\Element`. `\CraftCms\Cms\Element\Models\Element` should be used instead.
- Deprecated `\craft\records\Element_SiteSettings`. `\CraftCms\Cms\Element\Models\ElementSiteSettings` should be used instead.

#### ElementSources
- Deprecated `craft\services\ElementSources`. `CraftCms\Cms\Element\ElementSources` should be used instead.
- Deprecated `craft\events\DefineSourceSortOptionsEvent`. `CraftCms\Cms\Element\Events\ElementSourceSortOptionsResolving` should be used instead.
- Deprecated `craft\events\DefineSourceTableAttributesEvent`. `CraftCms\Cms\Element\Events\ElementSourceTableAttributesResolving` should be used instead.
- Element source headings can now have a `handle`, which gives their control panel navigation items stable IDs. ([#20247](https://github.com/craftcms/cms/pull/20247))

#### Element Queries
- Added `CraftCms\Cms\Element\Element::query()`. Static calls to element classes that aren’t macros, such as `Entry::section('news')`, return a new element query, as they do on Eloquent models. ([#20450](https://github.com/craftcms/cms/pull/20450))
- Added `CraftCms\Cms\Element\Queries\ElementQuery::toBase()`, which returns a base query builder with the query’s params applied. Element queries can be passed to Laravel query builder methods that take a subquery, such as `whereIn()`, `whereExists()`, and `joinSub()`. ([#20450](https://github.com/craftcms/cms/pull/20450))
- Added `CraftCms\Cms\Element\Queries\Events\ElementQueryPreparing` and `ElementQueryPrepared`, which are dispatched each time an element query is prepared to run, before and after its params are applied, so modules can scope every query of an element type, including its counts and pagination. ([#20705](https://github.com/craftcms/cms/issues/20705), [#20722](https://github.com/craftcms/cms/pull/20722))
- Deprecated `craft\elements\db\ElementQuery::EVENT_BEFORE_PREPARE` and `EVENT_AFTER_PREPARE`. `CraftCms\Cms\Element\Queries\Events\ElementQueryPreparing` and `ElementQueryPrepared` should be used instead. ([#20705](https://github.com/craftcms/cms/issues/20705), [#20722](https://github.com/craftcms/cms/pull/20722))
- Deprecated `craft\elements\db\ElementRelationParamParser`. `CraftCms\Cms\Database\ElementRelationParamFilter` should be used instead.
- Deprecated `craft\elements\db\NestedElementQueryInterface`. `CraftCms\Cms\Element\Queries\Contracts\NestedElementQueryInterface` should be used instead.
- Deprecated `craft\elements\db\NestedElementQueryTrait`. `CraftCms\Cms\Element\Queries\Concerns\QueriesNestedElements` should be used instead.
- Deprecated `craft\elements\db\OrderByPlaceholderExpression`. `CraftCms\Cms\Database\Expressions\OrderByPlaceholderExpression` should be used instead.
- Deprecated `\craft\elements\db\AddressQuery`. `\CraftCms\Cms\Element\Queries\AddressQuery` should be used instead.
- Deprecated `\craft\elements\db\AssetQuery` `\CraftCms\Cms\Element\Queries\AssetQuery` should be used instead.
- Deprecated `\craft\elements\db\ContentBlockQuery` `\CraftCms\Cms\Element\Queries\ContentBlockQuery` should be used instead.
- Deprecated `\craft\elements\db\ElementQuery` `\CraftCms\Cms\Element\Queries\ElementQuery` should be used instead.
- Deprecated `\craft\elements\db\ElementQueryInterface`
- Deprecated `\craft\elements\db\EntryQuery` `\CraftCms\Cms\Element\Queries\EntryQuery` should be used instead.
- Deprecated `\craft\elements\db\UserQuery` `\CraftCms\Cms\Element\Queries\UserQuery` should be used instead.
- Removed `craft\elements\db\ElementQuery::beforePrepare()`. `CraftCms\Cms\Element\Queries\ElementQuery::elementQueryBeforeQuery()` should be overridden instead. ([#19838](https://github.com/craftcms/cms/pull/19838))
- Removed `craft\elements\db\ElementQuery::joinElementTable()`. Element queries should now declare their element table via the `$table` property, which is joined automatically. ([#19838](https://github.com/craftcms/cms/pull/19838))
- Removed `craft\elements\db\ElementQuery::$subQuery`. Element queries are now a single query, so joins and conditions should be applied to `$query`. ([#19838](https://github.com/craftcms/cms/pull/19838))

#### Entries & Entry Types
- Updated entry type table pagination to return Laravel-style pagination metadata and use the `pageTrigger` query parameter.
- Deprecated `craft\services\Entries`. `CraftCms\Cms\Entry\Entries` and `CraftCms\Cms\Entry\EntryTypes` should be used instead.
- Deprecated `craft\models\EntryType`. `CraftCms\Cms\Entry\Data\EntryType` should be used instead.
- Deprecated `craft\records\EntryType`. `CraftCms\Cms\Entry\Models\EntryType` should be used instead.
- Deprecated `craft\records\Entry`. `CraftCms\Cms\Entry\Models\Entry` should be used instead.
- Deprecated `CraftCms\Cms\Entry\Elements\Entry::metaFieldsHtml()`. `metaFieldsNodes()` should be used instead. Entries’ editor sidebar is built from `metaFieldsNodes()`, and `CraftCms\Cms\Entry\Events\EntryMetaFieldsResolving` (and `craft\elements\Entry::EVENT_DEFINE_META_FIELDS`) listeners get its UI nodes rather than HTML. ([#20846](https://github.com/craftcms/cms/issues/20846))
- Deprecated `craft\errors\EntryTypeNotFoundException`. `CraftCms\Cms\Entry\Exceptions\EntryTypeNotFoundException` should be used instead.
- Deprecated `craft\events\EntryTypeEvent`. One of these should be used instead:
  - `craft\services\Entries::EVENT_BEFORE_DELETE_ENTRY_TYPE` => `CraftCms\Cms\Entry\Events\EntryTypeDeleting`
  - `craft\services\Entries::EVENT_BEFORE_APPLY_ENTRY_TYPE_DELETE` => `CraftCms\Cms\Entry\Events\EntryTypeDeletionApplying`
  - `craft\services\Entries::EVENT_AFTER_DELETE_ENTRY_TYPE` => `CraftCms\Cms\Entry\Events\EntryTypeDeleted`
  - `craft\services\Entries::EVENT_BEFORE_SAVE_ENTRY_TYPE` => `CraftCms\Cms\Entry\Events\EntryTypeSaving`
  - `craft\services\Entries::EVENT_AFTER_SAVE_ENTRY_TYPE` => `CraftCms\Cms\Entry\Events\EntryTypeSaved`
- Removed `craft\controllers\EntriesController`. The following controllers now implement this functionality:
  - `CraftCms\Cms\Http\Controllers\Entries\CreateEntryController`
  - `CraftCms\Cms\Http\Controllers\Entries\EntriesIndexController`
  - `CraftCms\Cms\Http\Controllers\Entries\MoveEntryToSectionController`
  - `CraftCms\Cms\Http\Controllers\Entries\StoreEntryController`
- Removed `craft\controllers\EntryTypesController` in favor of `CraftCms\Cms\Http\Controllers\Settings\EntryTypesController`
- Removed `craft\console\controllers\EntryTypesController` in favor of:
  - `CraftCms\Cms\Entry\Commands\MergeEntryTypesCommand`

#### Fields
- Added `CraftCms\Cms\Field\Contracts\FieldInterface::uiErrors()`, which fields that show nested elements’ fields, such as Matrix and Content Block fields, can use to show the nested elements’ validation errors on those fields in the element editor. ([#20522](https://github.com/craftcms/cms/pull/20522))
- Updated field index pagination to return Laravel-style pagination metadata and use the configured `pageTrigger` query parameter.
- Added `CraftCms\Cms\Field\Concerns\ProvidesAssetSettings`, which gives fields that select or upload assets, such as rich text editors, the Markdown field’s “Available Volumes”, “Show unpermitted volumes”, “Selectable Assets Condition”, and “Upload Volume” settings, and resolves them into the asset sources, selection condition, and upload folder for the field’s input. ([#20521](https://github.com/craftcms/cms/pull/20521))
- Removed `craft\controllers\FieldsController` in favor of `CraftCms\Cms\Http\Controllers\FieldsController`.
- Removed `craft\controllers\MatrixController`. `CraftCms\Cms\Http\Controllers\MatrixController` should be used instead.
- Removed `craft\controllers\RelationalFieldsController`. `CraftCms\Cms\Http\Controllers\RelationalFieldsController` should be used instead.
- Deprecated `craft\errors\InvalidFieldException`. `CraftCms\Cms\Field\Exceptions\InvalidFieldException` should be used instead.
- Deprecated `craft\fields\data\ColorData`. `CraftCms\Cms\Field\Data\ColorData` should be used instead.
- Deprecated `craft\fields\data\IconData`. `CraftCms\Cms\Field\Data\IconData` should be used instead.
- Deprecated `craft\fields\data\JsonData`. `CraftCms\Cms\Field\Data\JsonData` should be used instead.
- Deprecated `craft\fields\data\LinkData`. `CraftCms\Cms\Field\Data\LinkData` should be used instead.
- Deprecated `craft\fields\data\MultiOptionsFieldData`. `CraftCms\Cms\Field\Data\MultiOptionsFieldData` should be used instead.
- Deprecated `craft\fields\data\OptionData`. `CraftCms\Cms\Field\Data\OptionData` should be used instead.
- Deprecated `craft\fields\data\SingleOptionFieldData`. `CraftCms\Cms\Field\Data\SingleOptionFieldData` should be used instead.
- Deprecated `craft\fields\linktypes\Asset`. `CraftCms\Cms\Field\LinkTypes\Asset` should be used instead.
- Deprecated `craft\fields\linktypes\BaseElementLinkType`. `CraftCms\Cms\Field\LinkTypes\BaseElementLinkType` should be used instead.
- Deprecated `craft\fields\linktypes\BaseLinkType`. `CraftCms\Cms\Field\LinkTypes\BaseLinkType` should be used instead.
- Deprecated `craft\fields\linktypes\BaseTextLinkType`. `CraftCms\Cms\Field\LinkTypes\BaseTextLinkType` should be used instead.
- Deprecated `craft\fields\linktypes\Category`, which is now provided by the Yii adapter. Categories should be converted to entries with `php craft entrify/categories`.
- Deprecated `craft\fields\linktypes\Email`. `CraftCms\Cms\Field\LinkTypes\Email` should be used instead.
- Deprecated `craft\fields\linktypes\Entry`. `CraftCms\Cms\Field\LinkTypes\Entry` should be used instead.
- Deprecated `craft\fields\linktypes\Phone`. `CraftCms\Cms\Field\LinkTypes\Phone` should be used instead.
- Deprecated `craft\fields\linktypes\Sms`. `CraftCms\Cms\Field\LinkTypes\Sms` should be used instead.
- Deprecated `craft\fields\linktypes\Url`. `CraftCms\Cms\Field\LinkTypes\Url` should be used instead.
- Deprecated `craft\fields\Addresses`. `CraftCms\Cms\Field\Addresses` should be used instead.
- Deprecated `craft\fields\Assets`. `CraftCms\Cms\Field\Assets` should be used instead.
- Deprecated `craft\fields\BaseOptionsField`. `CraftCms\Cms\Field\BaseOptionsField` should be used instead.
- Deprecated `craft\fields\BaseRelationField`. `CraftCms\Cms\Field\BaseRelationField` should be used instead.
- Deprecated `craft\fields\ButtonGroup`. `CraftCms\Cms\Field\ButtonGroup` should be used instead.
- Deprecated `craft\fields\Categories`, which is now provided by the Yii adapter. `php craft entrify/categories` converts category groups to sections, and Categories fields to Entries fields.
- Deprecated `craft\fields\Checkboxes`. `CraftCms\Cms\Field\Checkboxes` should be used instead.
- Deprecated `craft\fields\Color`. `CraftCms\Cms\Field\Color` should be used instead.
- Deprecated `craft\fields\ContentBlock`. `CraftCms\Cms\Field\ContentBlock` should be used instead.
- Deprecated `craft\fields\Country`. `CraftCms\Cms\Field\Country` should be used instead.
- Deprecated `craft\fields\Date`. `CraftCms\Cms\Field\Date` should be used instead.
- Deprecated `craft\fields\Dropdown`. `CraftCms\Cms\Field\Dropdown` should be used instead.
- Deprecated `craft\fields\Email`. `CraftCms\Cms\Field\Email` should be used instead.
- Deprecated `craft\fields\Entries`. `CraftCms\Cms\Field\Entries` should be used instead.
- Deprecated `craft\fields\Icon`. `CraftCms\Cms\Field\Icon` should be used instead.
- Deprecated `craft\fields\Json`. `CraftCms\Cms\Field\Json` should be used instead.
- Deprecated `craft\fields\Lightswitch`. `CraftCms\Cms\Field\Lightswitch` should be used instead.
- Deprecated `craft\fields\Link`. `CraftCms\Cms\Field\Link` should be used instead.
- Deprecated `craft\fields\Matrix`. `CraftCms\Cms\Field\Matrix` should be used instead.
- Deprecated `craft\fields\MissingField`. `CraftCms\Cms\Field\MissingField` should be used instead.
- Deprecated `craft\fields\Money`. `CraftCms\Cms\Field\Money` should be used instead.
- Deprecated `craft\fields\MultiSelect`. `CraftCms\Cms\Field\MultiSelect` should be used instead.
- Deprecated `craft\fields\Number`. `CraftCms\Cms\Field\Number` should be used instead.
- Deprecated `craft\fields\PlainText`. `CraftCms\Cms\Field\PlainText` should be used instead.
- Deprecated `craft\fields\RadioButtons`. `CraftCms\Cms\Field\RadioButtons` should be used instead.
- Deprecated `craft\fields\Range`. `CraftCms\Cms\Field\Range` should be used instead.
- Deprecated `craft\fields\Table`. `CraftCms\Cms\Field\Table` should be used instead.
- Deprecated `craft\fields\Tags`, which is now provided by the Yii adapter. `php craft entrify/tags` converts tag groups to sections, and Tags fields to Entries fields.
- Deprecated `craft\fields\Time`. `CraftCms\Cms\Field\Time` should be used instead.
- Deprecated `craft\fields\Users`. `CraftCms\Cms\Field\Users` should be used instead.
- Deprecated `craft\services\Fields`. `CraftCms\Cms\Field\Fields` should be used instead.
- Deprecated `craft\base\CrossSiteCopyableFieldInterface`, which no longer has any effect. Field values are copied between sites on the Compare screen, for fields whose UI controls implement `CraftCms\Cms\Ui\Contracts\ReadableValueControl` and `CraftCms\Cms\Ui\Contracts\WritableValueControl`. ([#20384](https://github.com/craftcms/cms/pull/20384))
- Craft’s field types, other than relation fields, no longer implement Craft 5’s `inputHtml()` methods, and link types no longer have an `inputHtml()` method. Built-in fields render through `uiControl()`, so calling `getInputHtml()` or `getInlineInputHtml()` on them through the Yii adapter no longer returns their input. Plugin fields that extend a built-in field type render its UI control in element edit forms, unless they implement their own `inputHtml()`, `getInputHtml()`, or `getInlineInputHtml()`. ([#20518](https://github.com/craftcms/cms/pull/20518))

#### GQL
- Deprecated `\craft\records\GqlSchema`. `\CraftCms\Cms\Gql\Models\GqlSchema` should be used instead.
- Deprecated `\craft\records\GqlToken`. `\CraftCms\Cms\Gql\Models\GqlToken` should be used instead.

#### HTTP
- Deprecated `craft\filters\BasicHttpAuthLogin`. Use the `auth.basic` middleware instead. (see https://laravel.com/docs/12.x/authentication#http-basic-authentication)
- Deprecated `craft\filters\BasicHttpAuthStatic`. Use the `auth.basic` middleware instead. (see https://laravel.com/docs/12.x/authentication#http-basic-authentication)
- Deprecated `craft\filters\BasicHttpAuthTrait`. Use the `auth.basic` middleware instead. (see https://laravel.com/docs/12.x/authentication#http-basic-authentication)
- Deprecated `craft\filters\Cors`. Use Laravel's CORS settings instead. (see https://laravel.com/docs/12.x/routing#cors)
- Deprecated `craft\filters\Headers`. Use Laravel middleware instead. (see https://laravel.com/docs/middleware)
- Deprecated `craft\filters\ConditionalFilterTrait`.
- Deprecated `craft\filters\SiteFilterTrait`.
- Deprecated `craft\filters\UtilityAccess`.
- Removed `craft\controllers\AppController::actionLicensingIssues()`. `CraftCms\Cms\Http\Middleware\EnforceLicenses` should be used instead.
- Removed `craft\controllers\AppController::actionHealthCheck()`. `CraftCms\Cms\Http\Controllers\App\HealthCheckController` should be used instead.
- Removed `craft\controllers\AppController::actionGetCpAlerts()` and `actionShunCpAlert()`. `CraftCms\Cms\Http\Controllers\App\CpAlertsController` should be used instead.
- Removed `craft\controllers\AppController::actionIconPickerOptions()`. Use `CraftCms\Cms\Http\Controllers\IconController::pickerOptions()` instead.
- Removed `craft\controllers\AppController::actionSetLicenseShunCookie()`. `CraftCms\Cms\Http\Controllers\App\LicensesController::setShunCookie()` should be used instead.
- Removed `craft\controllers\AppController::actionGetPluginLicenseInfo()` and `actionUpdatePluginLicense()`. `CraftCms\Cms\Http\Controllers\App\PluginsController` should be used instead.
- Removed `craft\controllers\AppController::actionBrokenImage()`. `CraftCms\Cms\Http\Middleware\ShowBrokenImage` should be used instead.
- Removed `craft\controllers\AppController::actionRenderElements()` and `actionRenderComponents()`. `CraftCms\Cms\Http\Controllers\App\RenderController` should be used instead.
- Removed `craft\controllers\NotFoundController`. Laravel's exception handling should be used instead.
- Removed the header-setting logic in `craft\web\Application`. The new `\CraftCms\Cms\Http\Middleware\SetHeaders` middleware handles this functionality.
- Removed the licensing issues screen logic in `craft\web\Application`. The new `\CraftCms\Cms\Http\Middleware\EnforceLicenses` middleware handles this functionality.
- Removed `craft\controllers\AppController::actionTryEdition()` in favor of `CraftCms\Cms\Http\Controllers\EditionController`.

#### Mail
- Added `CraftCms\Cms\Email\Commands\SendTestMailCommand`.
- Added `CraftCms\Cms\Email\Mailables\CraftMailable`, a base mailable class that automatically applies project config email settings (from, replyTo, mailer) with site-specific overrides.
- Added `CraftCms\Cms\SystemMessage\Mailables\SystemMessageMailable`.
- Deprecated `Craft::$app->getMailer()`. Laravel mailers/drivers and `CraftCms\Cms\SystemMessage\SystemMessages::mailable()` should be used instead.
- Deprecated `craft\mail\Mailer`. Laravel mailers/drivers and `CraftCms\Cms\SystemMessage\SystemMessages::mailable()` should be used instead.
- Deprecated `craft\helpers\MailerHelper`. Laravel mail configuration and drivers should be used instead.
- Deprecated `craft\mail\Mailer::$template`, `craft\mail\Mailer::$siteOverrides`, `craft\models\MailSettings::$template`, and `craft\models\MailSettings::$siteOverrides`. Laravel mailable views and environment-specific Laravel mailers should be used instead.

#### Migrations
- Deprecated `craft\db\Migration`. `CraftCms\Cms\Database\Migration` should be used instead.
- Deprecated `craft\db\MigrationManager`
- Removed `craft\helpers\MigrationHelper` as it was deprecated since 4.0.0.
- Removed `craft\console\controllers\InstallController` in favor of:
  - `CraftCms\Cms\Console\Commands\Install\InstallCommand`
  - `CraftCms\Cms\Console\Commands\Install\InstallCheckCommand`
- Removed `craft\console\controllers\MigrateController` in favor of:
  - `CraftCms\Cms\Database\Commands\MigrateCommand`
- Removed `craft\console\controllers\UpController` in favor of:
  - `CraftCms\Cms\Console\Commands\UpCommand`

#### Request
- Added `Request::isPreview()` macro for detecting preview requests.
- Added `Request::isCpRequest()`, `Request::isSiteRequest()`, `Request::isActionRequest()`, `Request::actionSegments()`, `Request::actionSegmentsToRoute()`, `Request::duplicateWithUri()`, `Request::getToken()`, and `Request::getSigned()` macros.
- Deprecated `craft\web\Request::getPreviewParam()`. `getIsPreview()` should be used instead. ([#21673](https://github.com/craftcms/cms/pull/21673))

#### Security
- Added `CraftCms\Cms\Support\Security`.
- Added `CraftCms\Cms\Support\Facades\Security`.
- Added `CraftCms\Cms\Http\Middleware\AddLogContext`.
- Added `CraftCms\Cms\Http\RequestBodyLogProcessor`.
- Deprecated `Craft::$app->getSecurity()` in favor of Laravel's Hash and Crypt facades, or `CraftCms\Cms\Support\Facades\Security`.

#### Updates
The `craft\services\Updates` internal service has been removed. `CraftCms\Cms\Update\Updates` should be used instead.

Moved the following controllers:
- `craft\controllers\ConfigSyncController` => `CraftCms\Cms\Http\Controllers\ConfigSyncController`
- `craft\controllers\InstallController` => `CraftCms\Cms\Http\Controllers\InstallController`
- `craft\controllers\AppController::actionMigrate()` => `CraftCms\Cms\Http\Controllers\MigrateController`
- `craft\controllers\PluginStoreController` => `CraftCms\Cms\Http\Controllers\PluginStore\PluginStoreController`
- `craft\controllers\PluginStore\InstallController` => `CraftCms\Cms\Http\Controllers\PluginStore\InstallController`
- `craft\controllers\PluginStore\RemoveController` => `CraftCms\Cms\Http\Controllers\PluginStore\RemoveController`
- `craft\controllers\UpdaterController` => `CraftCms\Cms\Http\Controllers\Updates\UpdaterController`
- `craft\controllers\AppController::actionCheckForUpdates()` and `actionCacheUpdates()` => `CraftCms\Cms\Http\Controllers\Updates\UpdatesController`
- `craft\console\controllers\UpdateController` in favor of these commands:
  - `CraftCms\Cms\Update\Commands\UpdateCommand`
  - `CraftCms\Cms\Update\Commands\ComposerInstallCommand`
  - `CraftCms\Cms\Update\Commands\InfoCommand`

###### Deprecations & removals
- Deprecated `craft\helpers\Update`. The only method was `checkPhpConstraint` which is now available on `CraftCms\Cms\Support\PHP::checkConstraint()`
- Removed `craft\helpers\Install`. `CraftCms\Cms\Site\Concerns\SiteDefaults` should be used instead.
- Removed `craft\events\UpdateReleaseEvent` in favor of `CraftCms\Cms\Update\Events\CriticalUpdateReleased`
- Removed `craft\models\Update`. `CraftCms\Cms\Update\Data\Update` should be used instead.
- Removed `craft\models\UpdateRelease`. `CraftCms\Cms\Update\Data\UpdateRelease` should be used instead.
- Removed `craft\models\Updates`. `CraftCms\Cms\Update\Data\Updates` should be used instead.

##### Users
- Removed `craft\console\controllers\UsersController` in favor of the following commands (signatures are the same):
  - `CraftCms\Cms\User\Commands\ActivationUrlCommand`
  - `CraftCms\Cms\User\Commands\CreateCommand`
  - `CraftCms\Cms\User\Commands\DeleteCommand`
  - `CraftCms\Cms\User\Commands\ImpersonateCommand`
  - `CraftCms\Cms\User\Commands\ListAdminsCommand`
  - `CraftCms\Cms\User\Commands\LogoutAllCommand`
  - `CraftCms\Cms\User\Commands\PasswordResetUrlCommand`
  - `CraftCms\Cms\User\Commands\Remove2faCommand`
  - `CraftCms\Cms\User\Commands\SetPasswordCommand`
  - `CraftCms\Cms\User\Commands\UnlockCommand`

#### Project Config
- Deprecated `craft\services\ProjectConfig`. `CraftCms\Cms\ProjectConfig\ProjectConfig` should be used instead.
- Deprecated `craft\services\ProjectConfig::getAreConfigSchemaVersionsCompatible()`. `CraftCms\Cms\ProjectConfig\ProjectConfig::getIsConfigCompatible()` should be used instead. ([#21739](https://github.com/craftcms/cms/pull/21739))
- Removed `craft\base\ApplicationTrait::$schemaVersion`, `craft\base\ApplicationTrait::getInstalledSchemaVersion()`, `craft\models\Info::$schemaVersion`, and `craft\services\ProjectConfig::PATH_SCHEMA_VERSION`. ([#21739](https://github.com/craftcms/cms/pull/21739))
- Removed `craft\controllers\ProjectConfigController` in favor of `CraftCms\Cms\Http\Controllers\Utilities\ProjectConfigController`
- Removed `craft\console\controllers\PcController` & `craft\console\controllers\ProjectConfigController` in favor of the following commands:
  - `CraftCms\Cms\ProjectConfig\Commands\ApplyCommand`
  - `CraftCms\Cms\ProjectConfig\Commands\DiffCommand`
  - `CraftCms\Cms\ProjectConfig\Commands\ExportCommand`
  - `CraftCms\Cms\ProjectConfig\Commands\GetCommand`
  - `CraftCms\Cms\ProjectConfig\Commands\RebuildCommand`
  - `CraftCms\Cms\ProjectConfig\Commands\RemoveCommand`
  - `CraftCms\Cms\ProjectConfig\Commands\SetCommand`
  - `CraftCms\Cms\ProjectConfig\Commands\TouchCommand`
  - `CraftCms\Cms\ProjectConfig\Commands\WriteCommand`
  - All commands can be called using either `php craft project-config` or `php craft pc`
- Deprecated `craft\events\ConfigEvent` in favor of the following events:
  - `CraftCms\Cms\ProjectConfig\Events\ProjectConfigItemAdding`
  - `CraftCms\Cms\ProjectConfig\Events\ItemAdded`
  - `CraftCms\Cms\ProjectConfig\Events\ProjectConfigItemUpdated`
  - `CraftCms\Cms\ProjectConfig\Events\ItemUpdated`
  - `CraftCms\Cms\ProjectConfig\Events\ProjectConfigItemRemoved`
  - `CraftCms\Cms\ProjectConfig\Events\ItemRemoved`
- Deprecated `craft\services\ProjectConfig::EVENT_AFTER_APPLY_CHANGES`
  - Added `CraftCms\Cms\ProjectConfig\Events\ChangesApplied`
- Deprecated `craft\services\ProjectConfig::EVENT_AFTER_WRITE_YAML_FILES`
- Added `CraftCms\Cms\ProjectConfig\Events\YamlFilesWritten`
- Deprecated `craft\services\ProjectConfig::EVENT_REBUILD`
  - Added `CraftCms\Cms\ProjectConfig\Events\ProjectConfigRebuilt`
- Removed `craft\errors\BusyResourceException` in favor of `CraftCms\Cms\ProjectConfig\Exceptions\BusyResourceException`
- Removed `craft\errors\StaleResourceException` in favor of `CraftCms\Cms\ProjectConfig\Exceptions\StaleResourceException`
- Added `CraftCms\Cms\ProjectConfig\Exceptions\ReadonlyException`
- Added `CraftCms\Cms\ProjectConfig\Exceptions\ProjectConfigWriteException`, which `ConfigStorage::writeYaml()` throws when the YAML files can’t be written. ([#20547](https://github.com/craftcms/cms/pull/20547))
- Removed `craft\models\ProjectConfigData` in favor of `CraftCms\Cms\ProjectConfig\Data\ProjectConfigData`
- Removed `craft\models\ReadOnlyProjectConfigData` in favor of `CraftCms\Cms\ProjectConfig\Data\ReadOnlyProjectConfigData`
- Deprecated `craft\helpers\ProjectConfig`. `CraftCms\Cms\ProjectConfig\ProjectConfigHelper` should be used instead.

#### Revisions
- Deprecated `craft\services\Revisions`. `CraftCms\Cms\Element\Revisions` should be used instead.
- Deprecated `craft\events\RevisionEvent`. One of the events extending `CraftCms\Cms\Element\Events\RevisionEvent` should be used instead.
- Deprecated `craft\behaviors\RevisionBehavior`. `CraftCms\Cms\Element\Concerns\Revisionable` should be used instead.

#### Routes
- Deprecated `craft\services\Routes`. `CraftCms\Cms\Route\Routes` should be used instead.
- Added `CraftCms\Cms\Route\RedirectRule` and `CraftCms\Cms\Route\Events\Redirecting`, the Laravel equivalents of `craft\web\RedirectRule` and `craft\web\ErrorHandler::EVENT_BEFORE_REDIRECT`, which still work. ([#20448](https://github.com/craftcms/cms/pull/20448))

#### Search
- Added `CraftCms\Cms\Support\Facades\Search`.
- Deprecated `craft\services\Search`. `CraftCms\Cms\Search\Search` should be used instead.
- Deprecated `Craft::$app->getSearch()`. `CraftCms\Cms\Support\Facades\Search` or `app(CraftCms\Cms\Search\Search::class)` should be used instead.
- Deprecated `craft\search\SearchQuery`. `CraftCms\Cms\Search\SearchQuery` should be used instead.
- Deprecated `craft\search\SearchQueryTerm`. `CraftCms\Cms\Search\SearchQueryTerm` should be used instead.
- Deprecated `craft\search\SearchQueryTermGroup`. `CraftCms\Cms\Search\SearchQueryTermGroup` should be used instead.
- Deprecated `craft\events\SearchEvent` in favor of the following new events:
  - `craft\services\Search::EVENT_BEFORE_SEARCH` => `CraftCms\Cms\Search\Events\SearchStarting`
  - `craft\services\Search::EVENT_AFTER_SEARCH` => `CraftCms\Cms\Search\Events\SearchScoresResolving` and `CraftCms\Cms\Search\Events\SearchPerformed`
  - `craft\services\Search::EVENT_BEFORE_SCORE_RESULTS` => `CraftCms\Cms\Search\Events\SearchResultsResolving` and `CraftCms\Cms\Search\Events\SearchScoresResolving`
- Deprecated `craft\events\IndexKeywordsEvent`. `CraftCms\Cms\Search\Events\KeywordsIndexing` should be used instead.

#### Sections
- Updated section index pagination to return Laravel-style pagination metadata and use the configured `pageTrigger` query parameter.
- Deprecated the section related methods in `craft\services\Entries`. `CraftCms\Cms\Section\Sections` should be used instead.
- Deprecated `craft\models\Section`. `CraftCms\Cms\Section\Data\Section` should be used instead.
- Deprecated `craft\records\Section`. `CraftCms\Cms\Section\Models\Section` should be used instead.
- Deprecated `craft\models\Section_SiteSettings`. `CraftCms\Cms\Section\Data\SectionSiteSettings` should be used instead.
- Deprecated `craft\records\Section_SiteSettings`. `CraftCms\Cms\Section\Models\SectionSiteSettings` should be used instead.
- Deprecated `craft\events\SectionEvent`. One of these should be used instead:
  - `craft\services\Entries::EVENT_BEFORE_DELETE_SECTION` => `CraftCms\Cms\Section\Events\SectionDeleting`
  - `craft\services\Entries::EVENT_BEFORE_APPLY_SECTION_DELETE` => `CraftCms\Cms\Section\Events\SectionDeletionApplying`
  - `craft\services\Entries::EVENT_AFTER_DELETE_SECTION` => `CraftCms\Cms\Section\Events\SectionDeleted`
  - `craft\services\Entries::EVENT_BEFORE_SAVE_SECTION` => `CraftCms\Cms\Section\Events\SectionSaving`
  - `craft\services\Entries::EVENT_AFTER_SAVE_SECTION` => `CraftCms\Cms\Section\Events\SectionSaved`
- Removed `craft\controllers\SectionsController` in favor of `CraftCms\Cms\Http\Controllers\Settings\SectionsController`
- Removed `craft\console\controllers\SectionsController` in favor of:
  - `CraftCms\Cms\Section\Commands\CreateCommand`
  - `CraftCms\Cms\Section\Commands\DeleteCommand`
- Added `CraftCms\Cms\Section\Enums\DefaultPlacement`
- Added `CraftCms\Cms\Section\Enums\SectionType`
- Deprecated `craft\errors\SectionNotFoundException`. `CraftCms\Cms\Section\Exceptions\SectionNotFoundException` should be used instead.

#### Sites
- Deprecated `craft\services\Sites`. `CraftCms\Cms\Site\Sites` should be used instead.
- Deprecated `craft\models\Site`. `CraftCms\Cms\Site\Data\Site` should be used instead.
- Deprecated `craft\models\SiteGroup`. `CraftCms\Cms\Site\Data\SiteGroup` should be used instead.
- Deprecated `craft\records\Site`. `CraftCms\Cms\Site\Models\Site` should be used instead.
- Deprecated `craft\records\SiteGroup`. `CraftCms\Cms\Site\Models\SiteGroup` should be used instead.
- Deprecated `craft\events\SiteEvent`. One of `CraftCms\Cms\Site\Events\*` should be used instead.
- Deprecated `craft\events\DeleteSiteEvent`. One of `CraftCms\Cms\Site\Events\SiteDeleting` or `CraftCms\Cms\Site\Events\SiteDeleted` should be used instead.
- Deprecated `craft\events\ReorderSitesEvent`. One of `CraftCms\Cms\Site\Events\SitesReordering` or `CraftCms\Cms\Site\Events\SitesReordered` should be used instead.
- Deprecated `craft\events\SiteGroupEvent`. One of `CraftCms\Cms\Site\Events\*` should be used instead.
- Deprecated `craft\errors\SiteNotFoundException`. `CraftCms\Cms\Site\Exceptions\SiteNotFoundException` should be used instead.
- Deprecated `craft\errors\SiteGroupNotFoundException`.
- Removed `craft\controllers\SitesController` in favor of:
  - `CraftCms\Cms\Http\Controllers\Settings\SitesController`
  - `CraftCms\Cms\Http\Controllers\Settings\SiteGroupsController`

#### Structures
- Deprecated `craft\services\Structures`. `CraftCms\Cms\Structure\Structures` should be used instead.
- Deprecated `craft\models\Structure`. `CraftCms\Cms\Structure\Data\Structure` should be used instead.
- Deprecated `craft\records\Structure`. `CraftCms\Cms\Structure\Models\Structure` should be used instead.
- Deprecated `craft\records\StructureElement`. `CraftCms\Cms\Structure\Models\StructureElement` should be used instead.
- Replaced `craft\controllers\StructuresController`. `CraftCms\Cms\Http\Controllers\StructuresController`.
- Replaced the `utils/repair/section-structure` and `utils/repair/category-group-structure` commands (`craft\console\controllers\utils\RepairController`) with:
  - `CraftCms\Cms\Structure\Commands\RepairSectionStructureCommand`
  - `CraftCms\Yii2Adapter\Console\RepairCategoryGroupStructureCommand`, provided by the Yii adapter

#### System Messages
- Deprecated `craft\services\SystemMessages`. `CraftCms\Cms\SystemMessage\SystemMessages` should be used instead.
- Deprecated `craft\models\SystemMessage` and `craft\records\SystemMessage`. `CraftCms\Cms\SystemMessage\Models\SystemMessage` should be used instead.
- Replaced `craft\controllers\SystemMessagesController` with `CraftCms\Cms\Http\Controllers\Utilities\SystemMessagesController`
- System messages can now list the Twig variables they’re rendered with via a `variables` attribute, which the System Messages utility suggests while editing. Added `CraftCms\Cms\SystemMessage\SystemMessages::getTemplateVariables()`. ([#19946](https://github.com/craftcms/cms/pull/19946))

#### Tokens
- Deprecated `craft\services\Tokens`. `CraftCms\Cms\RouteToken\RouteTokens` should be used instead.
- Deprecated `craft\records\Token`. `CraftCms\Cms\RouteToken\Model\RouteToken` should be used instead.

#### Twig
- Added `CraftCms\Cms\Twig\Twig` service for managing Twig environments, replacing the Twig management logic previously in `craft\web\View`.
- Added `CraftCms\Cms\View\TemplateManager` and the `CraftCms\Cms\Support\Facades\Template` facade for rendering templates, replacing the rendering logic previously in `craft\web\View`.
- Added `CraftCms\Cms\View\PageLifecycle` for managing the page rendering lifecycle (head/body placeholder replacement), replacing the page lifecycle logic previously in `craft\web\View`.
- Added `CraftCms\Cms\Support\Facades\Twig` facade, resolving to `CraftCms\Cms\Twig\Twig`.
- Added `CraftCms\Cms\Twig\Environment`, moved from `craft\web\twig\Environment`.
- Added `CraftCms\Cms\View\TemplateResolver`.
- Added `CraftCms\Cms\Twig\TemplateLoader`.
- Added `CraftCms\Cms\Twig\Compiler`. ([#21114](https://github.com/craftcms/cms/pull/21114))
- Added `CraftCms\Cms\Twig\Exceptions\TemplateLoaderException`.
- Added helper functions in the `CraftCms\Cms` namespace: `template()`, `sandboxedTemplate()`, `pageTemplate()`, `renderString()`, `renderSandboxedString()`, `renderObjectTemplate()`, `renderSandboxedObjectTemplate()`.
- Deprecated `craft\web\View::getTwig()`. `CraftCms\Cms\Twig\Twig::get()` should be used instead.
- Deprecated `craft\web\View::setTwig()`. `CraftCms\Cms\Twig\Twig::set()` should be used instead.
- Deprecated `craft\web\View::createTwig()`. `CraftCms\Cms\Twig\Twig::create()` should be used instead.
- Deprecated `craft\web\View::registerCpTwigExtension()`. `CraftCms\Cms\Twig\Twig::registerExtension()` should be used instead.
- Deprecated `craft\web\View::registerSiteTwigExtension()`. `CraftCms\Cms\Twig\Twig::registerExtension()` should be used instead.
- Deprecated `craft\web\View::registerTwigExtension()`. `CraftCms\Cms\Twig\Twig::registerExtension()` should be used instead.
- Deprecated `craft\web\View::renderTemplate()`. `CraftCms\Cms\View\TemplateManager::renderTemplate()` or the `template()` helper should be used instead.
- Deprecated `craft\web\View::renderSandboxedTemplate()`. `CraftCms\Cms\View\TemplateManager::renderSandboxedTemplate()` or the `sandboxedTemplate()` helper should be used instead.
- Deprecated `craft\web\View::renderPageTemplate()`. `CraftCms\Cms\View\TemplateManager::renderPageTemplate()` or the `pageTemplate()` helper should be used instead.
- Deprecated `craft\web\View::renderString()`. `CraftCms\Cms\View\TemplateManager::renderString()` or the `renderString()` helper should be used instead.
- Deprecated `craft\web\View::renderSandboxedString()`. `CraftCms\Cms\View\TemplateManager::renderSandboxedString()` or the `renderSandboxedString()` helper should be used instead.
- Deprecated `craft\web\View::renderObjectTemplate()`. `CraftCms\Cms\View\TemplateManager::renderObjectTemplate()` or the `renderObjectTemplate()` helper should be used instead.
- Deprecated `craft\web\View::renderSandboxedObjectTemplate()`. `CraftCms\Cms\View\TemplateManager::renderSandboxedObjectTemplate()` or the `renderSandboxedObjectTemplate()` helper should be used instead.
- Deprecated `craft\web\View::normalizeObjectTemplate()`. `CraftCms\Cms\View\TemplateManager::normalizeObjectTemplate()` should be used instead.
- Deprecated `craft\web\View::getIsRenderingTemplate()`. `CraftCms\Cms\View\TemplateManager::isRenderingTemplate` should be used instead.
- Deprecated `craft\web\View::getIsRenderingPageTemplate()`. `CraftCms\Cms\View\TemplateManager::isRenderingPageTemplate` should be used instead.
- Deprecated `craft\web\twig\Environment`. `CraftCms\Cms\Twig\Environment` should be used instead.
- Deprecated `craft\web\View::EVENT_AFTER_CREATE_TWIG`. `CraftCms\Cms\Twig\Events\TwigCreated` should be used instead.
- Deprecated `craft\web\View::doesTemplateExist()`. `CraftCms\Cms\View\TemplateResolver::doesTemplateExist()` should be used instead.
- Deprecated `craft\web\View::resolveTemplate()`. `CraftCms\Cms\View\TemplateResolver::resolveTemplate()` should be used instead.
- Deprecated `craft\web\twig\TemplateLoader`. `CraftCms\Cms\Twig\TemplateLoader` should be used instead.
- Deprecated `craft\web\twig\TemplateLoaderException`. `CraftCms\Cms\Twig\Exceptions\TemplateLoaderException` should be used instead.
- Added `CraftCms\Cms\Twig\Twig::with()`, which runs a callback with a Twig environment set for a template mode and restores the previous one afterward. ([#20798](https://github.com/craftcms/cms/pull/20798))

##### Events
- Added `CraftCms\Cms\Twig\Events\TwigCreated`, dispatched when a Twig environment is created.
- Added `CraftCms\Cms\View\Events\TemplateRendering`, dispatched before a template is rendered. Supports cancellation via `ValidatableEvent`.
- Added `CraftCms\Cms\View\Events\TemplateRendered`, dispatched after a template is rendered. Has a mutable `output` property.
- Added `CraftCms\Cms\View\Events\PageTemplateRendering`, dispatched before a page template is rendered. Supports cancellation via `ValidatableEvent`.
- Added `CraftCms\Cms\View\Events\PageTemplateRendered`, dispatched after a page template is rendered. Has a mutable `output` property.
- Added `CraftCms\Cms\Twig\Events\PageStarting`, dispatched when page rendering begins.
- Added `CraftCms\Cms\Twig\Events\PageEnded`, dispatched when page rendering ends. Has nullable `headHtml`, `bodyBeginHtml`, and `bodyEndHtml` properties for overriding `HtmlStack` output.
- Deprecated `craft\web\View::EVENT_BEFORE_RENDER_TEMPLATE`. `CraftCms\Cms\View\Events\TemplateRendering` should be used instead.
- Deprecated `craft\web\View::EVENT_AFTER_RENDER_TEMPLATE`. `CraftCms\Cms\View\Events\TemplateRendered` should be used instead.
- Deprecated `craft\web\View::EVENT_BEFORE_RENDER_PAGE_TEMPLATE`. `CraftCms\Cms\View\Events\PageTemplateRendering` should be used instead.
- Deprecated `craft\web\View::EVENT_AFTER_RENDER_PAGE_TEMPLATE`. `CraftCms\Cms\View\Events\PageTemplateRendered` should be used instead.

#### Translations
- Deprecated `craft\i18n\FormatConverter`. `CraftCms\Cms\Translation\FormatConverter` should be used instead.
- Deprecated `craft\i18n\Formatter`. `CraftCms\Cms\Translation\Formatter` should be used instead.
- Deprecated `craft\i18n\I18N`. `CraftCms\Cms\Translation\I18N` should be used instead.
- Deprecated `craft\i18n\Locale`. `CraftCms\Cms\Translation\Locale` should be used instead.
- Deprecated `craft\i18n\MessageFormatter`.
- Deprecated `craft\i18n\PhpMessageSource`.
- Deprecated `craft\i18n\Translation`. `CraftCms\Cms\Support\Facades\I18N` should be used instead.
- Deprecated `Craft::t`. `CraftCms\Cms\t` should be used instead.

#### Users
- `CraftCms\Cms\User\Elements\User` now implements `Illuminate\Contracts\Auth\Authenticatable`, `Illuminate\Contracts\Auth\Access\Authorizable`, `Illuminate\Contracts\Auth\CanResetPassword`, and `Illuminate\Contracts\Auth\MustVerifyEmail`.
- Added `CraftCms\Cms\User\Notifications\VerifyEmailNotification`.
- `Users::purgeExpiredPendingUsers()` now joins the `password_reset_tokens` table to find expired pending users.
- Removed `verificationCode` and `verificationCodeIssuedDate` columns on the `users` table in favor of the `password_reset_tokens` table.
- Deprecated `craft\services\Users::isVerificationCodeValidForUser()`. `Password::broker()->tokenExists($user, $code)` should be used instead.
- Removed `craft\controllers\UsersController` in favor of:
  - `CraftCms\Cms\Http\Controllers\Users\ActivateController`.
  - `CraftCms\Cms\Http\Controllers\Users\PasswordController`.
  - `CraftCms\Cms\Http\Controllers\Users\SaveUserController`.
- Removed `\craft\controllers\UserSettingsController` in favor of:
  - `CraftCms\Cms\Http\Controllers\Settings\Users\UserGroupsController`
  - `CraftCms\Cms\Http\Controllers\Settings\Users\UserSettingsController`
- Deprecated `craft\events\UserGroupEvent` in favor of:
  - `CraftCms\Cms\User\Events\UserGroupSaving`
  - `CraftCms\Cms\User\Events\UserGroupSaved`
  - `CraftCms\Cms\User\Events\UserGroupDeletionApplying`
  - `CraftCms\Cms\User\Events\UserGroupDeleting`
  - `CraftCms\Cms\User\Events\UserGroupDeleted`
- Deprecated `craft\errors\UserGroupNotFoundException`.
- Deprecated `\craft\services\UserGroups`. `CraftCms\Cms\User\UserGroups` should be used instead.
- Deprecated `\craft\models\UserGroup`. `CraftCms\Cms\User\Data\UserGroup` should be used instead.
- Deprecated `\craft\records\User`. `\CraftCms\Cms\User\Models\User` should be used instead.
- Deprecated `\craft\records\UserGroup`. `\CraftCms\Cms\User\Models\UserGroup` should be used instead.
- Deprecated `\craft\records\UserPermission`. `\CraftCms\Cms\User\Models\UserPermission` should be used instead.
- Deprecated `craft\services\UserPermissions`. `CraftCms\Cms\User\UserPermissions` should be used instead.
- Deprecated `craft\events\DefineEditUserScreensEvent`. `CraftCms\Cms\User\Events\EditUserScreensResolving` should be used instead.
- Added `CraftCms\Cms\User\UserPermissions::actingAsGroup()`, which runs a callback with the current user’s permissions replaced by a user group’s. ([#20247](https://github.com/craftcms/cms/pull/20247))
- Added `CraftCms\Cms\User\Enums\UserAccountTransition`, which lists the ways a user account can change and the `users` columns each one writes. ([#20794](https://github.com/craftcms/cms/pull/20794))
- Added `CraftCms\Cms\User\Elements\User::isLocked()` and `CraftCms\Cms\User\Validation\UserRules::unique()`. ([#20794](https://github.com/craftcms/cms/pull/20794))
- Added `CraftCms\Cms\User\Elements\User::getAvatar()` and `hasFieldLayoutThumb()`. ([#21892](https://github.com/craftcms/cms/issues/21892), [#21971](https://github.com/craftcms/cms/pull/21971))

#### View
- Added `CraftCms\Cms\View\TwigEngine`.
- Added `CraftCms\Cms\View\HtmlStack`.
- Added `CraftCms\Cms\Support\Facades\HtmlStack`.
- Added `CraftCms\Cms\View\Enums\Position` enum.
- Added `CraftCms\Cms\View\InputNamespace`.
- Added `CraftCms\Cms\Support\Facades\InputNamespace`.
- Added `CraftCms\Cms\View\TemplateHooks`.
- Added `CraftCms\Cms\Support\Facades\TemplateHooks`.
- Added `CraftCms\Cms\View\DeltaRegistry`.
- Added `CraftCms\Cms\Support\Facades\DeltaRegistry`.
- Added `CraftCms\Cms\View\TemplateMode` enum.
- Added `CraftCms\Cms\View\TemplateRoots`.
- Added `CraftCms\Cms\View\TemplateCaches`.
- Added `CraftCms\Cms\View\CacheCollectors\ResourceCollector`.
- Added `CraftCms\Cms\View\Contracts\CacheCollectorInterface`.
- Added `CraftCms\Cms\View\Data\TemplateCacheContext`.
- Added `CraftCms\Cms\View\TemplateCacheCollectors`.
- Deprecated `craft\services\TemplateCaches`. `CraftCms\Cms\View\TemplateCaches` should be used instead.
- Deprecated `craft\web\View::registerJs()`. `CraftCms\Cms\View\HtmlStack::js()` should be used instead.
- Deprecated `craft\web\View::registerJsWithVars()`. `CraftCms\Cms\View\HtmlStack::jsWithVars()` should be used instead.
- Deprecated `craft\web\View::registerJsFile()`. `CraftCms\Cms\View\HtmlStack::jsFile()` should be used instead.
- Deprecated `craft\web\View::registerCss()`. `CraftCms\Cms\View\HtmlStack::css()` should be used instead.
- Deprecated `craft\web\View::registerCssFile()`. `CraftCms\Cms\View\HtmlStack::cssFile()` should be used instead.
- Deprecated `craft\web\View::registerScript()`. `CraftCms\Cms\View\HtmlStack::script()` should be used instead.
- Deprecated `craft\web\View::registerScriptWithVars()`. `CraftCms\Cms\View\HtmlStack::scriptWithVars()` should be used instead.
- Deprecated `craft\web\View::registerHtml()`. `CraftCms\Cms\View\HtmlStack::html()` should be used instead.
- Deprecated `craft\web\View::registerMetaTag()`. `CraftCms\Cms\View\HtmlStack::metaTag()` should be used instead.
- Deprecated `craft\web\View::registerLinkTag()`. `CraftCms\Cms\View\HtmlStack::linkTag()` should be used instead.
- Deprecated `craft\web\View::registerTranslations()`. `CraftCms\Cms\View\HtmlStack::translations()` should be used instead.
- Deprecated `craft\web\View::registerJsImport()`. `CraftCms\Cms\View\HtmlStack::jsImport()` should be used instead.
- Deprecated `craft\web\View::registerIcons()`. `CraftCms\Cms\View\HtmlStack::icons()` should be used instead.
- Deprecated `craft\web\View::startJsBuffer()`. `CraftCms\Cms\View\HtmlStack::startJsBuffer()` should be used instead.
- Deprecated `craft\web\View::clearJsBuffer()`. `CraftCms\Cms\View\HtmlStack::clearJsBuffer()` should be used instead.
- Deprecated `craft\web\View::startScriptBuffer()`. `CraftCms\Cms\View\HtmlStack::startScriptBuffer()` should be used instead.
- Deprecated `craft\web\View::clearScriptBuffer()`. `CraftCms\Cms\View\HtmlStack::clearScriptBuffer()` should be used instead.
- Deprecated `craft\web\View::startCssBuffer()`. `CraftCms\Cms\View\HtmlStack::startCssBuffer()` should be used instead.
- Deprecated `craft\web\View::clearCssBuffer()`. `CraftCms\Cms\View\HtmlStack::clearCssBuffer()` should be used instead.
- Deprecated `craft\web\View::startCssFileBuffer()`. `CraftCms\Cms\View\HtmlStack::startCssFileBuffer()` should be used instead.
- Deprecated `craft\web\View::clearCssFileBuffer()`. `CraftCms\Cms\View\HtmlStack::clearCssFileBuffer()` should be used instead.
- Deprecated `craft\web\View::startJsFileBuffer()`. `CraftCms\Cms\View\HtmlStack::startJsFileBuffer()` should be used instead.
- Deprecated `craft\web\View::clearJsFileBuffer()`. `CraftCms\Cms\View\HtmlStack::clearJsFileBuffer()` should be used instead.
- Deprecated `craft\web\View::startHtmlBuffer()`. `CraftCms\Cms\View\HtmlStack::startHtmlBuffer()` should be used instead.
- Deprecated `craft\web\View::clearHtmlBuffer()`. `CraftCms\Cms\View\HtmlStack::clearHtmlBuffer()` should be used instead.
- Deprecated `craft\web\View::startMetaTagBuffer()`. `CraftCms\Cms\View\HtmlStack::startMetaTagBuffer()` should be used instead.
- Deprecated `craft\web\View::clearMetaTagBuffer()`. `CraftCms\Cms\View\HtmlStack::clearMetaTagBuffer()` should be used instead.
- Deprecated `craft\web\View::startJsImportBuffer()`. `CraftCms\Cms\View\HtmlStack::startJsImportBuffer()` should be used instead.
- Deprecated `craft\web\View::clearJsImportBuffer()`. `CraftCms\Cms\View\HtmlStack::clearJsImportBuffer()` should be used instead.
- Deprecated `craft\web\View::getNamespace()`. `CraftCms\Cms\View\InputNamespace::get()` should be used instead.
- Deprecated `craft\web\View::setNamespace()`. `CraftCms\Cms\View\InputNamespace::set()` should be used instead.
- Deprecated `craft\web\View::namespaceInputs()`. `CraftCms\Cms\View\InputNamespace::namespaceInputs()` should be used instead.
- Deprecated `craft\web\View::namespaceInputName()`. `CraftCms\Cms\View\InputNamespace::namespaceInputName()` should be used instead.
- Deprecated `craft\web\View::namespaceInputId()`. `CraftCms\Cms\View\InputNamespace::namespaceInputId()` should be used instead.
- Deprecated `craft\web\View::TEMPLATE_MODE_CP`. `CraftCms\Cms\View\TemplateMode::Cp` should be used instead.
- Deprecated `craft\web\View::TEMPLATE_MODE_SITE`. `CraftCms\Cms\View\TemplateMode::Site` should be used instead.
- Deprecated `craft\web\View::getTemplateMode()`. `CraftCms\Cms\View\TemplateMode::get()` should be used instead.
- Deprecated `craft\web\View::setTemplateMode()`. `CraftCms\Cms\View\TemplateMode::set()` should be used instead.
- Deprecated `craft\web\View::getTemplatesPath()`. `CraftCms\Cms\View\TemplateMode::templatesPath()` should be used instead.
- Deprecated `craft\web\View::getCpTemplateRoots()`. `CraftCms\Cms\View\TemplateMode::templateRoots()` should be used instead.
- Deprecated `craft\web\View::getSiteTemplateRoots()`. `CraftCms\Cms\View\TemplateMode::templateRoots()` should be used instead.
- Deprecated `craft\web\View::EVENT_REGISTER_CP_TEMPLATE_ROOTS`. `CraftCms\Cms\View\TemplateRoots::register()` should be used instead.
- Deprecated `craft\web\View::EVENT_REGISTER_SITE_TEMPLATE_ROOTS`. `CraftCms\Cms\View\TemplateRoots::register()` should be used instead.
- Deprecated `craft\web\View::registerDeltaName()`. `CraftCms\Cms\View\DeltaRegistry::registerName()` should be used instead.
- Deprecated `craft\web\View::getDeltaNames()`. `CraftCms\Cms\View\DeltaRegistry::getNames()` should be used instead.
- Deprecated `craft\web\View::getModifiedDeltaNames()`. `CraftCms\Cms\View\DeltaRegistry::getModifiedNames()` should be used instead.
- Deprecated `craft\web\View::setInitialDeltaValue()`. `CraftCms\Cms\View\DeltaRegistry::setInitialValue()` should be used instead.
- Deprecated `craft\web\View::getInitialDeltaValues()`. `CraftCms\Cms\View\DeltaRegistry::getInitialValues()` should be used instead.
- Deprecated `craft\web\View::getIsDeltaRegistrationActive()`. `CraftCms\Cms\View\DeltaRegistry::isActive()` should be used instead.
- Deprecated `craft\web\View::setIsDeltaRegistrationActive()`. `CraftCms\Cms\View\DeltaRegistry::setActive()` should be used instead.
- Deprecated `craft\web\View::hook()`. `CraftCms\Cms\View\TemplateHooks::register()` should be used instead.
- Deprecated `craft\web\View::invokeHook()`. `CraftCms\Cms\View\TemplateHooks::invoke()` should be used instead.
- Added `CraftCms\Cms\View\TemplateCaches::abortTemplateCache()`, which closes a cache started with `startTemplateCache()` without storing it, such as when a `{% cache %}` tag’s body throws. ([#20798](https://github.com/craftcms/cms/pull/20798))
