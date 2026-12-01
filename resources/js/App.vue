<script setup lang="ts">
import { computed } from 'vue';
import { BApp } from 'bootstrap-vue-next/components';
import type { BootData } from './lib/types';
import { t } from './lib/i18n';
import AccountPage from './pages/AccountPage.vue';
import UploadsPage from './pages/UploadsPage.vue';

const props = defineProps<{ boot: BootData }>();

const onAccount = computed(() => window.location.pathname.startsWith('/account'));

function logout() {
  (document.getElementById('logout-form') as HTMLFormElement | null)?.submit();
}
</script>

<template>
  <BApp>
    <nav class="navbar navbar-expand bg-body-tertiary border-bottom mb-4">
      <div class="container">
        <a class="navbar-brand fw-bold text-primary" href="/uploads">Vulpload</a>
        <ul class="navbar-nav me-auto">
          <li class="nav-item"><a class="nav-link" :class="{ active: !onAccount }" href="/uploads">{{ t('nav-uploads') }}</a></li>
          <li class="nav-item"><a class="nav-link" :class="{ active: onAccount }" href="/account">{{ t('nav-account') }}</a></li>
        </ul>
        <span class="navbar-text me-3 d-none d-sm-inline">{{ props.boot.user.name }}</span>
        <button type="button" class="btn btn-link link-secondary btn-sm" data-theme-toggle :title="t('theme-toggle')" :aria-label="t('theme-toggle')" />
        <button type="button" class="btn btn-outline-secondary btn-sm" @click="logout">{{ t('sign-out') }}</button>
      </div>
    </nav>
    <main class="container pb-5">
      <AccountPage v-if="onAccount" :boot="props.boot" />
      <UploadsPage v-else :boot="props.boot" />
    </main>
  </BApp>
</template>
