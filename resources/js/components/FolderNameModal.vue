<script setup lang="ts">
import { ref, watch } from 'vue';
import { BFormInput, BFormGroup, BModal, BAlert } from 'bootstrap-vue-next/components';
import { t } from '../lib/i18n';

const props = defineProps<{ title: string; initial: string; error: string | null }>();
const open = defineModel<boolean>({ required: true });
const emit = defineEmits<{ save: [name: string] }>();

const name = ref(props.initial);
watch(open, (isOpen) => {
  if (isOpen) name.value = props.initial;
});

function submit(event: { preventDefault: () => void }) {
  event.preventDefault(); // the parent closes the modal once the server accepted the name
  if (name.value.trim() !== '') emit('save', name.value.trim());
}
</script>

<template>
  <BModal v-model="open" :title="title" :ok-title="t('save')" :cancel-title="t('cancel')" @ok="submit">
    <BAlert :model-value="error !== null" variant="danger">{{ error }}</BAlert>
    <BFormGroup :label="t('folder-name-label')" label-for="folder-name-input">
      <BFormInput id="folder-name-input" v-model="name" maxlength="255" autofocus @keydown.enter="submit" />
    </BFormGroup>
  </BModal>
</template>
