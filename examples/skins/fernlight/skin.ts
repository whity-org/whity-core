/**
 * Fernlight Clinic, an invented brand: calm, spacious and soft. Written with
 * the TypeScript builder, starting from one colour and a personality.
 *
 *   node packages/plugin-sdk/bin/whity-skin.mjs build examples/skins/fernlight
 */
import { defineSkin, skinFromColour } from '@whity/plugin-sdk/skin';

const start = skinFromColour('#2f6f62', { id: 'sample.fernlight', name: { en: 'Fernlight Clinic', ar: 'عيادة فيرنلايت' }, personality: 'calm' });

export default defineSkin({
  ...start,
  theme: {
    ...start.theme,
    colour: {
      scheme: 'tonal',
      neutral: 'warm',
      seeds: { tertiary: '#b98a2e' },
      overrides: { light: { 'primary-tint': '#e3efe8', 'sidebar-primary': '#e3efe8' } },
    },
    type: { family: 'plex', scale: 'roomy' },
  },
  fonts: [
    {
      id: 'baloo',
      family: 'Baloo Bhaijaan 2',
      scripts: ['latin', 'arabic'],
      files: [
        { path: 'assets/baloo-latin-400.woff2', weight: 400, script: 'latin' },
        { path: 'assets/baloo-latin-600.woff2', weight: 600, script: 'latin' },
        { path: 'assets/baloo-arabic-400.woff2', weight: 400, script: 'arabic' },
        { path: 'assets/baloo-arabic-600.woff2', weight: 600, script: 'arabic' },
      ],
      licence: { id: 'OFL-1.1', file: 'assets/baloo-ofl.txt' },
    },
  ],
  typography: { heading: { latin: 'skin:baloo', arabic: 'skin:baloo' } },
  signIn: { layout: 'split', artwork: { light: 'assets/sign-in.svg', dark: 'assets/sign-in-dark.svg' } },
  art: { empty: 'assets/empty.svg' },
  shell: {
    layout: 'sidebar',
    tone: 'page',
    menus: [
      {
        roles: ['*'],
        items: [
          { id: 'dashboard', label: { en: 'Today', ar: 'اليوم' } },
          { id: 'calendar', label: { en: 'Appointments', ar: 'المواعيد' } },
          { id: 'contacts', label: { en: 'Patients', ar: 'المرضى' } },
          { id: 'inbox' },
        ],
        rest: 'more',
      },
    ],
  },
  words: {
    strings: {
      'admin:contacts.title': { en: 'Patients', ar: 'المرضى' },
      'admin:contacts.new': { en: 'New patient', ar: 'مريض جديد' },
      'admin:contacts.empty.title': { en: 'No patients yet', ar: 'لا يوجد مرضى بعد' },
      'admin:contacts.kind.customer': { en: 'Patient', ar: 'مريض' },
      'admin:contacts.tab.customers': { en: 'Patients', ar: 'المرضى' },
      'admin:contacts.description': { en: 'Everyone in our care', ar: 'كل من نرعاهم' },
    },
  },
});
