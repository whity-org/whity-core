import { defineWebExtension } from '@whity/plugin-sdk/web';
import { {{Records}}Screen } from './screens/{{recordsSlug}}';

/** Each screen, by the id getFrontendFeatures() gives it in {{plugin}}Plugin.php. */
export default defineWebExtension({
  plugin: '{{plugin}}',
  screens: { '{{slug}}-{{recordsSlug}}': {{Records}}Screen },
});
