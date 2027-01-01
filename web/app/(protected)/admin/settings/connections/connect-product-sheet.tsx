'use client';

import { useAdminResponseRefusal } from '@/components/admin/use-admin-refusal';
import { useState } from 'react';
import { apiFetch } from '@/lib/api/client';
import { Input } from '@/components/ui/input';
import { Alert, AlertDescription } from '@whity/ui/alert';
import { Button } from '@whity/ui/button';
import { Sheet, SheetContent, SheetDescription, SheetFooter, SheetHeader, SheetTitle } from '@whity/ui/sheet';
import { useLanguageCode, useTranslation } from '@whity/features/i18n';
import { usePhoneWidth } from '../data-feed/feed-shared';
import { words, type OfferedProduct, type ProductConnection } from './products-shared';

/**
 * Connect a product, or sign in to one again (WHIT-1583). A product that signs
 * in on its own page sends the person there; one that takes a key asks for it
 * here. What is typed is checked with the product before anything is saved.
 */
export function ConnectProductSheet({
  product,
  connectionId = null,
  onClose,
  onConnected,
}: {
  product: OfferedProduct;
  connectionId?: number | null;
  onClose: () => void;
  onConnected: (connection: ProductConnection) => void;
}) {
  const t = useTranslation('admin');
  const productRefusal = useAdminResponseRefusal();
  const language = useLanguageCode();
  const phone = usePhoneWidth();
  const [values, setValues] = useState<Record<string, string>>({});
  const [saving, setSaving] = useState(false);
  const [error, setError] = useState<string | null>(null);
  const name = words(product.label, language, product.key);
  const failed = t('products.connect.failed', 'It could not be connected. Check what you typed and try again.');

  const connect = async () => {
    setSaving(true);
    setError(null);
    try {
      const response = connectionId === null
        ? await apiFetch('/api/v1/connections/products', {
            method: 'POST',
            headers: { 'Content-Type': 'application/json' },
            body: JSON.stringify({ provider: product.key, values }),
          })
        : await apiFetch(`/api/v1/connections/products/${connectionId}/sign-in`, {
            method: 'POST',
            headers: { 'Content-Type': 'application/json' },
            body: JSON.stringify({ values }),
          });
      if (!response.ok) {
        setError(await productRefusal(response, failed));
        return;
      }
      const body = (await response.json()) as { data: ProductConnection; authorize_url?: string };
      if (body.authorize_url) {
        window.location.assign(body.authorize_url);
        return;
      }
      onConnected(body.data);
    } catch {
      setError(failed);
    } finally {
      setSaving(false);
    }
  };

  const oauth = product.sign_in.kind === 'oauth2';
  const fields = product.sign_in.kind === 'api_key' ? product.sign_in.fields : [];

  return (
    <Sheet open onOpenChange={(open) => !open && onClose()}>
      <SheetContent
        side={phone ? 'bottom' : 'right'}
        closeLabel={t('connections.new.close', 'Close')}
        className={phone ? 'max-h-[90dvh] overflow-y-auto rounded-t-2xl pb-[calc(1.25rem+env(safe-area-inset-bottom))]' : 'w-full overflow-y-auto sm:max-w-xl'}
        data-testid="product-connect-sheet"
      >
        <SheetHeader>
          <SheetTitle>
            {connectionId === null
              ? t('products.connect.title', 'Connect {product}', { product: name })
              : t('products.signIn.title', 'Sign in to {product} again', { product: name })}
          </SheetTitle>
          <SheetDescription>
            {oauth
              ? t('products.connect.oauth', '{product} opens so you can sign in and give {product} access. Nothing is synced until you have seen the first sync and accepted it.', { product: name })
              : t('products.connect.key', 'Type what {product} gives you for programs. {product} checks it with {product} and keeps it encrypted. Nothing is synced until you have seen the first sync and accepted it.', { product: name })}
          </SheetDescription>
        </SheetHeader>
        <form
          className="space-y-6 px-4 pb-4"
          onSubmit={(e) => {
            e.preventDefault();
            void connect();
          }}
        >
          {fields.map((field) => (
            <label key={field.key} className="block space-y-1.5">
              <span className="text-sm font-medium">{words(field.label, language, field.key)}</span>
              <Input
                type={field.secret ? 'password' : field.url ? 'url' : 'text'}
                dir="ltr"
                autoComplete="off"
                value={values[field.key] ?? ''}
                onChange={(e) => setValues((now) => ({ ...now, [field.key]: e.target.value }))}
                data-testid={`product-field-${field.key}`}
              />
            </label>
          ))}
          {error !== null && (
            <Alert variant="destructive">
              <AlertDescription>{error}</AlertDescription>
            </Alert>
          )}
          <SheetFooter className="px-0">
            <Button type="button" variant="outline" onClick={() => onClose()}>
              {t('connections.cancel', 'Cancel')}
            </Button>
            <Button
              type="submit"
              loading={saving}
              disabled={fields.some((field) => (values[field.key] ?? '').trim() === '')}
              data-testid="product-connect"
            >
              {oauth ? t('products.connect.goSignIn', 'Sign in to {product}', { product: name }) : t('products.connect.go', 'Connect')}
            </Button>
          </SheetFooter>
        </form>
      </SheetContent>
    </Sheet>
  );
}
