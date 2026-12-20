import { describe, expect, it } from 'vitest';
import { setMessages, t } from '../../resources/js/lib/i18n';
import { childrenByParent, subtree, subtreeTotals } from '../../resources/js/lib/folders';
import { formatBytes } from '../../resources/js/lib/format';
import { listUrl } from '../../resources/js/lib/upload-url';
import type { UploadFolder } from '../../resources/js/lib/types';

const folder = (id: string, parent_id: string | null, name = id): UploadFolder => ({
  id, parent_id, name, disable_thumbnails: false, disable_conversion: false, protect_uploads: false, domain_id: null, upload_count: 0, upload_bytes: 0,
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

  it('adds up the sizes and counts of every folder and its subfolders', () => {
    const sized = all.map((f, i) => ({ ...f, upload_count: i + 1, upload_bytes: (i + 1) * 1024 }));
    const totals = subtreeTotals(sized);
    // a (1 kB, 1 file) -> b (2 kB, 2) -> c (3 kB, 3)
    expect(totals.get('a')).toEqual({ count: 6, bytes: 6 * 1024 });
    expect(totals.get('b')).toEqual({ count: 5, bytes: 5 * 1024 });
    expect(totals.get('c')).toEqual({ count: 3, bytes: 3 * 1024 });
    expect(totals.get('d')).toEqual({ count: 4, bytes: 4 * 1024 });
  });
});

describe('formatBytes', () => {
  it('formats sizes like the server', () => {
    expect(formatBytes(0)).toBe('0 B');
    expect(formatBytes(1536)).toBe('1.5 kB');
    expect(formatBytes(1024 * 1024 * 300)).toBe('300 MB');
  });
});

describe('listUrl', () => {
  it('adds the folder only when there is one', () => {
    expect(listUrl({ page: 2, orderby: 'size desc', folder: null })).toBe('/uploads/list?page=2&orderby=size+desc');
    expect(listUrl({ page: 1, orderby: 'size asc', folder: 'x' }, '/uploads/wipe')).toBe('/uploads/wipe?page=1&orderby=size+asc&folder=x');
  });
});
