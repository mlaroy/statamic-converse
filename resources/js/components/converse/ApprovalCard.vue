<script setup lang="ts">
// From Converse's Vue starter, restyled with Statamic's CP UI components.
import {
    toolTitle,
    type ApprovalDecision,
    type PendingApproval,
} from '@laravel/converse-vue';
import { Button, Description, Heading } from '@statamic/cms/ui';

defineProps<{
    approval: PendingApproval;
    decision?: ApprovalDecision;
    disabled: boolean;
}>();

defineEmits<{ approve: []; reject: [] }>();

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

        <details v-if="Object.keys(approval.arguments).length" class="text-xs text-gray-500 dark:text-gray-400">
            <summary class="cursor-pointer select-none">Details</summary>
            <dl class="mt-2 grid grid-cols-[auto_1fr] gap-x-3 gap-y-1 font-mono">
                <template v-for="(value, name) in approval.arguments" :key="name">
                    <dt>{{ name }}</dt>
                    <dd class="break-all text-gray-900 dark:text-gray-100">{{ display(value) }}</dd>
                </template>
            </dl>
        </details>

        <Description v-if="decision">{{ decision.action === 'approve' ? 'Approved' : 'Rejected' }}. Waiting for the other answers.</Description>

        <div v-else class="flex gap-2">
            <Button variant="primary" size="sm" icon="checkmark" text="Approve" :disabled @click="$emit('approve')" />
            <Button size="sm" icon="x" text="Reject" :disabled @click="$emit('reject')" />
        </div>
    </div>
</template>
