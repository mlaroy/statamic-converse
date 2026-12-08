<script setup lang="ts">
// From Converse's Vue starter, restyled with Statamic's CP UI components.
import type { ChatComposerBindings } from '@laravel/converse-vue';
import { Button } from '@statamic/cms/ui';
import { useTemplateRef } from 'vue';

const props = defineProps<{
    composer: ChatComposerBindings;
    streaming: boolean;
}>();

const emit = defineEmits<{
    cancel: [];
}>();

const textarea = useTemplateRef('textarea');
const fileInput = useTemplateRef('fileInput');

function submitOnEnter(event: KeyboardEvent): void {
    if (event.shiftKey || event.isComposing) {
        return;
    }

    event.preventDefault();
    props.composer.submit();
}

function attachPicked(event: Event): void {
    const input = event.target as HTMLInputElement;

    props.composer.addFiles(Array.from(input.files ?? []));

    input.value = '';
    textarea.value?.focus();
}

function attachPasted(event: ClipboardEvent): void {
    const files = Array.from(event.clipboardData?.files ?? []);

    // A copied file also carries its name as text.
    if (files.length > 0) {
        event.preventDefault();
        props.composer.addFiles(files);
    }
}
</script>

<template>
    <form @submit.prevent="composer.submit()">
        <ul v-if="composer.rejectedFiles.length" class="mb-2 space-y-1 px-1 text-xs text-red-600 dark:text-red-400">
            <li v-for="({ file, reason }, index) in composer.rejectedFiles" :key="`${file.name}-${index}`">
                {{ file.name }}: {{ reason }}
            </li>
        </ul>

        <div
            class="rounded-xl border border-gray-300 bg-white shadow-ui-sm focus-within:border-gray-400 dark:border-gray-700 dark:bg-gray-900 dark:focus-within:border-gray-600"
        >
            <ul v-if="composer.files.length" class="flex flex-wrap gap-2 px-3 pt-3">
                <li
                    v-for="(file, index) in composer.files"
                    :key="`${file.name}-${index}`"
                    class="flex items-center gap-1 rounded-md border border-gray-200 bg-gray-50 py-0.5 pr-0.5 pl-2.5 text-xs dark:border-gray-700 dark:bg-gray-800"
                >
                    <span class="max-w-48 truncate">{{ file.name }}</span>
                    <Button variant="ghost" size="xs" icon="x" icon-only :aria-label="`Remove ${file.name}`" @click="composer.removeFile(file)" />
                </li>
            </ul>

            <div class="flex items-end gap-2 p-1.5">
                <!-- Statamic's icon set has no paperclip, so this keeps the starter's icon on a ghost-style button. -->
                <button
                    type="button"
                    aria-label="Attach files"
                    title="Attach files"
                    class="flex size-9 shrink-0 cursor-pointer items-center justify-center rounded-lg text-gray-500 outline-none hover:bg-gray-100 hover:text-gray-900 focus-visible:ring-2 focus-visible:ring-primary dark:text-gray-400 dark:hover:bg-gray-800 dark:hover:text-gray-100"
                    @click="fileInput?.click()"
                >
                    <svg
                        xmlns="http://www.w3.org/2000/svg"
                        viewBox="0 0 24 24"
                        fill="none"
                        stroke="currentColor"
                        stroke-width="2"
                        stroke-linecap="round"
                        stroke-linejoin="round"
                        class="size-4"
                        aria-hidden="true"
                    >
                        <path d="m16 6-8.414 8.586a2 2 0 0 0 2.829 2.829l8.414-8.586a4 4 0 1 0-5.657-5.657l-8.379 8.551a6 6 0 1 0 8.485 8.485l8.379-8.551" />
                    </svg>
                </button>
                <input ref="fileInput" type="file" multiple :accept="composer.accept" class="sr-only" tabindex="-1" @change="attachPicked" />

                <textarea
                    ref="textarea"
                    v-model="composer.draft"
                    rows="1"
                    aria-label="Message"
                    placeholder="Ask the assistant…"
                    class="[field-sizing:content] max-h-40 min-h-9 min-w-0 flex-1 resize-none bg-transparent py-1.5 text-sm text-gray-900 outline-none placeholder:text-gray-400 dark:text-gray-100 dark:placeholder:text-gray-500"
                    @keydown.enter="submitOnEnter"
                    @paste="attachPasted"
                />

                <Button v-if="streaming" icon="x-square" icon-only aria-label="Stop" title="Stop" @click="emit('cancel')" />
                <Button v-else type="submit" variant="primary" icon="arrow-up" icon-only aria-label="Send" title="Send" />
            </div>
        </div>
    </form>
</template>
