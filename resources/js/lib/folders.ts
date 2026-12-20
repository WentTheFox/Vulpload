import type { UploadFolder } from './types';

export function childrenByParent(folders: UploadFolder[]): Map<string | null, UploadFolder[]> {
  const map = new Map<string | null, UploadFolder[]>();
  folders.forEach((folder) => {
    const list = map.get(folder.parent_id) ?? [];
    list.push(folder);
    map.set(folder.parent_id, list);
  });
  map.forEach((list) => list.sort((a, b) => a.name.localeCompare(b.name)));
  return map;
}

/** The folder and every folder below it. */
export function subtree(folders: UploadFolder[], rootId: string): UploadFolder[] {
  const children = childrenByParent(folders);
  const result: UploadFolder[] = [];
  const queue = [rootId];
  while (queue.length) {
    const id = queue.shift() as string;
    const folder = folders.find((f) => f.id === id);
    if (folder) result.push(folder);
    (children.get(id) ?? []).forEach((child) => queue.push(child.id));
  }
  return result;
}

export interface FolderTotals {
  count: number;
  bytes: number;
}

/** Files directly in each folder plus all of its subfolders, keyed by folder id. */
export function subtreeTotals(folders: UploadFolder[]): Map<string, FolderTotals> {
  const children = childrenByParent(folders);
  const totals = new Map<string, FolderTotals>();

  const visit = (folder: UploadFolder): FolderTotals => {
    const cached = totals.get(folder.id);
    if (cached) return cached;

    const total = { count: folder.upload_count, bytes: folder.upload_bytes };
    for (const child of children.get(folder.id) ?? []) {
      const childTotals = visit(child);
      total.count += childTotals.count;
      total.bytes += childTotals.bytes;
    }
    totals.set(folder.id, total);
    return total;
  };

  folders.forEach((folder) => visit(folder));
  return totals;
}
