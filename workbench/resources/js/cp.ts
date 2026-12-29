import {registerPage} from '@craftcms/cp';
import UiKitchenSink from './pages/UiKitchenSink.vue';
import Chips from './chips/Chips.vue';
import Headings from './headings/Headings.vue';
import DragAndDrop from './drag-and-drop/DragAndDrop.vue';
import TabSpacing from './tab-spacing/TabSpacing.vue';
import './layout-slots-demo/register';
import './plugin-store/releasedCraftApi';
import './assistant-demo/register';

registerPage('workbench/UiKitchenSink', UiKitchenSink);
registerPage('workbench/Chips', Chips);
registerPage('workbench/Headings', Headings);
registerPage('workbench/DragAndDrop', DragAndDrop);
registerPage('workbench/TabSpacing', TabSpacing);
