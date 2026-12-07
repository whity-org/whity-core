'use client';

/**
 * Platform › Categories (design section 45 §4.1): what vendors sell in, up to
 * three levels, with any fields plugins add to each. Its key is made from the
 * name once and never changes, because links use it; people never see it.
 */

import { useState } from 'react';
import { FieldSelect } from '@/components/field-select';
import { LoadProblem } from '@/components/load-problem';
import { Labelled, Problem, useLocalName, usePlatformErrorText } from '@/components/platform/bits';
import { NamesFields, PluginField, namesBody, namesOf } from '@/components/platform/fields';
import { PlatformPage } from '@/components/platform/platform-frame';
import { Dialog, DialogContent, DialogDescription, DialogFooter, DialogHeader, DialogTitle } from '@/components/ui/dialog';
import { useCapabilities } from '@/hooks/useCapabilities';
import { useFetch } from '@/hooks/useFetch';
import { PLATFORM_RULES, keyFrom, platformApi, type PlatformCategory, type PlatformField } from '@/lib/platform/api';
import { useToast } from '@/lib/toast-context';
import { useTranslation } from '@whity/features/i18n';
import { Button } from '@whity/ui/button';
import { EmptyState } from '@whity/ui/empty-state';
import { Icon } from '@whity/ui/icon';

const TOP = '__top';
const LEVELS = 3;

export default function CategoriesPage() {
  const t = useTranslation('admin');
  const name = useLocalName();
  const toast = useToast();
  const { has } = useCapabilities();
  const [editing, setEditing] = useState<PlatformCategory | 'new' | null>(null);
  const categories = useFetch(() => platformApi.categories(), []);
  const list = categories.data?.data ?? [];
  const canChange = has(PLATFORM_RULES);
  const add = canChange ? (
    <Button onClick={() => setEditing('new')} data-testid="category-new">
      <Icon name="plus" />
      {t('marketplace.category.new', 'New category')}
    </Button>
  ) : undefined;

  return (
    <PlatformPage tab="categories" description={t('marketplace.categories.description', 'What your vendors sell in. Customers will look for things by these.')} action={list.length > 0 ? add : undefined}>
      {categories.error ? (
        <LoadProblem
          forbidden={categories.forbidden}
          message={t('marketplace.error.categories', 'The categories could not be loaded.')}
          onRetry={() => void categories.refetch()}
          area={t('marketplace.area', 'the platform')}
        />
      ) : categories.data === null ? (
        <div className="h-40 animate-pulse rounded-lg bg-muted" aria-busy="true" />
      ) : list.length === 0 ? (
        <EmptyState
          icon={<Icon name="list-bullet" size={24} />}
          title={t('marketplace.categories.empty', 'No categories yet')}
          description={t('marketplace.categories.emptyHint', 'Such as Bakery, or Cakes under it.')}
          action={add}
        />
      ) : (
        <ul className="divide-y divide-border rounded-lg border border-border bg-card" data-testid="categories">
          {list.map((category) => (
            <li key={category.id} className="flex min-h-12 items-center justify-between gap-3 px-4 py-1" data-testid={`category-${category.id}`}>
              <span dir="auto" className={category.level === 1 ? 'font-medium' : undefined} style={{ marginInlineStart: `${(category.level - 1) * 1.5}rem` }}>
                {name(category.name)}
              </span>
              {canChange && (
                <Button variant="outline" size="sm" onClick={() => setEditing(category)} aria-label={t('marketplace.category.changeNamed', 'Change {name}', { name: name(category.name) })}>
                  {t('marketplace.change', 'Change')}
                </Button>
              )}
            </li>
          ))}
        </ul>
      )}
      {editing !== null && (
        <CategoryDialog
          category={editing === 'new' ? null : editing}
          all={list}
          fields={categories.data?.fields ?? []}
          onClose={() => setEditing(null)}
          onSaved={() => {
            setEditing(null);
            toast.addToast(t('marketplace.saved', 'Saved.'), 'success');
            void categories.refetchSilent();
          }}
        />
      )}
    </PlatformPage>
  );
}

/** Where a category can go: not under itself or anything under it, nor so deep that what is under it falls off. */
function possibleParents(all: PlatformCategory[], category: PlatformCategory | null): PlatformCategory[] {
  const inside = new Set<number>(category === null ? [] : [category.id]);
  // The list puts every category after the one it is under.
  for (const one of all) if (one.parent_id !== null && inside.has(one.parent_id)) inside.add(one.id);
  const below = category === null ? 0 : Math.max(0, ...all.filter((one) => inside.has(one.id)).map((one) => one.level - category.level));
  return all.filter((one) => !inside.has(one.id) && one.level + 1 + below <= LEVELS);
}

function CategoryDialog({
  category,
  all,
  fields,
  onClose,
  onSaved,
}: {
  category: PlatformCategory | null;
  all: PlatformCategory[];
  fields: PlatformField[];
  onClose: () => void;
  onSaved: () => void;
}) {
  const t = useTranslation('admin');
  const name = useLocalName();
  const errorText = usePlatformErrorText();
  const [names, setNames] = useState(namesOf(category?.name));
  const [parent, setParent] = useState<number | null>(category?.parent_id ?? null);
  const [answers, setAnswers] = useState<Record<string, unknown>>(category?.fields ?? {});
  const [busy, setBusy] = useState(false);
  const [problem, setProblem] = useState<string | null>(null);

  const run = async (work: () => Promise<unknown>) => {
    setBusy(true);
    setProblem(null);
    try {
      await work();
      onSaved();
    } catch (e) {
      setProblem(errorText(e));
      setBusy(false);
    }
  };
  const save = () => {
    const given = namesBody(names);
    if (given === null) {
      setProblem(t('marketplace.needName', 'Write a name in English or Arabic.'));
      return;
    }
    const missing = fields.find((field) => field.required && (answers[field.key] === undefined || answers[field.key] === ''));
    if (missing) {
      setProblem(t('marketplace.field.needed', '{label} needs an answer.', { label: name(missing.label) }));
      return;
    }
    const body = { name: given, parent_id: parent, ...(fields.length > 0 ? { fields: Object.fromEntries(fields.map((field) => [field.key, answers[field.key] ?? null])) } : {}) };
    void run(() =>
      category === null
        ? platformApi.addCategory({
            key: keyFrom(
              names.en,
              all.map((one) => one.key),
              'category'
            ),
            ...body,
          })
        : platformApi.changeCategory(category.id, body)
    );
  };

  return (
    <Dialog open onOpenChange={(o) => !o && onClose()}>
      <DialogContent data-testid="category-dialog" className="max-h-[90vh] overflow-y-auto">
        <DialogHeader>
          <DialogTitle>{category ? t('marketplace.category.edit', 'Change the category') : t('marketplace.category.new', 'New category')}</DialogTitle>
          <DialogDescription>{t('marketplace.category.hint', 'Categories go up to three levels deep.')}</DialogDescription>
        </DialogHeader>
        <div className="grid gap-4">
          <NamesFields id="category-name" value={names} onChange={setNames} />
          <Labelled id="category-parent" label={t('marketplace.category.parent', 'Under')}>
            <FieldSelect
              id="category-parent"
              value={parent === null ? TOP : String(parent)}
              onChange={(v) => setParent(v === TOP ? null : Number(v))}
              options={[
                { value: TOP, label: t('marketplace.category.top', 'Nothing, it is at the top') },
                ...possibleParents(all, category).map((one) => ({ value: String(one.id), label: `${'– '.repeat(one.level - 1)}${name(one.name)}` })),
              ]}
            />
          </Labelled>
          {fields.map((field) => (
            <PluginField key={field.key} field={field} value={answers[field.key]} onChange={(value) => setAnswers({ ...answers, [field.key]: value })} />
          ))}
        </div>
        <Problem>{problem}</Problem>
        <DialogFooter>
          {category !== null && (
            <Button variant="outline" className="text-destructive sm:me-auto" disabled={busy} onClick={() => void run(() => platformApi.deleteCategory(category.id))} data-testid="category-delete">
              {t('marketplace.category.delete', 'Delete')}
            </Button>
          )}
          <Button variant="outline" onClick={onClose} disabled={busy}>
            {t('action.cancel', 'Cancel')}
          </Button>
          <Button onClick={save} loading={busy} data-testid="category-save">
            {category ? t('marketplace.save', 'Save changes') : t('marketplace.category.add', 'Add the category')}
          </Button>
        </DialogFooter>
      </DialogContent>
    </Dialog>
  );
}
