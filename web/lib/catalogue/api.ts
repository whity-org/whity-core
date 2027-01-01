/**
 * The menu, its add-ons, coupons and opening hours as the web uses them
 * (WHIT-1520, design section 45 §6). Types come from the generated schema;
 * every call goes through the typed `api` client.
 *
 * ERRORS. A 403 on a read becomes `ForbiddenError` (the access-denied state).
 * A refused write keeps the server's sentence for 409 and 422, and the field
 * it is about.
 */

import type { components } from '@whity/api-client';
import { api } from '@/lib/api/client';
import { ForbiddenError } from '@/lib/forbidden';

type Schemas = components['schemas'];

export type Listing = Schemas['CatalogueListing'];
export type ListingRequest = Schemas['CatalogueListingRequest'];
export type ListingUpdate = Schemas['CatalogueListingUpdateRequest'];
export type ListingChange = Schemas['CatalogueListingChange'];
export type Section = Schemas['CatalogueSection'];
export type AddonGroup = Schemas['CatalogueAddonGroup'];
export type AddonGroupRequest = Schemas['CatalogueAddonGroupRequest'];
export type MenuSettings = Schemas['CatalogueSettings'];
export type Hours = Schemas['OpeningHours'];
export type HoursRequest = Schemas['OpeningHoursRequest'];
export type Promotion = Schemas['CataloguePromotion'];
export type PromotionRequest = Schemas['CataloguePromotionRequest'];
export type PromotionUpdate = Schemas['CataloguePromotionUpdateRequest'];
export type PromotionCondition = { key: string; label: Record<string, string> };
type Pagination = Schemas['Pagination'];

export const CATALOGUE_READ = 'catalogue:read';
export const CATALOGUE_WRITE = 'catalogue:write';
export const PROMOTIONS_READ = 'promotions:read';
export const PROMOTIONS_WRITE = 'promotions:write';

export class CatalogueRequestError extends Error {
  constructor(
    message: string,
    public readonly status: number,
    public readonly field: string | null,
    /** Which refusal it is, so a screen can say it in the reader's language (#3480). */
    public readonly code: string | null = null,
    /** What the words need, such as the most that is allowed. */
    public readonly details: Record<string, unknown> = {},
    /** Whether the message is the server's own sentence. */
    public readonly said: boolean = false
  ) {
    super(message);
    this.name = 'CatalogueRequestError';
  }
}

interface Result {
  data?: unknown;
  error?: unknown;
  response: Response;
}

function failed(result: Result, fallback: string): CatalogueRequestError {
  const body = (result.error ?? {}) as { error?: unknown; field?: unknown; details?: Record<string, unknown> };
  const said = (result.response.status === 422 || result.response.status === 409) && typeof body.error === 'string' && body.error !== '';
  const field = body.details?.field ?? body.field;
  const code = body.details?.code;
  return new CatalogueRequestError(said ? (body.error as string) : fallback, result.response.status, typeof field === 'string' ? field : null, typeof code === 'string' ? code : null, body.details ?? {}, said);
}

function readAll<T>(result: Result, fallback: string): T {
  if (result.response.status === 403) throw new ForbiddenError();
  if (!result.response.ok) throw failed(result, fallback);
  return result.data as T;
}

const read = <T>(result: Result, fallback: string): T => readAll<{ data: T }>(result, fallback).data;

function send<T>(result: Result, fallback: string): T {
  if (!result.response.ok) throw failed(result, fallback);
  return (result.data as { data: T }).data;
}

const at = (id: number) => ({ params: { path: { id } } });

export const catalogueApi = {
  listings: async (filters: { q?: string; status?: string | null; section?: number | null; page?: number; perPage?: number } = {}) =>
    readAll<{ data: Listing[]; pagination: Pagination }>(
      await api.GET('/api/v1/catalogue/listings', {
        params: {
          query: {
            ...(filters.q ? { q: filters.q } : {}),
            ...(filters.status ? { status: filters.status } : {}),
            ...(filters.section ? { category_id: filters.section } : {}),
            page: filters.page ?? 1,
            per_page: filters.perPage ?? 50,
          },
        },
      }),
      'The menu could not be loaded'
    ),
  listing: async (id: number) => read<Listing>(await api.GET('/api/v1/catalogue/listings/{id}', at(id)), 'The item could not be loaded'),
  createListing: async (body: ListingRequest) => send<Listing>(await api.POST('/api/v1/catalogue/listings', { body }), 'The item could not be added. Try again.'),
  updateListing: async (id: number, body: ListingUpdate) =>
    send<Listing>(await api.PATCH('/api/v1/catalogue/listings/{id}', { ...at(id), body }), 'The change could not be saved. Try again.'),
  deleteListing: async (id: number) => send<{ deleted: boolean }>(await api.DELETE('/api/v1/catalogue/listings/{id}', at(id)), 'The item could not be removed. Try again.'),
  step: async (id: number, to: string, reason = '') =>
    send<Listing>(await api.POST('/api/v1/catalogue/listings/{id}/status', { ...at(id), body: { to, reason } }), 'That could not be changed. Try again.'),
  history: async (id: number) => read<ListingChange[]>(await api.GET('/api/v1/catalogue/listings/{id}/history', at(id)), 'The history could not be loaded'),

  addPhoto: async (id: number, file: File) => {
    const form = new FormData();
    form.append('file', file);
    return send<Listing>(
      await api.POST('/api/v1/catalogue/listings/{id}/photos', { ...at(id), body: form as never, bodySerializer: (b: unknown) => b as FormData }),
      'The photo could not be added. Try again.'
    );
  },
  updatePhoto: async (id: number, photoId: number, body: { alt?: Record<string, string> | null; position?: number }) =>
    send<Listing>(
      await api.PATCH('/api/v1/catalogue/listings/{id}/photos/{photo_id}', { params: { path: { id, photo_id: photoId } }, body }),
      'The photo could not be changed. Try again.'
    ),
  deletePhoto: async (id: number, photoId: number) =>
    send<unknown>(await api.DELETE('/api/v1/catalogue/listings/{id}/photos/{photo_id}', { params: { path: { id, photo_id: photoId } } }), 'The photo could not be removed. Try again.'),
  photoUrl: (photoId: number) => `/api/v1/catalogue/photos/${photoId}`,

  sections: async () => read<Section[]>(await api.GET('/api/v1/catalogue/categories'), 'The sections could not be loaded'),
  createSection: async (name: Record<string, string>) =>
    send<Section>(await api.POST('/api/v1/catalogue/categories', { body: { name } }), 'The section could not be added. Try again.'),
  updateSection: async (id: number, body: { name?: Record<string, string>; position?: number }) =>
    send<Section>(await api.PATCH('/api/v1/catalogue/categories/{id}', { ...at(id), body }), 'The section could not be saved. Try again.'),
  deleteSection: async (id: number) => send<{ deleted: boolean }>(await api.DELETE('/api/v1/catalogue/categories/{id}', at(id)), 'The section could not be removed. Try again.'),

  addonGroups: async () => read<AddonGroup[]>(await api.GET('/api/v1/catalogue/addon-groups'), 'The add-ons could not be loaded'),
  createAddonGroup: async (body: AddonGroupRequest) =>
    send<AddonGroup>(await api.POST('/api/v1/catalogue/addon-groups', { body }), 'The add-ons could not be saved. Try again.'),
  updateAddonGroup: async (id: number, body: Partial<AddonGroupRequest>) =>
    send<AddonGroup>(await api.PATCH('/api/v1/catalogue/addon-groups/{id}', { ...at(id), body }), 'The add-ons could not be saved. Try again.'),
  deleteAddonGroup: async (id: number) => send<{ deleted: boolean }>(await api.DELETE('/api/v1/catalogue/addon-groups/{id}', at(id)), 'The add-ons could not be removed. Try again.'),

  settings: async () => read<MenuSettings>(await api.GET('/api/v1/catalogue/settings'), 'The menu’s settings could not be loaded'),
  updateSettings: async (menu_page_enabled: boolean) =>
    send<MenuSettings>(await api.PATCH('/api/v1/catalogue/settings', { body: { menu_page_enabled } }), 'That could not be changed. Try again.'),

  hours: async (type: 'workspace' | 'ou' | 'listing', id: number) =>
    read<Hours>(await api.GET('/api/v1/opening-hours/{type}/{id}', { params: { path: { type, id } } }), 'The opening hours could not be loaded'),
  saveHours: async (type: 'workspace' | 'ou' | 'listing', id: number, body: HoursRequest) =>
    send<Hours>(await api.PUT('/api/v1/opening-hours/{type}/{id}', { params: { path: { type, id } }, body }), 'The opening hours could not be saved. Try again.'),

  promotions: async (page = 1) =>
    readAll<{ data: Promotion[]; conditions: PromotionCondition[]; pagination: Pagination }>(
      await api.GET('/api/v1/catalogue/promotions', { params: { query: { page, per_page: 50 } } }),
      'The coupons could not be loaded'
    ),
  createPromotion: async (body: PromotionRequest) =>
    send<Promotion>(await api.POST('/api/v1/catalogue/promotions', { body }), 'The coupon could not be saved. Try again.'),
  updatePromotion: async (id: number, body: PromotionUpdate) =>
    send<Promotion>(await api.PATCH('/api/v1/catalogue/promotions/{id}', { ...at(id), body }), 'The coupon could not be saved. Try again.'),
  deletePromotion: async (id: number) => send<{ deleted: boolean }>(await api.DELETE('/api/v1/catalogue/promotions/{id}', at(id)), 'The coupon could not be removed. Try again.'),
};

/** "0.750" as "0.75": quantities read best without trailing zeros. */
export { quantityText } from '@/lib/inventory/api';
