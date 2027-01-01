import {actionClient, type CraftTextExpander} from '@craftcms/ui';
import {createApp, h, nextTick} from 'vue';
import {afterEach, expect, it, vi} from 'vite-plus/test';
import type {ActivityEvent} from '@/modules/activity/composables/useActivityTimeline';
import ActivityTimelineComment from './ActivityTimelineComment.vue';

vi.mock('../../markdown-field/markdown-field', () => {
  customElements.define(
    'craft-markdown-field',
    class extends HTMLElement {
      connectedCallback() {
        const textarea = document.createElement('textarea');
        textarea.id = this.id;
        this.id += '-editor';
        this.append(textarea);
      }
    }
  );

  return {};
});

const container = document.createElement('div');
let app: ReturnType<typeof createApp>;

afterEach(() => {
  app.unmount();
  container.remove();
  vi.restoreAllMocks();
});

function commentEvent(actor: ActivityEvent['actor']): ActivityEvent {
  return {
    id: 'comment-1',
    component: 'craft:activity-timeline-comment',
    props: {},
    icon: 'comment',
    occurredAt: '2026-09-15T09:41:00+00:00',
    formattedOccurredAt: {
      date: '2026-09-15',
      dateLabel: 'Sep 15, 2026',
      dateLang: null,
      time: '9:41 AM',
      timeLang: null,
      full: 'September 15, 2026 at 9:41 AM UTC',
      fullLang: null,
    },
    actor,
    impersonator: null,
    source: {label: 'Craft'},
    description: {text: 'Commented', html: null},
    changes: [],
    comment: {
      html: '<p>Please clarify this.</p>',
      markdown: null,
      edited: true,
      deleted: false,
      canEdit: false,
      canDelete: false,
    },
  };
}

async function mountComment(event: ActivityEvent): Promise<void> {
  document.body.append(container);
  app = createApp({
    render: () =>
      h(ActivityTimelineComment, {
        event,
        elementType: 'CraftCms\\Cms\\Entry\\Elements\\Entry',
        elementId: 12,
        siteId: 1,
      }),
  });
  app.mount(container);
  await nextTick();
}

it('renders an existing comment with its activity metadata', async () => {
  await mountComment(commentEvent({label: 'Ada', url: null, deleted: false}));

  expect(container.textContent).toContain('Ada commented');
  expect(container.textContent).toContain('Please clarify this.');
  expect(container.textContent).toContain('Edited');
});

it.each<[string, ActivityEvent['actor'], string]>([
  [
    'its author, with their own colors',
    {label: 'Grace', url: null, deleted: false, photoColors: ['teal', 'amber']},
    'var(--color-teal-500)',
  ],
  [
    'an author without colors, without any',
    {label: 'Craft', url: null, deleted: false},
    '',
  ],
])('tints a comment by %s', async (_, actor, startColor) => {
  await mountComment(commentEvent(actor));

  const bubble = container.querySelector<HTMLElement>('.message-bubble')!;
  expect(bubble.style.getPropertyValue('--photo-color-start')).toBe(startColor);
});

it('inserts mentions into the active composer without changing another comment', async () => {
  vi.spyOn(HTMLElement.prototype, 'offsetWidth', 'get').mockReturnValue(1);
  vi.spyOn(actionClient, 'get').mockResolvedValue({
    data: [{label: 'Ada Lovelace', value: '[@ada](craft-user:42)'}],
  });

  document.body.append(container);
  app = createApp({
    render: () =>
      [1, 2].map((elementId) =>
        h(ActivityTimelineComment, {
          elementType: 'CraftCms\\Cms\\Entry\\Elements\\Entry',
          elementId,
          siteId: 1,
        })
      ),
  });
  app.mount(container);
  await nextTick();

  const editors = [...container.querySelectorAll('textarea')];
  expect(editors).toHaveLength(2);
  expect(new Set(editors.map((editor) => editor.id)).size).toBe(2);

  for (const composer of container.querySelectorAll(
    '[data-activity-comment-draft]'
  )) {
    const editor = composer.querySelector('textarea')!;
    const label = composer.querySelector('label')!;
    const expander = composer.querySelector<CraftTextExpander>(
      'craft-text-expander'
    )!;
    await expander.updateComplete;

    expect(label.control).toBe(editor);
    expect(editor.getAttribute('aria-controls')).toBe(
      expander.querySelector('[role="listbox"]')!.id
    );
  }

  const [firstEditor, secondEditor] = editors as [
    HTMLTextAreaElement,
    HTMLTextAreaElement,
  ];
  firstEditor.value = 'Another comment';
  firstEditor.dispatchEvent(new InputEvent('input', {bubbles: true}));
  secondEditor.focus();
  secondEditor.value = 'Hello @ad';
  secondEditor.setSelectionRange(9, 9);
  secondEditor.dispatchEvent(new InputEvent('input', {bubbles: true}));

  const secondComposer = secondEditor.closest('[data-activity-comment-draft]')!;
  await vi.waitFor(() => {
    expect(
      secondComposer.querySelector('[role="option"]')?.textContent
    ).toContain('Ada Lovelace');
    expect(
      secondComposer
        .querySelector('[role="option"]')
        ?.getAttribute('aria-selected')
    ).toBe('true');
  });

  secondEditor.dispatchEvent(
    new KeyboardEvent('keydown', {key: 'Enter', bubbles: true})
  );
  await nextTick();

  expect(secondEditor.value).toBe('Hello [@ada](craft-user:42)');
  expect(firstEditor.value).toBe('Another comment');
});

it.each([
  {key: 'Enter', modifiers: {}, markdown: 'Looks good', posts: true},
  {
    key: 'Ctrl + Enter',
    modifiers: {ctrlKey: true},
    markdown: 'Looks good',
    posts: true,
  },
  {
    key: 'Command + Enter in a code block',
    modifiers: {metaKey: true},
    markdown: '```\na',
    posts: true,
  },
  {
    key: 'Enter after a code block',
    modifiers: {},
    markdown: '```\na\n```',
    posts: true,
  },
  {
    key: 'Shift + Enter',
    modifiers: {shiftKey: true},
    markdown: 'Looks good',
    posts: false,
  },
  {
    key: 'Enter in a code block',
    modifiers: {},
    markdown: 'Try:\n```twig\n{{ a }}',
    posts: false,
  },
  {
    key: 'Enter on a list item',
    modifiers: {},
    markdown: '- First\n- Second',
    posts: false,
  },
  {
    key: 'Enter on a numbered list item',
    modifiers: {},
    markdown: '1. First',
    posts: false,
  },
])(
  'on $key, posts the comment: $posts',
  async ({modifiers, markdown, posts}) => {
    const post = vi.spyOn(actionClient, 'post').mockResolvedValue({
      data: {event: {id: 'comment-2'}},
    });

    document.body.append(container);
    app = createApp({
      render: () =>
        h(ActivityTimelineComment, {
          elementType: 'CraftCms\\Cms\\Entry\\Elements\\Entry',
          elementId: 12,
          siteId: 1,
        }),
    });
    app.mount(container);
    await nextTick();

    const editor = container.querySelector('textarea')!;
    editor.value = markdown;
    editor.setSelectionRange(markdown.length, markdown.length);
    editor.dispatchEvent(new InputEvent('input', {bubbles: true}));
    await nextTick();

    const event = new KeyboardEvent('keydown', {
      key: 'Enter',
      bubbles: true,
      cancelable: true,
      ...modifiers,
    });
    editor.dispatchEvent(event);

    if (posts) {
      await vi.waitFor(() => expect(post).toHaveBeenCalledTimes(1));
      expect(post.mock.calls[0]![1]).toMatchObject({markdown});
    } else {
      await nextTick();
      expect(post).not.toHaveBeenCalled();
    }
    expect(event.defaultPrevented).toBe(posts);
  }
);

it('blocks a comment that’s over the length limit', async () => {
  const post = vi.spyOn(actionClient, 'post').mockResolvedValue({
    data: {event: {id: 'comment-3'}},
  });

  document.body.append(container);
  app = createApp({
    render: () =>
      h(ActivityTimelineComment, {
        elementType: 'CraftCms\\Cms\\Entry\\Elements\\Entry',
        elementId: 12,
        siteId: 1,
      }),
  });
  app.mount(container);
  await nextTick();

  const editor = container.querySelector('textarea')!;
  editor.value = 'a'.repeat(10_001);
  editor.dispatchEvent(new InputEvent('input', {bubbles: true}));
  await nextTick();

  const submit = container.querySelector(
    '.comment-field__submit'
  ) as HTMLElement & {disabled: boolean};

  expect(submit.disabled).toBe(true);
  expect(container.textContent).toContain('1 character over the limit');

  editor.dispatchEvent(
    new KeyboardEvent('keydown', {key: 'Enter', metaKey: true, bubbles: true})
  );
  await nextTick();
  expect(post).not.toHaveBeenCalled();
});
