<script setup lang="ts">
// Wraps the chat so files dropped anywhere on it are attached the same way
// as the paperclip (composer.addFiles: same accepted types, size and count
// limits, and the same messages for files it turns away).
import type { ChatComposerBindings } from '@laravel/converse-vue';
import { onBeforeUnmount, onMounted } from 'vue';
import { useFileDrop } from '../../composables/fileDrop';

const props = defineProps<{
    composer: ChatComposerBindings;
}>();

const { dragging, listeners, cancel } = useFileDrop((files) => props.composer.addFiles(files));

function escape(event: KeyboardEvent): void {
    if (event.key === 'Escape') cancel();
}

// Dropping outside the window, or pressing Escape, never reaches our drop handler.
onMounted(() => {
    window.addEventListener('dragend', cancel);
    window.addEventListener('keydown', escape);
});

onBeforeUnmount(() => {
    window.removeEventListener('dragend', cancel);
    window.removeEventListener('keydown', escape);
});
</script>

<template>
    <!-- Light colours use not-dark: because Statamic's own CP stylesheet also
         defines those classes, in a layer that would beat our dark: ones. -->
    <div class="relative" v-on="listeners">
        <slot />

        <div
            v-if="dragging"
            class="pointer-events-none absolute inset-0 z-10 flex items-center justify-center rounded-xl border-2 border-dashed border-primary not-dark:bg-white/85 dark:bg-gray-900/90"
            aria-hidden="true"
        >
            <div class="flex flex-col items-center gap-2 rounded-xl px-5 py-4 shadow-ui-sm not-dark:bg-white not-dark:text-gray-700 dark:bg-gray-850 dark:text-gray-100">
                <svg
                    xmlns="http://www.w3.org/2000/svg"
                    viewBox="0 0 24 24"
                    fill="none"
                    stroke="currentColor"
                    stroke-width="2"
                    stroke-linecap="round"
                    stroke-linejoin="round"
                    class="size-6"
                >
                    <path d="m16 6-8.414 8.586a2 2 0 0 0 2.829 2.829l8.414-8.586a4 4 0 1 0-5.657-5.657l-8.379 8.551a6 6 0 1 0 8.485 8.485l8.379-8.551" />
                </svg>
                <span class="text-sm font-medium">Drop files to attach them</span>
            </div>
        </div>

        <span class="sr-only" aria-live="polite">{{ dragging ? 'Drop files to attach them' : '' }}</span>
    </div>
</template>
