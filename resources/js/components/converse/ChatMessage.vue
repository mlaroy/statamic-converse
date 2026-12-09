<script setup lang="ts">
// From Converse's Vue starter, restyled with Statamic's CP UI components and theme colours.
import {
    foldToolCalls,
    isAwaitingNextPart,
    promptAttribute,
    type ApprovalDecision,
    type ChatMessage,
} from '@laravel/converse-vue';
import { computed, inject, ref, watch } from 'vue';
import { Button, Card, Description } from '@statamic/cms/ui';
import ApprovalCard from './ApprovalCard.vue';
import MessagePart from './MessagePart.vue';
import ResolvedApproval from './ResolvedApproval.vue';

const props = defineProps<{
    message: ChatMessage;
    isQueued: boolean;
    canApprove: boolean;
    decisions: Record<string, ApprovalDecision>;
    streaming: boolean;
    canRetry: boolean;
}>();

defineEmits<{ approve: [id: string]; reject: [id: string]; retry: [] }>();

const groups = computed(() => foldToolCalls(props.message.parts));

// Keep each card's text once it's answered, so the transcript still shows it.
type Resolved = { reason: string; at: string | null };
const resolvedApprovals = inject<Record<string, Resolved>>('converseResolvedApprovals', {});

watch(
    () => props.message.approvals,
    (approvals) => {
        for (const approval of approvals) {
            if (approval.reason && !resolvedApprovals[approval.id]) {
                resolvedApprovals[approval.id] = { reason: approval.reason.split('\n')[0].replace(/:$/, ''), at: null };
            }
        }
    },
    { immediate: true },
);

// Answered during this visit: note when (a reload gets it from the server).
watch(
    () => props.message.parts.map((part) => (part.type === 'dynamic-tool' ? `${part.toolCallId}:${part.state}` : '')).join('|'),
    () => {
        for (const part of props.message.parts) {
            if (part.type === 'dynamic-tool' && part.state !== 'awaiting_approval' && resolvedApprovals[part.toolCallId] && !resolvedApprovals[part.toolCallId].at) {
                resolvedApprovals[part.toolCallId].at = new Date().toISOString();
            }
        }
    },
    { immediate: true },
);

// The answered approvals among a group's tool calls, shown right after its chip.
function answeredIn(parts: ChatMessage['parts']) {
    return parts
        .filter((part) => part.type === 'dynamic-tool' && part.state !== 'awaiting_approval' && resolvedApprovals[part.toolCallId])
        .filter((part) => !props.message.approvals.some((approval) => approval.id === (part as { toolCallId: string }).toolCallId))
        .map((part) => {
            const tool = part as { toolCallId: string; state: string };
            const resolved = resolvedApprovals[tool.toolCallId];
            const decision = props.decisions[tool.toolCallId]?.action;

            return {
                id: tool.toolCallId,
                approved: decision ? decision === 'approve' : tool.state !== 'denied',
                reason: resolved.reason,
                at: resolved.at,
            };
        });
}

// Converse only reports "An error occurred."; ask the add-on what actually went wrong.
const diagnoseUrl = inject<string | null>('converseDiagnoseUrl', null);
const explained = ref<string | null>(null);

watch(
    () => props.message.error,
    async (error) => {
        explained.value = null;
        if (!error || !diagnoseUrl) return;
        try {
            const response = await fetch(diagnoseUrl, { headers: { Accept: 'application/json' }, credentials: 'same-origin' });
            if (response.ok) explained.value = (await response.json()).message ?? null;
        } catch {
            // Keep Converse's own message.
        }
    },
    { immediate: true },
);
</script>

<template>
    <article v-if="message.role === 'user'" class="flex justify-end">
        <div
            v-bind="{ [promptAttribute]: '' }"
            class="flex max-w-[85%] flex-col items-end gap-1"
        >
            <div
                class="flex flex-col items-end gap-2"
                :class="{ 'opacity-60': isQueued }"
            >
                <template v-for="(part, index) in message.parts" :key="index">
                    <div
                        v-if="part.type === 'text'"
                        class="rounded-2xl bg-gray-100 px-4 py-2.5 text-sm break-words whitespace-pre-wrap text-gray-900 dark:bg-gray-800 dark:text-gray-100"
                    >
                        {{ part.text }}
                    </div>
                    <MessagePart
                        v-else
                        :part
                        :calls="[part]"
                        :streaming="false"
                    />
                </template>
            </div>
            <Description v-if="isQueued" class="px-1 text-xs" text="Queued" />
            <Button v-if="canRetry" variant="ghost" size="xs" icon="sync" text="Retry" @click="$emit('retry')" />
        </div>
    </article>

    <article v-else class="flex min-w-0 flex-col gap-3 text-sm">
        <template v-for="(group, index) in groups" :key="index">
            <MessagePart
                :part="group.part"
                :calls="group.parts"
                :streaming="
                    message.status === 'streaming' && index === groups.length - 1
                "
            />
            <!-- Where the approval card was: after its tool call, before the reply that follows. -->
            <ResolvedApproval
                v-for="item in answeredIn(group.parts)"
                :key="item.id"
                :approved="item.approved"
                :reason="item.reason"
                :at="item.at"
            />
        </template>

        <div v-if="message.citations.length" class="flex flex-wrap gap-1.5">
            <a
                v-for="(citation, index) in message.citations"
                :key="citation.url"
                :href="citation.url"
                :title="citation.title ?? citation.url"
                target="_blank"
                rel="noreferrer"
                class="inline-flex max-w-56 items-center gap-1.5 rounded-full border border-gray-200 px-2.5 py-1 text-xs text-gray-600 hover:bg-gray-50 hover:text-gray-900 dark:border-gray-700 dark:text-gray-400 dark:hover:bg-gray-800 dark:hover:text-gray-100"
            >
                <span class="text-gray-400">{{ index + 1 }}</span>
                <span class="truncate">{{ citation.host }}</span>
            </a>
        </div>

        <Description v-if="isAwaitingNextPart(message)" class="motion-safe:animate-pulse" text="Thinking…" />

        <Card v-if="canApprove && message.approvals.length" class="space-y-4">
            <ApprovalCard
                v-for="approval in message.approvals"
                :key="approval.id"
                :approval
                :decision="decisions[approval.id]"
                :disabled="streaming"
                @approve="$emit('approve', approval.id)"
                @reject="$emit('reject', approval.id)"
            />
        </Card>

        <div
            v-if="message.error || message.status === 'cancelled' || canRetry"
            class="flex items-center gap-3 text-xs text-gray-500 dark:text-gray-400"
        >
            <span v-if="message.error" class="text-red-600 dark:text-red-400">
                {{ explained ?? message.error }}
            </span>
            <span v-else-if="message.status === 'cancelled'">Stopped</span>
            <Button v-if="canRetry" variant="ghost" size="xs" icon="sync" text="Retry" @click="$emit('retry')" />
        </div>
    </article>
</template>
