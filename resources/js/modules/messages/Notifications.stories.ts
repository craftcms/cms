import type {Meta, StoryObj} from '@storybook/vue3-vite';
import {onBeforeUnmount, onMounted, useTemplateRef, watchEffect} from 'vue';
import {actionClient} from '@craftcms/ui/utilities/api/actionClient';
import '@craftcms/ui/components/button/button';
import '@craftcms/ui/components/progress-bar/progress-bar';
import './components/cp-messages';
import {CopiedNotification} from './copied-notification';
import {
  resetMessages,
  showError,
  showMessage,
  showNotice,
  showSuccess,
  type MessageType,
} from './messages';

/*
 * Notifications fetch their icons from the server, which Storybook doesn't
 * have, so those requests are answered from its static icons instead.
 */
const ICON_PATHS: Record<string, string> = {
  info: 'solid/circle-info',
  'circle-check': 'solid/circle-check',
  alert: 'solid/triangle-exclamation',
  'clone-dashed': 'custom-icons/clone-dashed',
};

const post = actionClient.post.bind(actionClient);

actionClient.post = (async (url: string, data?: any, config?: any) => {
  if (url !== 'app/icon-svg') {
    return post(url, data, config);
  }

  const path = ICON_PATHS[data.icon] ?? `solid/${data.icon}`;
  const response = await fetch(`/vendor/craft/icons/${path}.svg`);

  return {data: {iconSvg: response.ok ? await response.text() : ''}};
}) as typeof actionClient.post;

type Position = 'start-start' | 'start-end' | 'end-start' | 'end-end';

export interface NotificationArgs {
  position: Position;
  /** How long, in milliseconds, a notification stays before closing itself. */
  duration: number;
}

/**
 * Puts a `<cp-messages>` stack on the page for the story, as the CP layout
 * does, and clears it away again when the story changes.
 */
function useMessages(args: NotificationArgs, show?: () => void) {
  const root = useTemplateRef<HTMLElement>('root');
  let stack: HTMLElement | null = null;

  // Storybook changes args in place rather than remounting the story
  watchEffect(() => {
    window.Craft = {
      ...window.Craft,
      notificationDuration: args.duration,
      notificationPosition: args.position,
    } as typeof window.Craft;
    stack?.setAttribute('position', args.position);
  });

  onMounted(() => {
    resetMessages();
    stack = document.createElement('cp-messages');
    stack.id = 'messages';
    stack.setAttribute('position', args.position);
    root.value?.append(stack);
    show?.();
  });

  onBeforeUnmount(() => {
    stack?.remove();
    resetMessages();
  });
}

const meta = {
  title: 'CP/Notifications',
  args: {
    position: 'end-start',
    duration: 5000,
  },
  argTypes: {
    position: {
      control: 'select',
      options: ['start-start', 'start-end', 'end-start', 'end-end'],
      description:
        'Which corner the stack sits in, block axis first. Users choose it in their preferences.',
    },
    duration: {
      control: {type: 'number', step: 1000},
      description:
        'How long a notice or success stays, in milliseconds (`Craft.notificationDuration`). Errors, and notifications with something to act on, stay until they’re dismissed.',
    },
  },
  parameters: {
    layout: 'fullscreen',
    docs: {
      // the stack is fixed to the viewport, so each story gets a frame of its own
      story: {inline: false, iframeHeight: 420},
      description: {
        component:
          'Messages that aren’t sent to an inline outlet appear as ' +
          'notifications in the `<cp-messages>` stack, which the CP layout ' +
          'puts on every page. Show one with `showNotice()`, ' +
          '`showSuccess()` or `showError()`, or `showMessage()` for any ' +
          'type; messages the server flashes, and those in JSON responses, ' +
          'end up there too.\n\n' +
          'The newest is in front, with the rest tucked behind it until ' +
          'the stack is hovered, pressed or focused, which also pauses ' +
          'their timers. Errors are announced right away, everything else ' +
          'when screen readers are free.\n\n' +
          "```ts\nimport {showSuccess} from '@/modules/messages/messages';\n\nshowSuccess('Entry saved.');\n```",
      },
    },
  },
} satisfies Meta<NotificationArgs>;

export default meta;
type Story = StoryObj<NotificationArgs>;

const samples: Record<MessageType, string> = {
  notice: 'The import will run once the queue picks it up.',
  success: 'Entry saved.',
  error: 'Couldn’t save entry.',
};

/** Each button shows a notification of its type. */
export const Types: Story = {
  render: (args) => ({
    setup() {
      useMessages(args);
      const show = (type: MessageType) =>
        showMessage({type, message: samples[type]});

      return {show};
    },
    template: `
      <div ref="root" class="flex flex-wrap gap-2 p-6">
        <craft-button type="button" @click="show('notice')">Notice</craft-button>
        <craft-button type="button" @click="show('success')">Success</craft-button>
        <craft-button type="button" @click="show('error')">Error</craft-button>
      </div>
    `,
  }),
};

/**
 * Several at once stack up, newest in front. Hover over the stack to spread
 * it out. Only the newest five are shown; the rest wait their turn.
 */
export const Stack: Story = {
  render: (args) => ({
    setup() {
      useMessages(args, () => {
        showSuccess('Entry saved.', {persist: true});
        showNotice('Your session will expire in 5 minutes.', {persist: true});
        showError('Couldn’t publish “Spring Sale”.');
        showSuccess('3 entries moved to “Archive”.', {persist: true});
        showNotice('Clearing caches…', {persist: true});
        showSuccess('Caches cleared.', {persist: true});
      });
    },
    template: `<div ref="root"></div>`,
  }),
};

/** `details` go below the message: text, HTML or an element. */
export const WithDetails: Story = {
  render: (args) => ({
    setup() {
      useMessages(args, () =>
        showError('Couldn’t save entry.', {
          details:
            '<ul><li>Title cannot be blank.</li><li>Slug “about” is already taken.</li></ul>',
        })
      );
    },
    template: `<div ref="root"></div>`,
  }),
};

/**
 * A button in the details, as an import's “Import started” notification has
 * to cancel it. Having something to act on, it stays until it's dismissed.
 */
export const WithAnAction: Story = {
  render: (args) => ({
    setup() {
      useMessages(args, () => {
        const details = document.createElement('div');
        const cancel = document.createElement('craft-button');
        cancel.setAttribute('size', 'small');
        cancel.textContent = 'Cancel';
        details.append(cancel);

        const notification = showSuccess('Import started.', {details});
        cancel.addEventListener('click', () => {
          notification?.close();
          showNotice('Import canceled.');
        });
      });
    },
    template: `<div ref="root"></div>`,
  }),
};

/**
 * A notice that `persist`s stays up while its caller updates the details,
 * such as a transfer's progress, until the caller closes it.
 */
export const Progress: Story = {
  render: (args) => ({
    setup() {
      let timer: ReturnType<typeof setInterval> | undefined;

      useMessages(args, () => {
        const details = document.createElement('div');
        const bar = document.createElement('craft-progress-bar');
        bar.setAttribute('label', 'Files uploaded');
        bar.setAttribute('total', '4');
        bar.setAttribute('processed', '0');
        bar.setAttribute('show-status', '');
        bar.setAttribute('smooth', '');
        details.append(bar);

        let processed = 0;
        const notification = showNotice('Uploading 4 files…', {
          details,
          persist: true,
        });
        timer = setInterval(() => {
          processed += 1;
          bar.setAttribute('processed', String(processed));

          if (processed === 4) {
            clearInterval(timer);
            notification?.close();
            showSuccess('4 files uploaded.');
          }
        }, 1200);
      });

      onBeforeUnmount(() => clearInterval(timer));
    },
    template: `<div ref="root"></div>`,
  }),
};

class CopiedTextNotification extends CopiedNotification {
  constructor(private text: string) {
    super('Copied to the clipboard.');
  }

  override async getDetails() {
    return this.copiedDetails(null, this.text);
  }
}

/**
 * What's copied for pasting elsewhere in the CP, with Cancel to clear it.
 * It stays until it's cleared or replaced.
 */
export const Copied: Story = {
  render: (args) => ({
    setup() {
      useMessages(args, () => {
        void new CopiedTextNotification(
          'The quick brown fox jumps over the lazy dog.'
        ).show();
      });
    },
    template: `<div ref="root"></div>`,
  }),
};
