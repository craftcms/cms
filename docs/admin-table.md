# AdminTable

`AdminTable` renders the data tables on the control panel's settings and index
screens. Plugins can import it from the `@craftcms/cp` import-map module, along
with the helpers Craft's own pages use to build their tables:

```ts
import {
  AdminTable,
  createCraftColumnHelper,
  DeleteButton,
  SearchForm,
  useCraftTable,
} from '@craftcms/cp';
```

For tables that are paged and sorted on the server, pass `useCraftTable` an
`inertia` option (`url`, `pagination`, `sort`, `dataProp`). Each page or sort
change then becomes an Inertia visit that reloads those props.

Leave `vue`, `@inertiajs/vue3` and `@craftcms/cp` out of the plugin's bundle
(see **Plugins → Getting Started** in Storybook) so the page runs on the control
panel's own copies.

The full guide is in Storybook under **CP → AdminTable → Guide**
(`resources/js/modules/admin-table/AdminTable.mdx`). It covers columns and
column helpers, row actions, server-side pagination and sorting, search,
reordering, selection, empty states, and the component's props. Runnable
examples are under **CP → AdminTable → Recipes**, and the table composables are
under **Composables**. Run `pnpm storybook` to browse them.
