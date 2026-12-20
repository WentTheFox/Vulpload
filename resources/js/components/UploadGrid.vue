<script setup lang="ts">
import { Check, Copy, ExternalLink, Film, Shield, ShieldCheck, Trash2 } from '@lucide/vue';
import { ref } from 'vue';
import { BButton } from 'bootstrap-vue-next/components';
import type { UploadItem } from '../lib/types';
import { copyText } from '../lib/clipboard';
import { t } from '../lib/i18n';

defineProps<{ uploads: UploadItem[]; selected: Set<string> }>();
const emit = defineEmits<{ toggle: [id: string]; delete: [upload: UploadItem]; protect: [upload: UploadItem] }>();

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
      :class="{ selected: selected.has(upload.id), 'not-selected': selected.size > 0 && !selected.has(upload.id), protected: upload.is_protected }"
      @click.ctrl.prevent="!upload.is_protected && emit('toggle', upload.id)"
    >
      <img v-if="upload.preview_url" class="thumb" :src="upload.preview_url" :alt="upload.name" loading="lazy">
      <img v-else-if="!upload.is_video" class="thumb" :src="upload.url" :alt="upload.name" loading="lazy">
      <div v-else class="thumb-placeholder" role="img" :aria-label="upload.name"><Film :size="40" aria-hidden="true" /></div>

      <div class="tile-actions">
        <input
          type="checkbox" class="form-check-input mt-1" :checked="selected.has(upload.id)"
          :disabled="upload.is_protected" :title="upload.is_protected ? t('protected') : undefined"
          :aria-label="t('select')" @change="emit('toggle', upload.id)"
        >
        <BButton size="sm" variant="light" :href="upload.url" target="_blank" rel="noopener" :title="t('open-file')"><ExternalLink :size="14" aria-hidden="true" /></BButton>
        <BButton size="sm" variant="light" :title="t('copy-link')" @click="copy(upload)"><Check v-if="copiedId === upload.id" :size="14" aria-hidden="true" /><Copy v-else :size="14" aria-hidden="true" /></BButton>
        <BButton
          size="sm" :variant="upload.is_protected ? 'warning' : 'light'"
          :title="upload.is_protected ? t('unprotect') : t('protect')" :aria-pressed="upload.is_protected"
          @click="emit('protect', upload)"
        >
          <ShieldCheck v-if="upload.is_protected" :size="14" aria-hidden="true" /><Shield v-else :size="14" aria-hidden="true" />
        </BButton>
        <BButton size="sm" variant="danger" :title="upload.is_protected ? t('protected') : t('delete')" :disabled="upload.is_protected" @click="emit('delete', upload)"><Trash2 :size="14" aria-hidden="true" /></BButton>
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
