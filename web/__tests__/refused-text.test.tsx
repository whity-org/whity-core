/** A refusal reads in the reader's language when the server sends its code (#3480). */
import React from 'react';
import { render, screen, waitFor } from '@testing-library/react';
import { LanguageContext } from '@whity/features/i18n';
import { InventoryRequestError } from '@/lib/inventory/api';
import { SalesRequestError } from '@/lib/sales/api';
import { RefusedAnswer, refusedText } from '@/lib/refused-text';

const mockApiClient = jest.fn();
jest.mock('@/lib/auth-context', () => ({ useAuth: () => ({ apiClient: mockApiClient, user: { id: 7 } }) }));
jest.mock('@/lib/api/client', () => jest.requireActual('./helpers/client-via-mock').clientVia(() => mockApiClient));
jest.mock('@/lib/toast-context', () => ({ useToast: () => ({ addToast: jest.fn() }) }));
jest.mock('next/navigation', () => ({ ...jest.requireActual('next/navigation'), useSearchParams: () => new URLSearchParams() }));

import { useLibraryRefusal } from '@/app/(protected)/admin/document-library/use-library-refusal';
import { useRouteRefusal } from '@/app/(protected)/admin/document-route-templates/use-route-refusal';
import { useInventoryRefusal } from '@/components/inventory/use-inventory-refusal';
import { useSalesRefusal } from '@/components/sales/use-sales-refusal';
import { useAdapterInWords } from '@/components/use-people-refusal';
import { useStructureRefusal } from '@/components/use-structure-refusal';
import { useAccountRefusal } from '@/components/use-account-refusal';
import { useRoutingRefusal } from '@/components/documents/use-routing-refusal';
import ApprovalsPage from '@/app/(protected)/admin/approvals/page';

const words = { already_gone: 'فات أوان التراجع عن هذا.' };
const gone = { error: 'It is too late to take this back.', details: { code: 'already_gone' } };

describe('refusedText', () => {
  it('uses the words for the code, and the server’s sentence for English or an unknown code', () => {
    expect(refusedText(gone, 'ar', words, 'x')).toBe(words.already_gone);
    expect(refusedText({ ...gone, details: { reason: 'already_gone' } }, 'ar', words, 'x')).toBe(words.already_gone);
    expect(refusedText(gone, 'en', words, 'x')).toBe(gone.error);
    expect(refusedText({ error: 'New one', details: { code: 'toString' } }, 'ar', words, 'x')).toBe('New one');
    expect(refusedText(undefined, 'ar', words, 'لم يُحفظ')).toBe('لم يُحفظ');
  });
});

it('says that Approvals could not load in Arabic, though the texts arrive after the failure', async () => {
  mockApiClient.mockResolvedValue({ ok: false, status: 500, json: () => Promise.resolve({ error: 'Internal error' }) });
  const context = (arabic: boolean) =>
    ({
      currentLanguage: arabic ? 'ar' : null,
      ensureDomain: () => undefined,
      getTranslation: (_domain: string, key: string, fallback?: string) =>
        arabic && key === 'approvals.error.list' ? 'تعذّر تحميل الموافقات.' : (fallback ?? key),
    }) as unknown as React.ContextType<typeof LanguageContext>;
  const page = (arabic: boolean) => (
    <LanguageContext.Provider value={context(arabic)}>
      <ApprovalsPage />
    </LanguageContext.Provider>
  );
  const { rerender } = render(page(false));
  await waitFor(() => expect(screen.getByText('Your approvals could not be loaded.')).toBeInTheDocument());
  rerender(page(true));
  expect(screen.getByText('تعذّر تحميل الموافقات.')).toBeInTheDocument();
});

it('tells an Arabic reader that a collection name is taken', () => {
  const taken = { error: 'You already have a collection with that name', details: { code: 'collection_name_taken' } };
  const Shown = () => <p>{useLibraryRefusal()(taken, 'x')}</p>;
  const context = {
    currentLanguage: 'ar',
    ensureDomain: () => undefined,
    getTranslation: (_domain: string, key: string, fallback?: string) =>
      key === 'organizer.refused.nameTaken' ? 'لديك مجموعة بهذا الاسم من قبل.' : (fallback ?? key),
  } as unknown as React.ContextType<typeof LanguageContext>;
  render(
    <LanguageContext.Provider value={context}>
      <Shown />
    </LanguageContext.Provider>
  );
  expect(screen.getByText('لديك مجموعة بهذا الاسم من قبل.')).toBeInTheDocument();
});

it('keeps the numbers when it says in Arabic that a step reaches too many people', () => {
  const crowd = { error: 'Step 2 resolved to 900', details: { code: 'too_many_people', step: 2, count: 900, limit: 500 } };
  const Shown = () => <p>{useRoutingRefusal()(crowd, 'x')}</p>;
  const context = {
    currentLanguage: 'ar',
    ensureDomain: () => undefined,
    getTranslation: (_domain: string, key: string, fallback?: string) =>
      key === 'routing.refused.tooManyPeople' ? 'الخطوة {step}: {count} من {limit}' : (fallback ?? key),
  } as unknown as React.ContextType<typeof LanguageContext>;
  render(
    <LanguageContext.Provider value={context}>
      <Shown />
    </LanguageContext.Provider>
  );
  expect(screen.getByText('الخطوة 2: 900 من 500')).toBeInTheDocument();
});

it('says what is wrong with a drawn route in plain words, in English too', () => {
  const nobody = { error: "Step 2: the 'role' rule needs a 'role_id' naming the role its recipients hold", details: { code: 'choose_who', step: 2 } };
  const plugin = { error: 'Step 1: choose a committee', details: null };
  const Shown = () => {
    const refused = useRouteRefusal();
    return <p>{[nobody, plugin].map((answer) => refused(answer, 'x')).join(' | ')}</p>;
  };
  const context = {
    currentLanguage: 'en',
    ensureDomain: () => undefined,
    getTranslation: (_domain: string, key: string, fallback?: string) => fallback ?? key,
  } as unknown as React.ContextType<typeof LanguageContext>;
  render(
    <LanguageContext.Provider value={context}>
      <Shown />
    </LanguageContext.Provider>
  );
  expect(
    screen.getByText('Choose again who stage 2 goes to. Nobody is chosen, or the choice can’t be used. | Step 1: choose a committee')
  ).toBeInTheDocument();
});

it('says why an email address or password was refused, with the limit filled in', () => {
  const answers = [
    { error: 'Password must be at least 12 characters', details: { code: 'password_short', limit: 12 } },
    { error: 'Too many attempts. Try again in a minute.', details: { code: 'rate_limited', retry_after: 60 } },
  ];
  const Shown = () => {
    const refused = useAccountRefusal();
    return <p>{answers.map((answer) => refused(answer, 'x')).join(' | ')}</p>;
  };
  const context = {
    currentLanguage: 'ar',
    ensureDomain: () => undefined,
    getTranslation: (_domain: string, key: string, fallback?: string) => fallback ?? key,
  } as unknown as React.ContextType<typeof LanguageContext>;
  render(
    <LanguageContext.Provider value={context}>
      <Shown />
    </LanguageContext.Provider>
  );
  expect(
    screen.getByText('Choose a longer password, with at least 12 characters. | Too many tries. Wait a few minutes, then try again.')
  ).toBeInTheDocument();
});

it('words the refusals of a shared screen’s adapter, and leaves the rest of it alone', async () => {
  const broken = new Error('offline');
  const own = {
    save: async (): Promise<string> => {
      throw new RefusedAnswer('Role already exists', { error: 'Role already exists', details: { code: 'role_name_taken' } });
    },
    load: async (id: number): Promise<number> => id,
    fail: async (): Promise<void> => {
      throw broken;
    },
  };
  const seen: (typeof own)[] = [];
  const Shown = () => {
    seen.push(useAdapterInWords(own));
    return null;
  };
  const reader = (currentLanguage: string) =>
    ({
      currentLanguage,
      ensureDomain: () => undefined,
      getTranslation: (_domain: string, key: string, fallback?: string) => fallback ?? key,
    }) as unknown as React.ContextType<typeof LanguageContext>;
  const shown = render(
    <LanguageContext.Provider value={reader('ar')}>
      <Shown />
    </LanguageContext.Provider>
  );
  await expect(seen[0].save()).rejects.toThrow('There is already a role with this name. Choose another name.');
  await expect(seen[0].load(7)).resolves.toBe(7);
  await expect(seen[0].fail()).rejects.toBe(broken);

  shown.rerender(
    <LanguageContext.Provider value={reader('en')}>
      <Shown />
    </LanguageContext.Provider>
  );
  expect(seen.at(-1)).toBe(seen[0]);
  await expect(seen[0].save()).rejects.toThrow('Role already exists');
});

it('says which line of an order was refused, and never shows our own English to other readers', () => {
  const over = new SalesRequestError('Not saved', 409, 'lines[1]: that is more Cake than is left to deliver', 'over_delivery', {
    field: 'lines[1].quantity',
    code: 'over_delivery',
    name: 'Cake',
  });
  const zero = new SalesRequestError('Not saved', 422, 'lines[1].quantity must be more than 0', 'quantity_zero', { field: 'lines[1]', code: 'quantity_zero' });
  const veto = new SalesRequestError('Not saved', 409, 'Our add-on says no', 'vetoed', { code: 'vetoed' });
  const lost = new SalesRequestError('The order could not be saved', 500, null);
  const Shown = () => {
    const refused = useSalesRefusal();
    return <p>{[over, zero, veto, lost].map((error) => refused(error)).join(' | ')}</p>;
  };
  const context = {
    currentLanguage: 'ar',
    ensureDomain: () => undefined,
    getTranslation: (_domain: string, key: string, fallback?: string) => fallback ?? key,
  } as unknown as React.ContextType<typeof LanguageContext>;
  render(
    <LanguageContext.Provider value={context}>
      <Shown />
    </LanguageContext.Provider>
  );
  expect(
    screen.getByText('That is more Cake than is left to deliver. | Line 2: The quantity has to be more than 0. | Our add-on says no | That didn’t work. Try again.')
  ).toBeInTheDocument();
});

it('names the item when stock is refused, also when an order moves it', () => {
  const details = { field: 'lines[1].quantity', code: 'unit_mismatch', name: 'Flour', unit: 'box', base: 'kg' };
  const flour = new InventoryRequestError('Not saved', 422, '"box" doesn\'t convert to kg for this item', 'unit_mismatch', details);
  const gone = new InventoryRequestError('Not saved', 404, 'Count not found');
  const order = new SalesRequestError('Not saved', 422, '"box" doesn\'t convert to kg for this item', 'unit_mismatch', details);
  const Shown = () => {
    const stock = useInventoryRefusal();
    const sales = useSalesRefusal();
    return <p>{[stock(flour), stock(gone), sales(order)].join(' | ')}</p>;
  };
  const context = {
    currentLanguage: 'ar',
    ensureDomain: () => undefined,
    getTranslation: (_domain: string, key: string, fallback?: string) => fallback ?? key,
  } as unknown as React.ContextType<typeof LanguageContext>;
  render(
    <LanguageContext.Provider value={context}>
      <Shown />
    </LanguageContext.Provider>
  );
  const said = 'Flour: “box” can’t be turned into “kg” for this item.';
  expect(screen.getByText(`${said} | This is no longer here. Reload the page. | ${said}`)).toBeInTheDocument();
});

it('says why a unit, a time away or a workspace was refused, with the count and the handle’s own Arabic', () => {
  const answers = [
    { error: 'Cannot delete organizational unit with 3 assigned member(s)', details: { code: 'unit_has_people', count: 3 } },
    { error: 'Choose someone else to decide for you.', details: { code: 'away_self', reason: 'self' } },
    { error: 'Another workspace already uses that handle.', details: { code: 'handle_taken', fields_ar: { slug: 'مساحة عمل أخرى تستخدم هذا المعرّف.' } } },
  ];
  const Shown = () => {
    const refused = useStructureRefusal();
    return <p>{answers.map((answer) => refused(answer, 'x')).join(' | ')}</p>;
  };
  const context = {
    currentLanguage: 'ar',
    ensureDomain: () => undefined,
    getTranslation: (_domain: string, key: string, fallback?: string) =>
      key === 'structure.refused.awaySelf' ? 'اختر شخصاً آخر يقرّر بدلاً منك.' : (fallback ?? key),
  } as unknown as React.ContextType<typeof LanguageContext>;
  render(
    <LanguageContext.Provider value={context}>
      <Shown />
    </LanguageContext.Provider>
  );
  expect(
    screen.getByText('People are still in it (3). Move them to another unit first. | اختر شخصاً آخر يقرّر بدلاً منك. | مساحة عمل أخرى تستخدم هذا المعرّف.')
  ).toBeInTheDocument();
});
