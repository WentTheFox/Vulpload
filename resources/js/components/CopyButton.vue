<script setup lang="ts">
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
    {{ copied ? '✓' : (label ?? t('copy')) }}
  </BButton>
</template>
