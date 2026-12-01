<script setup lang="ts">
import { ref } from 'vue';
import { BButton } from 'bootstrap-vue-next/components';
import type { UploadItem } from '../lib/types';
import { copyText } from '../lib/clipboard';
import { t } from '../lib/i18n';

defineProps<{ uploads: UploadItem[]; selected: Set<string> }>();
const emit = defineEmits<{ toggle: [id: string]; delete: [upload: UploadItem] }>();

const copiedId = ref<string | null>(null);
async function copy(upload: UploadItem) {
  if (await copyText(upload.url)) {
    copiedId.value = upload.id;
    setTimeout(() => { copiedId.value = null; }, 1500);
  }
}

function localTime(iso: string | null): string {
  return iso ? new Date(iso).toLocaleString() : '';
}
</script>

<template>
  <div class="upload-grid">
    <div
      v-for="upload in uploads"
      :key="upload.id"
      class="upload-tile"
      :class="{ selected: selected.has(upload.id), 'not-selected': selected.size > 0 && !selected.has(upload.id) }"
      @click.ctrl.prevent="emit('toggle', upload.id)"
    >
      <img v-if="upload.preview_url" class="thumb" :src="upload.preview_url" :alt="upload.name" loading="lazy">
      <img v-else-if="!upload.is_video" class="thumb" :src="upload.url" :alt="upload.name" loading="lazy">
      <div v-else class="thumb-placeholder" role="img" :aria-label="upload.name">🎞</div>

      <div class="tile-actions">
        <input type="checkbox" class="form-check-input mt-1" :checked="selected.has(upload.id)" :aria-label="t('select')" @change="emit('toggle', upload.id)">
        <BButton size="sm" variant="light" :href="upload.url" target="_blank" rel="noopener" :title="t('open-file')">↗</BButton>
        <BButton size="sm" variant="light" :title="t('copy-link')" @click="copy(upload)">{{ copiedId === upload.id ? '✓' : '⧉' }}</BButton>
        <BButton size="sm" variant="danger" :title="t('delete')" @click="emit('delete', upload)">🗑</BButton>
      </div>

      <div class="meta">
        <span class="name" :title="upload.name">{{ upload.name }}</span>
        <span v-if="upload.width && upload.height">{{ upload.width }}×{{ upload.height }} · </span>
        <abbr :title="`${upload.readable_original_size} + ${upload.readable_additional_size}`">{{ upload.readable_size }}</abbr>
        <span class="d-block text-body-secondary">{{ localTime(upload.uploaded_at) }}</span>
      </div>
    </div>
  </div>
</template>
