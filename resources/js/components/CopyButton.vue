<script setup lang="ts">
import { Check, Copy } from '@lucide/vue';
import { ref } from 'vue';
import { BButton } from 'bootstrap-vue-next/components';
import { copyText } from '../lib/clipboard';
import { t } from '../lib/i18n';

const props = defineProps<{ text: string; label?: string; size?: 'sm' | 'lg' }>();
const copied = ref(false);

async function copy() {
  if (await copyText(props.text)) {
    copied.value = true;
    setTimeout(() => { copied.value = false; }, 1500);
  }
}
</script>

<template>
  <BButton variant="secondary" :size="size" :title="t('copy')" @click="copy">
    <Check v-if="copied" :size="16" aria-hidden="true" />
    <template v-else>
      <Copy :size="16" aria-hidden="true" />
      <span v-if="label" class="ms-1">{{ label }}</span>
    </template>
    <span class="visually-hidden">{{ label ?? t('copy') }}</span>
  </BButton>
</template>
