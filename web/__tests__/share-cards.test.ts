/**
 * Link previews (design 3.4 `SiteShareCards`, WHIT-1041): the text rules the
 * renderer depends on. The pictures themselves were checked by eye.
 */
import { clip, forDisplay, initials, inkOn, isArabic } from '@/lib/share-cards/card';
import { formShare } from '@/lib/share-cards/data';

jest.mock('next/og', () => ({ ImageResponse: class {} }));
jest.mock('next/headers', () => ({ headers: async () => new Headers() }));

describe('share card text', () => {
  it('tells Arabic content from Latin', () => {
    expect(isArabic('مخبز المثال')).toBe(true);
    expect(isArabic('Example Bakery')).toBe(false);
    expect(isArabic('Book a time · مخبز')).toBe(false);
  });

  it('clips on a word boundary with an ellipsis', () => {
    expect(clip('Book your first visit', 100)).toBe('Book your first visit');
    expect(clip('Ethics approval for the long study of bread', 20)).toBe('Ethics approval for…');
  });

  it('gives the renderer Arabic words in display order, short enough not to wrap', () => {
    expect(forDisplay('انضم إلى مخبز', true, 28)).toBe('مخبز إلى انضم');
    expect(forDisplay('Join Example Bakery', false, 28)).toBe('Join Example Bakery');
  });

  it('writes white on a dark colour and near-black on a light one', () => {
    expect(inkOn('#0961bb')).toBe('#ffffff');
    expect(inkOn('#f5d000')).toBe('#141414');
    expect(inkOn('not a colour')).toBe('#ffffff');
  });

  it('makes two initials for a workspace with no logo', () => {
    expect(initials('Example Bakery')).toBe('EB');
    expect(initials('default')).toBe('D');
  });
});

describe("a form's link preview", () => {
  const serve = (form: unknown) => {
    global.fetch = jest.fn(async (url: string) => ({
      ok: true,
      json: async () => ({ data: url.includes('/public/forms/') ? form : { siteName: 'Example University' } }),
    })) as unknown as typeof fetch;
  };
  const before = global.fetch;
  afterEach(() => {
    global.fetch = before;
  });

  it('reads a title and description kept in two languages', async () => {
    serve({ name: { en: 'Ethics form' }, title: { en: 'Ethics application', ar: 'طلب أخلاقيات' }, description: { en: 'Before you start.' } });
    const share = await formShare('abc');
    expect(share.title).toBe('Ethics application · Example University');
    expect(share.description).toBe('Before you start.');
    expect(share.card).toMatchObject({ title: 'Ethics application', subtitle: 'Before you start.' });
  });

  it('still reads plain texts, and a form with only Arabic', async () => {
    serve({ name: 'Contact us', title: null, description: null });
    expect((await formShare('abc')).title).toBe('Contact us · Example University');
    serve({ name: { ar: 'نموذج طلب الموافقة الأخلاقية' } });
    expect((await formShare('abc')).title).toBe('نموذج طلب الموافقة الأخلاقية · Example University');
  });
});
