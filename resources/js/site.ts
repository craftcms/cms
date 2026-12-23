import {configureSiteComponents} from '@/modules/site-components/config';
import {
  loadComponentsOnDemand,
  loadNamedComponents,
} from '@/modules/site-components/loader';

const {components} = configureSiteComponents();

if (components) {
  loadNamedComponents(components);
} else {
  loadComponentsOnDemand();
}
