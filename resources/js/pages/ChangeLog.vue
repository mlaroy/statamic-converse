<script setup lang="ts">
// Pro: CP > Tools > Assistant > Change log. Every change the assistant asked
// to make, newest first. All record text goes in slots or mustaches, never
// a text prop, because Statamic renders those as HTML.
import { Head, router } from '@statamic/cms/inertia';
import { Badge, Button, Card, Description, Header, Heading, Select } from '@statamic/cms/ui';

type Option = { value: string; label: string };

type Change = { field: string; before: string | null; after: string | null };

type EntryChange = {
    title: string;
    collection: string | null;
    site: string | null;
    editUrl: string | null;
    workingCopy: boolean;
    changes: Change[];
};

type ChangeRecord = {
    id: number;
    tool: string;
    channel: string | null;
    outcome: 'approved' | 'rejected' | 'pending' | 'unanswered';
    requestedBy: string | null;
    decidedBy: string | null;
    summary: string | null;
    error: string | null;
    planned: boolean;
    entries: EntryChange[];
    createdAt: string | null;
    decidedAt: string | null;
};

type Filters = { user: string | null; channel: string | null; outcome: string | null };

const props = defineProps<{
    title: string;
    assistantUrl: string;
    indexUrl: string;
    filters: Filters;
    userOptions: Option[];
    channelOptions: Option[];
    outcomeOptions: Option[];
    records: ChangeRecord[];
    previousUrl: string | null;
    nextUrl: string | null;
}>();

const outcomes: Record<ChangeRecord['outcome'], { label: string; color: string }> = {
    approved: { label: 'Approved', color: 'green' },
    rejected: { label: 'Rejected', color: 'red' },
    pending: { label: 'Waiting for an answer', color: 'amber' },
    unanswered: { label: 'Not answered', color: 'default' },
};

function filter(key: keyof Filters, value: string | null): void {
    const query = { ...props.filters, [key]: value || null };

    router.get(
        props.indexUrl,
        Object.fromEntries(Object.entries(query).filter(([, v]) => v)),
        { preserveScroll: true, preserveState: true, replace: true },
    );
}

function when(value: string | null): string {
    return value ? new Date(value).toLocaleString() : '';
}

function where(entry: EntryChange): string {
    return [entry.collection, entry.site].filter(Boolean).join(', ');
}
</script>

<template>
    <Head :title="props.title" />

    <div class="mx-auto max-w-4xl space-y-4">
        <Header :title="props.title" icon="ai-chat-spark">
            <Button :href="props.assistantUrl" icon="arrow-left" text="Assistant" />
        </Header>

        <Description>
            Every change the assistant asked to make: who asked, where, who approved or rejected it, and what changed.
        </Description>

        <div class="flex flex-wrap gap-2">
            <Select
                class="w-56"
                clearable
                placeholder="Anyone"
                :options="props.userOptions"
                :model-value="props.filters.user"
                @update:model-value="filter('user', $event)"
            />
            <Select
                class="w-48"
                clearable
                placeholder="Any channel"
                :options="props.channelOptions"
                :model-value="props.filters.channel"
                @update:model-value="filter('channel', $event)"
            />
            <Select
                class="w-56"
                clearable
                placeholder="Any outcome"
                :options="props.outcomeOptions"
                :model-value="props.filters.outcome"
                @update:model-value="filter('outcome', $event)"
            />
        </div>

        <Card v-if="!props.records.length">
            <Description>No changes match.</Description>
        </Card>

        <Card v-for="record in props.records" :key="record.id" class="space-y-3">
            <div class="flex flex-wrap items-start justify-between gap-2">
                <div class="min-w-0 space-y-1">
                    <Heading>{{ record.tool }}</Heading>
                    <div class="text-sm text-gray-600 dark:text-gray-400">
                        <span>Asked by {{ record.requestedBy ?? 'someone unknown' }}</span>
                        <span v-if="record.channel"> in {{ record.channel }}</span>
                        <span v-if="record.createdAt">, {{ when(record.createdAt) }}</span>
                    </div>
                    <div v-if="record.decidedBy || record.decidedAt" class="text-sm text-gray-600 dark:text-gray-400">
                        <span>{{ outcomes[record.outcome].label }}</span>
                        <span v-if="record.decidedBy"> by {{ record.decidedBy }}</span>
                        <span v-if="record.decidedAt">, {{ when(record.decidedAt) }}</span>
                    </div>
                </div>
                <Badge :color="outcomes[record.outcome].color">{{ outcomes[record.outcome].label }}</Badge>
            </div>

            <Description v-if="record.summary" class="whitespace-pre-line">{{ record.summary }}</Description>

            <Description v-if="record.error" class="text-red-700 dark:text-red-400">{{ record.error }}</Description>

            <details v-if="record.entries.length" class="text-sm">
                <summary class="cursor-pointer select-none text-gray-600 dark:text-gray-400">
                    {{ record.planned ? 'Would have changed' : 'Changed' }} {{ record.entries.length }}
                    {{ record.entries.length === 1 ? 'entry' : 'entries' }}
                </summary>
                <div class="mt-2 space-y-3">
                    <div v-for="(entry, index) in record.entries" :key="index" class="space-y-1">
                        <div class="font-medium">
                            <a v-if="entry.editUrl" :href="entry.editUrl" class="underline">{{ entry.title }}</a>
                            <span v-else>{{ entry.title }}</span>
                            <span v-if="where(entry)" class="text-gray-500"> [{{ where(entry) }}]</span>
                            <span v-if="entry.workingCopy" class="text-gray-500"> (saved as a working copy)</span>
                        </div>
                        <dl class="grid grid-cols-[auto_1fr_1fr] gap-x-3 gap-y-0.5">
                            <template v-for="change in entry.changes" :key="change.field">
                                <dt class="font-mono text-gray-600 dark:text-gray-400">{{ change.field }}</dt>
                                <dd class="break-all whitespace-pre-wrap text-gray-500 line-through">{{ change.before ?? '(none)' }}</dd>
                                <dd class="break-all whitespace-pre-wrap">{{ change.after ?? '(removed)' }}</dd>
                            </template>
                        </dl>
                    </div>
                </div>
            </details>
        </Card>

        <div v-if="props.previousUrl || props.nextUrl" class="flex justify-between">
            <Button v-if="props.previousUrl" :href="props.previousUrl" icon="arrow-left" text="Newer" />
            <span v-else />
            <Button v-if="props.nextUrl" :href="props.nextUrl" icon-append="arrow-right" text="Older" />
        </div>
    </div>
</template>
