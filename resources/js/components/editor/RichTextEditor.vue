<script setup lang="ts">
import { computed, nextTick, onBeforeUnmount, onMounted, ref, shallowRef, watch, type HTMLAttributes } from 'vue';
import { Editor, EditorContent, VueRenderer } from '@tiptap/vue-3';
import StarterKit from '@tiptap/starter-kit';
import { TextStyle } from '@tiptap/extension-text-style';
import { Placeholder } from '@tiptap/extensions';
import MentionSuggestionList, { type MentionSuggestionItem } from '@/components/editor/MentionSuggestionList.vue';
import MentionExtension, { type MentionAttributes } from './extensions/mention';
import { appendRichText, hasRichTextContent } from '@/lib/richText';
import { cn } from '@/lib/utils';
import { useDebounceFn } from '@vueuse/core';
import {
    Bold as BoldIcon,
    Code as CodeIcon,
    Eye,
    EyeOff,
    Italic as ItalicIcon,
    List,
    ListOrdered,
    MessageSquareCode,
    Quote,
    Redo,
    Strikethrough,
    Undo,
} from '@lucide/vue';
import tippy, { type Instance as TippyInstance } from 'tippy.js';
import type { SuggestionProps } from '@tiptap/suggestion';

const props = withDefaults(
    defineProps<{
        id?: string;
        modelValue: string;
        placeholder?: string;
        /** What the writing box is called for a screen reader (it is a `textbox` with no label of its own, and the id is on the wrapper). */
        label?: string;
        class?: HTMLAttributes['class'];
        storageKey?: string | null;
        autofocus?: boolean;
    }>(),
    {
        placeholder: '',
        label: 'Message',
        storageKey: null,
        autofocus: false,
    },
);

const emit = defineEmits<{
    'update:modelValue': [value: string];
}>();

// shallowRef: the editor manages its own reactive state; deep proxies are wasted work.
const editor = shallowRef<Editor | null>(null);
const isPreviewing = ref(false);
const lastSavedAt = ref<Date | null>(null);
const hasInitialised = ref(false);

const mentionCache = new Map<string, MentionSuggestionItem[]>();
let mentionAbortController: AbortController | null = null;
let mentionLoading = false;
let updateMentionLoading: ((loading: boolean) => void) | null = null;
let removeEditorKeydownListener: (() => void) | null = null;

const fetchMentionSuggestions = async (query: string): Promise<MentionSuggestionItem[]> => {
    const trimmed = query.trim();

    if (trimmed === '' || trimmed.length > 50) {
        return [];
    }

    if (mentionCache.has(trimmed)) {
        return mentionCache.get(trimmed) ?? [];
    }

    if (mentionAbortController) {
        mentionAbortController.abort();
    }

    const controller = typeof AbortController !== 'undefined' ? new AbortController() : null;
    mentionAbortController = controller;
    mentionLoading = true;
    updateMentionLoading?.(true);

    try {
        const url = route('forum.mentions.index', { q: trimmed });
        const response = await fetch(url, {
            signal: controller?.signal,
            headers: {
                Accept: 'application/json',
                'X-Requested-With': 'XMLHttpRequest',
            },
            credentials: 'same-origin',
        });

        if (!response.ok) {
            throw new Error('Failed to load mention suggestions');
        }

        const payload = (await response.json()) as { data?: Array<Record<string, unknown>> };
        const items = Array.isArray(payload.data) ? payload.data : [];

        const mapped = items
            .map((item): MentionSuggestionItem => ({
                id: item.id as number | string,
                nickname: (item.nickname as string) ?? '',
                label: (item.nickname as string) ?? '',
                profileUrl: (item.profile_url as string | null | undefined) ?? null,
                avatarUrl: (item.avatar_url as string | null | undefined) ?? null,
            }))
            .filter((item) => item.id !== undefined && item.id !== null && item.nickname !== '');

        mentionCache.set(trimmed, mapped);
        return mapped;
    } catch (error) {
        if ((error as DOMException)?.name === 'AbortError') {
            return [];
        }

        return [];
    } finally {
        if (mentionAbortController === controller) {
            mentionAbortController = null;
        }

        mentionLoading = false;
        updateMentionLoading?.(false);
    }
};

const storageKey = computed(() => props.storageKey ?? null);

const queueAutosave = useDebounceFn((content: string) => {
    if (!storageKey.value || typeof window === 'undefined') {
        return;
    }

    const trimmed = content.replace(/<[^>]*>/g, '').trim();

    if (trimmed === '') {
        window.localStorage.removeItem(storageKey.value);
        lastSavedAt.value = null;
        return;
    }

    window.localStorage.setItem(storageKey.value, content);
    lastSavedAt.value = new Date();
}, 1200);

const autosaveMessage = computed(() => {
    if (!storageKey.value) {
        return 'Formatting and autosave keep drafts safe as you write.';
    }

    if (!lastSavedAt.value) {
        return 'Draft autosaves will appear once you start typing.';
    }

    const diff = Date.now() - lastSavedAt.value.getTime();

    if (diff < 5000) {
        return 'Draft autosaved just now.';
    }

    const minute = 60 * 1000;

    if (diff < minute) {
        const seconds = Math.round(diff / 1000);
        return `Draft autosaved ${seconds} second${seconds === 1 ? '' : 's'} ago.`;
    }

    const minutes = Math.round(diff / minute);

    if (minutes < 60) {
        return `Draft autosaved ${minutes} minute${minutes === 1 ? '' : 's'} ago.`;
    }

    const hours = Math.round(minutes / 60);
    return `Draft autosaved ${hours} hour${hours === 1 ? '' : 's'} ago.`;
});

const clearDraft = () => {
    if (!storageKey.value || typeof window === 'undefined') {
        return;
    }

    window.localStorage.removeItem(storageKey.value);
    lastSavedAt.value = null;
};

const loadInitialContent = () => {
    if (typeof window === 'undefined') {
        return props.modelValue;
    }

    if (storageKey.value) {
        const stored = window.localStorage.getItem(storageKey.value);

        if (stored && stored.trim() !== '') {
            // The parent can put content in before this editor exists: the forum's Quote action
            // works while the editor is still downloading. That content follows the saved draft,
            // where the action would have put it on an editor that was already drawn. Content
            // equal to the draft is the draft itself, from an editor drawn again, not something new.
            const added = props.modelValue.trim();
            const content = hasRichTextContent(added) && added !== stored.trim() ? appendRichText(stored, added) : stored;

            emit('update:modelValue', content);
            lastSavedAt.value = new Date();
            return content;
        }
    }

    return props.modelValue;
};

const createMentionExtension = () =>
    MentionExtension.configure({
        suggestion: {
            char: '@',
            items: async ({ query }) => fetchMentionSuggestions(query ?? ''),
            render: () => {
                let component: VueRenderer | null = null;
                let popup: TippyInstance | null = null;
                let currentProps: SuggestionProps | null = null;

                const referenceRect = (suggestion: SuggestionProps) => () => suggestion.clientRect?.() ?? new DOMRect();

                const getComponentProps = (props: SuggestionProps) => ({
                    items: (props.items ?? []) as MentionSuggestionItem[],
                    command: (item: MentionSuggestionItem) => {
                        props.command({
                            id: item.id,
                            nickname: item.nickname,
                            label: item.label ?? item.nickname,
                            profileUrl: item.profileUrl ?? null,
                        } as MentionAttributes);
                    },
                    query: props.query,
                    loading: mentionLoading,
                });

                return {
                    onStart: (props) => {
                        component = new VueRenderer(MentionSuggestionList, {
                            props: getComponentProps(props),
                            editor: props.editor,
                        });

                        popup = tippy(document.body, {
                            getReferenceClientRect: referenceRect(props),
                            appendTo: () => document.body,
                            content: component.element ?? undefined,
                            showOnCreate: true,
                            interactive: true,
                            trigger: 'manual',
                            placement: 'bottom-start',
                        });

                        currentProps = props;

                        updateMentionLoading = (loading: boolean) => {
                            mentionLoading = loading;

                            if (component && currentProps) {
                                component.updateProps(getComponentProps(currentProps));
                            }
                        };
                    },
                    onUpdate: (props) => {
                        if (!component || !popup) {
                            return;
                        }

                        currentProps = props;
                        component.updateProps(getComponentProps(props));

                        const clientRect = props.clientRect?.();

                        if (clientRect) {
                            popup.setProps({
                                getReferenceClientRect: referenceRect(props),
                            });
                        }
                    },
                    onKeyDown: (props) => {
                        if (component?.ref?.onKeyDown(props)) {
                            return true;
                        }

                        return false;
                    },
                    onExit: () => {
                        popup?.destroy();
                        popup = null;

                        component?.destroy();
                        component = null;

                        currentProps = null;
                        updateMentionLoading = null;
                        mentionLoading = false;

                        if (mentionAbortController) {
                            mentionAbortController.abort();
                            mentionAbortController = null;
                        }
                    },
                };
            },
        },
    });

const createEditor = (initialContent: string) => {
    editor.value = new Editor({
        content: initialContent,
        autofocus: props.autofocus,
        extensions: [
            // Headings, links and underline are not offered in the toolbar, and the
            // server-side sanitiser strips them from community content.
            StarterKit.configure({
                heading: false,
                link: false,
                underline: false,
                dropcursor: {
                    // The line that shows where a dragged item will land. A token, so a rebrand of --primary reaches it.
                    color: 'hsl(var(--primary))',
                },
            }),
            TextStyle,
            createMentionExtension(),
            Placeholder.configure({
                placeholder: props.placeholder,
            }),
        ],
        editorProps: {
            attributes: {
                class: 'max-w-none focus:outline-hidden px-3 py-2 min-h-64',
                'aria-label': props.label,
            },
        },
        onUpdate: ({ editor: current }) => {
            const html = current.getHTML();
            emit('update:modelValue', html);
            queueAutosave(html);
        },
    });
};

const formattingGroups = computed(() => {
    if (!editor.value) {
        return [];
    }

    return [
        [
            {
                icon: BoldIcon,
                label: 'Bold',
                isActive: () => editor.value?.isActive('bold') ?? false,
                action: () => editor.value?.chain().focus().toggleBold().run(),
            },
            {
                icon: ItalicIcon,
                label: 'Italic',
                isActive: () => editor.value?.isActive('italic') ?? false,
                action: () => editor.value?.chain().focus().toggleItalic().run(),
            },
            {
                icon: Strikethrough,
                label: 'Strikethrough',
                isActive: () => editor.value?.isActive('strike') ?? false,
                action: () => editor.value?.chain().focus().toggleStrike().run(),
            },
            {
                icon: CodeIcon,
                label: 'Inline code',
                isActive: () => editor.value?.isActive('code') ?? false,
                action: () => editor.value?.chain().focus().toggleCode().run(),
            },
        ],
        [
            {
                icon: List,
                label: 'Bullet list',
                isActive: () => editor.value?.isActive('bulletList') ?? false,
                action: () => editor.value?.chain().focus().toggleBulletList().run(),
            },
            {
                icon: ListOrdered,
                label: 'Numbered list',
                isActive: () => editor.value?.isActive('orderedList') ?? false,
                action: () => editor.value?.chain().focus().toggleOrderedList().run(),
            },
            {
                icon: Quote,
                label: 'Quote',
                isActive: () => editor.value?.isActive('blockquote') ?? false,
                action: () => editor.value?.chain().focus().toggleBlockquote().run(),
            },
            {
                icon: MessageSquareCode,
                label: 'Code block',
                isActive: () => editor.value?.isActive('codeBlock') ?? false,
                action: () => editor.value?.chain().focus().toggleCodeBlock().run(),
            },
        ],
    ];
});

const togglePreview = () => {
    if (!editor.value) {
        return;
    }

    if (isPreviewing.value) {
        isPreviewing.value = false;
        void nextTick(() => {
            editor.value?.commands.focus('end');
        });
        return;
    }

    isPreviewing.value = true;
};

const undo = () => editor.value?.chain().focus().undo().run();
const redo = () => editor.value?.chain().focus().redo().run();

const toolbarButtonClass = (active: boolean) =>
    cn(
        'inline-flex h-8 w-8 items-center justify-center rounded-md text-sm transition-colors hover:bg-muted focus:ring-2 focus:ring-ring focus:ring-offset-2 focus:ring-offset-background focus:outline-hidden',
        active ? 'bg-muted text-foreground shadow-inner' : 'text-muted-foreground',
    );

watch(
    () => props.modelValue,
    (value) => {
        if (!editor.value) {
            return;
        }

        const current = editor.value.getHTML();

        if (value !== current && !(value === '' && current === '<p></p>')) {
            editor.value.commands.setContent(value || '<p></p>', { emitUpdate: false });
        }
    },
);

onMounted(() => {
    const initialContent = loadInitialContent();
    createEditor(initialContent);

    const instance = editor.value;

    if (instance) {
        const dom = instance.view.dom;
        const handleKeydown = (event: KeyboardEvent) => {
            if (event.key === 'Escape' && isPreviewing.value) {
                event.preventDefault();
                togglePreview();
            }
        };

        dom.addEventListener('keydown', handleKeydown);
        removeEditorKeydownListener = () => {
            dom.removeEventListener('keydown', handleKeydown);
        };
    }

    hasInitialised.value = true;
});

onBeforeUnmount(() => {
    if (removeEditorKeydownListener) {
        removeEditorKeydownListener();
        removeEditorKeydownListener = null;
    }

    if (editor.value) {
        editor.value.destroy();
        editor.value = null;
    }
});
</script>

<template>
    <div :id="id" :class="cn('flex flex-col gap-2', props.class)">
        <div class="overflow-hidden rounded-lg border border-border bg-card">
            <div class="flex flex-wrap items-center gap-1 border-b border-border bg-muted/40 px-2 py-1">
                <div class="flex flex-wrap items-center gap-1">
                    <template v-for="group in formattingGroups" :key="group[0]?.label ?? ''">
                        <div class="flex items-center gap-1">
                            <button
                                v-for="item in group"
                                :key="item.label"
                                type="button"
                                class="shrink-0"
                                :class="toolbarButtonClass(item.isActive())"
                                :aria-label="item.label"
                                @mousedown.prevent
                                @click.prevent="item.action()"
                            >
                                <component :is="item.icon" class="h-4 w-4" />
                            </button>
                        </div>
                    </template>
                </div>

                <div class="ml-auto flex items-center gap-1">
                    <button
                        type="button"
                        class="shrink-0"
                        :class="toolbarButtonClass(false)"
                        aria-label="Undo"
                        @mousedown.prevent
                        @click.prevent="undo"
                    >
                        <Undo class="h-4 w-4" />
                    </button>
                    <button
                        type="button"
                        class="shrink-0"
                        :class="toolbarButtonClass(false)"
                        aria-label="Redo"
                        @mousedown.prevent
                        @click.prevent="redo"
                    >
                        <Redo class="h-4 w-4" />
                    </button>
                    <button
                        type="button"
                        class="shrink-0"
                        :class="toolbarButtonClass(isPreviewing)"
                        aria-label="Preview"
                        :aria-pressed="isPreviewing"
                        @mousedown.prevent
                        @click.prevent="togglePreview"
                    >
                        <component :is="isPreviewing ? EyeOff : Eye" class="h-4 w-4" />
                    </button>
                </div>
            </div>

            <div class="bg-background">
                <EditorContent v-if="!isPreviewing" :editor="editor ?? undefined" />
                <div v-else class="tiptap min-h-64 max-w-none px-3 py-2">
                    <div
                        v-if="(editor && editor.getText().trim() !== '') || (props.modelValue && props.modelValue.trim() !== '')"
                        v-html="editor?.getHTML() ?? props.modelValue"
                    ></div>
                    <p v-else class="text-sm text-muted-foreground">Nothing to preview yet.</p>
                </div>
            </div>
        </div>

        <div class="flex flex-wrap items-center justify-between gap-2 text-xs text-muted-foreground">
            <span>{{ autosaveMessage }}</span>
            <button
                v-if="storageKey && hasInitialised"
                type="button"
                class="font-medium text-muted-foreground transition-colors hover:text-foreground"
                @click.prevent="clearDraft"
            >
                Discard draft
            </button>
        </div>
    </div>
</template>

<style scoped>
:deep(.ProseMirror) {
    min-height: 16rem;
    cursor: text;
}

:deep(.ProseMirror p.is-editor-empty:first-child::before) {
    color: var(--color-muted-foreground);
    content: attr(data-placeholder);
    float: left;
    height: 0;
    pointer-events: none;
}
</style>
