type Loader = () => Promise<unknown>;

/** The components site pages can use, by tag. */
export const siteComponents: Record<string, Loader> = {
  'craft-action-item': () =>
    import('@craftcms/ui/components/action-item/action-item'),
  'craft-action-menu': () =>
    import('@craftcms/ui/components/action-menu/action-menu'),
  'craft-avatar': () => import('@craftcms/ui/components/avatar/avatar'),
  'craft-badge': () => import('@craftcms/ui/components/badge/badge'),
  'craft-badge-indicator': () =>
    import('@craftcms/ui/components/badge-indicator/badge-indicator'),
  'craft-breadcrumb-item': () =>
    import('@craftcms/ui/components/breadcrumb-item/breadcrumb-item'),
  'craft-breadcrumbs': () =>
    import('@craftcms/ui/components/breadcrumbs/breadcrumbs'),
  'craft-button': () => import('@craftcms/ui/components/button/button'),
  'craft-button-group': () =>
    import('@craftcms/ui/components/button-group/button-group'),
  'craft-callout': () => import('@craftcms/ui/components/callout/callout'),
  'craft-card': () => import('@craftcms/ui/components/card/card'),
  'craft-checkbox': () => import('@craftcms/ui/components/checkbox/checkbox'),
  'craft-checkbox-group': () =>
    import('@craftcms/ui/components/checkbox-group/checkbox-group'),
  'craft-checkbox-select': () =>
    import('@craftcms/ui/components/checkbox-select/checkbox-select'),
  'craft-chip': () => import('@craftcms/ui/components/chip/chip'),
  'craft-combobox': () => import('@craftcms/ui/components/combobox/combobox'),
  'craft-combobox-token': () =>
    import('@craftcms/ui/components/combobox/combobox-token'),
  'craft-copy-attribute': () =>
    import('@craftcms/ui/components/copy-attribute/copy-attribute'),
  'craft-copy-button': () =>
    import('@craftcms/ui/components/copy-button/copy-button'),
  'craft-dialog': () => import('@craftcms/ui/components/dialog/dialog'),
  'craft-disclosure': () =>
    import('@craftcms/ui/components/disclosure/disclosure'),
  'craft-empty': () => import('@craftcms/ui/components/empty/empty'),
  'craft-field': () => import('@craftcms/ui/components/field/field'),
  'craft-field-group': () =>
    import('@craftcms/ui/components/field-group/field-group'),
  'craft-icon': () => import('@craftcms/ui/components/icon/icon'),
  'craft-indicator': () =>
    import('@craftcms/ui/components/indicator/indicator'),
  'craft-info-icon': () =>
    import('@craftcms/ui/components/info-icon/info-icon'),
  'craft-input': () => import('@craftcms/ui/components/input/input'),
  'craft-input-color': () =>
    import('@craftcms/ui/components/input-color/input-color'),
  'craft-input-copy': () =>
    import('@craftcms/ui/components/input-copy/input-copy'),
  'craft-input-date': () =>
    import('@craftcms/ui/components/input-date/input-date'),
  'craft-input-date-time': () =>
    import('@craftcms/ui/components/input-date-time/input-date-time'),
  'craft-input-handle': () =>
    import('@craftcms/ui/components/input-handle/input-handle'),
  'craft-input-money': () =>
    import('@craftcms/ui/components/input-money/input-money'),
  'craft-input-password': () =>
    import('@craftcms/ui/components/input-password/input-password'),
  'craft-input-search': () =>
    import('@craftcms/ui/components/input-search/input-search'),
  'craft-input-time': () =>
    import('@craftcms/ui/components/input-time/input-time'),
  'craft-link': () => import('@craftcms/ui/components/link/link'),
  'craft-media-item': () =>
    import('@craftcms/ui/components/media-item/media-item'),
  'craft-nav-item': () => import('@craftcms/ui/components/nav-item/nav-item'),
  'craft-nav-list': () => import('@craftcms/ui/components/nav-list/nav-list'),
  'craft-option': () => import('@craftcms/ui/components/option/option'),
  'craft-option-group': () =>
    import('@craftcms/ui/components/option/option-group'),
  'craft-pane': () => import('@craftcms/ui/components/pane/pane'),
  'craft-popover': () => import('@craftcms/ui/components/popover/popover'),
  'craft-progress': () => import('@craftcms/ui/components/progress/progress'),
  'craft-progress-bar': () =>
    import('@craftcms/ui/components/progress-bar/progress-bar'),
  'craft-radio': () => import('@craftcms/ui/components/radio/radio'),
  'craft-radio-group': () =>
    import('@craftcms/ui/components/radio-group/radio-group'),
  'craft-reorder-button': () =>
    import('@craftcms/ui/components/reorder-button/reorder-button'),
  'craft-resize-grips': () =>
    import('@craftcms/ui/components/resize-grips/resize-grips'),
  'craft-select': () => import('@craftcms/ui/components/select/select'),
  'craft-select-color': () =>
    import('@craftcms/ui/components/select-color/select-color'),
  'craft-select-invoker': () =>
    import('@craftcms/ui/components/select-rich/select-invoker'),
  'craft-select-rich': () =>
    import('@craftcms/ui/components/select-rich/select-rich'),
  'craft-shortcut': () => import('@craftcms/ui/components/shortcut/shortcut'),
  'craft-slide-picker': () =>
    import('@craftcms/ui/components/slide-picker/slide-picker'),
  'craft-slide-picker-button': () =>
    import('@craftcms/ui/components/slide-picker-button/slide-picker-button'),
  'craft-slide-picker-slider': () =>
    import('@craftcms/ui/components/slide-picker/slide-picker-slider'),
  'craft-slide-rule': () =>
    import('@craftcms/ui/components/slide-rule/slide-rule'),
  'craft-spinner': () => import('@craftcms/ui/components/spinner/spinner'),
  'craft-status': () => import('@craftcms/ui/components/status/status'),
  'craft-switch': () => import('@craftcms/ui/components/switch/switch'),
  'craft-switch-button': () =>
    import('@craftcms/ui/components/switch-button/switch-button'),
  'craft-tab': () => import('@craftcms/ui/components/tab/tab'),
  'craft-tabs': () => import('@craftcms/ui/components/tabs/tabs'),
  'craft-text-diff': () =>
    import('@craftcms/ui/components/text-diff/text-diff'),
  'craft-text-expander': () =>
    import('@craftcms/ui/components/text-expander/text-expander'),
  'craft-textarea': () => import('@craftcms/ui/components/textarea/textarea'),
  'craft-thumbnail': () =>
    import('@craftcms/ui/components/thumbnail/thumbnail'),
  'craft-thumbnail-loader': () =>
    import('@craftcms/ui/components/thumbnail-loader/thumbnail-loader'),
  'craft-timeline-item': () =>
    import('@craftcms/ui/components/timeline-item/timeline-item'),
  'craft-tooltip': () => import('@craftcms/ui/components/tooltip/tooltip'),
  'craft-truncate': () => import('@craftcms/ui/components/truncate/truncate'),
  'craft-visually-hidden': () =>
    import('@craftcms/ui/components/visually-hidden/visually-hidden'),
};

/** The components site pages can't use, and why. */
export const cpOnlyComponents: Record<string, string> = {
  'craft-element-selector-modal':
    'it needs the control panel’s element indexes',
  'craft-missing-component': 'it stands in for control panel components',
  'craft-permission-tree': 'it edits control panel permissions',
};
