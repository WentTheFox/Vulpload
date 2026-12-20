<script setup lang="ts">
import { Folder } from '@lucide/vue';
import { BBadge } from 'bootstrap-vue-next/components';
import type { UploadFolder } from '../lib/types';

import type { FolderTotals } from '../lib/folders';
import { formatBytes } from '../lib/format';

defineProps<{
  folder: UploadFolder;
  depth: number;
  childrenByParent: Map<string | null, UploadFolder[]>;
  totals: Map<string, FolderTotals>;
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
      <span class="d-flex align-items-center gap-1">
        <BBadge variant="secondary">{{ totals.get(folder.id)?.count ?? folder.upload_count }}</BBadge>
        <BBadge variant="light">{{ formatBytes(totals.get(folder.id)?.bytes ?? folder.upload_bytes) }}</BBadge>
      </span>
    </a>
    <ul v-if="(childrenByParent.get(folder.id) ?? []).length" class="list-unstyled mb-0">
      <FolderTreeNode
        v-for="child in childrenByParent.get(folder.id)"
        :key="child.id"
        :folder="child"
        :depth="depth + 1"
        :children-by-parent="childrenByParent"
        :totals="totals"
        :selected-id="selectedId"
        @select="(id) => emit('select', id)"
      />
    </ul>
  </li>
</template>
