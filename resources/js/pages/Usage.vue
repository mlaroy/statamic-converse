<script setup lang="ts">
// Pro: CP > Tools > Assistant > Usage. This month's tokens and estimated
// cost per person and for the site, against the spending caps.
import { Head } from '@statamic/cms/inertia';
import { Button, Card, Description, Header, Heading } from '@statamic/cms/ui';

type Person = {
    name: string;
    input: number;
    cached: number;
    output: number;
    tokens: number;
    cost: number | null;
    calls: number;
    limit: string | null;
    percent: number | null;
};

const props = defineProps<{
    title: string;
    assistantUrl: string;
    month: string;
    resetsOn: string;
    people: Person[];
    site: { tokens: number; cost: number; limit: string | null; percent: number | null };
}>();

const number = (value: number) => value.toLocaleString();
const money = (value: number | null) => (value === null ? 'unknown' : `$${value.toFixed(2)}`);
</script>

<template>
    <Head :title="props.title" />

    <div class="mx-auto max-w-5xl space-y-6">
        <Header :title="props.title" icon="ai-chat-spark">
            <Button :href="props.assistantUrl" variant="ghost" text="Back to the assistant" />
        </Header>

        <Card class="space-y-2 p-5">
            <Heading size="lg">{{ props.month }}: {{ number(props.site.tokens) }} tokens, about {{ money(props.site.cost) }}</Heading>
            <Description>
                <span v-if="props.site.limit">The site's limit is {{ props.site.limit }} a month ({{ props.site.percent ?? 0 }}% used). </span>
                <span v-else>The site has no monthly limit. </span>
                <span>Limits reset on {{ props.resetsOn }}. Costs are estimates from the token counts and list prices, so your provider's bill may differ.</span>
            </Description>
        </Card>

        <Card class="overflow-hidden p-0">
            <table class="w-full text-sm">
                <thead class="bg-gray-50 dark:bg-gray-925">
                    <tr class="text-left text-xs font-medium tracking-wide text-gray-600 uppercase dark:text-gray-400">
                        <th scope="col" class="px-4 py-2 font-medium">Person</th>
                        <th scope="col" class="px-4 py-2 text-right font-medium">Replies</th>
                        <th scope="col" class="px-4 py-2 text-right font-medium">Input (cached)</th>
                        <th scope="col" class="px-4 py-2 text-right font-medium">Output</th>
                        <th scope="col" class="px-4 py-2 text-right font-medium">Est. cost</th>
                        <th scope="col" class="px-4 py-2 font-medium">Limit</th>
                    </tr>
                </thead>
                <tbody class="divide-y divide-gray-200 dark:divide-white/10">
                    <tr v-if="!props.people.length">
                        <td colspan="6" class="px-4 py-6 text-center text-gray-500 dark:text-gray-400">Nobody has used the assistant this month.</td>
                    </tr>
                    <tr v-for="(person, index) in props.people" :key="index">
                        <td class="px-4 py-2 text-gray-900 dark:text-gray-100">{{ person.name }}</td>
                        <td class="px-4 py-2 text-right tabular-nums">{{ number(person.calls) }}</td>
                        <td class="px-4 py-2 text-right tabular-nums">{{ number(person.input) }} ({{ number(person.cached) }})</td>
                        <td class="px-4 py-2 text-right tabular-nums">{{ number(person.output) }}</td>
                        <td class="px-4 py-2 text-right tabular-nums">{{ money(person.cost) }}</td>
                        <td class="px-4 py-2 text-gray-600 dark:text-gray-400">
                            <span v-if="person.limit">{{ person.limit }} ({{ person.percent ?? 0 }}% used)</span>
                            <span v-else>No limit</span>
                        </td>
                    </tr>
                </tbody>
            </table>
        </Card>
    </div>
</template>
