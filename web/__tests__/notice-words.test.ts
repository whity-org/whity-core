import { noticeWords, type Notice } from '@/components/inbox/inbox-notices';

jest.mock('@/lib/api/client', () => ({ api: {} }));

const notice = (data: Record<string, unknown>): Notice => ({
  id: 1, type: 'document.routing.moved', subject: '2 requests were moved to you', body: 'They now wait for you.', data, read: false, created_at: null,
});

it('reads a notice in Arabic when it carries its Arabic, and in English otherwise', () => {
  const both = notice({ subjectAr: 'نُقل إليك: طلبان', bodyAr: 'هي الآن بانتظارك.' });
  const english = { subject: '2 requests were moved to you', body: 'They now wait for you.' };

  expect(noticeWords(both, true)).toEqual({ subject: 'نُقل إليك: طلبان', body: 'هي الآن بانتظارك.' });
  expect(noticeWords(both, false)).toEqual(english);
  expect(noticeWords(notice({}), true)).toEqual(english);
});
