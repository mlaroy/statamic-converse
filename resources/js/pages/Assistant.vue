<script setup lang="ts">
// CP > Tools > Assistant: the site's Converse bot over the add-on's web
// connection. Based on Converse's Vue starter page (MIT), laid out with
// Statamic's CP UI components so it matches the rest of the control panel.
import { Chat, type ChatPayload } from '@laravel/converse-vue';
import { Head } from '@statamic/cms/inertia';
import { Alert, Button, Description, Header, Heading } from '@statamic/cms/ui';
import { provide, reactive } from 'vue';
import ChatComposer from '../components/converse/ChatComposer.vue';
import ChatMessage from '../components/converse/ChatMessage.vue';
import FileDropZone from '../components/converse/FileDropZone.vue';

const props = defineProps<{
    chat: ChatPayload | null;
    problem: string | null;
    title: string;
    newChatUrl: string;
    accountsUrl: string;
    changesUrl?: string | null;
    usageUrl?: string | null;
    usageLine?: string | null;
    diagnoseUrl: string;
    cardArguments?: { mode: 'none' | 'readable' | 'raw'; tools: string[]; url: string };
    resolvedApprovals?: Record<string, { reason: string; at: string | null }>;
}>();

provide('converseDiagnoseUrl', props.diagnoseUrl);
provide('converseCardArguments', props.cardArguments ?? { mode: 'raw', tools: [], url: '' });

// Answered approvals: from the server (so they survive a reload) and from
// cards shown in this visit.
provide('converseResolvedApprovals', reactive({ ...(props.resolvedApprovals ?? {}) }));
</script>

<template>
    <Head :title="props.title" />

    <div v-if="!props.chat" class="mx-auto max-w-3xl space-y-4">
        <Header :title="props.title" icon="ai-chat-spark">
            <Button v-if="props.changesUrl" :href="props.changesUrl" variant="ghost" text="Change log" />
            <Button :href="props.accountsUrl" variant="ghost" text="Linked accounts" />
        </Header>
        <!-- Alert's text prop is rendered as HTML; the slot keeps the message plain text. -->
        <Alert variant="warning">
            <Description>{{ props.problem ?? 'The assistant is not available.' }}</Description>
        </Alert>
    </div>

    <Chat
        v-else
        :chat="props.chat"
        v-slot="{ messages, queued, streaming, error, can, approve, reject, decisions, cancel, retry, clearError, composer, waitingSeconds, errorCode }"
    >
        <FileDropZone :composer class="flex h-[calc(100vh-8rem)] min-h-[28rem] flex-col">
            <Header :title="props.title" icon="ai-chat-spark">
                <Button v-if="props.changesUrl" :href="props.changesUrl" variant="ghost" text="Change log" />
                <Button v-if="props.usageUrl" :href="props.usageUrl" variant="ghost" text="Usage" />
                <Button :href="props.accountsUrl" variant="ghost" text="Linked accounts" />
                <Button v-if="messages.length" :href="props.newChatUrl" icon="plus" text="New chat" />
            </Header>

            <div :ref="composer.container" role="log" class="min-h-0 flex-1 overflow-y-auto">
                <div class="mx-auto flex min-h-full w-full max-w-3xl flex-col gap-6 pt-2 pb-6">
                    <div v-if="!messages.length" class="my-auto flex flex-col items-center gap-1 text-center">
                        <Heading size="lg" text="How can I help?" />
                        <Description text="Ask about the site's content. Changes always need your approval and use your own permissions." />
                        <p v-if="props.usageLine" class="mt-2 text-xs text-gray-500 dark:text-gray-400">{{ props.usageLine }}</p>
                    </div>

                    <div class="flex flex-col gap-6">
                        <ChatMessage
                            v-for="(message, index) in messages"
                            :key="message.key"
                            :message
                            :is-queued="queued.some(({ id }) => id === message.id)"
                            :can-approve="can.approve"
                            :decisions
                            :streaming
                            :can-retry="can.retry && waitingSeconds === null && index === messages.length - 1"
                            @approve="approve"
                            @reject="reject"
                            @retry="retry()"
                        />
                    </div>

                    <div :style="composer.spacerStyle" />
                </div>
            </div>

            <footer class="mx-auto w-full max-w-3xl shrink-0 space-y-2 pb-2">
                <Alert v-if="error && errorCode !== 'rate_limited' && !messages[messages.length - 1]?.error" variant="error">
                    <div class="flex items-center justify-between gap-3">
                        <span>{{ error }}</span>
                        <Button variant="ghost" size="xs" text="Dismiss" @click="clearError()" />
                    </div>
                </Alert>
                <Alert v-if="waitingSeconds !== null" variant="warning">
                    <Description>Too many messages. Sending again in {{ waitingSeconds }}s.</Description>
                </Alert>
                <ChatComposer :composer :streaming @cancel="cancel()" />
            </footer>
        </FileDropZone>
    </Chat>
</template>
