import {registerPage} from '@craftcms/cp';
import UiKitchenSink from './pages/UiKitchenSink.vue';
import Chips from './chips/Chips.vue';
import Headings from './headings/Headings.vue';
import IconAudit from './icon-audit/IconAudit.vue';
import TabSpacing from './tab-spacing/TabSpacing.vue';
import './layout-slots-demo/register';
import './plugin-store/releasedCraftApi';
import './assistant-demo/register';

registerPage('workbench/UiKitchenSink', UiKitchenSink);
registerPage('workbench/Chips', Chips);
registerPage('workbench/Headings', Headings);
registerPage('workbench/IconAudit', IconAudit);
registerPage('workbench/TabSpacing', TabSpacing);
