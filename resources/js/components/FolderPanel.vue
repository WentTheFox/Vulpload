<script setup lang="ts">
import { RefreshCw } from '@lucide/vue';
import { computed, ref } from 'vue';
import { BAlert, BButton, BFormCheckbox, BFormInput, BFormSelect, BInputGroup } from 'bootstrap-vue-next/components';
import type { BootData, UploadFolder } from '../lib/types';
import { del, post, put } from '../lib/api';
import { t } from '../lib/i18n';
import CopyButton from './CopyButton.vue';
import ConfirmModal from './ConfirmModal.vue';

const props = defineProps<{ folder: UploadFolder; boot: BootData }>();
const emit = defineEmits<{ updated: [folder: UploadFolder] }>();

const error = ref<string | null>(null);
const expiry = ref<number | ''>('');
const confirmNewLink = ref(false);
const confirmStop = ref(false);
const confirmRegen = ref(false);

const expiryOptions = computed(() => [
  { value: '', text: t('folder-share-never') },
  ...[7, 30, 90, 365].map((days) => ({ value: days, text: t('folder-share-in-days', { count: days }) })),
]);
const langOptions = computed(() => Object.entries(props.boot.languages).map(([value, text]) => ({ value, text })));

async function run<T>(action: () => Promise<T>): Promise<T | undefined> {
  error.value = null;
  try {
    return await action();
  } catch (e) {
    error.value = (e as Error).message;
    return undefined;
  }
}

const domainOptions = computed(() => [
  { value: '', text: t('folder-domain-none') },
  ...props.boot.domains.map((d) => ({ value: d.id, text: d.misconfigured ? `${d.host} (${t('domain-misconfigured-short')})` : d.host })),
]);

async function setDomain(domainId: string | null) {
  const folder = await run(() => put<UploadFolder>(`/uploads/folders/${props.folder.id}`, { domain_id: domainId }));
  if (folder) emit('updated', folder);
}

async function setting(flag: 'disable_thumbnails' | 'disable_conversion' | 'protect_uploads', value: boolean) {
  const folder = await run(() => put<UploadFolder>(`/uploads/folders/${props.folder.id}`, { [flag]: value }));
  if (folder) emit('updated', folder);
}

async function regen() {
  const data = await run(() => post<{ upload_key: string; upload_url: string }>(`/uploads/folders/${props.folder.id}/regen`));
  if (data) emit('updated', { ...props.folder, upload_key: data.upload_key, upload_url: data.upload_url });
}

async function share() {
  const folder = await run(() => post<UploadFolder>(`/uploads/folders/${props.folder.id}/share`, { expires_in_days: expiry.value === '' ? null : expiry.value }));
  if (folder) emit('updated', folder);
}

async function unshare() {
  const folder = await run(() => del<UploadFolder>(`/uploads/folders/${props.folder.id}/share`));
  if (folder) emit('updated', folder);
}

async function shareLang(lang: string) {
  const folder = await run(() => put<UploadFolder>(`/uploads/folders/${props.folder.id}/share/lang`, { lang }));
  if (folder) emit('updated', folder);
}
</script>

<template>
  <div>
    <BAlert :model-value="error !== null" variant="danger" dismissible @close="error = null">{{ error }}</BAlert>

    <h4 class="h6">{{ t('folder-settings') }}</h4>
    <BFormCheckbox :model-value="folder.disable_thumbnails" @update:model-value="(v) => setting('disable_thumbnails', v === true)">
      {{ t('folder-settings-thumbnails') }}
    </BFormCheckbox>
    <BFormCheckbox :model-value="folder.disable_conversion" @update:model-value="(v) => setting('disable_conversion', v === true)">
      {{ t('folder-settings-conversion') }}
    </BFormCheckbox>
    <BFormCheckbox :model-value="folder.protect_uploads" @update:model-value="(v) => setting('protect_uploads', v === true)">
      {{ t('folder-settings-protect') }}
    </BFormCheckbox>
    <BFormGroup v-if="boot.domains.length" :label="t('folder-settings-domain')" label-for="folder-domain" class="mt-2">
      <BFormSelect id="folder-domain" :model-value="folder.domain_id ?? ''" :options="domainOptions" class="w-auto" @update:model-value="(v) => setDomain(v === '' ? null : String(v))" />
    </BFormGroup>

    <h4 class="h6 mt-4">{{ t('folder-key-heading') }}</h4>
    <p class="small text-body-secondary mb-1">{{ t('folder-key-description') }}</p>
    <BInputGroup>
      <BFormInput :model-value="folder.upload_url ?? ''" readonly class="secret" @focus="($event.target as HTMLInputElement).select()" />
      <CopyButton :text="folder.upload_url ?? ''" />
      <BButton variant="warning" :title="t('keyregen')" @click="confirmRegen = true"><RefreshCw :size="16" aria-hidden="true" /></BButton>
    </BInputGroup>
    <p class="small mt-1"><a :href="boot.api_docs_url" target="_blank" rel="noopener">{{ t('folder-apidocs-link') }}</a></p>

    <h4 class="h6 mt-4">{{ t('folder-share-heading') }}</h4>
    <p class="small text-body-secondary">{{ t('folder-share-help') }}</p>
    <template v-if="folder.share_url">
      <BInputGroup>
        <BFormInput :model-value="folder.share_url" readonly class="secret" @focus="($event.target as HTMLInputElement).select()" />
        <CopyButton :text="folder.share_url" :label="t('folder-share-copy')" />
      </BInputGroup>
      <p class="small mt-1 mb-2" :class="{ 'text-danger': folder.share_expired }">
        <template v-if="folder.share_expired">{{ t('folder-share-expired', { date: folder.share_expires_at ?? '' }) }}</template>
        <template v-else-if="folder.share_expires_at">{{ t('folder-share-until', { date: folder.share_expires_at }) }}</template>
        <template v-else>{{ t('folder-share-no-expiry') }}</template>
      </p>
      <div class="d-flex flex-wrap gap-2 align-items-center">
        <label class="small" for="share-lang">{{ t('folder-share-lang') }}</label>
        <BFormSelect id="share-lang" :model-value="folder.share_lang" :options="langOptions" class="w-auto" @update:model-value="(v) => shareLang(String(v))" />
        <BButton variant="warning" size="sm" @click="confirmNewLink = true">{{ t('folder-share-new') }}</BButton>
        <BButton variant="danger" size="sm" @click="confirmStop = true">{{ t('folder-share-stop') }}</BButton>
      </div>
    </template>
    <div v-else class="d-flex flex-wrap gap-2 align-items-center">
      <label class="small" for="share-expiry">{{ t('folder-share-expiry') }}</label>
      <BFormSelect id="share-expiry" v-model="expiry" :options="expiryOptions" class="w-auto" />
      <BButton variant="primary" size="sm" @click="share">{{ t('folder-share-create') }}</BButton>
    </div>

    <ConfirmModal v-model="confirmRegen" :title="t('keyregen')" ok-variant="warning" @ok="regen">
      <p>{{ t('folder-regen-text') }}</p>
    </ConfirmModal>
    <ConfirmModal v-model="confirmNewLink" :title="t('folder-share-new')" ok-variant="warning" @ok="share">
      <p>{{ t('folder-share-new-text') }}</p>
      <BFormSelect v-model="expiry" :options="expiryOptions" />
    </ConfirmModal>
    <ConfirmModal v-model="confirmStop" :title="t('folder-share-stop')" @ok="unshare">
      <p>{{ t('folder-share-stop-text') }}</p>
    </ConfirmModal>
  </div>
</template>
