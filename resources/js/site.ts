import {configureSiteComponents} from '@/modules/site-components/config';
import {
  loadComponents,
  loadComponentsOnDemand,
} from '@/modules/site-components/loader';

const {components} = configureSiteComponents();

if (components) {
  void loadComponents(components);
} else {
  loadComponentsOnDemand();
}
