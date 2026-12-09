<script setup lang="ts">
// A compact line where an answered approval card was: "Approved: Publish 1
// entry on the live website". Who and when are on hover.
import { Icon } from '@statamic/cms/ui';
import { computed } from 'vue';

const props = defineProps<{
    approved: boolean;
    reason: string;
    at: string | null;
}>();

const when = computed(() =>
    props.at
        ? new Date(props.at).toLocaleString(undefined, { month: 'short', day: 'numeric', hour: 'numeric', minute: '2-digit' })
        : null,
);

const title = computed(() => `${props.approved ? 'Approved' : 'Rejected'} by you${when.value ? `, ${when.value}` : ''}`);
</script>

<template>
    <div
        class="flex max-w-full items-start gap-2 rounded-lg border px-3 py-2 text-xs"
        :class="
            approved
                ? 'border-green-600/25 text-gray-700 not-dark:bg-green-50 dark:border-green-400/20 dark:bg-green-400/10 dark:text-gray-200'
                : 'border-gray-300 text-gray-600 not-dark:bg-gray-50 dark:border-white/10 dark:bg-white/5 dark:text-gray-300'
        "
        :title="title"
    >
        <Icon :name="approved ? 'checkmark' : 'x'" class="mt-px size-3.5 shrink-0" :class="approved ? 'text-green-700 dark:text-green-400' : 'text-gray-500 dark:text-gray-400'" />
        <span class="min-w-0">
            <span class="font-medium">{{ approved ? 'Approved' : 'Rejected' }}:</span>
            {{ reason }}
        </span>
    </div>
</template>
