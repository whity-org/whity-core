/**
 * The DemoCatalog plugin's web extension: the reference for a plugin that ships
 * its own React screen (`@whity/plugin-sdk/web`).
 *
 * It renders the plugin's `screen: 'custom'` feature, `demo-catalog`, and owns
 * every address under it, driven by the URL rather than local state:
 *
 *   /admin/x/demo-catalog        the list
 *   /admin/x/demo-catalog/new    a new item
 *   /admin/x/demo-catalog/12     item 12
 *
 * It imports nothing from the web app (`@/…`): the host hands it what it needs
 * through `useWhityHost()`, and the components come from `@whity/ui` and
 * `@whity/features`, the same packages the app is built from. The web build
 * compiles it in because this folder exists (web/scripts/plugin-web-extensions.mjs).
 */
import { useMemo } from 'react';
import { defineWebExtension, useWhityHost, type WebExtensionScreenProps, type WhityHost } from '@whity/plugin-sdk/web';
import { PageHeader } from '@whity/ui/page-header';
import {
  DemoCatalogDetail,
  DemoCatalogList,
  type DemoCatalogAdapter,
  type DemoCatalogItem,
  type DemoCatalogItemInput,
} from '@whity/features/demo-catalog';
import { useTranslation } from '@whity/features/i18n';

const ITEMS = '/api/v1/demo-catalog/items';

/** The plugin's REST API through the host's session. */
function demoCatalogAdapter(host: WhityHost): DemoCatalogAdapter {
  const read = async <T,>(response: Response, what: string): Promise<T> => {
    if (!response.ok) {
      throw new Error(`Failed to ${what} (${response.status})`);
    }
    const body = (await response.json()) as { data?: T };
    if (body.data === undefined) {
      throw new Error(`Malformed demo-catalog response (${what})`);
    }
    return body.data;
  };

  return {
    async list(): Promise<DemoCatalogItem[]> {
      return read<DemoCatalogItem[]>(await host.request(ITEMS), 'list demo-catalog items');
    },
    async get(id: number): Promise<DemoCatalogItem | null> {
      const response = await host.request(`${ITEMS}/${id}`);
      return response.status === 404 ? null : read<DemoCatalogItem>(response, `fetch demo-catalog item ${id}`);
    },
    async save(input: DemoCatalogItemInput): Promise<DemoCatalogItem> {
      const payload = JSON.stringify({
        name: input.name,
        description: input.description ?? null,
        status: input.status ?? 'active',
      });
      const response = await host.request(input.id !== undefined ? `${ITEMS}/${input.id}` : ITEMS, {
        method: input.id !== undefined ? 'PATCH' : 'POST',
        headers: { 'Content-Type': 'application/json' },
        body: payload,
      });
      return read<DemoCatalogItem>(response, 'save demo-catalog item');
    },
  };
}

/** What the path names: the list, a new item, or one item. */
function viewOf(path: readonly string[]): { kind: 'list' } | { kind: 'detail'; itemId: number | null } {
  const [first] = path;
  if (first === undefined) return { kind: 'list' };
  if (first === 'new') return { kind: 'detail', itemId: null };
  const id = Number(first);
  return Number.isInteger(id) && id > 0 ? { kind: 'detail', itemId: id } : { kind: 'list' };
}

function DemoCatalogScreen({ feature }: WebExtensionScreenProps) {
  const host = useWhityHost();
  const t = useTranslation('plugin');
  const adapter = useMemo(() => demoCatalogAdapter(host), [host]);
  const view = viewOf(host.path);

  return (
    <div className="space-y-8">
      <PageHeader
        title={feature.label}
        description={t('feature.providedBy', 'Provided by the {plugin} plugin.', { plugin: feature.plugin })}
      />
      {view.kind === 'list' ? (
        <DemoCatalogList
          adapter={adapter}
          onSelect={(itemId) => host.navigate(String(itemId))}
          onCreate={() => host.navigate('new')}
        />
      ) : (
        <DemoCatalogDetail
          key={view.itemId ?? 'new'}
          adapter={adapter}
          itemId={view.itemId}
          onCancel={() => host.navigate('')}
          onSaved={() => host.navigate('')}
        />
      )}
    </div>
  );
}

export default defineWebExtension({
  plugin: 'DemoCatalog',
  screens: { 'demo-catalog': DemoCatalogScreen },
  // A row in Ctrl+K's Actions, for people who have the feature and may write.
  actions: [
    {
      id: 'new-item',
      feature: 'demo-catalog',
      label: { en: 'New catalog item', ar: 'عنصر جديد في الكتالوج' },
      keywords: ['add', 'create', 'إضافة'],
      to: 'new',
      permission: 'demo_catalog:manage',
      icon: 'plus',
    },
  ],
});
