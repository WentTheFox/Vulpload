export interface ListQuery {
  page: number;
  orderby: string;
  folder: string | null;
}

export function listUrl(query: ListQuery, base = '/uploads/list'): string {
  const params = new URLSearchParams({ page: String(query.page), orderby: query.orderby });
  if (query.folder) params.set('folder', query.folder);
  return `${base}?${params.toString()}`;
}
