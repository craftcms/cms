import {configureIcons} from '@/bootstrap/icons';
import {setTranslations} from '@craftcms/ui/utilities/translate';

interface SiteComponentsConfig {
  /** The tags to load, or `null` to load each one the page uses. */
  components: string[] | null;
  iconBaseUrl?: string;
  translations?: Parameters<typeof setTranslations>[0];
}

/** Reads what PHP's `WebComponents` put on the page, and sets the components up with it. */
export function configureSiteComponents(): SiteComponentsConfig {
  const json = document.getElementById('craft-web-components')?.textContent;
  const config: SiteComponentsConfig = json
    ? JSON.parse(json)
    : {components: null};

  setTranslations(config.translations ?? {});
  configureIcons(config.iconBaseUrl);

  return config;
}
