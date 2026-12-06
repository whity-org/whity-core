/**
 * WHIT-1537: the operator's "What each tier includes" screen showed core plan
 * features as names derived from their keys ("Mcp Access", "Sso Tenant Idp").
 * Core keys now have written names; keys a plugin invents still fall back.
 */
import { featureLabel } from '@/app/(protected)/admin/billing/tier-features';

const t = (_key: string, fallback: string) => fallback;

it('gives core features their plain names', () => {
  expect(featureLabel('mcp.access', t)).toBe('AI agents and assistants');
  expect(featureLabel('sso.tenant_idp', t)).toBe('Own sign-in provider');
  expect(featureLabel('members.max', t)).toBe('Staff members');
});

it('still derives a name for a key a plugin adds', () => {
  expect(featureLabel('lms.courses.max', t)).toBe('Courses Max');
});
