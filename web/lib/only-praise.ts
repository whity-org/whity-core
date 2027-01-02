/**
 * A note that only says "Good" (WHIT-2346). It tells nobody what to do, and the
 * choice beside it already says it, so it is not sent as a note. Whole notes
 * only, from a short list: "Good, but shorten it" and "Not good" stay notes.
 */
const PRAISE = new Set([
  'good', 'very good', 'good job', 'good work', 'all good', 'looks good', 'it is good', 'its good', 'good as it is', 'well done', 'excellent', 'great', 'perfect', 'nice',
  'ok', 'okay', 'fine', 'agree', 'agreed', 'approved', 'accepted',
  'none', 'nothing', 'no comment', 'no comments', 'no note', 'no notes', 'no changes', 'no changes needed',
  'جيد', 'جيدة', 'جيد جدا', 'جيدة جدا', 'جيد كما هو', 'ممتاز', 'ممتازة', 'رائع', 'رائعة', 'تمام', 'حسن', 'حسنا', 'مناسب', 'مناسبة', 'موافق', 'موافقة', 'مقبول', 'مقبولة',
  'لا شيء', 'لا يوجد', 'لا ملاحظات', 'لا يوجد ملاحظات', 'لا توجد ملاحظات', 'لا يوجد تعليق', 'لا تعليق', 'لا يلزم تعديل',
]);

export function onlyPraise(text: string): boolean {
  const words = text
    .normalize('NFKC')
    .toLowerCase()
    .replace(/[\u064B-\u0652\u0640'’]/g, '')
    .replace(/[^\p{L}\p{N}]+/gu, ' ')
    .trim();
  return PRAISE.has(words);
}
