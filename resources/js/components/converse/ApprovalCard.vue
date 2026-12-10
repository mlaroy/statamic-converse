<script setup lang="ts">
// From Converse's Vue starter, restyled with Statamic's CP UI components.
import {
    toolTitle,
    type ApprovalDecision,
    type PendingApproval,
} from '@laravel/converse-vue';
import { Button, Description, Heading } from '@statamic/cms/ui';
import { computed, inject, ref, useId } from 'vue';

const props = defineProps<{
    approval: PendingApproval;
    decision?: ApprovalDecision;
    disabled: boolean;
}>();

defineEmits<{ approve: []; reject: [] }>();

const detailsOpen = ref(false);
const detailsId = useId();

// statamic-converse.card_arguments: for the add-on's own tools the reason
// already says what changes, so "none" hides Details and "readable" shows a
// short version (entries by title) fetched from the server. Other tools,
// and "raw", show the arguments as sent.
const settings = inject<{ mode: string; tools: string[]; url: string }>('converseCardArguments', { mode: 'raw', tools: [], url: '' });
const own = computed(() => settings.mode !== 'raw' && settings.tools.includes(props.approval.tool));
const readable = ref<Record<string, unknown> | null>(null);
const shown = computed<Record<string, unknown>>(() => (own.value ? (readable.value ?? {}) : props.approval.arguments));
const hasDetails = computed(() => (own.value ? settings.mode === 'readable' : Object.keys(props.approval.arguments).length > 0));

async function toggle() {
    detailsOpen.value = !detailsOpen.value;

    if (detailsOpen.value && own.value && readable.value === null && settings.url) {
        const query = new URLSearchParams({ tool: props.approval.tool, arguments: JSON.stringify(props.approval.arguments) });
        const response = await fetch(`${settings.url}?${query}`, { credentials: 'same-origin', headers: { Accept: 'application/json' } });
        readable.value = response.ok ? ((await response.json()).arguments ?? {}) : {};
    }
}

function display(value: unknown): string {
    return typeof value === 'string' ? value : JSON.stringify(value);
}
</script>

<template>
    <div class="space-y-3">
        <div class="space-y-1">
            <Heading>{{ toolTitle(approval.tool) }} needs approval</Heading>
            <!-- Statamic's Description renders its text prop as HTML, so the reason (entry titles, tool arguments) goes in the slot as plain text. -->
            <Description v-if="approval.reason" class="whitespace-pre-line">{{ approval.reason }}</Description>
        </div>

        <div v-if="hasDetails" class="space-y-2 text-xs">
            <Button
                class="-ms-2"
                size="xs"
                variant="ghost"
                :icon="detailsOpen ? 'chevron-down' : 'chevron-right'"
                :aria-expanded="detailsOpen ? 'true' : 'false'"
                :aria-controls="detailsId"
                @click="toggle"
            >
                Details
            </Button>
            <dl
                v-if="detailsOpen"
                :id="detailsId"
                class="ms-1 grid grid-cols-[auto_1fr] gap-x-3 gap-y-1 border-s border-gray-200 ps-3 font-mono text-gray-500 dark:border-white/10 dark:text-gray-400"
            >
                <template v-for="(value, name) in shown" :key="name">
                    <dt>{{ name }}</dt>
                    <dd class="break-all text-gray-900 dark:text-gray-100">{{ display(value) }}</dd>
                </template>
            </dl>
        </div>

        <Description v-if="decision">{{ decision.action === 'approve' ? 'Approved' : 'Rejected' }}. Waiting for the other answers.</Description>

        <div v-else class="flex gap-2">
            <Button variant="primary" size="sm" icon="checkmark" text="Approve" :disabled @click="$emit('approve')" />
            <Button size="sm" icon="x" text="Reject" :disabled @click="$emit('reject')" />
        </div>
    </div>
</template>
