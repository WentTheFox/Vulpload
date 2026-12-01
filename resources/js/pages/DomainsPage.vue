<script setup lang="ts">
import { onMounted, ref } from 'vue';
import { BAlert, BBadge, BButton, BForm, BFormInput, BInputGroup, BSpinner } from 'bootstrap-vue-next/components';
import { CircleCheck, CircleX, RefreshCw, Trash2 } from '@lucide/vue';
import type { DomainItem } from '../lib/types';
import { del, get, post } from '../lib/api';
import { t } from '../lib/i18n';
import CloudflareSettings from '../components/CloudflareSettings.vue';
import ConfirmModal from '../components/ConfirmModal.vue';
import CopyButton from '../components/CopyButton.vue';

const target = ref('');
const domains = ref<DomainItem[]>([]);
const host = ref('');
const error = ref<string | null>(null);
const busy = ref<string | null>(null);
const pendingDelete = ref<DomainItem | null>(null);
const confirmDelete = ref(false);

async function load() {
  const data = await get<{ target: string; domains: DomainItem[] }>('/domains/data');
  target.value = data.target;
  domains.value = data.domains;
}

async function guard(action: () => Promise<void>) {
  error.value = null;
  try {
    await action();
  } catch (e) {
    error.value = (e as Error).message;
  }
}

const add = () => guard(async () => {
  const domain = await post<DomainItem>('/domains', { host: host.value });
  host.value = '';
  domains.value = [...domains.value, domain].sort((a, b) => a.host.localeCompare(b.host));
});

const verify = (domain: DomainItem) => guard(async () => {
  busy.value = domain.id;
  try {
    const updated = await post<DomainItem>(`/domains/${domain.id}/verify`);
    domains.value = domains.value.map((d) => (d.id === domain.id ? updated : d));
  } finally {
    busy.value = null;
  }
});

const remove = () => guard(async () => {
  if (!pendingDelete.value) return;
  await del(`/domains/${pendingDelete.value.id}`);
  await load();
});

function ask(domain: DomainItem) {
  pendingDelete.value = domain;
  confirmDelete.value = true;
}

onMounted(() => guard(load));
</script>

<template>
  <div>
    <h2>{{ t('domains-heading') }}</h2>
    <p class="text-body-secondary">{{ t('domains-help') }}</p>
    <BAlert :model-value="error !== null" variant="danger" dismissible @close="error = null">{{ error }}</BAlert>

    <BForm class="mb-4" @submit.prevent="add">
      <BInputGroup>
        <BFormInput v-model="host" :placeholder="t('domain-placeholder')" autocomplete="off" required />
        <BButton type="submit" variant="primary">{{ t('domain-add') }}</BButton>
      </BInputGroup>
    </BForm>

    <p v-if="domains.length === 0" class="text-body-secondary">{{ t('domains-none') }}</p>

    <div v-for="domain in domains" :key="domain.id" class="card mb-3">
      <div class="card-body">
        <div class="d-flex justify-content-between align-items-center flex-wrap gap-2">
          <h3 class="h5 mb-0">
            {{ domain.host }}
            <BBadge v-if="domain.misconfigured" variant="danger">{{ t('domain-misconfigured') }}</BBadge>
            <BBadge v-else :variant="domain.verified ? 'success' : 'warning'">{{ domain.verified ? t('domain-verified') : t('domain-pending') }}</BBadge>
          </h3>
          <span class="d-flex gap-2">
            <BButton size="sm" variant="primary" :disabled="busy === domain.id" @click="verify(domain)">
              <BSpinner v-if="busy === domain.id" small class="me-1" />
              <RefreshCw v-else :size="14" class="me-1" aria-hidden="true" />{{ t('domain-verify') }}
            </BButton>
            <BButton size="sm" variant="outline-danger" :title="t('delete')" @click="ask(domain)"><Trash2 :size="14" aria-hidden="true" /></BButton>
          </span>
        </div>

        <BAlert :model-value="domain.misconfigured" variant="danger" class="mt-3 mb-0">{{ t('domain-misconfigured-help', { count: domain.failed_checks }) }}</BAlert>
        <p class="small mt-3 mb-1">{{ t('domain-dns-help', { target }) }}</p>
        <table class="table table-sm align-middle mb-2">
          <thead><tr><th>{{ t('domain-record-name') }}</th><th>{{ t('domain-record-type') }}</th><th>{{ t('domain-record-value') }}</th><th /></tr></thead>
          <tbody>
            <tr v-for="name in [domain.host]" :key="name">
              <td><code>{{ name }}</code></td>
              <td>CNAME</td>
              <td><code>{{ target }}</code> <CopyButton :text="target" size="sm" /></td>
              <td class="text-nowrap small">
                <template v-for="check in domain.checks.filter((c) => c.name === name)" :key="check.name">
                  <CircleCheck v-if="check.ok" :size="16" class="text-success" aria-hidden="true" />
                  <CircleX v-else :size="16" class="text-danger" aria-hidden="true" />
                  {{ check.detail }}
                </template>
              </td>
            </tr>
          </tbody>
        </table>
        <p v-if="domain.aliases.length" class="small text-body-secondary mb-1">{{ t('domain-aliases', { names: domain.aliases.join(', ') }) }}</p>
        <p v-if="domain.last_checked_at" class="small text-body-secondary mb-0">{{ t('domain-last-checked', { date: new Date(domain.last_checked_at).toLocaleString() }) }}</p>

        <CloudflareSettings :domain="domain" @updated="(d) => { domains = domains.map((x) => (x.id === d.id ? d : x)); }" />
      </div>
    </div>

    <ConfirmModal v-model="confirmDelete" :title="t('domain-delete-title', { host: pendingDelete?.host ?? '' })" @ok="remove">
      <p>{{ t('domain-delete-text') }}</p>
    </ConfirmModal>
  </div>
</template>
