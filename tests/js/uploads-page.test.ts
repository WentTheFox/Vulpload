import { afterEach, beforeEach, describe, expect, it, vi } from 'vitest';
import { flushPromises, mount } from '@vue/test-utils';
import { createBootstrap } from 'bootstrap-vue-next';
import UploadsPage from '../../resources/js/pages/UploadsPage.vue';
import { setMessages } from '../../resources/js/lib/i18n';
import type { BootData } from '../../resources/js/lib/types';

const boot: BootData = {
  user: { name: 'Me', email: 'me@example.com', lang: 'en', is_admin: true },
  root_key: 'secret-root-key', max_file_bytes: 1048576, default_domain: 'example.test', domains: [{ id: 'd1', host: 'example.org', misconfigured: false }],
  languages: { en: 'English', hu: 'Magyar' }, api_docs_url: '/docs/api', locale: 'en', messages: {},
};

const folder = {
  id: 'f1', parent_id: null, name: 'Holiday', disable_thumbnails: false, disable_conversion: false, domain_id: null,
  upload_count: 1, upload_key: 'fk', upload_url: 'http://x/api/upload/fk', share_url: null, share_expires_at: null, share_expired: false, share_lang: 'en',
};
const upload = {
  id: 'u1', name: 'cat.png', width: 10, height: 10, size: 1500, readable_size: '1.46 kB', readable_original_size: '1 kB',
  readable_additional_size: '0.5 kB', uploaded_at: '2026-01-01T00:00:00+00:00', is_video: false, url: 'https://i.example.test/a.png', preview_url: 'https://i.example.test/ap.png',
};

function respond(body: unknown) {
  return Promise.resolve(new Response(JSON.stringify(body), { status: 200, headers: { 'Content-Type': 'application/json' } }));
}

describe('UploadsPage', () => {
  beforeEach(() => {
    setMessages({ 'folder-root': 'Root', 'no-uploads': 'Nothing here' });
    vi.stubGlobal('fetch', vi.fn((url: string) => {
      if (url.startsWith('/uploads/folders')) return respond({ status: true, folders: [folder] });
      return respond({ status: true, uploads: [upload], total: 1, page: 1, last_page: 1, orderby: 'uploaded_at desc', used_space: '1 kB', quota: '500 MB' });
    }));
  });
  afterEach(() => vi.unstubAllGlobals());

  it('shows the folders, the files and the (hidden) root key', async () => {
    const wrapper = mount(UploadsPage, { props: { boot }, global: { plugins: [createBootstrap()] } });
    await flushPromises();

    expect(wrapper.text()).toContain('Holiday');
    expect(wrapper.text()).toContain('cat.png');
    const input = wrapper.find('input[readonly]').element as HTMLInputElement;
    expect(input.value).toBe('*'.repeat('secret-root-key'.length));
  });

  it('selects a folder and asks the server for its files', async () => {
    const wrapper = mount(UploadsPage, { props: { boot }, global: { plugins: [createBootstrap()] } });
    await flushPromises();

    await wrapper.findAll('.folder-tree a').find((a) => a.text().includes('Holiday'))!.trigger('click');
    await flushPromises();

    const urls = (fetch as unknown as ReturnType<typeof vi.fn>).mock.calls.map((c) => c[0] as string);
    expect(urls.some((u) => u.startsWith('/uploads/list') && u.includes('folder=f1'))).toBe(true);
    expect(wrapper.text()).toContain('folder-settings'); // the key itself, as no messages were loaded
  });
});
