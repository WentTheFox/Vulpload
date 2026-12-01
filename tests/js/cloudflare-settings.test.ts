import { afterEach, beforeEach, describe, expect, it, vi } from 'vitest';
import { flushPromises, mount } from '@vue/test-utils';
import { createBootstrap } from 'bootstrap-vue-next';
import CloudflareSettings from '../../resources/js/components/CloudflareSettings.vue';
import { setMessages } from '../../resources/js/lib/i18n';
import type { DomainItem } from '../../resources/js/lib/types';

const domain = (overrides: Partial<DomainItem> = {}): DomainItem => ({
  id: 'd1', host: 'shop.example.com', files_host: 'i.shop.example.com', verified: true, verified_at: null, last_checked_at: null, checks: [],
  in_use: false, misconfigured: false, misconfigured_at: null, failed_checks: 0,
  cloudflare_configured: false, cloudflare_zone_id: null, cloudflare_last_purged_at: null, cloudflare_last_error: null, ...overrides,
});

describe('CloudflareSettings', () => {
  beforeEach(() => {
    setMessages({ 'cloudflare-off': 'Not configured', 'cloudflare-on': 'Purging is on', 'cloudflare-test': 'Test purge', 'cloudflare-error': 'Last problem: :error' });
    document.head.innerHTML = '<meta name="csrf-token" content="t">';
  });
  afterEach(() => vi.unstubAllGlobals());

  it('offers only the form while nothing is configured', () => {
    const wrapper = mount(CloudflareSettings, { props: { domain: domain() }, global: { plugins: [createBootstrap()] } });

    expect(wrapper.text()).toContain('Not configured');
    expect(wrapper.text()).not.toContain('Test purge');
  });

  it('shows the saved zone, a test button and the last problem; the token field stays empty', () => {
    const wrapper = mount(CloudflareSettings, {
      props: { domain: domain({ cloudflare_configured: true, cloudflare_zone_id: 'a'.repeat(32), cloudflare_last_error: 'HTTP 403' }) },
      global: { plugins: [createBootstrap()] },
    });

    expect(wrapper.text()).toContain('Purging is on');
    expect(wrapper.text()).toContain('Test purge');
    expect(wrapper.text()).toContain('Last problem: HTTP 403');
    expect((wrapper.find('input[type="password"]').element as HTMLInputElement).value).toBe('');
    expect((wrapper.find('input.secret').element as HTMLInputElement).value).toBe('a'.repeat(32));
  });

  it('sends the zone and token and hands the updated domain up', async () => {
    const updated = domain({ cloudflare_configured: true, cloudflare_zone_id: 'b'.repeat(32) });
    const fetchMock = vi.fn(() => Promise.resolve(new Response(JSON.stringify({ status: true, ...updated }), { status: 200 })));
    vi.stubGlobal('fetch', fetchMock);
    const wrapper = mount(CloudflareSettings, { props: { domain: domain() }, global: { plugins: [createBootstrap()] } });

    await wrapper.find('input.secret').setValue('b'.repeat(32));
    await wrapper.find('input[type="password"]').setValue('a-token-with-enough-characters');
    await wrapper.find('form').trigger('submit');
    await flushPromises();

    const [url, init] = fetchMock.mock.calls[0] as unknown as [string, RequestInit];
    expect(url).toBe('/domains/d1/cloudflare');
    expect(init.method).toBe('PUT');
    expect(JSON.parse(init.body as string)).toEqual({ zone_id: 'b'.repeat(32), api_token: 'a-token-with-enough-characters' });
    expect(wrapper.emitted('updated')?.[0][0]).toMatchObject({ cloudflare_configured: true });
    expect((wrapper.find('input[type="password"]').element as HTMLInputElement).value).toBe('');
  });
});
