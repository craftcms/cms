import {nothing} from 'lit';
import CraftDialog from '@craftcms/ui/components/dialog/dialog';
import {setIconResolver} from '@craftcms/ui/utilities/icons';

/**
 * A dialog built on `craft-dialog` under its own name, as the element selector
 * modal and plugins' dialogs are. Defined as `plugin-dialog`.
 */
class PluginDialog extends CraftDialog {}

if (!customElements.get('plugin-dialog')) {
  customElements.define('plugin-dialog', PluginDialog);
}

// The real dialog brings in `craft-icon`, which would fetch its icons
setIconResolver(() => nothing);
