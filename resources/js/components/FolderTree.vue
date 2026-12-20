<script setup lang="ts">
import { House } from '@lucide/vue';
import { computed } from 'vue';
import type { UploadFolder } from '../lib/types';
import { childrenByParent, subtreeTotals } from '../lib/folders';
import { t } from '../lib/i18n';
import FolderTreeNode from './FolderTreeNode.vue';

const props = defineProps<{ folders: UploadFolder[]; selectedId: string | null }>();
const emit = defineEmits<{ select: [id: string | null] }>();

const children = computed(() => childrenByParent(props.folders));
const roots = computed(() => children.value.get(null) ?? []);
const totals = computed(() => subtreeTotals(props.folders));
</script>

<template>
  <div class="folder-tree">
    <ul class="list-group list-unstyled mb-0">
      <li>
        <a
          href="/uploads"
          class="list-group-item list-group-item-action"
          :class="{ active: selectedId === null }"
          @click.prevent="emit('select', null)"
        >
          <House :size="16" class="me-1" aria-hidden="true" />{{ t('folder-root') }}
        </a>
      </li>
      <FolderTreeNode
        v-for="folder in roots"
        :key="folder.id"
        :folder="folder"
        :depth="0"
        :children-by-parent="children"
        :totals="totals"
        :selected-id="selectedId"
        @select="(id) => emit('select', id)"
      />
    </ul>
    <p v-if="folders.length === 0" class="text-body-secondary small mt-2 mb-0">{{ t('folder-empty') }}</p>
  </div>
</template>
