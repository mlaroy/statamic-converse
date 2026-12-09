// Drag and drop files onto the chat. Only drags that carry files count:
// dragged text and links are left to the browser. A counter, rather than
// dragleave alone, keeps the drop target from flickering as the pointer
// crosses child elements.
import { ref } from 'vue';

export function hasFiles(event: DragEvent): boolean {
    return Array.from(event.dataTransfer?.types ?? []).includes('Files');
}

export function useFileDrop(onFiles: (files: File[]) => void) {
    const dragging = ref(false);
    let depth = 0;

    function enter(event: DragEvent): void {
        if (!hasFiles(event)) return;

        event.preventDefault();
        depth++;
        dragging.value = true;
    }

    function over(event: DragEvent): void {
        if (!hasFiles(event)) return;

        // Without this the browser won't fire drop, and would open the file instead.
        event.preventDefault();

        if (event.dataTransfer) {
            event.dataTransfer.dropEffect = 'copy';
        }
    }

    function leave(event: DragEvent): void {
        if (!hasFiles(event)) return;

        depth = Math.max(0, depth - 1);

        if (depth === 0) {
            dragging.value = false;
        }
    }

    function drop(event: DragEvent): void {
        if (!hasFiles(event)) return;

        event.preventDefault();
        depth = 0;
        dragging.value = false;

        const files = Array.from(event.dataTransfer?.files ?? []);

        if (files.length > 0) {
            onFiles(files);
        }
    }

    function cancel(): void {
        depth = 0;
        dragging.value = false;
    }

    return { dragging, listeners: { dragenter: enter, dragover: over, dragleave: leave, drop }, cancel };
}
