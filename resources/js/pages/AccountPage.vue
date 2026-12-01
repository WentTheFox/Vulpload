<script setup lang="ts">
import { onMounted, reactive, ref } from 'vue';
import { BAlert, BButton, BForm, BFormGroup, BFormInput, BFormSelect, BModal } from 'bootstrap-vue-next/components';
import type { AccountData, BootData } from '../lib/types';
import { Passkeys, UserCancelledError, PasskeyExistsError, ServerError } from '@laravel/passkeys';
import { ApiError, del, get, post, put } from '../lib/api';
import { KeyRound, Trash2 } from '@lucide/vue';
import { t } from '../lib/i18n';

const props = defineProps<{ boot: BootData }>();

const account = ref<AccountData | null>(null);
const notice = ref<{ variant: 'success' | 'danger'; text: string } | null>(null);

const profile = reactive({ name: '', email: '', lang: 'en' });
const password = reactive({ current_password: '', password: '', password_confirmation: '' });
const twoFactor = reactive({ code: '', current_password: '' });
const defaultDomain = ref('');
const domainOptions = [{ value: '', text: t('default-domain-none') }, ...props.boot.domains.map((d) => ({ value: d.id, text: d.host }))];
const languageOptions = Object.entries(props.boot.languages).map(([value, text]) => ({ value, text }));

function applyAccount(data: AccountData) {
  account.value = data;
  Object.assign(profile, { name: data.name, email: data.email, lang: data.lang });
  defaultDomain.value = data.default_domain_id ?? '';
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

async function saveDefaultDomain() {
  const data = await guard(() => put<AccountData>('/account/default-domain', { domain_id: defaultDomain.value || null }), t('saved'));
  if (data) applyAccount(data);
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

// ---- passkeys
const passkeyName = ref('');
const passkeySupported = Passkeys.isSupported();
const confirmOpen = ref(false);
const confirmPassword = ref('');
const confirmError = ref<string | null>(null);
let afterConfirm: (() => Promise<void>) | null = null;

async function refresh() {
  applyAccount(await get<AccountData>('/account/data'));
}

/** Runs an action that needs a recent password confirmation; asks for the password when the server says so (423). */
async function withConfirmation(action: () => Promise<void>) {
  try {
    await action();
  } catch (e) {
    if (e instanceof ServerError && e.status === 423) {
      afterConfirm = action;
      confirmPassword.value = '';
      confirmError.value = null;
      confirmOpen.value = true;
      return;
    }
    if (e instanceof UserCancelledError) return;
    notice.value = { variant: 'danger', text: e instanceof PasskeyExistsError ? t('passkey-exists') : (e as Error).message };
  }
}

async function submitConfirmation(event: { preventDefault: () => void }) {
  event.preventDefault();
  try {
    await post('/confirm-password', { password: confirmPassword.value });
  } catch (e) {
    confirmError.value = (e as ApiError).message;
    return;
  }
  confirmOpen.value = false;
  const action = afterConfirm;
  afterConfirm = null;
  if (action) await withConfirmation(action);
}

async function addPasskey() {
  const name = passkeyName.value.trim();
  if (name === '') return;
  await withConfirmation(async () => {
    notice.value = null;
    await Passkeys.register({ name });
    passkeyName.value = '';
    await refresh();
    notice.value = { variant: 'success', text: t('passkey-added') };
  });
}

async function removePasskey(id: number) {
  await withConfirmation(async () => {
    notice.value = null;
    await del(`/user/passkeys/${id}`);
    await refresh();
    notice.value = { variant: 'success', text: t('passkey-removed') };
  });
}

function when(iso: string | null): string {
  return iso ? new Date(iso).toLocaleDateString() : t('passkey-never-used');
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

    <BForm class="mb-5" @submit.prevent="saveDefaultDomain">
      <h3 class="h5">{{ t('default-domain-heading') }}</h3>
      <p class="text-body-secondary small">{{ t('default-domain-help') }}</p>
      <BFormGroup :label="t('default-domain')" label-for="p-domain" class="mb-3"><BFormSelect id="p-domain" v-model="defaultDomain" :options="domainOptions" /></BFormGroup>
      <BButton type="submit" variant="primary">{{ t('save') }}</BButton>
    </BForm>

    <BForm class="mb-5" @submit.prevent="savePassword">
      <h3 class="h5">{{ t('change-password') }}</h3>
      <BFormGroup :label="t('current-password')" label-for="pw-cur" class="mb-2"><BFormInput id="pw-cur" v-model="password.current_password" type="password" autocomplete="current-password" required /></BFormGroup>
      <BFormGroup :label="t('new-password')" label-for="pw-new" class="mb-2"><BFormInput id="pw-new" v-model="password.password" type="password" autocomplete="new-password" minlength="10" required /></BFormGroup>
      <BFormGroup :label="t('confirm-password')" label-for="pw-conf" class="mb-3"><BFormInput id="pw-conf" v-model="password.password_confirmation" type="password" autocomplete="new-password" required /></BFormGroup>
      <BButton type="submit" variant="primary">{{ t('change-password') }}</BButton>
    </BForm>

    <section class="mb-5">
      <h3 class="h5">{{ t('passkeys-heading') }}</h3>
      <p class="text-body-secondary small">{{ t('passkeys-help') }}</p>
      <ul v-if="account.passkeys.length" class="list-group mb-3">
        <li v-for="passkey in account.passkeys" :key="passkey.id" class="list-group-item d-flex justify-content-between align-items-center">
          <span>
            <KeyRound :size="16" class="me-2" aria-hidden="true" /><strong>{{ passkey.name }}</strong>
            <span v-if="passkey.authenticator" class="text-body-secondary"> · {{ passkey.authenticator }}</span>
            <span class="d-block small text-body-secondary">{{ t('passkey-last-used', { date: when(passkey.last_used_at) }) }}</span>
          </span>
          <BButton size="sm" variant="outline-danger" :title="t('delete')" @click="removePasskey(passkey.id)"><Trash2 :size="14" aria-hidden="true" /></BButton>
        </li>
      </ul>
      <p v-else class="small">{{ t('passkeys-none') }}</p>
      <BForm v-if="passkeySupported" class="d-flex gap-2 align-items-end" @submit.prevent="addPasskey">
        <BFormGroup :label="t('passkey-name')" label-for="pk-name"><BFormInput id="pk-name" v-model="passkeyName" maxlength="255" :placeholder="t('passkey-name-placeholder')" required /></BFormGroup>
        <BButton type="submit" variant="primary">{{ t('passkey-add') }}</BButton>
      </BForm>
      <p v-else class="small text-warning">{{ t('passkeys-unsupported') }}</p>
    </section>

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
    <BModal v-model="confirmOpen" :title="t('confirm-password-title')" :ok-title="t('confirm')" :cancel-title="t('cancel')" @ok="submitConfirmation">
      <p>{{ t('confirm-password-text') }}</p>
      <BAlert :model-value="confirmError !== null" variant="danger">{{ confirmError }}</BAlert>
      <BFormInput v-model="confirmPassword" type="password" autocomplete="current-password" @keydown.enter="submitConfirmation" />
    </BModal>
  </div>
</template>
