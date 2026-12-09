<script setup lang="ts">
// Pro: CP > Tools > Assistant > Change log. Every change the assistant asked
// to make, newest first. All record text goes in slots or mustaches, never
// a text prop, because Statamic renders those as HTML.
import { Head, router } from '@statamic/cms/inertia';
import { Badge, Button, Card, Description, Header, Heading, Select } from '@statamic/cms/ui';
import { reactive } from 'vue';

type Option = { value: string; label: string };

type Change = { field: string; before: string | null; after: string | null };

type EntryChange = {
    title: string;
    collection: string | null;
    site: string | null;
    editUrl: string | null;
    workingCopy: boolean;
    hidden?: boolean;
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
    everyone: boolean;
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

// "Dec 9, 2026, 11:43 AM"; just the time when it's the same day as `since`.
function when(value: string | null, since: string | null = null): string {
    if (!value) return '';

    const date = new Date(value);
    const sameDay = since && new Date(since).toDateString() === date.toDateString();

    return sameDay
        ? date.toLocaleTimeString(undefined, { hour: 'numeric', minute: '2-digit' })
        : date.toLocaleString(undefined, { month: 'short', day: 'numeric', year: 'numeric', hour: 'numeric', minute: '2-digit' });
}

function full(value: string): string {
    return new Date(value).toLocaleString(undefined, { dateStyle: 'full', timeStyle: 'long' });
}

function decision(record: ChangeRecord): string {
    return { approved: 'Approved', rejected: 'Rejected' }[record.outcome as string] ?? outcomes[record.outcome].label;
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
            <template v-if="props.everyone">Every change the assistant asked to make: who asked, where, who approved or rejected it, and what changed.</template>
            <template v-else>The changes you asked the assistant to make: where, whether they were approved, and what changed.</template>
        </Description>

        <div class="flex flex-wrap gap-2">
            <Select
                v-if="props.everyone"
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

        <Card v-for="record in props.records" :key="record.id" class="space-y-4">
            <div class="flex items-start justify-between gap-4">
                <div class="min-w-0 space-y-1">
                    <Heading size="lg" class="font-semibold">{{ record.tool }}</Heading>
                    <div class="space-y-0.5 text-xs text-gray-500 dark:text-gray-400">
                        <p>
                            Asked by {{ record.requestedBy ?? 'someone unknown' }}<template v-if="record.channel"> in {{ record.channel }}</template>
                            <template v-if="record.createdAt">
                                &middot; <time :datetime="record.createdAt" :title="full(record.createdAt)">{{ when(record.createdAt) }}</time>
                            </template>
                        </p>
                        <p v-if="record.decidedBy || record.decidedAt">
                            {{ decision(record) }}<template v-if="record.decidedBy"> by {{ record.decidedBy }}</template>
                            <template v-if="record.decidedAt">
                                &middot; <time :datetime="record.decidedAt" :title="full(record.decidedAt)">{{ when(record.decidedAt, record.createdAt) }}</time>
                            </template>
                        </p>
                    </div>
                </div>
                <Badge class="shrink-0" :color="outcomes[record.outcome].color">{{ outcomes[record.outcome].label }}</Badge>
            </div>

            <p
                v-if="record.summary"
                class="border-t border-gray-200 pt-4 text-sm whitespace-pre-line text-gray-900 dark:border-white/10 dark:text-gray-100"
            >{{ record.summary }}</p>

            <Description v-if="record.error" class="text-red-700 dark:text-red-400">{{ record.error }}</Description>

            <div v-if="record.entries.length" class="space-y-4">
                <Button
                    class="-ms-2"
                    size="sm"
                    variant="ghost"
                    :icon="open[record.id] ? 'chevron-down' : 'chevron-right'"
                    :aria-expanded="open[record.id] ? 'true' : 'false'"
                    :aria-controls="`change-${record.id}-entries`"
                    @click="open[record.id] = !open[record.id]"
                >
                    {{ record.planned ? 'Would have changed' : 'Changed' }} {{ record.entries.length }}
                    {{ record.entries.length === 1 ? 'entry' : 'entries' }}
                </Button>

                <div
                    v-if="open[record.id]"
                    :id="`change-${record.id}-entries`"
                    class="ms-1 space-y-6 border-s border-gray-200 py-1 ps-4 dark:border-white/10"
                >
                    <section v-for="(entry, index) in record.entries" :key="index" class="space-y-3">
                        <h3 class="text-sm font-medium text-gray-900 dark:text-gray-100">
                            <a
                                v-if="entry.editUrl"
                                :href="entry.editUrl"
                                class="underline decoration-gray-300 underline-offset-2 hover:decoration-current dark:decoration-gray-600"
                            >{{ entry.title }}</a>
                            <span v-else>{{ entry.title }}</span>
                            <span v-if="where(entry)" class="ms-1 text-xs font-normal text-gray-500 dark:text-gray-400">{{ where(entry) }}</span>
                            <span v-if="entry.workingCopy" class="ms-1 text-xs font-normal text-gray-500 dark:text-gray-400">(saved as a working copy)</span>
                        </h3>

                        <p v-if="entry.hidden" class="text-sm text-gray-500 dark:text-gray-400">
                            You don't have permission to view this, so what changed is hidden.
                        </p>

                        <div v-else class="overflow-hidden rounded-lg border border-gray-200 dark:border-white/10">
                            <table class="w-full table-fixed text-sm">
                                <thead class="bg-gray-50 dark:bg-gray-925">
                                    <tr class="text-left text-xs font-medium tracking-wide text-gray-600 uppercase dark:text-gray-400">
                                        <th scope="col" class="w-1/5 px-3 py-2 font-medium">Field</th>
                                        <th scope="col" class="w-2/5 px-3 py-2 font-medium">Before</th>
                                        <th scope="col" class="w-2/5 px-3 py-2 font-medium">{{ record.planned ? 'Would have been' : 'After' }}</th>
                                    </tr>
                                </thead>
                                <tbody class="divide-y divide-gray-200 dark:divide-white/10">
                                    <tr v-for="change in entry.changes" :key="change.field">
                                        <td class="px-3 py-2 align-top font-mono text-xs text-gray-600 dark:text-gray-400">{{ change.field }}</td>
                                        <td class="px-3 py-2 align-top break-words whitespace-pre-wrap text-gray-500 dark:text-gray-400">{{ change.before ?? '(none)' }}</td>
                                        <td
                                            class="px-3 py-2 align-top break-words whitespace-pre-wrap"
                                            :class="record.planned
                                                ? 'text-gray-900 dark:text-gray-100'
                                                : 'font-medium text-gray-900 not-dark:bg-green-50 dark:bg-green-400/10 dark:text-gray-100'"
                                        >{{ change.after ?? '(removed)' }}</td>
                                    </tr>
                                </tbody>
                            </table>
                        </div>
                    </section>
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
