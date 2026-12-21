// The 5.x sidebar. craftcms/cms syncs this file with its docs/ folder, so edit it there or here, like any 5.x page.
module.exports = {
  // Sections here are greedily-matched, so the more specific ones must come first:
  "/reference/": [
    {
      title: "Reference",
      collapsable: false,
      children: [
        ["", "Index"],
      ],
    },
    {
      title: "Element Types",
      collapsable: false,
      children: [
        "element-types/addresses",
        "element-types/assets",
        "element-types/categories",
        "element-types/entries",
        "element-types/globals",
        "element-types/tags",
        "element-types/users",
      ],
    },
    {
      title: "Field Types",
      collapsable: false,
      children: [
        "field-types/addresses",
        "field-types/assets",
        "field-types/button-group",
        "field-types/categories",
        "field-types/checkboxes",
        "field-types/color",
        "field-types/content-block",
        "field-types/country",
        "field-types/date-time",
        "field-types/dropdown",
        "field-types/email",
        "field-types/entries",
        "field-types/json",
        "field-types/icon",
        "field-types/lightswitch",
        "field-types/link",
        "field-types/matrix",
        "field-types/money",
        "field-types/multi-select",
        "field-types/number",
        "field-types/plain-text",
        "field-types/radio-buttons",
        "field-types/range",
        "field-types/table",
        "field-types/tags",
        "field-types/time",
        "field-types/users",
      ],
    },
    {
      title: "Configuration",
      collapsable: false,
      children: [
        "config/general",
        "config/db",
        "config/app",
        "config/bootstrap",
      ],
    },
    {
      title: "Twig",
      collapsable: false,
      children: [
        "twig/filters",
        "twig/functions",
        "twig/global-variables",
        "twig/tags",
        "twig/tests"
      ],
    },
    {
      title: "Controller Actions",
      collapsable: false,
      children: [
        "controller-actions",
      ],
    },
    {
      title: "CLI",
      collapsable: false,
      children: [
        "cli",
      ],
    },
  ],
  "/extend/": [
    {
      title: "Extending Craft",
      collapsable: false,
      children: [
        ["", "Introduction"],
        "coding-guidelines",
        "generator",
        "topics"
      ]
    },
    {
      title: "Module Development",
      collapsable: false,
      children: ["module-guide"]
    },
    {
      title: "Plugin Development",
      collapsable: false,
      children: [
        "plugin-guide",
        "updating-plugins",
        "plugin-settings",
        "project-config",
        "changelogs-and-updates",
        "security",
        "plugin-editions",
        "plugin-store"
      ]
    },
    {
      title: "Extending the Control Panel",
      collapsable: false,
      children: [
        "cp-section",
        "cp-templates",
        "cp-edit-pages"
      ]
    },
    {
      title: "System Components",
      collapsable: false,
      children: [
        "element-types",
        "element-exporter-types",
        "field-types",
        "field-layout-element-types",
        "filesystem-types",
        "widget-types",
      ]
    },
    {
      title: "More",
      collapsable: false,
      children: [
        "announcements",
        "asset-bundles",
        "behaviors",
        "commands",
        "conditions",
        "controllers",
        "element-actions",
        "environmental-settings",
        "events",
        "extending-twig",
        "graphql",
        "mcp",
        "migrations",
        "queue-jobs",
        "services",
        "soft-deletes",
        "template-hooks",
        "template-roots",
        "translation-categories",
        "user-permissions",
        "utilities",
      ]
    }
  ],
  "/": [
    {
      title: "Welcome to Craft",
      collapsable: false,
      children: [
        ["", "About Craft CMS"],
        "coc"
      ]
    },
    {
      title: "Getting Started",
      collapsable: false,
      children: [
        // All top-level pages:
        "requirements",
        "install",
        "editions",
        "update",
        "deploy",
        "upgrade",
        ["configure", 'Configuration'],
      ]
    },
    {
      title: "System",
      collapsable: false,
      children: [
        "system/directory-structure",
        "system/control-panel",
        "system/user-management",
        "system/elements",
        "system/drafts-revisions",
        "system/fields",
        "system/relations",
        "system/sites",
        "system/searching",
        "system/project-config",
        "system/plugins",
        "system/cli",
        "system/routing", // Development?
        "system/mcp",
        "system/oauth",
      ],
      toggleChildren: [
        "system/object-templates",
        "system/reference-tags",
        "system/logging",
        "system/queue",
        "system/mail",
        "system/gc"
      ]
    },
    {
      title: "Front-End Development",
      collapsable: false,
      children: [
        "development/templates",
        "development/twig",
        "development/element-queries",
        "development/eager-loading",
        "development/image-transforms",
        "development/forms",
        "development/accessibility",
        "development/graphql",
        "development/collections",
      ]
    },
  ],
};
