'use client';

import { useCallback, useEffect, useState } from 'react';
import { api } from '@/lib/api/client';
import { useToast } from '@/lib/toast-context';
import {
  Sheet,
  SheetContent,
  SheetDescription,
  SheetHeader,
  SheetTitle,
} from '@/components/ui/sheet';
import { Button } from '@whity/ui/button';
import { ConfirmAction } from '@whity/ui/confirm-action';
import { Badge } from '@whity/ui/badge';
import { Skeleton } from '@whity/ui/skeleton';
import { IconEdit, IconPlus, IconTrash, IconUser, IconUserOff, IconX } from '@tabler/icons-react';
import { useTranslation } from '@whity/features/i18n';
import { useDateDisplay } from '@whity/features/datetime';
import type { Person, RelationView } from './types';
import type { PersonAction } from './relations-view';
import { useStructureRefusal } from '@/components/use-structure-refusal';

interface PersonDetailDrawerProps {
  /** The selected person (drawer is open when non-null), or null when closed. */
  person: Person | null;
  /** Close the drawer (clears the selection on the page). */
  onClose: () => void;
  /** Bubble an action (edit / delete / add-relation) to the page. */
  onAction: (action: PersonAction, person: Person) => void;
  /** Notify the page that the person/relations changed (triggers a refetch). */
  onChanged: () => void;
  /**
   * Whether the caller holds `relations:manage` (WC-177). When false the write
   * affordances are hidden — the structural action row (Add relation / Edit /
   * Delete) and each relation's "Remove" control — while the relations LIST
   * itself (read) stays visible.
   */
  canManage: boolean;
}

/**
 * `PersonDetailDrawer` — the management hub for the selected person, reusing the
 * OU hub's shared detail drawer (`sheet.tsx`). It owns its own relations fetch
 * (re-fetched whenever the selected person changes) so the list reflects live
 * reciprocal-derived relations, shows the person's details + the structural
 * actions (bubbled via `onAction`), and lets the operator remove a relation in
 * place. Editing/deleting are offered only for non-user relatives (a user-linked
 * shadow is managed via user management).
 */
export function PersonDetailDrawer({
  person,
  onClose,
  onAction,
  onChanged,
  canManage,
}: PersonDetailDrawerProps) {
  const { addToast } = useToast();
  const t = useTranslation('admin');
  const refused = useStructureRefusal();
  const dates = useDateDisplay();

  const [relations, setRelations] = useState<RelationView[]>([]);
  const [isLoading, setIsLoading] = useState(false);
  const [isMutating, setIsMutating] = useState(false);

  const personId = person?.id ?? null;

  const loadRelations = useCallback(async () => {
    if (personId === null) {
      return;
    }
    setIsLoading(true);
    try {
      const { data, response: res } = await api.GET('/api/v1/persons/{id}/relations', {
        params: { path: { id: personId } },
      });
      if (res.ok) {
        setRelations(((data as { data?: unknown[] } | undefined)?.data ?? []) as RelationView[]);
      }
    } catch {
      addToast(t('relations.detail.loadError', 'Failed to load relations'), 'error');
    } finally {
      setIsLoading(false);
    }
  }, [personId, addToast, t]);

  useEffect(() => {
    if (personId !== null) {
      void (async () => {
        await loadRelations();
      })();
    }
  }, [personId, loadRelations]);

  // Removing a relation can't be taken back from here: ask first (tier 2).
  const [removing, setRemoving] = useState<(typeof relations)[number] | null>(null);

  const handleRemoveRelation = async (relationId: number) => {
    setIsMutating(true);
    try {
      const { response: res, error: body } = await api.DELETE('/api/v1/relations/{id}', {
        params: { path: { id: relationId } },
      });
      if (!res.ok) {
        throw new Error(
          refused(body, t('relations.detail.removeError', 'Failed to remove relation'))
        );
      }
      addToast(t('relations.detail.removeSuccess', 'Relation removed'), 'success');
      await loadRelations();
      onChanged();
    } catch (error) {
      addToast(
        error instanceof Error
          ? error.message
          : t('relations.detail.removeError', 'Failed to remove relation'),
        'error'
      );
    } finally {
      setIsMutating(false);
    }
  };

  const Icon = person?.hasAccount ? IconUser : IconUserOff;

  return (
    <Sheet open={person !== null} onOpenChange={(open) => !open && onClose()}>
      <SheetContent aria-describedby={undefined}>
        {person && (
          <>
            <SheetHeader>
              <SheetTitle className="flex items-center gap-2">
                <Icon className="size-4 text-muted-foreground" aria-hidden />
                {person.displayName}
              </SheetTitle>
              <SheetDescription>
                {person.hasAccount
                  ? t('relations.detail.hasAccount', 'Linked to a platform account.')
                  : t('relations.detail.noAccount', 'A relative without a platform account.')}
              </SheetDescription>
              <div className="mt-1 flex flex-wrap gap-2 text-xs text-muted-foreground">
                {/*
                  #1068. A date of birth is a date on a screen, so it is
                  covered — a tenant that turned this on and then read "Born
                  1994-03-02" here would rightly call the promise broken. It is
                  also, until now, the raw wire value printed into a translated
                  sentence, which is what going through the one path fixes for
                  everybody else too.

                  The EDIT form is untouched: a date INPUT is a control a person
                  types into, not the platform's account of when work happened.
                */}
                {(() => {
                  const born = dates.date(person.birthDate);
                  if (born === null) return null;

                  return <span>{t('relations.detail.born', 'Born {date}', { date: born })}</span>;
                })()}
                {person.deceased && (
                  <Badge variant="outline">{t('relations.detail.deceased', 'Deceased')}</Badge>
                )}
              </div>
              {person.notes && (
                <p className="mt-2 text-xs text-muted-foreground">{person.notes}</p>
              )}
            </SheetHeader>

            {/* The structural action row is entirely writes; hide it unless the
                caller holds relations:manage (WC-177). */}
            {canManage && (
              <div className="flex flex-wrap gap-2">
                <Button size="sm" variant="outline" onClick={() => onAction('add-relation', person)}>
                  <IconPlus />
                  {t('relations.detail.action.addRelation', 'Add relation')}
                </Button>
                {!person.hasAccount && (
                  <Button size="sm" variant="outline" onClick={() => onAction('edit', person)}>
                    <IconEdit />
                    {t('relations.detail.action.edit', 'Edit')}
                  </Button>
                )}
                {!person.hasAccount && (
                  <Button size="sm" variant="destructive" onClick={() => onAction('delete', person)}>
                    <IconTrash />
                    {t('relations.detail.action.delete', 'Delete')}
                  </Button>
                )}
              </div>
            )}

            <section aria-labelledby="person-relations-heading" className="space-y-2">
              <h3
                id="person-relations-heading"
                className="font-heading text-xs font-semibold uppercase tracking-wide text-muted-foreground"
              >
                {t('relations.detail.relations.heading', 'Relations')}
              </h3>

              {isLoading ? (
                <Skeleton className="h-8 w-full" />
              ) : relations.length === 0 ? (
                <p className="text-xs text-muted-foreground">
                  {t('relations.detail.relations.empty', 'No relations yet.')}
                </p>
              ) : (
                <ul className="space-y-1">
                  {relations.map((relation) => (
                    <li
                      key={relation.relationId}
                      className="flex items-center justify-between gap-2 rounded-md border border-border bg-card px-2 py-1"
                    >
                      <div className="min-w-0">
                        <Badge variant="secondary">{relation.typeName}</Badge>
                        <span className="ms-2 truncate text-xs text-foreground">
                          {relation.otherPersonName}
                        </span>
                        {!relation.otherPersonHasAccount && (
                          <span className="ms-1 text-xs text-muted-foreground">
                            {t('relations.detail.relations.relativeTag', '(relative)')}
                          </span>
                        )}
                      </div>
                      {/* Remove is a DELETE write; hide it unless the caller
                          holds relations:manage (WC-177). The relation row
                          (read) stays visible. */}
                      {canManage && (
                        <Button
                          variant="ghost"
                          size="icon-sm"
                          aria-label={t(
                            'relations.detail.relations.remove',
                            'Remove relation to {name}',
                            { name: relation.otherPersonName }
                          )}
                          disabled={isMutating}
                          onClick={() => setRemoving(relation)}
                        >
                          <IconX />
                        </Button>
                      )}
                    </li>
                  ))}
                </ul>
              )}
              <p className="text-xs text-muted-foreground">
                {t(
                  'relations.detail.relations.perspective',
                  'Relations are shown from {name}’s perspective; the reciprocal is derived automatically.',
                  { name: person.displayName }
                )}
              </p>
            </section>
          </>
        )}
      </SheetContent>
      <ConfirmAction
        open={removing !== null}
        onOpenChange={(open) => {
          if (!open) setRemoving(null);
        }}
        title={t('relations.detail.remove.title', 'Remove this relation?')}
        description={t(
          'relations.detail.remove.description',
          '{person} will no longer be shown as {type} of {other}. Neither person is deleted.',
          {
            person: person?.displayName ?? '',
            type: removing?.typeName ?? '',
            other: removing?.otherPersonName ?? '',
          }
        )}
        confirmLabel={t('relations.detail.remove.confirm', 'Remove relation')}
        cancelLabel={t('relations.detail.remove.cancel', 'Cancel')}
        onConfirm={async () => {
          if (removing !== null) await handleRemoveRelation(removing.relationId);
        }}
      />
    </Sheet>
  );
}
