/** The extension of a registered export format, such as `csv`. */
export type ElementIndexExportFormat = string;

/** A type of export an element index's Export menu offers. */
export type ElementIndexExporter = {
  type: string;
  name: string;
  formattable: boolean;
  /**
   * The formats it can be written as. Empty for an exporter that writes its
   * own file.
   */
  formats?: Array<{
    extension: ElementIndexExportFormat;
    name: string;
    /** Why the format can't export the index's elements, if it can't. */
    disabledReason?: string;
  }>;
  /**
   * Whether the user can include sensitive data, which the type otherwise
   * removes.
   */
  canIncludeSensitiveData?: boolean;
};
