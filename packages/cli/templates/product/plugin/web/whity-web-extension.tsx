import { defineWebExtension } from '@whity/plugin-sdk/web';
import { ItemsScreen } from './screens/items';

/** Each screen, by the id getFrontendFeatures() gives it in {{plugin}}Plugin.php. */
export default defineWebExtension({
  plugin: '{{plugin}}',
  screens: { '{{slug}}-items': ItemsScreen },
});
