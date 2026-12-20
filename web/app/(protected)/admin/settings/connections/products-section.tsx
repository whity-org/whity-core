'use client';

import Link from 'next/link';
import { useRouter } from 'next/navigation';
import { useState } from 'react';
import { apiFetch } from '@/lib/api/client';
import { useFetch } from '@/hooks/useFetch';
import { Button } from '@whity/ui/button';
import { EmptyState } from '@whity/ui/empty-state';
import { Icon } from '@whity/ui/icon';
import { useDateDisplay } from '@whity/features/datetime';
import { useLanguageCode, useTranslation } from '@whity/features/i18n';
import { ConnectProductSheet } from './connect-product-sheet';
import { ConnectionBadge, stateText, words, type OfferedProduct, type ProductConnection } from './products-shared';

/**
 * Connected products on Settings › Connections (WHIT-1583, design section 46
 * §6.1, §9): the products this workspace's plugins can connect, and each
 * connection's state in words. Rows on every width (PW.1).
 */
export function ProductsSection() {
  const t = useTranslation('admin');
  const language = useLanguageCode();
  const dates = useDateDisplay();
  const router = useRouter();
  const [connecting, setConnecting] = useState<OfferedProduct | null>(null);

  const products = useFetch<{ data: ProductConnection[]; offered: OfferedProduct[] }>(async () => {
    const response = await apiFetch('/api/v1/connections/products');
    if (!response.ok) throw new Error('not loaded');
    return (await response.json()) as { data: ProductConnection[]; offered: OfferedProduct[] };
  }, []);
  const connections = (products.data?.data ?? []).filter((c) => c.status !== 'connecting');
  const offered = products.data?.offered ?? [];

  return (
    <section aria-labelledby="products-title" className="space-y-4" data-testid="products-section">
      <div className="min-w-0 max-w-2xl space-y-1">
        <h2 id="products-title" className="text-lg font-semibold">{t('products.title', 'Connected products')}</h2>
        <p className="text-sm text-muted-foreground">
          {t('products.description', 'Keep {product} in step with another product you use, such as a CRM or an accounting package. Each one comes with its plugin.')}
        </p>
      </div>

      {products.data === null && !products.error ? (
        <div className="h-12 animate-pulse rounded-lg bg-muted/40" />
      ) : connections.length === 0 && offered.length === 0 ? (
        <EmptyState
          icon={<Icon name="plugin" size={24} />}
          title={t('products.empty.title', 'No products to connect yet')}
          description={t('products.empty.description', 'Products such as HubSpot or Odoo can be connected once their plugin is on in this workspace.')}
          data-testid="products-empty"
        />
      ) : (
        <>
          {connections.length > 0 && (
            <ul className="divide-y divide-border rounded-lg border border-border" data-testid="products-connections">
              {connections.map((connection) => (
                <li key={connection.id}>
                  <Link href={`/admin/settings/connections/products/${connection.id}`} className="flex min-h-12 items-center gap-3 px-4 py-3 hover:bg-muted">
                    <div className="min-w-0 flex-1">
                      <p className="flex flex-wrap items-center gap-2 font-medium">
                        <span className="truncate">{connection.name}</span>
                        <ConnectionBadge status={connection.status} />
                      </p>
                      <p className="truncate text-sm text-muted-foreground">
                        {connection.account !== null && <span dir="auto">{connection.account} · </span>}
                        {stateText(connection, t, dates)}
                      </p>
                    </div>
                    <Icon name="chevron-right" size={18} className="text-muted-foreground" />
                  </Link>
                </li>
              ))}
            </ul>
          )}
          {offered.length > 0 && (
            <div className="flex flex-wrap gap-2" data-testid="products-offered">
              {offered.map((product) => (
                <Button key={product.key} variant="outline" className="gap-1" onClick={() => setConnecting(product)} data-testid={`product-offer-${product.key}`}>
                  <Icon name="plus" size={16} />
                  {t('products.connect.title', 'Connect {product}', { product: words(product.label, language, product.key) })}
                </Button>
              ))}
            </div>
          )}
        </>
      )}

      {connecting !== null && (
        <ConnectProductSheet
          product={connecting}
          onClose={() => setConnecting(null)}
          onConnected={(connection) => router.push(`/admin/settings/connections/products/${connection.id}`)}
        />
      )}
    </section>
  );
}
