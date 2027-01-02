'use client';

import { useState } from 'react';
import { api } from '@/lib/api/client';
import { useToast } from '@/lib/toast-context';
import {
  Dialog,
  DialogContent,
  DialogDescription,
  DialogFooter,
  DialogHeader,
  DialogTitle,
} from '@/components/ui/dialog';
import { Button } from '@whity/ui/button';
import { Select, SelectContent, SelectItem, SelectTrigger, SelectValue } from '@whity/ui/select';
import { usePeopleRefusal } from '@/components/use-people-refusal';
import { useTranslation } from '@whity/features/i18n';
import { useRoleOptions } from './use-role-options';
import type { User } from './page';

interface MakeStaffModalProps {
  isOpen: boolean;
  onOpenChange: (open: boolean) => void;
  user: Pick<User, 'id' | 'name' | 'email'>;
  onSuccess: () => void;
}

/**
 * Make a customer staff (somebody who joined through the workspace's join
 * link): choose the role they get. The server changes the membership's kind and
 * role together, checks the role holds nothing the admin does not, takes a staff
 * seat, and records it in the audit log.
 */
export function MakeStaffModal({ isOpen, onOpenChange, user, onSuccess }: MakeStaffModalProps) {
  const { addToast } = useToast();
  const t = useTranslation('admin');
  const refused = usePeopleRefusal();
  const { roleOptions, isLoadingRoles } = useRoleOptions(isOpen);
  const [role, setRole] = useState('');
  const [saving, setSaving] = useState(false);

  const save = async () => {
    if (role === '') return;
    setSaving(true);
    try {
      const { error, response } = await api.POST('/api/v1/users/{id}/make-staff', {
        params: { path: { id: user.id } },
        body: { role },
      });
      if (error !== undefined || !response.ok) {
        const code = (error as { details?: { code?: string } } | undefined)?.details?.code;
        throw new Error(
          code === 'seat_limit'
            ? t('users.makeStaff.seatLimit', 'All the staff places on your plan are taken. Move to a larger plan on Billing to add more.')
            : refused(error, t('users.makeStaff.error', 'Could not make this person staff')),
        );
      }
      addToast(t('users.makeStaff.success', '{name} is now staff', { name: user.name || user.email }), 'success');
      setRole('');
      onSuccess();
    } catch (failure) {
      addToast(failure instanceof Error ? failure.message : t('users.makeStaff.error', 'Could not make this person staff'), 'error');
    } finally {
      setSaving(false);
    }
  };

  return (
    <Dialog open={isOpen} onOpenChange={onOpenChange}>
      <DialogContent>
        <DialogHeader>
          <DialogTitle>{t('users.makeStaff.title', 'Make staff')}</DialogTitle>
          <DialogDescription>
            {t(
              'users.makeStaff.description',
              '{name} joined as a customer. As staff they can do everything the role you choose allows, here in this workspace.',
              { name: user.name || user.email },
            )}
          </DialogDescription>
        </DialogHeader>

        <div className="space-y-2 py-4">
          <label htmlFor="make-staff-role" className="text-sm font-medium">
            {t('users.makeStaff.role', 'Role')}
          </label>
          <Select value={role} onValueChange={setRole}>
            <SelectTrigger id="make-staff-role" data-testid="make-staff-role" className="w-full">
              <SelectValue
                placeholder={
                  isLoadingRoles
                    ? t('users.edit.role.loading', 'Loading roles…')
                    : t('users.edit.role.placeholder', 'Select a role')
                }
              />
            </SelectTrigger>
            <SelectContent>
              {roleOptions.map((option) => (
                <SelectItem key={option.value} value={option.value}>
                  {option.label}
                </SelectItem>
              ))}
            </SelectContent>
          </Select>
        </div>

        <DialogFooter>
          <Button type="button" variant="outline" onClick={() => onOpenChange(false)} disabled={saving}>
            {t('users.makeStaff.cancel', 'Cancel')}
          </Button>
          <Button type="button" onClick={save} disabled={saving || role === ''} data-testid="make-staff-save">
            {t('users.makeStaff.save', 'Make staff')}
          </Button>
        </DialogFooter>
      </DialogContent>
    </Dialog>
  );
}
