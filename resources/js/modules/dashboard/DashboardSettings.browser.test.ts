import "../../../css/cp.css";
import "@craftcms/ui/components/button/button";
import "@craftcms/ui/components/reorder-button/reorder-button";
import "@craftcms/ui/components/action-menu/action-menu";
import "@craftcms/ui/components/select-color/select-color";
import "@craftcms/ui/components/slide-picker-button/slide-picker-button";
import { createApp, h, nextTick, ref } from "vue";
import { afterEach, beforeEach, expect, it, vi } from "vite-plus/test";
import { page, userEvent } from "vite-plus/test/browser/context";
import { expectOwnTarget } from "@/test/expect-own-target";
import DashboardSettings from "./DashboardSettings.vue";
import type { DashboardWidget } from "./types";

const state = vi.hoisted(() => ({ loadSettingsUi: vi.fn() }));
vi.mock("./settingsUi", () => ({ loadSettingsUi: state.loadSettingsUi }));

let app: ReturnType<typeof createApp> | undefined;

beforeEach(() => {
  state.loadSettingsUi.mockResolvedValue({
    scope: ["widget2-settings"],
    nodes: [],
    values: {},
    errors: [],
    globalErrors: [],
    refreshable: false,
  });
});

afterEach(() => {
  app?.unmount();
  document.body.innerHTML = "";
});

function widget(id: number, title: string): DashboardWidget {
  return { id, title, name: title, colspan: 1, maxColspan: 2 } as DashboardWidget;
}

it("opens with only the tab being shown expanded", async () => {
  const container = document.createElement("div");
  document.body.append(container);
  app = createApp({
    setup: () => () =>
      h(DashboardSettings, {
        tabs: [
          { key: "main", name: "General", widgets: [widget(1, "Feed")] },
          { key: "t-news", name: "News", widgets: [widget(2, "Updates")] },
          { key: "u-mine", name: "Mine", widgets: [] },
        ],
        selectedTab: "t-news",
        columns: 2,
        busy: false,
        colors: ["red"],
      }),
  });
  app.mount(container);
  await nextTick();

  for (const [name, expanded] of [
    ["General", "false"],
    ["News", "true"],
    ["Mine", "false"],
  ]) {
    await expect
      .element(page.getByRole("button", { name, exact: true }))
      .toHaveAttribute("aria-expanded", expanded);
  }
  await expect
    .element(page.elementLocator(document.getElementById("widget-label-2")!))
    .toBeVisible();
  await expect
    .element(page.elementLocator(document.getElementById("widget-label-1")!))
    .not.toBeVisible();
});

it("moves a widget to another tab from its handle’s menu", async () => {
  const moves: [number, string, string][] = [];
  const container = document.createElement("div");
  document.body.append(container);
  app = createApp({
    setup: () => () =>
      h(DashboardSettings, {
        tabs: [
          { key: "main", name: "General", widgets: [widget(1, "Feed")] },
          { key: "u-mine", name: "Mine", widgets: [] },
        ],
        selectedTab: "main",
        columns: 2,
        busy: false,
        colors: ["red"],
        onMove: (moved: DashboardWidget, to: string, from: string) =>
          moves.push([moved.id, to, from]),
      }),
  });
  app.mount(container);
  await nextTick();

  await page.getByRole("button", { name: "Reorder Feed", exact: true }).click();
  await page.getByRole("button", { name: "Move to Mine" }).click();

  await vi.waitFor(() => expect(moves).toEqual([[1, "u-mine", "main"]]));
});

it("moves a widget dragged onto another tab there, or into its list beside another widget", async () => {
  const moves: [number, string, string, number | undefined][] = [];
  const container = document.createElement("div");
  document.body.append(container);
  app = createApp({
    setup: () => () =>
      h(DashboardSettings, {
        tabs: [
          {
            key: "main",
            name: "General",
            widgets: [widget(1, "Feed"), widget(3, "Drafts")],
          },
          { key: "u-mine", name: "Mine", widgets: [widget(2, "Updates")] },
        ],
        selectedTab: "main",
        columns: 2,
        busy: false,
        colors: ["red"],
        onMove: (moved: DashboardWidget, to: string, from: string, index?: number) =>
          moves.push([moved.id, to, from, index]),
      }),
  });
  app.mount(container);
  await nextTick();

  const handle = page.getByRole("button", { name: "Reorder Feed", exact: true });
  const mine = page.getByRole("button", { name: "Mine", exact: true });

  // Within its own tab, it only reorders.
  await handle.dropTo(page.getByRole("heading", { name: "Drafts" }));
  expect(moves).toEqual([]);

  await handle.dropTo(mine);

  await vi.waitFor(() => expect(moves).toEqual([[1, "u-mine", "main", undefined]]));
  await expect.element(mine).toHaveAttribute("aria-expanded", "true");

  // Into its list, it goes beside the widget it's dropped on.
  const updates = document.getElementById("widget-label-2")!.closest("li")!;
  await page
    .getByRole("button", { name: "Reorder Drafts", exact: true })
    .dropTo(page.elementLocator(updates), {
      targetPosition: { x: 40, y: updates.getBoundingClientRect().height - 4 },
    });

  await vi.waitFor(() => expect(moves[1]).toEqual([3, "u-mine", "main", 1]));
});

it("shows a widget’s settings in place of the tabs, and goes back to its tab", async () => {
  const container = document.createElement("div");
  document.body.append(container);
  const settings = ref<{ openWidget: (id: number) => Promise<void> }>();
  app = createApp({
    setup: () => () =>
      h(DashboardSettings, {
        ref: settings,
        tabs: [
          { key: "main", name: "General", widgets: [widget(1, "Feed")] },
          {
            key: "t-news",
            name: "News",
            widgets: [{ ...widget(2, "Updates"), hasSettings: true }],
          },
        ],
        selectedTab: "main",
        columns: 2,
        busy: false,
        colors: ["red"],
      }),
  });
  app.mount(container);
  await nextTick();

  await settings.value!.openWidget(2);

  await expect.element(page.getByRole("heading", { name: "Updates" })).toBeVisible();
  await expect.element(page.getByRole("button", { name: "Save", exact: true })).toBeVisible();
  await expect
    .element(page.elementLocator(document.getElementById("widget-label-1")!))
    .not.toBeVisible();
  expect(state.loadSettingsUi).toHaveBeenCalledWith({ widgetId: 2 }, "widget2-settings");

  await page.getByRole("button", { name: "Back" }).click();

  await expect
    .element(page.getByRole("button", { name: "News", exact: true }))
    .toHaveAttribute("aria-expanded", "true");
  await expect
    .element(
      page.elementLocator(document.querySelector('[data-widget-actions="2"] [slot="invoker"]')!),
    )
    .toHaveFocus();
});

it("shows a widget’s settings when its row is double-clicked, but not its controls or a widget without settings", async () => {
  const container = document.createElement("div");
  document.body.append(container);
  app = createApp({
    setup: () => () =>
      h(DashboardSettings, {
        tabs: [
          {
            key: "main",
            name: "General",
            widgets: [widget(1, "Feed"), { ...widget(2, "Updates"), hasSettings: true }],
          },
        ],
        selectedTab: "main",
        columns: 2,
        busy: false,
        colors: ["red"],
      }),
  });
  app.mount(container);
  await nextTick();
  state.loadSettingsUi.mockClear();
  const row = document.getElementById("widget-label-2")!.closest("li")!;

  await userEvent.dblClick(document.getElementById("widget-label-1")!);
  await userEvent.dblClick(row.querySelector('[data-widget-actions] [slot="invoker"]')!);
  expect(state.loadSettingsUi).not.toHaveBeenCalled();

  await userEvent.keyboard("{Escape}");
  await userEvent.dblClick(document.getElementById("widget-label-2")!);

  await expect.element(page.getByRole("button", { name: "Save", exact: true })).toBeVisible();
  expect(state.loadSettingsUi).toHaveBeenCalledWith({ widgetId: 2 }, "widget2-settings");
});

it("shows a widget’s settings read-only, with nothing else to change", async () => {
  const container = document.createElement("div");
  document.body.append(container);
  const settings = ref<{ openWidget: (id: number) => Promise<void> }>();
  app = createApp({
    setup: () => () =>
      h(DashboardSettings, {
        ref: settings,
        tabs: [
          {
            key: "main",
            name: "General",
            widgets: [{ ...widget(2, "Updates"), hasSettings: true }],
          },
        ],
        selectedTab: "main",
        columns: 2,
        busy: false,
        colors: ["red"],
        readOnly: true,
      }),
  });
  app.mount(container);
  await nextTick();

  await expect.element(page.getByRole("button", { name: "New tab" })).not.toBeInTheDocument();

  await page.getByRole("button", { name: "Actions Updates" }).click();
  await expect.element(page.getByRole("button", { name: "Remove widget" })).toBeDisabled();
  await page.getByRole("button", { name: "Edit" }).click();

  await expect.element(page.getByRole("heading", { name: "Updates" })).toBeVisible();
  await expect.element(page.getByRole("button", { name: "Back" })).toBeVisible();
  await expect
    .element(page.getByRole("button", { name: "Save", exact: true }))
    .not.toBeInTheDocument();
});

it("stays on a widget’s settings while they save", async () => {
  // The save never finishes.
  vi.spyOn(XMLHttpRequest.prototype, "send").mockImplementation(() => {});
  const container = document.createElement("div");
  document.body.append(container);
  const settings = ref<{
    openWidget: (id: number) => Promise<void>;
    closeWidget: (id: number) => void;
  }>();
  app = createApp({
    setup: () => () =>
      h(DashboardSettings, {
        ref: settings,
        tabs: [
          {
            key: "main",
            name: "General",
            widgets: [
              { ...widget(2, "Updates"), hasSettings: true },
              { ...widget(3, "Feed"), hasSettings: true },
            ],
          },
        ],
        selectedTab: "main",
        anchor: document.body,
        columns: 2,
        busy: false,
        colors: ["red"],
      }),
  });
  app.mount(container);
  await nextTick();

  await settings.value!.openWidget(2);
  await page.getByRole("button", { name: "Save", exact: true }).click();

  await expect.element(page.getByRole("button", { name: "Back" })).toBeDisabled();

  settings.value!.closeWidget(2);
  await settings.value!.openWidget(3);
  await nextTick();

  await expect.element(page.getByRole("heading", { name: "Updates" })).toBeVisible();
});

it("pads a tab added later out to whole grid cells", async () => {
  const tabs = ref([{ key: "main", name: "General", widgets: [widget(1, "Feed")] }]);
  const container = document.createElement("div");
  container.style.inlineSize = "320px";
  document.body.append(container);
  app = createApp({
    setup: () => () =>
      h(DashboardSettings, {
        tabs: tabs.value,
        selectedTab: "u-new",
        columns: 2,
        busy: false,
        colors: ["red"],
      }),
  });
  app.mount(container);
  await nextTick();

  tabs.value = [
    ...tabs.value,
    {
      key: "u-new",
      name: "New",
      widgets: [widget(2, "Updates"), widget(3, "Stats")],
    },
  ];
  await expect
    .element(page.getByRole("button", { name: "New", exact: true }))
    .toHaveAttribute("aria-expanded", "true");

  const root = container.querySelector<HTMLElement>(".dashboard-settings")!;
  const cell = parseFloat(getComputedStyle(root).paddingInlineStart);
  const content = document.getElementById("dashboard-settings-tab-u-new")!;
  expect(cell).toBeGreaterThan(0);

  // Its outline, a pixel past its bottom edge, lands on a row of dots.
  await expect.poll(() => (content.getBoundingClientRect().height + 1) % cell).toBe(0);
});

/**
 * The element that paints a control's box: the `craft-button` around it, found
 * from the control's role and name, or the control itself if it isn't in one.
 */
async function targetOf(role: "button" | "combobox", name: string) {
  const control = page.getByRole(role, { name, exact: true });
  await expect.element(control).toBeVisible();

  for (
    let node: Node | null = control.element();
    node;
    node =
      node instanceof ShadowRoot ? node.host : ((node as Element).assignedSlot ?? node.parentNode)
  ) {
    if (node instanceof Element && node.localName === "craft-button") {
      return node;
    }
  }

  return control.element();
}

function mountOneTab() {
  const container = document.createElement("div");
  container.style.inlineSize = "400px";
  document.body.append(container);
  app = createApp({
    setup: () => () =>
      h(DashboardSettings, {
        tabs: [{ key: "main", name: "General", widgets: [widget(1, "Feed")] }],
        selectedTab: "main",
        columns: 2,
        busy: false,
        colors: ["red", "gray"],
      }),
  });
  app.mount(container);
}

it("gives each control in a widget’s row its own 24px target", async () => {
  mountOneTab();
  await nextTick();

  for (const [role, name] of [
    ["button", "Reorder Feed"],
    ["combobox", "Color Feed"],
    ["button", "1 column"],
    ["button", "Actions Feed"],
  ] as const) {
    expectOwnTarget(await targetOf(role, name));
  }
});

it("gives each control in a tab’s header its own 24px target", async () => {
  mountOneTab();
  await nextTick();

  for (const name of ["Reorder General", "General", "Settings General"]) {
    expectOwnTarget(await targetOf("button", name));
  }
});
