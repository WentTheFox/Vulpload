import { afterEach, beforeEach, describe, expect, it, vi } from 'vitest';
import { flushPromises, mount } from '@vue/test-utils';
import { createBootstrap } from 'bootstrap-vue-next';
import UploadsPage from '../../resources/js/pages/UploadsPage.vue';
import { setMessages } from '../../resources/js/lib/i18n';
import type { BootData } from '../../resources/js/lib/types';

const boot: BootData = {
  app_name: 'Vulpload',
  user: { name: 'Me', email: 'me@example.com', lang: 'en', is_admin: true },
  root_key: 'secret-root-key', max_file_bytes: 1048576, default_domain: 'example.test', domains: [{ id: 'd1', host: 'example.org', misconfigured: false }],
  languages: { en: 'English', hu: 'Magyar' }, api_docs_url: '/docs/api', locale: 'en', messages: {},
};

const folder = {
  id: 'f1', parent_id: null, name: 'Holiday', disable_thumbnails: false, disable_conversion: false, protect_uploads: false, domain_id: null,
  upload_count: 1, upload_bytes: 1500, upload_key: 'fk', upload_url: 'http://x/api/upload/fk', share_url: null, share_expires_at: null, share_expired: false, share_lang: 'en',
};
const upload = {
  id: 'u1', name: 'cat.png', width: 10, height: 10, size: 1500, readable_size: '1.46 kB', readable_original_size: '1 kB',
  readable_additional_size: '0.5 kB', uploaded_at: '2026-01-01T00:00:00+00:00', is_video: false, domain_id: null, domain_locked: false,
  is_protected: false, url: 'https://i.example.test/a.png', preview_url: 'https://i.example.test/ap.png',
};

function respond(body: unknown) {
  return Promise.resolve(new Response(JSON.stringify(body), { status: 200, headers: { 'Content-Type': 'application/json' } }));
}

describe('UploadsPage', () => {
  beforeEach(() => {
    setMessages({ 'folder-root': 'Root', 'no-uploads': 'Nothing here', 'nav-uploads': 'Uploads' });
    vi.stubGlobal('fetch', vi.fn((url: string) => {
      if (url.startsWith('/uploads/folders')) return respond({ status: true, folders: [folder] });
      return respond({ status: true, uploads: [upload], total: 1, page: 1, last_page: 1, orderby: 'uploaded_at desc', used_space: '1 kB', quota: '500 MB' });
    }));
  });
  afterEach(() => {
    vi.unstubAllGlobals();
    window.history.replaceState(null, '', '/uploads');
    document.title = '';
  });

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
    expect(document.title).toBe('Holiday · Uploads · Vulpload');
  });

  it('uses the plain uploads title for the Default folder', async () => {
    const wrapper = mount(UploadsPage, { props: { boot }, global: { plugins: [createBootstrap()] } });
    await flushPromises();
    expect(document.title).toBe('Uploads · Vulpload');

    await wrapper.findAll('.folder-tree a').find((a) => a.text().includes('Holiday'))!.trigger('click');
    await flushPromises();
    expect(document.title).toBe('Holiday · Uploads · Vulpload');

    await wrapper.findAll('.folder-tree a')[0].trigger('click');
    await flushPromises();
    expect(document.title).toBe('Uploads · Vulpload');
  });

  it('restores and persists the sorting in the URL query params', async () => {
    window.history.replaceState(null, '', '/uploads?orderby=size+asc');
    const fetchMock = vi.fn((url: string) => {
      if (url.startsWith('/uploads/folders')) return respond({ status: true, folders: [folder] });
      return respond({ status: true, uploads: [upload], total: 1, page: 1, last_page: 1, orderby: 'size asc', used_space: '1 kB', quota: '500 MB' });
    });
    vi.stubGlobal('fetch', fetchMock);
    const wrapper = mount(UploadsPage, { props: { boot }, global: { plugins: [createBootstrap()] } });
    await flushPromises();

    const urls = fetchMock.mock.calls.map((c) => c[0] as string);
    expect(urls.some((u) => u.startsWith('/uploads/list') && u.includes('orderby=size+asc'))).toBe(true);

    await wrapper.findAll('.upload-toolbar button').find((b) => b.text().includes('sort-size-desc'))!.trigger('click');
    await flushPromises();
    expect(window.location.search).toBe('?orderby=size+desc');
    expect(fetchMock.mock.calls.some(([url]) => (url as string).includes('orderby=size+desc'))).toBe(true);
  });

  it('labels the default folder and shows its size', async () => {
    setMessages({ 'folder-root': 'Default', 'no-uploads': 'Nothing here' });
    vi.stubGlobal('fetch', vi.fn((url: string) => {
      if (url.startsWith('/uploads/folders')) return respond({ status: true, folders: [folder], root: { upload_count: 2, upload_bytes: 2048 } });
      return respond({ status: true, uploads: [upload], total: 1, page: 1, last_page: 1, orderby: 'uploaded_at desc', used_space: '1 kB', quota: '500 MB' });
    }));
    const wrapper = mount(UploadsPage, { props: { boot }, global: { plugins: [createBootstrap()] } });
    await flushPromises();

    const tree = wrapper.find('.folder-tree');
    expect(tree.text()).toContain('Default');
    expect(tree.text()).toContain('2 kB');
  });

  it('protects every file in the selected folder', async () => {
    setMessages({
      'folder-root': 'Root', 'no-uploads': 'Nothing here', 'folder-protect-all': 'Protect all',
      'folder-protected-all': 'Protected :count file(s).',
    });
    const fetchMock = vi.fn((url: string, init?: RequestInit) => {
      if (url === '/uploads/folders/f1/protect' && init?.method === 'POST') return respond({ status: true, protected: 1 });
      if (url.startsWith('/uploads/folders')) return respond({ status: true, folders: [folder] });
      return respond({ status: true, uploads: [upload], total: 1, page: 1, last_page: 1, orderby: 'uploaded_at desc', used_space: '1 kB', quota: '500 MB' });
    });
    vi.stubGlobal('fetch', fetchMock);
    const wrapper = mount(UploadsPage, { props: { boot }, global: { plugins: [createBootstrap()] } });
    await flushPromises();

    await wrapper.findAll('.folder-tree a').find((a) => a.text().includes('Holiday'))!.trigger('click');
    await flushPromises();
    await wrapper.findAll('button').find((b) => b.text().includes('Protect all'))!.trigger('click');
    await flushPromises();

    expect(fetchMock).toHaveBeenCalledWith('/uploads/folders/f1/protect', expect.objectContaining({ method: 'POST' }));
    expect(wrapper.text()).toContain('Protected 1 file(s).');
  });

  it('protects the selected files in one bulk action', async () => {
    setMessages({
      'folder-root': 'Root', 'no-uploads': 'Nothing here', 'protect-selected': 'Protect :count selected',
    });
    const second = { ...upload, id: 'u2', name: 'dog.png' };
    const fetchMock = vi.fn((url: string, init?: RequestInit) => {
      if (url.startsWith('/uploads/folders')) return respond({ status: true, folders: [folder] });
      if (url === '/uploads/protect' && init?.method === 'POST') return respond({ status: true, updated: 2 });
      return respond({ status: true, uploads: [upload, second], total: 2, page: 1, last_page: 1, orderby: 'uploaded_at desc', used_space: '1 kB', quota: '500 MB' });
    });
    vi.stubGlobal('fetch', fetchMock);
    const wrapper = mount(UploadsPage, { props: { boot }, global: { plugins: [createBootstrap()] } });
    await flushPromises();

    window.dispatchEvent(new KeyboardEvent('keydown', { key: 'a', ctrlKey: true }));
    await flushPromises();
    await wrapper.findAll('.upload-toolbar button').find((b) => b.text().includes('Protect 2 selected'))!.trigger('click');
    await flushPromises();

    expect(fetchMock).toHaveBeenCalledWith('/uploads/protect', expect.objectContaining({
      method: 'POST', body: JSON.stringify({ ids: ['u1', 'u2'], is_protected: true }),
    }));
    expect(wrapper.findAll('.upload-tile').every((t) => t.classes().includes('protected'))).toBe(true);
    expect(wrapper.find('.upload-toolbar').text()).not.toContain('Protect 2 selected');
  });

  it('lets protected files be selected and toggled', async () => {
    setMessages({
      'folder-root': 'Root', 'no-uploads': 'Nothing here', protect: 'Protect from deletion',
      unprotect: 'Allow deletion', protected: 'Protected from deletion', delete: 'Delete',
      'protect-selected': 'Protect :count selected', 'unprotect-selected': 'Unprotect :count selected',
    });
    const locked = { ...upload, id: 'u2', name: 'locked.png', is_protected: true };
    const fetchMock = vi.fn((url: string, init?: RequestInit) => {
      if (url.startsWith('/uploads/folders')) return respond({ status: true, folders: [folder] });
      if (url === '/uploads/u1/protect' && init?.method === 'PUT') {
        return respond({ status: true, upload: { ...upload, is_protected: true } });
      }
      return respond({ status: true, uploads: [upload, locked], total: 2, page: 1, last_page: 1, orderby: 'uploaded_at desc', used_space: '1 kB', quota: '500 MB' });
    });
    vi.stubGlobal('fetch', fetchMock);
    const wrapper = mount(UploadsPage, { props: { boot }, global: { plugins: [createBootstrap()] } });
    await flushPromises();

    let tiles = wrapper.findAll('.upload-tile');
    expect(tiles[0].find('input[type="checkbox"]').attributes('disabled')).toBeUndefined();
    expect(tiles[1].classes()).toContain('protected');
    expect(tiles[1].find('input[type="checkbox"]').attributes('disabled')).toBeUndefined();
    expect(tiles[1].find('button[title="Protected from deletion"]').attributes('disabled')).toBeDefined();

    window.dispatchEvent(new KeyboardEvent('keydown', { key: 'a', ctrlKey: true }));
    await flushPromises();
    tiles = wrapper.findAll('.upload-tile');
    expect(tiles[0].classes()).toContain('selected');
    expect(tiles[1].classes()).toContain('selected');
    expect(wrapper.find('.upload-toolbar').text()).toContain('Protect 1 selected');
    expect(wrapper.find('.upload-toolbar').text()).toContain('Unprotect 1 selected');

    await tiles[0].find('button[title="Protect from deletion"]').trigger('click');
    await flushPromises();
    expect(fetchMock).toHaveBeenCalledWith('/uploads/u1/protect', expect.objectContaining({
      method: 'PUT', body: JSON.stringify({ is_protected: true }),
    }));
    tiles = wrapper.findAll('.upload-tile');
    expect(tiles[0].classes()).toContain('protected');
  });

  it('unprotects the selected files in one bulk action', async () => {
    setMessages({
      'folder-root': 'Root', 'no-uploads': 'Nothing here', 'protect-selected': 'Protect :count selected',
      'unprotect-selected': 'Unprotect :count selected',
    });
    const locked = { ...upload, id: 'u2', name: 'locked.png', is_protected: true };
    const fetchMock = vi.fn((url: string, init?: RequestInit) => {
      if (url.startsWith('/uploads/folders')) return respond({ status: true, folders: [folder] });
      if (url === '/uploads/protect' && init?.method === 'POST') return respond({ status: true, updated: 1 });
      return respond({ status: true, uploads: [upload, locked], total: 2, page: 1, last_page: 1, orderby: 'uploaded_at desc', used_space: '1 kB', quota: '500 MB' });
    });
    vi.stubGlobal('fetch', fetchMock);
    const wrapper = mount(UploadsPage, { props: { boot }, global: { plugins: [createBootstrap()] } });
    await flushPromises();

    window.dispatchEvent(new KeyboardEvent('keydown', { key: 'a', ctrlKey: true }));
    await flushPromises();
    await wrapper.findAll('.upload-toolbar button').find((b) => b.text().includes('Unprotect 1 selected'))!.trigger('click');
    await flushPromises();

    expect(fetchMock).toHaveBeenCalledWith('/uploads/protect', expect.objectContaining({
      method: 'POST', body: JSON.stringify({ ids: ['u1', 'u2'], is_protected: false }),
    }));
    expect(wrapper.findAll('.upload-tile').every((t) => !t.classes().includes('protected'))).toBe(true);
    expect(wrapper.find('.upload-toolbar').text()).not.toContain('Unprotect');
  });
});
