import type {AdminTableStatusOption} from '@/modules/admin-table/types';
import type {UiNodePayload, UiValues} from './types';
import type {
  PaginationData,
  TableAppearanceValue,
  TableSpacingValue,
} from '@/common/types';

export interface TableColumn {
  key: string;
  label: string;
  sortable?: boolean;
  width?: string;
  /** As narrow as its content, which doesn't wrap. Needs the table's auto layout. */
  thin?: boolean;
  headerSrOnly?: boolean;
  wrap?: boolean;
  /** Makes the column's cells headers for their rows. */
  rowHeader?: boolean;
}

export interface TableLink {
  label: string;
  url?: string | null;
  /** Opens the URL's screen in a slideout, reloading the table once it's saved. */
  slideout?: boolean;
  /** The slideout's width, as a CSS length. */
  slideoutWidth?: string | null;
}

/** A menu item that opens a server-built form in a modal instead of following a link. */
export interface TableModalAction {
  label: string;
  modalUrl: string;
  actionUrl: string;
  params?: UiValues;
}

export interface TableMenu {
  label: string;
  items: Array<TableLink | TableModalAction>;
}

export interface TableIcon {
  icon: string;
  label?: string;
  /** A palette color, such as `success`. */
  color?: string;
}

export interface TableHtml {
  html: string;
}

export interface TableDate {
  date: string;
}

/** A button that posts to a URL, then reloads the table. */
export interface TableAction {
  label: string;
  url: string;
  icon?: string;
  /** A `craft-button` variant, such as `danger-plain`. */
  variant?: string;
  /** Asked before posting. */
  confirm?: string;
  params?: Record<string, unknown>;
  /** What the action applies to, such as the row's title. It follows the label in the accessible name. */
  context?: string;
}

export interface TableActions {
  actions: TableAction[];
}

export interface BulkActionSingle {
  label: string;
  url: string;
  params?: Record<string, unknown>;
  allowMultiple?: boolean;
  fill?: string;
}

export interface BulkActionMenu {
  label?: string;
  icon?: string;
  items: BulkActionSingle[];
}

export type BulkActionDescriptor = BulkActionSingle | BulkActionMenu;

export type TableCellValue =
  | string
  | number
  | boolean
  | null
  | TableLink
  | TableLink[]
  | TableMenu
  | TableIcon
  | TableHtml
  | TableDate
  | TableActions;

export interface TableStatus {
  value?: string;
  fill: string;
  label: string | null;
}

export type TableRow = Record<string, TableCellValue> & {
  id?: string | number;
  _deletable?: boolean;
  _reorderable?: boolean;
  _deleteDisabledReason?: string | null;
  _deleteUrl?: string;
  _deleteConfirmMessage?: string;
  _deleteLabel?: string;
  _status?: TableStatus | null;
  _search?: string;
  _sort?: Record<string, string | number | boolean | null>;
};

export interface TableProps {
  pagination?: PaginationData | null;
  columns: TableColumn[];
  rows: TableRow[];
  dataUrl: string | null;
  perPage: number;
  perPageOptions: number[];
  moveToPageUrl: string | null;
  emptyMessage: string | null;
  createLabel: string | null;
  createUrl: string | null;
  createSlideout?: boolean;
  createSlideoutWidth?: string | null;
  createMenuItems: Array<{label: string; url: string}> | null;
  createActionPosition: CraftCms.Cms.Ui.Enums.CreateActionPosition;
  /** @deprecated in 6.0.0. Use `createActionPosition` instead. */
  createActionInPageHeader?: boolean;
  reorderUrl: string | null;
  reorderSuccessMessage: string | null;
  reorderFailMessage: string | null;
  deleteUrl: string | null;
  deletable?: boolean;
  deleteConfirmMessage: string | null;
  deletionBlockerType?: string | null;
  bulkDeleteUrl: string | null;
  bulkDeleteConfirmMessage: string | null;
  bulkActions: BulkActionDescriptor[];
  statusActions: BulkActionSingle[];
  statusFilterOptions: AdminTableStatusOption[];
  columnsToggleable: boolean;
  hiddenColumnsByDefault: string[];
  searchable: boolean;
  searchPlaceholder: string | null;
  /** Null when the page decides; see `AdminTableNode`. */
  appearance: TableAppearanceValue | null;
  layout?: 'auto' | 'fixed';
  spacing?: TableSpacingValue | null;
  showFooter?: boolean;
}

export type TableNodePayload = UiNodePayload<TableProps>;
