<script setup lang="ts">
// CP > Tools > Assistant > Linked accounts: the chat accounts that act as
// the signed-in user, with a way to unlink each one.
import { Head, router } from '@statamic/cms/inertia';
import { Button, Card, Description, Header, Heading } from '@statamic/cms/ui';

type Account = {
    id: number;
    platform: string;
    connection: string;
    name: string | null;
    username: string | null;
    externalId: string;
    linkedAt: string | null;
    unlinkUrl: string;
};

const props = defineProps<{
    title: string;
    assistantUrl: string;
    accounts: Account[];
}>();

function unlink(account: Account): void {
    if (confirm(`Unlink this ${account.platform} account? It will stop acting as you.`)) {
        router.delete(account.unlinkUrl, { preserveScroll: true });
    }
}

function date(value: string | null): string {
    return value ? new Date(value).toLocaleDateString() : '';
}
</script>

<template>
    <Head :title="props.title" />

    <div class="mx-auto max-w-3xl space-y-4">
        <Header :title="props.title" icon="ai-chat-spark">
            <Button :href="props.assistantUrl" icon="arrow-left" text="Assistant" />
        </Header>

        <Description>
            These chat accounts act as you when you talk to the assistant there. Unlink any you don't recognise.
        </Description>

        <Card v-if="!props.accounts.length">
            <Description>No chat accounts are linked to you.</Description>
        </Card>

        <Card v-for="account in props.accounts" :key="account.id" class="flex items-start justify-between gap-4">
            <div class="min-w-0 space-y-1">
                <Heading>{{ account.platform }}<template v-if="account.connection.toLowerCase() !== account.platform.toLowerCase()"> ({{ account.connection }})</template></Heading>
                <dl class="grid grid-cols-[auto_1fr] gap-x-3 gap-y-0.5 text-sm text-gray-600 dark:text-gray-400">
                    <template v-if="account.name">
                        <dt>Name</dt>
                        <dd class="break-all">{{ account.name }}</dd>
                    </template>
                    <template v-if="account.username">
                        <dt>Username</dt>
                        <dd class="break-all">@{{ account.username }}</dd>
                    </template>
                    <dt>Account id</dt>
                    <dd class="break-all font-mono">{{ account.externalId }}</dd>
                    <template v-if="account.linkedAt">
                        <dt>Linked</dt>
                        <dd>{{ date(account.linkedAt) }}</dd>
                    </template>
                </dl>
            </div>
            <Button size="sm" icon="x" text="Unlink" @click="unlink(account)" />
        </Card>
    </div>
</template>
