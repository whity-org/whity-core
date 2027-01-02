/** WHIT-1489: core's inbox items are said in the reader's language, from `meta.text` and its parts. */

import { renderHook } from '@testing-library/react';
import ar from '../../database/i18n/ar/documents.json';

let language = 'ar';
jest.mock('@whity/features/i18n', () => ({
  useLanguageCode: () => language,
  useTranslation: () => (key: string, fallback: string, params: Record<string, string> = {}) =>
    Object.entries(params).reduce(
      (text, [name, value]) => text.replace(`{${name}}`, value),
      language === 'ar' ? ((ar.keys as Record<string, string>)[key] ?? fallback) : fallback
    ),
}));

import { useInboxItemText } from '@/lib/inbox-item-text';
import { proposalsInboxHref } from '@/lib/proposals/api';

const say = (item: Parameters<ReturnType<typeof useInboxItemText>>[0]) => renderHook(() => useInboxItemText()).result.current(item);

describe('useInboxItemText', () => {
  beforeEach(() => {
    language = 'ar';
  });

  it.each([
    ['next_step', { kind: 'call', subject: '', about: 'دانا' }, 'مكالمة', 'الخطوة التالية في دانا'],
    ['quote_accepted', { deal_title: 'حفل', number: null }, 'قُبل عرض السعر: هل تسجّل أن حفل تمت؟', 'قبل العميل عرض السعر'],
    ['proposal_accepted', { deal_title: 'حفل', number: 'P-7' }, 'قُبل العرض: هل تسجّل أن حفل تمت؟', 'قبل العميل ⁦P-7⁩'],
    ['questions_answered', { contact_name: 'دانا', draft_title: 'تطبيق' }, 'وصلت إجابات دانا عن أسئلتك', 'راجع المسودة «تطبيق» وأرسلها'],
    ['new_hours', { names: { en: 'App', ar: 'تطبيق' }, name: 'App', finished_count: 3, hours: '45', usual_hours: '30' }, 'ساعات معتادة جديدة لـ تطبيق؟', 'المشاريع المنتهية: 3. الساعات الفعلية نحو 45، والمعتادة 30'],
    ['platform_applied', { name: 'مخبز المثال', handle: '@example-bakery' }, 'مخبز المثال: طلب بيع على منصتك', '⁦@example-bakery⁩'],
    ['platform_invited', { names: { en: 'Example Market', ar: 'سوق المثال' }, name: 'Example Market', handle: '@example-market' }, 'دعوة إلى البيع على سوق المثال', '⁦@example-market⁩'],
    ['webhook_paused', { name: 'المتجر', host: 'shop.example.com', reason: 'failing' }, 'توقف خطاف الويب مؤقتًا: المتجر', 'لم يستلم ⁦shop.example.com⁩ شيئًا منذ 3 أيام'],
    ['batch_failed', { made: 12, total: 40 }, 'توقف إصدار مستنداتك: أُنجز ⁦12⁩ من ⁦40⁩', 'يظهر ذلك أيضًا لمن يدير Whity، ويمكنه تشغيله مجددًا. وما صدر من المستندات باقٍ.'],
    ['payment_waiting', { amount: '5.000 JOD', customer: 'دانا', reason: 'late' }, 'دفعة قدرها ⁦5.000 JOD⁩ من دانا', 'دُفعت بعد فوات الأوان'],
  ])('says %s in Arabic', (text, meta, title, subtitle) => {
    expect(say({ title: 'English', subtitle: 'English', meta: { text, ...meta } })).toEqual({ title, subtitle });
  });

  it('says a form’s name in the reader’s language', () => {
    const names = { en: 'Grant request', ar: 'طلب منحة' };
    expect(say({ title: 'Grant request', subtitle: null, meta: { names } }).title).toBe('طلب منحة');
    expect(say({ title: 'Grant request', subtitle: null, meta: { text: 'opinion_requested', names } }).title).toBe('طلب منحة');
    expect(say({ title: 'Grant request', subtitle: null, meta: { name: 'Something else' } }).title).toBe('Grant request');
  });

  it('goes by what a form is about, else its name and number (WHIT-2355)', () => {
    const names = { en: 'Grant request', ar: 'طلب منحة' };
    expect(say({ title: 'Orbit study', subtitle: 'Grant request', meta: { names, headline: 'Orbit study', reference: null } })).toEqual({ title: 'Orbit study', subtitle: 'طلب منحة' });
    expect(say({ title: 'Grant request · GR-7', subtitle: null, meta: { names, headline: null, reference: 'GR-7' } }).title).toBe('طلب منحة · GR-7');
  });

  it('says the first rate without a rate before it', () => {
    language = 'en';
    const meta = { text: 'new_rate', catalog_name: 'Apps', rate: 'JOD 33.500', current_rate: null };
    expect(say({ title: '', subtitle: null, meta }).subtitle).toBe('Costs and hours moved: ⁦JOD 33.500⁩ an hour');
  });

  it('keeps the server’s words for anything else', () => {
    expect(say({ title: 'Leave request', subtitle: 'HR', meta: { text: 'acme' } })).toEqual({ title: 'Leave request', subtitle: 'HR' });
  });

  it('opens the draft a customer’s answers made', () => {
    expect(proposalsInboxHref({ resource_type: 'proposal', resource_id: '12', meta: {} })).toBe('/sales/proposals/12');
  });
});
