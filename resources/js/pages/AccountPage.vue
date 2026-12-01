<script setup lang="ts">
import { onMounted, reactive, ref } from 'vue';
import { BAlert, BButton, BForm, BFormGroup, BFormInput, BFormSelect } from 'bootstrap-vue-next/components';
import type { AccountData, BootData } from '../lib/types';
import { get, post, put } from '../lib/api';
import { t } from '../lib/i18n';

const props = defineProps<{ boot: BootData }>();

const account = ref<AccountData | null>(null);
const notice = ref<{ variant: 'success' | 'danger'; text: string } | null>(null);

const profile = reactive({ name: '', email: '', lang: 'en' });
const password = reactive({ current_password: '', password: '', password_confirmation: '' });
const twoFactor = reactive({ code: '', current_password: '' });
const languageOptions = Object.entries(props.boot.languages).map(([value, text]) => ({ value, text }));

function applyAccount(data: AccountData) {
  account.value = data;
  Object.assign(profile, { name: data.name, email: data.email, lang: data.lang });
}

async function guard<T>(action: () => Promise<T>, success?: string): Promise<T | undefined> {
  notice.value = null;
  try {
    const result = await action();
    if (success) notice.value = { variant: 'success', text: success };
    return result;
  } catch (e) {
    notice.value = { variant: 'danger', text: (e as Error).message };
    return undefined;
  }
}

async function saveProfile() {
  const langChanged = account.value?.lang !== profile.lang;
  const data = await guard(() => put<AccountData>('/account/profile', { ...profile }), t('saved'));
  if (data) {
    applyAccount(data);
    if (langChanged) window.location.reload(); // the interface strings come with the page
  }
}

async function savePassword() {
  const done = await guard(() => put('/account/password', { ...password }), t('password-changed'));
  if (done) Object.assign(password, { current_password: '', password: '', password_confirmation: '' });
}

async function setupTwoFactor() {
  const data = await guard(() => post<AccountData>('/account/2fa/setup'));
  if (data) applyAccount(data);
}

async function confirmTwoFactor() {
  const data = await guard(() => post<AccountData>('/account/2fa/confirm', { code: twoFactor.code }), t('2fa-enabled'));
  if (data) {
    twoFactor.code = '';
    applyAccount(data);
  }
}

async function disableTwoFactor() {
  const data = await guard(() => post<AccountData>('/account/2fa/disable', { current_password: twoFactor.current_password }), t('2fa-disabled'));
  if (data) {
    twoFactor.current_password = '';
    applyAccount(data);
  }
}

onMounted(async () => {
  const data = await guard(() => get<AccountData>('/account/data'));
  if (data) applyAccount(data);
});
</script>

<template>
  <div v-if="account" class="col-lg-7 px-0">
    <h2>{{ t('account-heading') }}</h2>
    <BAlert :model-value="notice !== null" :variant="notice?.variant" dismissible @close="notice = null">{{ notice?.text }}</BAlert>

    <BForm class="mb-5" @submit.prevent="saveProfile">
      <h3 class="h5">{{ t('profile') }}</h3>
      <BFormGroup :label="t('name')" label-for="p-name" class="mb-2"><BFormInput id="p-name" v-model="profile.name" required /></BFormGroup>
      <BFormGroup :label="t('email')" label-for="p-email" class="mb-2"><BFormInput id="p-email" v-model="profile.email" type="email" required /></BFormGroup>
      <BFormGroup :label="t('language')" label-for="p-lang" class="mb-3"><BFormSelect id="p-lang" v-model="profile.lang" :options="languageOptions" /></BFormGroup>
      <BButton type="submit" variant="primary">{{ t('save') }}</BButton>
    </BForm>

    <BForm class="mb-5" @submit.prevent="savePassword">
      <h3 class="h5">{{ t('change-password') }}</h3>
      <BFormGroup :label="t('current-password')" label-for="pw-cur" class="mb-2"><BFormInput id="pw-cur" v-model="password.current_password" type="password" autocomplete="current-password" required /></BFormGroup>
      <BFormGroup :label="t('new-password')" label-for="pw-new" class="mb-2"><BFormInput id="pw-new" v-model="password.password" type="password" autocomplete="new-password" minlength="10" required /></BFormGroup>
      <BFormGroup :label="t('confirm-password')" label-for="pw-conf" class="mb-3"><BFormInput id="pw-conf" v-model="password.password_confirmation" type="password" autocomplete="new-password" required /></BFormGroup>
      <BButton type="submit" variant="primary">{{ t('change-password') }}</BButton>
    </BForm>

    <section>
      <h3 class="h5">{{ t('2fa-heading') }}</h3>
      <template v-if="account.two_factor_enabled">
        <p>{{ t('2fa-is-on') }}</p>
        <BForm class="d-flex gap-2 align-items-end" @submit.prevent="disableTwoFactor">
          <BFormGroup :label="t('current-password')" label-for="tf-pw"><BFormInput id="tf-pw" v-model="twoFactor.current_password" type="password" required /></BFormGroup>
          <BButton type="submit" variant="danger">{{ t('2fa-disable') }}</BButton>
        </BForm>
      </template>
      <template v-else-if="account.two_factor_pending">
        <p>{{ t('2fa-scan') }}</p>
        <!-- eslint-disable-next-line vue/no-v-html: SVG generated by the server from the secret -->
        <div class="qr mb-2" v-html="account.two_factor_pending.qr_code_svg" />
        <p class="small">{{ t('2fa-manual') }} <code class="secret">{{ account.two_factor_pending.secret }}</code></p>
        <BForm class="d-flex gap-2 align-items-end" @submit.prevent="confirmTwoFactor">
          <BFormGroup :label="t('2fa-code')" label-for="tf-code"><BFormInput id="tf-code" v-model="twoFactor.code" inputmode="numeric" autocomplete="one-time-code" required /></BFormGroup>
          <BButton type="submit" variant="primary">{{ t('2fa-confirm') }}</BButton>
        </BForm>
      </template>
      <template v-else>
        <p>{{ t('2fa-is-off') }}</p>
        <BButton variant="primary" @click="setupTwoFactor">{{ t('2fa-enable') }}</BButton>
      </template>
    </section>
  </div>
</template>
