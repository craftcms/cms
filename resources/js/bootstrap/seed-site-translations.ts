import {setTranslations} from '@craftcms/ui/utilities/translate';

// Imported first by the site entry, so components upgraded as their modules
// define them already have the translations.
const translations = document.getElementById(
  'craft-web-components-translations'
)?.textContent;

if (translations) {
  setTranslations(JSON.parse(translations));
}
