import { describe, expect, it } from 'vitest';
import { setMessages, t } from '../../resources/js/lib/i18n';
import { childrenByParent, subtree } from '../../resources/js/lib/folders';
import { listUrl } from '../../resources/js/lib/upload-url';
import type { UploadFolder } from '../../resources/js/lib/types';

const folder = (id: string, parent_id: string | null, name = id): UploadFolder => ({
  id, parent_id, name, disable_thumbnails: false, disable_conversion: false, secondary_domain: false, upload_count: 0,
  upload_key: null, upload_url: null, share_url: null, share_expires_at: null, share_expired: false, share_lang: 'en',
});

describe('i18n', () => {
  it('replaces placeholders and falls back to the key', () => {
    setMessages({ done: 'Uploaded :count file(s).' });
    expect(t('done', { count: 3 })).toBe('Uploaded 3 file(s).');
    expect(t('missing')).toBe('missing');
  });
});

describe('folders', () => {
  const all = [folder('a', null, 'B'), folder('b', 'a'), folder('c', 'b'), folder('d', null, 'A')];

  it('groups children by parent, sorted by name', () => {
    const map = childrenByParent(all);
    expect(map.get(null)?.map((f) => f.id)).toEqual(['d', 'a']);
    expect(map.get('a')?.map((f) => f.id)).toEqual(['b']);
  });

  it('finds the whole subtree', () => {
    expect(subtree(all, 'a').map((f) => f.id)).toEqual(['a', 'b', 'c']);
    expect(subtree(all, 'd').map((f) => f.id)).toEqual(['d']);
  });
});

describe('listUrl', () => {
  it('adds the folder only when there is one', () => {
    expect(listUrl({ page: 2, orderby: 'size desc', folder: null })).toBe('/uploads/list?page=2&orderby=size+desc');
    expect(listUrl({ page: 1, orderby: 'size asc', folder: 'x' }, '/uploads/wipe')).toBe('/uploads/wipe?page=1&orderby=size+asc&folder=x');
  });
});
