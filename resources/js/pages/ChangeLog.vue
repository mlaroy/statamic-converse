<script setup lang="ts">
// Pro: CP > Tools > Assistant > Change log. Every change the assistant asked
// to make, newest first. All record text goes in slots or mustaches, never
// a text prop, because Statamic renders those as HTML.
import { Head, router } from '@statamic/cms/inertia';
import {
    Badge,
    Button,
    Card,
    Description,
    Header,
    Heading,
    Select,
    Table,
    TableCell,
    TableColumn,
    TableColumns,
    TableRow,
    TableRows,
} from '@statamic/cms/ui';
import { reactive } from 'vue';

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

// Which records have their entry changes shown.
const open = reactive<Record<number, boolean>>({});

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

            <div v-if="record.entries.length" class="space-y-3">
                <Button
                    size="sm"
                    variant="ghost"
                    inset
                    :icon="open[record.id] ? 'chevron-down' : 'chevron-right'"
                    :aria-expanded="open[record.id] ? 'true' : 'false'"
                    :aria-controls="`change-${record.id}-entries`"
                    @click="open[record.id] = !open[record.id]"
                >
                    {{ record.planned ? 'Would have changed' : 'Changed' }} {{ record.entries.length }}
                    {{ record.entries.length === 1 ? 'entry' : 'entries' }}
                </Button>

                <div v-if="open[record.id]" :id="`change-${record.id}-entries`" class="space-y-4">
                    <div v-for="(entry, index) in record.entries" :key="index" class="space-y-1">
                        <div class="text-sm font-medium text-gray-900 dark:text-gray-100">
                            <a v-if="entry.editUrl" :href="entry.editUrl" class="underline decoration-gray-300 underline-offset-2 hover:decoration-current dark:decoration-gray-600">{{ entry.title }}</a>
                            <span v-else>{{ entry.title }}</span>
                            <span v-if="where(entry)" class="font-normal text-gray-500 dark:text-gray-400"> [{{ where(entry) }}]</span>
                            <span v-if="entry.workingCopy" class="font-normal text-gray-500 dark:text-gray-400"> (saved as a working copy)</span>
                        </div>
                        <Table class="table-fixed">
                            <TableColumns>
                                <TableColumn class="w-1/5">Field</TableColumn>
                                <TableColumn class="w-2/5">Before</TableColumn>
                                <TableColumn class="w-2/5">After</TableColumn>
                            </TableColumns>
                            <TableRows>
                                <TableRow v-for="change in entry.changes" :key="change.field">
                                    <TableCell class="align-top font-mono text-xs text-gray-600 dark:text-gray-400">{{ change.field }}</TableCell>
                                    <TableCell class="align-top break-words whitespace-pre-wrap text-gray-500 dark:text-gray-400">{{ change.before ?? '(none)' }}</TableCell>
                                    <TableCell class="align-top break-words whitespace-pre-wrap text-gray-900 dark:text-gray-100">{{ change.after ?? '(removed)' }}</TableCell>
                                </TableRow>
                            </TableRows>
                        </Table>
                    </div>
                </div>
            </div>
        </Card>

        <div v-if="props.previousUrl || props.nextUrl" class="flex justify-between">
            <Button v-if="props.previousUrl" :href="props.previousUrl" icon="arrow-left" text="Newer" />
            <span v-else />
            <Button v-if="props.nextUrl" :href="props.nextUrl" icon-append="arrow-right" text="Older" />
        </div>
    </div>
</template>
