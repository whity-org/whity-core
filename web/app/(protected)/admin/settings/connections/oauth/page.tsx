'use client';

import { useAdminResponseRefusal } from '@/components/admin/use-admin-refusal';
import { useRouter, useSearchParams } from 'next/navigation';
import { useEffect, useRef, useState } from 'react';
import { apiFetch } from '@/lib/api/client';
import { AdminHeader } from '@/components/admin/admin-header';
import { Alert, AlertDescription } from '@whity/ui/alert';
import { Button } from '@whity/ui/button';
import { Skeleton } from '@whity/ui/skeleton';
import { useTranslation } from '@whity/features/i18n';
import type { ProductConnection } from '../products-shared';

/**
 * Where a product sends the person back after they signed in (WHIT-1583,
 * docs/design/46-connector-framework.md §3). The code and state go to the API
 * under the person's own session, once; then the connection's page opens.
 */
export default function ConnectionSignInReturnPage() {
  const t = useTranslation('admin');
  const productRefusal = useAdminResponseRefusal();
  const router = useRouter();
  const query = useSearchParams();
  const [error, setError] = useState<string | null>(null);
  const sent = useRef(false);

  useEffect(() => {
    if (sent.current) return;
    sent.current = true;
    const failed = t('products.oauth.failed', 'The sign-in could not be finished. Start it again from Settings › Connections.');
    void (async () => {
      try {
        const response = await apiFetch('/api/v1/connections/products/oauth', {
          method: 'POST',
          headers: { 'Content-Type': 'application/json' },
          body: JSON.stringify({ state: query.get('state'), code: query.get('code'), error: query.get('error') ?? undefined }),
        });
        if (!response.ok) {
          setError(await productRefusal(response, failed));
          return;
        }
        const connection = ((await response.json()) as { data: ProductConnection }).data;
        router.replace(`/admin/settings/connections/products/${connection.id}`);
      } catch {
        setError(failed);
      }
    })();
  }, [productRefusal, query, router, t]);

  return (
    <div className="mx-auto max-w-3xl space-y-6 px-4 pb-16 md:px-0">
      <AdminHeader title={t('products.oauth.title', 'Finishing the sign-in')} />
      {error === null ? (
        <Skeleton className="h-24 w-full" />
      ) : (
        <>
          <Alert variant="destructive">
            <AlertDescription dir="auto">{error}</AlertDescription>
          </Alert>
          <Button variant="outline" onClick={() => router.push('/admin/settings/connections')}>
            {t('connections.title', 'Connections')}
          </Button>
        </>
      )}
    </div>
  );
}
