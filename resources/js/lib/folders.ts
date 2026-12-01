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
