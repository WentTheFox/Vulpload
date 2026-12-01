<script setup lang="ts">
import { BModal } from 'bootstrap-vue-next/components';
import { t } from '../lib/i18n';

defineProps<{ title: string; okVariant?: 'danger' | 'warning' | 'primary'; okLabel?: string }>();
const open = defineModel<boolean>({ required: true });
const emit = defineEmits<{ ok: [] }>();
</script>

<template>
  <BModal
    v-model="open"
    :title="title"
    :ok-variant="okVariant ?? 'danger'"
    :ok-title="okLabel ?? t('confirm')"
    :cancel-title="t('cancel')"
    @ok="emit('ok')"
  >
    <slot />
  </BModal>
</template>
