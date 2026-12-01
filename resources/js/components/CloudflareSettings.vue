<script setup lang="ts">
import { ref, watch } from 'vue';
import { BAlert, BBadge, BButton, BForm, BFormGroup, BFormInput, BSpinner } from 'bootstrap-vue-next/components';
import type { DomainItem } from '../lib/types';
import { del, post, put } from '../lib/api';
import { t } from '../lib/i18n';

const props = defineProps<{ domain: DomainItem }>();
const emit = defineEmits<{ updated: [domain: DomainItem] }>();

const zoneId = ref(props.domain.cloudflare_zone_id ?? '');
const token = ref('');
const error = ref<string | null>(null);
const busy = ref<'save' | 'test' | 'remove' | null>(null);

// The domain is replaced after every action; the form follows it (the token field is never filled in)
watch(() => props.domain.cloudflare_zone_id, (value) => { zoneId.value = value ?? ''; });

async function run(kind: 'save' | 'test' | 'remove', action: () => Promise<DomainItem>) {
  error.value = null;
  busy.value = kind;
  try {
    emit('updated', await action());
    token.value = '';
  } catch (e) {
    error.value = (e as Error).message;
  } finally {
    busy.value = null;
  }
}

const save = () => run('save', () => put<DomainItem>(`/domains/${props.domain.id}/cloudflare`, { zone_id: zoneId.value, api_token: token.value || null }));
const test = () => run('test', () => post<DomainItem>(`/domains/${props.domain.id}/cloudflare/test`));
const remove = () => run('remove', () => del<DomainItem>(`/domains/${props.domain.id}/cloudflare`));
</script>

<template>
  <section class="mt-4 pt-3 border-top">
    <h4 class="h6">
      {{ t('cloudflare-heading') }}
      <BBadge :variant="domain.cloudflare_configured ? 'success' : 'secondary'">{{ domain.cloudflare_configured ? t('cloudflare-on') : t('cloudflare-off') }}</BBadge>
    </h4>
    <p class="small text-body-secondary">{{ t('cloudflare-help', { host: domain.host }) }}</p>
    <BAlert :model-value="error !== null" variant="danger" dismissible @close="error = null">{{ error }}</BAlert>

    <BForm class="row g-2 align-items-end" @submit.prevent="save">
      <BFormGroup class="col-md-5" :label="t('cloudflare-zone')" :label-for="`cf-zone-${domain.id}`">
        <BFormInput :id="`cf-zone-${domain.id}`" v-model="zoneId" class="secret" maxlength="32" autocomplete="off" required />
      </BFormGroup>
      <BFormGroup class="col-md-5" :label="t('cloudflare-token')" :label-for="`cf-token-${domain.id}`">
        <BFormInput
          :id="`cf-token-${domain.id}`" v-model="token" type="password" autocomplete="new-password" class="secret"
          :placeholder="domain.cloudflare_configured ? t('cloudflare-token-keep') : ''" :required="!domain.cloudflare_configured"
        />
      </BFormGroup>
      <div class="col-md-2 d-grid">
        <BButton type="submit" variant="primary" :disabled="busy !== null">
          <BSpinner v-if="busy === 'save'" small class="me-1" />{{ t('cloudflare-save') }}
        </BButton>
      </div>
    </BForm>

    <div v-if="domain.cloudflare_configured" class="d-flex flex-wrap gap-2 align-items-center mt-3">
      <BButton size="sm" variant="outline-primary" :disabled="busy !== null" @click="test">
        <BSpinner v-if="busy === 'test'" small class="me-1" />{{ t('cloudflare-test') }}
      </BButton>
      <BButton size="sm" variant="outline-danger" :disabled="busy !== null" @click="remove">{{ t('cloudflare-remove') }}</BButton>
      <span class="small text-body-secondary">
        {{ domain.cloudflare_last_purged_at ? t('cloudflare-last-purged', { date: new Date(domain.cloudflare_last_purged_at).toLocaleString() }) : t('cloudflare-never-purged') }}
      </span>
    </div>
    <p v-if="domain.cloudflare_last_error" class="small text-danger mt-2 mb-0">{{ t('cloudflare-error', { error: domain.cloudflare_last_error }) }}</p>
  </section>
</template>
