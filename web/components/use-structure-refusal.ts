'use client';

import { useCallback } from 'react';
import { useLanguageCode, useTranslation } from '@whity/features/i18n';
import { refusedText } from '@/lib/refused-text';

/**
 * Why a change to a unit, a family link, a delegation, a time away or a
 * workspace was refused, in the reader’s language (#3480).
 */
export function useStructureRefusal(): (answer: unknown, fallback: string) => string {
  const t = useTranslation('admin');
  const language = useLanguageCode();

  return useCallback(
    (answer, fallback) => {
      const details = (answer as { details?: { count?: unknown; limit?: unknown; max?: unknown; fields_ar?: { slug?: unknown } } } | null | undefined)?.details ?? {};
      // The rules of a workspace's handle come with their own Arabic.
      if (language === 'ar' && typeof details.fields_ar?.slug === 'string') return details.fields_ar.slug;
      const words = {
        away_staff_only: t('structure.refused.awayStaffOnly', 'Handing over is for the people who work here.'),
        away_self: t('structure.refused.awaySelf', 'Choose someone else to decide for you.'),
        away_delegate: t('structure.refused.awayDelegate', 'That person isn’t in this workspace.'),
        away_covers: t('structure.refused.awayCovers', 'Choose at least one thing to hand over.'),
        away_dates: t('structure.refused.awayDates', 'Choose a start day and a later day you’re back, within a year.'),
        grantee_gone: t('structure.refused.granteeGone', 'Whoever you chose is no longer here. Choose again.'),
        permission_missing: t('structure.refused.permissionMissing', 'Choose at least one permission.'),
        end_not_ahead: t('structure.refused.endNotAhead', 'Choose an end day that is still to come.'),
        delegation_gone: t('structure.refused.delegationGone', 'This delegation is no longer here.'),
        exceeds_your_access: t('people.refused.exceedsYourAccess', 'This needs access you don’t have yourself. Ask somebody who has it.'),
        unit_gone: t('people.refused.unitGone', 'This unit isn’t in the workspace. Choose another one.'),
        name_missing: t('people.refused.nameMissing', 'Enter a name.'),
        text_empty: t('people.refused.nameMissing', 'Enter a name.'),
        text_long: t('people.refused.tooLong', 'That text is too long. The most allowed is {limit} characters.', { limit: String(details.max ?? '') }),
        role_gone: t('people.refused.roleGone', 'This role no longer exists. Choose another one.'),
        too_long: t('people.refused.tooLong', 'That text is too long. The most allowed is {limit} characters.', { limit: String(details.limit ?? '') }),
        add_on_refused: t('people.refused.addOnRefused', 'An add-on in this workspace doesn’t allow this.'),
        parent_gone: t('structure.refused.parentGone', 'The unit above it isn’t in this workspace. Choose another one.'),
        unit_name_taken: t('structure.refused.unitNameTaken', 'There is already a unit with this name in the same place. Choose another name.'),
        unit_inside_itself: t('structure.refused.unitInsideItself', 'A unit can’t be placed inside itself or a unit below it.'),
        unit_has_units: t('structure.refused.unitHasUnits', 'There are other units inside it ({count}). Move or delete them first.', { count: String(details.count ?? '') }),
        unit_has_people: t('structure.refused.unitHasPeople', 'People are still in it ({count}). Move them to another unit first.', { count: String(details.count ?? '') }),
        unit_has_documents: t('structure.refused.unitHasDocuments', 'Documents are still filed under it ({count}). Move them first.', { count: String(details.count ?? '') }),
        unit_has_role: t('structure.refused.unitHasRole', 'This unit has that role already, or the role is gone.'),
        unit_role_gone: t('structure.refused.unitRoleGone', 'This unit no longer has that role.'),
        family_person_gone: t('structure.refused.familyPersonGone', 'This person is no longer here. Load the page again.'),
        choose_workspace: t('structure.refused.chooseWorkspace', 'Open one workspace first, then add the person there.'),
        has_account: t('structure.refused.hasAccount', 'This person has an account here, so change them on the Users page.'),
        related_to_self: t('structure.refused.relatedToSelf', 'A person can’t be related to themselves. Choose somebody else.'),
        relation_exists: t('structure.refused.relationExists', 'These two are already linked this way.'),
        relation_gone: t('structure.refused.relationGone', 'This link is no longer here.'),
        workspace_name_taken: t('structure.refused.workspaceNameTaken', 'There is already a workspace with this name. Choose another name.'),
        operators_only: t('structure.refused.operatorsOnly', 'Only whoever runs this {product} can add workspaces here.'),
      };
      return refusedText(answer, language, words, fallback);
    },
    [language, t]
  );
}
