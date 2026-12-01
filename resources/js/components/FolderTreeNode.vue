<script setup lang="ts">
import { Folder } from '@lucide/vue';
import { BBadge } from 'bootstrap-vue-next/components';
import type { UploadFolder } from '../lib/types';

defineProps<{
  folder: UploadFolder;
  depth: number;
  childrenByParent: Map<string | null, UploadFolder[]>;
  selectedId: string | null;
}>();
const emit = defineEmits<{ select: [id: string] }>();
</script>

<template>
  <li>
    <a
      :href="`/uploads?folder=${folder.id}`"
      class="list-group-item list-group-item-action d-flex justify-content-between align-items-center"
      :class="{ active: folder.id === selectedId }"
      :style="{ paddingLeft: `${1 + depth}rem` }"
      @click.prevent="emit('select', folder.id)"
    >
      <span><Folder :size="16" class="me-1" aria-hidden="true" />{{ folder.name }}</span>
      <BBadge variant="secondary">{{ folder.upload_count }}</BBadge>
    </a>
    <ul v-if="(childrenByParent.get(folder.id) ?? []).length" class="list-unstyled mb-0">
      <FolderTreeNode
        v-for="child in childrenByParent.get(folder.id)"
        :key="child.id"
        :folder="child"
        :depth="depth + 1"
        :children-by-parent="childrenByParent"
        :selected-id="selectedId"
        @select="(id) => emit('select', id)"
      />
    </ul>
  </li>
</template>
