/** Why connecting to Whity ID did not work, in the reader's language (#3480). */
import { useCallback } from 'react';
import { useLanguageCode, useTranslation } from '@whity/features/i18n';
import { refusedText } from '@/lib/refused-text';

export function useWhityIdRefusal(): (answer: unknown, fallback: string, status?: number) => string {
  const t = useTranslation('admin');
  const language = useLanguageCode();

  return useCallback(
    (answer, fallback, status) => {
      const words = {
        not_allowed: t('settings.whityId.refused.notAllowed', 'You don’t have the permission for this. Ask an administrator.'),
        operator_only: t('settings.whityId.refused.operatorOnly', 'Only whoever runs this Whity installation can connect it to Whity ID.'),
        whity_id_address: t('settings.whityId.refused.address', 'Whity ID’s address must start with https://.'),
        app_address: t('settings.whityId.refused.appAddress', 'This installation needs an address that starts with https:// and has nothing after the name (APP_URL).'),
        two_addresses: t('settings.whityId.refused.twoAddresses', 'The web app and the API must be on one address (FRONTEND_URL and APP_URL).'),
        set_by_server: t('settings.whityId.refused.setByServer', 'The server’s own settings name another sign-in service (MCP_OAUTH_ISSUER). Change it there.'),
        connection_expired: t('settings.whityId.refused.expired', 'This took too long, or was started somewhere else. Connect again.'),
        another_person: t('settings.whityId.refused.anotherPerson', 'Somebody else started this. They have to finish it.'),
        not_connected: t('settings.whityId.refused.notConnected', 'This installation isn’t connected to Whity ID.'),
        whity_id_unreachable: t('settings.whityId.refused.unreachable', 'Whity ID can’t be reached. Try again in a minute.'),
        whity_id_failed: t('settings.whityId.connected.failed', 'Whity ID did not connect this installation. Connect again.'),
      };
      return refusedText(answer, language, words, fallback, status);
    },
    [language, t]
  );
}
