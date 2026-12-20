<script setup lang="ts">
import { Eraser, Eye, EyeOff, FolderPlus, Pencil, RefreshCw, Shield, ShieldCheck, Trash2, Upload } from '@lucide/vue';
import { computed, onBeforeUnmount, onMounted, ref, watchEffect } from 'vue';
import { BAlert, BBadge, BButton, BButtonGroup, BFormInput, BFormSelect, BInputGroup, BPagination } from 'bootstrap-vue-next/components';
import type { BootData, UploadFolder, UploadItem, UploadListing } from '../lib/types';
import { ApiError, del, get, post, put } from '../lib/api';
import { t } from '../lib/i18n';
import { listUrl } from '../lib/upload-url';
import { subtree } from '../lib/folders';
import ConfirmModal from '../components/ConfirmModal.vue';
import CopyButton from '../components/CopyButton.vue';
import FolderNameModal from '../components/FolderNameModal.vue';
import FolderPanel from '../components/FolderPanel.vue';
import FolderTree from '../components/FolderTree.vue';
import UploadGrid from '../components/UploadGrid.vue';

const props = defineProps<{ boot: BootData }>();

const folders = ref<UploadFolder[]>([]);
const rootStats = ref({ upload_count: 0, upload_bytes: 0 });
const listing = ref<UploadListing | null>(null);
const loading = ref(false);
const loadError = ref<string | null>(null);

const sortOptions = [
  ['uploaded_at asc', 'sort-uploaded_at-asc'],
  ['uploaded_at desc', 'sort-uploaded_at-desc'],
  ['size asc', 'sort-size-asc'],
  ['size desc', 'sort-size-desc'],
] as const;

const initialParams = new URLSearchParams(window.location.search);
const initialFolder = initialParams.get('folder');
const initialOrderby = initialParams.get('orderby');
const folderId = ref<string | null>(initialFolder);
const page = ref(1);
const orderby = ref<string>(sortOptions.some(([value]) => value === initialOrderby) ? initialOrderby! : 'uploaded_at desc');

const rootKey = ref(props.boot.root_key ?? '');
const keyRevealed = ref(false);
const confirmRegenRoot = ref(false);

const currentFolder = computed(() => folders.value.find((f) => f.id === folderId.value) ?? null);
const selected = ref<Set<string>>(new Set());
const selectedItems = computed(() => (listing.value?.uploads ?? []).filter((u) => selected.value.has(u.id)));
const selectedProtectedCount = computed(() => selectedItems.value.filter((u) => u.is_protected).length);
const selectedUnprotectedCount = computed(() => selectedItems.value.length - selectedProtectedCount.value);

watchEffect(() => {
  const nav = t('nav-uploads');
  const folder = currentFolder.value;
  document.title = `${folder ? `${folder.name} · ` : ''}${nav} · ${props.boot.app_name}`;
});

async function loadFolders() {
  const data = await get<{ folders: UploadFolder[]; root?: { upload_count: number; upload_bytes: number } }>('/uploads/folders');
  folders.value = data.folders;
  rootStats.value = data.root ?? { upload_count: 0, upload_bytes: 0 };
  if (folderId.value && !currentFolder.value) folderId.value = null;
}

async function loadList() {
  loading.value = true;
  loadError.value = null;
  try {
    listing.value = await get<UploadListing>(listUrl({ page: page.value, orderby: orderby.value, folder: folderId.value }));
    if (page.value > listing.value.last_page && listing.value.last_page > 0) {
      page.value = listing.value.last_page;
      await loadList();
    }
  } catch (e) {
    loadError.value = (e as Error).message;
  } finally {
    loading.value = false;
  }
}

function syncUrl() {
  const params = new URLSearchParams();
  if (folderId.value) params.set('folder', folderId.value);
  params.set('orderby', orderby.value);
  window.history.replaceState(null, '', `/uploads?${params}`);
}

async function selectFolder(id: string | null) {
  folderId.value = id;
  page.value = 1;
  selected.value = new Set();
  folderNotice.value = null;
  syncUrl();
  await loadList();
}

async function changePage(next: number) {
  page.value = next;
  selected.value = new Set();
  await loadList();
}

async function changeOrder(value: string) {
  orderby.value = value;
  page.value = 1;
  syncUrl();
  await loadList();
}

// ---- folder management
const nameModal = ref<{ mode: 'create' | 'rename' } | null>(null);
const nameModalOpen = computed({ get: () => nameModal.value !== null, set: (v: boolean) => { if (!v) nameModal.value = null; } });
const nameError = ref<string | null>(null);
const confirmDeleteFolder = ref(false);
const confirmEmptyFolder = ref(false);
const folderNotice = ref<string | null>(null);
const folderNoticeVariant = ref<'success' | 'warning'>('success');

function openNameModal(mode: 'create' | 'rename') {
  nameError.value = null;
  nameModal.value = { mode };
}

async function saveName(name: string) {
  nameError.value = null;
  try {
    if (nameModal.value?.mode === 'create') {
      const folder = await post<UploadFolder>('/uploads/folders', { name, parent_id: folderId.value });
      folders.value.push(folder);
      nameModal.value = null;
      await selectFolder(folder.id);
    } else if (currentFolder.value) {
      const folder = await put<UploadFolder>(`/uploads/folders/${currentFolder.value.id}`, { name });
      replaceFolder(folder);
      nameModal.value = null;
    }
  } catch (e) {
    nameError.value = (e as Error).message;
  }
}

function replaceFolder(folder: UploadFolder) {
  folders.value = folders.value.map((f) => (f.id === folder.id ? folder : f));
}

const deleteSummary = computed(() => {
  if (!currentFolder.value) return { files: 0, folders: 0 };
  const tree = subtree(folders.value, currentFolder.value.id);
  return { files: tree.reduce((sum, f) => sum + f.upload_count, 0), folders: tree.length - 1 };
});

async function deleteFolder() {
  if (!currentFolder.value) return;
  try {
    await del(`/uploads/folders/${currentFolder.value.id}`);
    const parent = currentFolder.value.parent_id;
    await loadFolders();
    await selectFolder(parent);
  } catch (e) {
    loadError.value = (e as Error).message;
  }
}

async function protectFolder() {
  if (!currentFolder.value) return;
  loadError.value = null;
  folderNotice.value = null;
  try {
    const result = await post<{ protected: number }>(`/uploads/folders/${currentFolder.value.id}/protect`);
    selected.value = new Set();
    folderNoticeVariant.value = 'success';
    folderNotice.value = t('folder-protected-all', { count: result.protected });
    await Promise.all([loadFolders(), loadList()]);
  } catch (e) {
    loadError.value = (e as Error).message;
  }
}

async function emptyFolder() {
  if (!currentFolder.value) return;
  loadError.value = null;
  folderNotice.value = null;
  try {
    const result = await del<{ deleted: number; skipped: number }>(`/uploads/folders/${currentFolder.value.id}/files`);
    selected.value = new Set();
    page.value = 1;
    folderNoticeVariant.value = result.skipped ? 'warning' : 'success';
    folderNotice.value = result.skipped
      ? t('folder-emptied-some', { deleted: result.deleted, skipped: result.skipped })
      : t('folder-emptied', { count: result.deleted });
    await Promise.all([loadFolders(), loadList()]);
  } catch (e) {
    loadError.value = (e as Error).message;
  }
}

// ---- root key
async function regenRoot() {
  try {
    rootKey.value = (await post<{ upload_key: string }>('/uploads/regen')).upload_key;
  } catch (e) {
    loadError.value = (e as Error).message;
  }
}
const shownKey = computed(() => (keyRevealed.value ? rootKey.value : rootKey.value.replace(/./g, '*')));

// ---- uploading
const status = ref('');
const dragging = ref(false);
let dragDepth = 0;
let uploading = false;

async function uploadFiles(files: File[]) {
  if (files.length === 0 || uploading) return;
  uploading = true;
  const errors: string[] = [];
  let ok = 0;
  for (let i = 0; i < files.length; i += 1) {
    const file = files[i];
    if (file.size > props.boot.max_file_bytes) {
      errors.push(t('upload-too-large', { name: file.name, max: `${Math.round(props.boot.max_file_bytes / 1048576)} MB` }));
      continue;
    }
    status.value = t('upload-progress', { done: i + 1, total: files.length });
    const body = new FormData();
    body.append('file', file);
    if (folderId.value) body.append('folder', folderId.value);
    try {
      await post('/uploads/upload', body);
      ok += 1;
    } catch (e) {
      errors.push(`${file.name}: ${(e as ApiError).message}`);
    }
  }
  status.value = errors.length === 0
    ? t('upload-done', { count: ok })
    : t('upload-partial', { ok, total: files.length, errors: errors.join('; ') });
  uploading = false;
  page.value = 1;
  await Promise.all([loadList(), loadFolders()]);
}

function onPick(event: Event) {
  const input = event.target as HTMLInputElement;
  const files = Array.from(input.files ?? []);
  input.value = '';
  uploadFiles(files);
}

const isFileDrag = (e: DragEvent) => Array.from(e.dataTransfer?.types ?? []).includes('Files');
const onDragEnter = (e: DragEvent) => { if (isFileDrag(e)) { dragDepth += 1; dragging.value = true; } };
const onDragLeave = (e: DragEvent) => { if (isFileDrag(e)) { dragDepth = Math.max(dragDepth - 1, 0); if (dragDepth === 0) dragging.value = false; } };
const onDragOver = (e: DragEvent) => { if (isFileDrag(e)) e.preventDefault(); };
const onDrop = (e: DragEvent) => {
  if (!isFileDrag(e)) return;
  e.preventDefault();
  dragDepth = 0;
  dragging.value = false;
  uploadFiles(Array.from(e.dataTransfer?.files ?? []));
};

// ---- deleting files
const pendingDelete = ref<UploadItem[]>([]);
const confirmDelete = ref(false);

function askDelete(items: UploadItem[]) {
  const deletable = items.filter((u) => !u.is_protected);
  if (deletable.length === 0) return;
  pendingDelete.value = deletable;
  confirmDelete.value = true;
}

function toggle(id: string) {
  const next = new Set(selected.value);
  if (next.has(id)) next.delete(id); else next.add(id);
  selected.value = next;
}

async function setSelectedProtection(nextProtected: boolean) {
  const ids = [...selected.value];
  if (ids.length === 0) return;
  loadError.value = null;
  try {
    await post('/uploads/protect', { ids, is_protected: nextProtected });
    if (listing.value) {
      listing.value.uploads = listing.value.uploads.map((u) => (selected.value.has(u.id) ? { ...u, is_protected: nextProtected } : u));
    }
    selected.value = new Set();
  } catch (e) {
    loadError.value = (e as Error).message;
  }
}

async function toggleProtect(upload: UploadItem) {
  loadError.value = null;
  try {
    const result = await put<{ upload: UploadItem }>(`/uploads/${upload.id}/protect`, { is_protected: !upload.is_protected });
    if (listing.value) {
      listing.value.uploads = listing.value.uploads.map((u) => (u.id === upload.id ? result.upload : u));
    }
  } catch (e) {
    loadError.value = (e as Error).message;
  }
}

// ---- moving files to another domain
const moveTarget = ref('');
const moveOptions = computed(() => [{ value: '', text: t('move-default') }, ...props.boot.domains.map((d) => ({ value: d.id, text: d.host }))]);
const moveNotice = ref<string | null>(null);

async function moveFiles() {
  const ids = [...selected.value];
  moveNotice.value = null;
  try {
    const params = new URLSearchParams({ page: String(page.value), orderby: orderby.value });
    if (folderId.value) params.set('folder', folderId.value);
    const result = await post<UploadListing & { moved: number; skipped: number }>(`/uploads/move?${params}`, { ids, domain_id: moveTarget.value || null });
    listing.value = result;
    selected.value = new Set();
    moveNotice.value = result.skipped ? t('moved-some', { moved: result.moved, skipped: result.skipped }) : t('moved', { count: result.moved });
  } catch (e) {
    loadError.value = (e as Error).message;
  }
}

async function deleteFiles() {
  const ids = pendingDelete.value.map((u) => u.id);
  try {
    const params = new URLSearchParams({ page: String(page.value), orderby: orderby.value });
    if (folderId.value) params.set('folder', folderId.value);
    listing.value = await post<UploadListing>(`/uploads/wipe?${params}`, { ids });
    selected.value = new Set();
    await loadFolders();
    if (listing.value.uploads.length === 0 && page.value > 1) await changePage(page.value - 1);
  } catch (e) {
    loadError.value = (e as Error).message;
  }
}

function onKeydown(e: KeyboardEvent) {
  if (/^a$/i.test(e.key) && e.ctrlKey && !e.shiftKey && !e.altKey && !(e.target instanceof HTMLInputElement)) {
    e.preventDefault();
    selected.value = new Set((listing.value?.uploads ?? []).map((u) => u.id));
  }
}

onMounted(async () => {
  window.addEventListener('dragenter', onDragEnter);
  window.addEventListener('dragleave', onDragLeave);
  window.addEventListener('dragover', onDragOver);
  window.addEventListener('drop', onDrop);
  window.addEventListener('keydown', onKeydown);
  await loadFolders();
  await loadList();
});
onBeforeUnmount(() => {
  window.removeEventListener('dragenter', onDragEnter);
  window.removeEventListener('dragleave', onDragLeave);
  window.removeEventListener('dragover', onDragOver);
  window.removeEventListener('drop', onDrop);
  window.removeEventListener('keydown', onKeydown);
});
</script>

<template>
  <div>
    <h2>{{ t('uploads-heading') }}</h2>
    <BAlert :model-value="loadError !== null" variant="danger" dismissible @close="loadError = null">{{ loadError }}</BAlert>

    <BInputGroup class="mb-2">
      <BButton variant="secondary" :title="t('keytoggle')" @click="keyRevealed = !keyRevealed"><EyeOff v-if="keyRevealed" :size="16" aria-hidden="true" /><Eye v-else :size="16" aria-hidden="true" /></BButton>
      <BButton variant="warning" :title="t('keyregen')" @click="confirmRegenRoot = true"><RefreshCw :size="16" aria-hidden="true" /></BButton>
      <BFormInput :model-value="shownKey" readonly class="secret" @focus="($event.target as HTMLInputElement).select()" />
      <CopyButton :text="rootKey" />
    </BInputGroup>
    <p class="mb-4"><a :href="boot.api_docs_url" target="_blank" rel="noopener">{{ t('apidocs-link') }}</a></p>

    <p>
      <strong>{{ t('used-space') }}:</strong> {{ listing?.used_space }} / {{ listing?.quota }}
    </p>

    <h3 class="h5">{{ t('folder-heading') }}</h3>
    <div class="row mb-4">
      <div class="col-lg-4 mb-3">
        <FolderTree :folders="folders" :selected-id="folderId" :root-count="rootStats.upload_count" :root-bytes="rootStats.upload_bytes" @select="selectFolder" />
        <div class="d-grid mt-2">
          <BButton size="sm" variant="success" @click="openNameModal('create')"><FolderPlus :size="14" class="me-1" aria-hidden="true" />{{ t('folder-create') }}</BButton>
        </div>
      </div>
      <div class="col-lg-8">
        <div v-if="currentFolder" class="mb-3 d-flex align-items-center gap-2 flex-wrap">
          <strong>{{ currentFolder.name }}</strong>
          <BButton size="sm" variant="secondary" @click="openNameModal('rename')"><Pencil :size="14" class="me-1" aria-hidden="true" />{{ t('folder-rename') }}</BButton>
          <BButton size="sm" variant="outline-warning" :disabled="deleteSummary.files === 0" @click="protectFolder"><ShieldCheck :size="14" class="me-1" aria-hidden="true" />{{ t('folder-protect-all') }}</BButton>
          <BButton size="sm" variant="outline-danger" :disabled="deleteSummary.files === 0" @click="confirmEmptyFolder = true"><Eraser :size="14" class="me-1" aria-hidden="true" />{{ t('folder-empty-action') }}</BButton>
          <BButton size="sm" variant="danger" @click="confirmDeleteFolder = true"><Trash2 :size="14" class="me-1" aria-hidden="true" />{{ t('folder-delete') }}</BButton>
        </div>
        <BAlert :model-value="folderNotice !== null" :variant="folderNoticeVariant" dismissible @close="folderNotice = null">{{ folderNotice }}</BAlert>
        <FolderPanel v-if="currentFolder" :key="currentFolder.id" :folder="currentFolder" :boot="boot" @updated="replaceFolder" />
      </div>
    </div>

    <h3 class="h5">{{ t('upload-heading') }}</h3>
    <div class="dropzone p-3 mb-4" :class="{ active: dragging }">
      <label class="btn btn-primary mb-1" for="upload-file-input"><Upload :size="16" class="me-1" aria-hidden="true" />{{ t('upload-button') }}</label>
      <input
        id="upload-file-input" type="file" class="d-none" multiple
        accept="image/jpeg,image/png,image/gif,image/bmp,image/webp,video/webm,video/mp4"
        @change="onPick"
      >
      <span class="ms-2" role="status">{{ status }}</span>
      <div class="form-text">{{ t('upload-help') }}</div>
    </div>

    <h3 class="h5">
      {{ t('list-heading') }} <BBadge variant="secondary">{{ listing?.total ?? 0 }}</BBadge>
    </h3>
    <div class="upload-toolbar mb-3 d-flex align-items-center gap-2 flex-wrap">
      <strong>{{ t('sorting') }}:</strong>
      <BButtonGroup size="sm">
        <BButton
          v-for="[value, label] in sortOptions" :key="value"
          variant="outline-secondary" :pressed="orderby === value" @click="changeOrder(value)"
        >
{{ t(label) }}
</BButton>
      </BButtonGroup>
      <BButton v-if="selectedUnprotectedCount" size="sm" variant="danger" @click="askDelete(selectedItems)">
        {{ t('delete-selected', { count: selectedUnprotectedCount }) }}
      </BButton>
      <BButton v-if="selectedUnprotectedCount" size="sm" variant="outline-warning" @click="setSelectedProtection(true)">
        <Shield :size="14" class="me-1" aria-hidden="true" />{{ t('protect-selected', { count: selectedUnprotectedCount }) }}
      </BButton>
      <BButton v-if="selectedProtectedCount" size="sm" variant="outline-secondary" @click="setSelectedProtection(false)">
        <ShieldCheck :size="14" class="me-1" aria-hidden="true" />{{ t('unprotect-selected', { count: selectedProtectedCount }) }}
      </BButton>
      <template v-if="selected.size && boot.domains.length">
        <BFormSelect v-model="moveTarget" size="sm" class="w-auto" :options="moveOptions" :aria-label="t('move-domain')" />
        <BButton size="sm" variant="outline-primary" @click="moveFiles">{{ t('move-selected', { count: selected.size }) }}</BButton>
      </template>
    </div>
    <BAlert :model-value="moveNotice !== null" variant="success" dismissible @close="moveNotice = null">{{ moveNotice }}</BAlert>

    <div :style="{ opacity: loading ? 0.5 : 1 }">
      <UploadGrid v-if="listing && listing.uploads.length" :uploads="listing.uploads" :selected="selected" @toggle="toggle" @delete="(u) => askDelete([u])" @protect="toggleProtect" />
      <BAlert v-else-if="listing" :model-value="true" variant="info">{{ t('no-uploads') }}</BAlert>
    </div>
    <BPagination
      v-if="listing && listing.last_page > 1"
      class="mt-3" :model-value="page" :total-rows="listing.total" :per-page="25"
      @update:model-value="(p) => changePage(Number(p))"
    />

    <FolderNameModal
      v-model="nameModalOpen"
      :title="nameModal?.mode === 'rename' ? t('folder-rename-dialog-title') : t('folder-create-dialog-title')"
      :initial="nameModal?.mode === 'rename' ? currentFolder?.name ?? '' : ''"
      :error="nameError"
      @save="saveName"
    />
    <ConfirmModal v-model="confirmRegenRoot" :title="t('keyregen')" ok-variant="warning" @ok="regenRoot">
      <p>{{ t('regen-text') }}</p>
    </ConfirmModal>
    <ConfirmModal v-model="confirmDeleteFolder" :title="t('folder-delete-dialog-title', { name: currentFolder?.name ?? '' })" @ok="deleteFolder">
      <p>{{ t('folder-delete-dialog-text', { files: deleteSummary.files, folders: deleteSummary.folders }) }}</p>
    </ConfirmModal>
    <ConfirmModal v-model="confirmEmptyFolder" :title="t('folder-empty-dialog-title', { name: currentFolder?.name ?? '' })" @ok="emptyFolder">
      <p>{{ t('folder-empty-dialog-text', { files: deleteSummary.files }) }}</p>
    </ConfirmModal>
    <ConfirmModal v-model="confirmDelete" :title="t('delete-files-title', { count: pendingDelete.length })" @ok="deleteFiles">
      <p>{{ t('delete-files-text', { count: pendingDelete.length }) }}</p>
      <ul class="small mb-0"><li v-for="u in pendingDelete.slice(0, 10)" :key="u.id">{{ u.name }}</li></ul>
    </ConfirmModal>
  </div>
</template>
