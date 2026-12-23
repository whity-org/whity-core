import { defineSkin } from '@whity/plugin-sdk/skin';

export default defineSkin({
  id: 'comet.juniors',
  version: '1.0.0',
  name: { en: 'Comet Juniors', ar: 'كوميت للناشئين' },
  brand: { colour: '#ff5a1f', ink: '#1d1035', name: { en: 'Comet Juniors', ar: 'كوميت للناشئين' }, icon: { app: 'assets/icon.svg', maskable: 'assets/icon-maskable.svg', tab: 'assets/icon-tab.svg' }, loader: { light: 'assets/loader.svg' } },
  theme: {
    colour: {
      scheme: 'vibrant',
      neutral: 'warm',
      seeds: { tertiary: '#2436e8' },
      overrides: { light: { 'primary-container': '#ffd84d', 'on-primary-container': '#171717' } },
    },
    type: { family: 'rubik' },
    shape: { preset: 'square' },
    elevation: { style: 'flat', float: 'strong' },
    motion: { preset: 'expressive' },
  },
  fonts: [
    {
      id: 'lalezar',
      family: 'Lalezar',
      scripts: ['latin', 'arabic'],
      files: [
        { path: 'assets/lalezar-latin.woff2', weight: 400, script: 'latin' },
        { path: 'assets/lalezar-arabic.woff2', weight: 400, script: 'arabic' },
      ],
      licence: { id: 'OFL-1.1', file: 'assets/lalezar-ofl.txt' },
    },
  ],
  typography: { heading: { latin: 'skin:lalezar', arabic: 'skin:lalezar' }, headingCase: 'upper', headingScale: 'loud', numbers: 'text' },
  components: { button: 'poster', card: 'tinted', table: 'striped', navigation: 'underline' },
  shell: {
    layout: 'topbar',
    tone: 'brand',
    menus: [
      {
        roles: ['*'],
        items: [
          { id: 'dashboard', label: { en: 'Clubhouse', ar: 'النادي' } },
          { id: 'contacts', label: { en: 'Players', ar: 'اللاعبون' } },
          { id: 'calendar', label: { en: 'Training', ar: 'التدريب' } },
          { id: 'inbox' },
        ],
        rest: 'more',
      },
    ],
  },
  signIn: {
    layout: 'cover',
    artwork: { light: 'assets/cover.svg', dark: 'assets/cover-dark.svg' },
    headline: { en: 'Boots on. Game on.', ar: 'جاهزون للمباراة' },
  },
  art: { empty: 'assets/empty.svg', error: 'assets/error.svg', home: 'assets/home.svg' },
  words: {
    strings: {
      'admin:contacts.title': { en: 'Players', ar: 'اللاعبون' },
      'admin:contacts.new': { en: 'Sign a player', ar: 'لاعب جديد' },
      'admin:contacts.empty.title': { en: 'No players yet', ar: 'لا يوجد لاعبون بعد' },
      'admin:contacts.kind.customer': { en: 'Player', ar: 'لاعب' },
      'admin:contacts.tab.customers': { en: 'Players', ar: 'اللاعبون' },
      'admin:contacts.description': { en: 'The whole squad', ar: 'الفريق كله' },
    },
  },
});
