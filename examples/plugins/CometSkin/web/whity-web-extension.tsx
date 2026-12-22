import { defineWebExtension } from '@whity/plugin-sdk/web';
import { NextMatch } from './next-match';

export default defineWebExtension({
  plugin: 'CometSkin',
  screens: {},
  slots: [{ slot: 'home.hero', skin: 'comet.juniors', component: NextMatch }],
});
