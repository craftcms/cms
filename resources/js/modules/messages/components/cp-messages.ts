import {t} from '@craftcms/ui/utilities/translate';
import {
  announceEach,
  isModalDialog,
  isModalLayerOpen,
} from '@/common/announcer';
import {registerShortcut, type ShortcutRegistration} from '@/common/shortcuts';
import {detectPlatform} from '@tanstack/hotkeys';
import type {Notification} from '../notification';
import {messageTypeLabel} from '../message-types';

const POSITIONS = ['start-start', 'start-end', 'end-start', 'end-end'];

/** How many of the newest notifications are shown at once. */
const VISIBLE_COUNT = 5;

/**
 * Moves focus to the messages from anywhere, as `registerShortcut()` takes
 * it: the physical M key, which macOS's Option turns into another letter.
 */
export const GO_TO_MESSAGES = 'Alt+Shift+[KeyM]';

/** {@link GO_TO_MESSAGES}'s keys, as `aria-keyshortcuts` names them. */
const GO_TO_MESSAGES_KEYS = ['Alt', 'Shift', 'M'];

/**
 * Modal dialogs, which hand focus back to a notification that opened them,
 * such as an upload's Compare. Not popovers and other non-modal dialogs,
 * which are places people come from.
 */
function inModalDialog(element: Element | null): boolean {
  for (let node = element; node; node = node.parentElement) {
    if (isModalDialog(node) || node.getAttribute('aria-modal') === 'true') {
      return true;
    }
  }

  return Boolean(element?.closest('dialog')?.matches(':modal'));
}

interface Timed {
  pauseTimer(): void;
  resumeTimer(): void;
}

/**
 * The container messages render into. Both the Twig layout and the
 * Inertia root view output one, as `<cp-messages id="messages">`.
 *
 * It builds its own contents: a visually hidden heading and the stack, which
 * holds two regions, one for errors and one for everything else, and a
 * visually hidden live region that each notification announces a line of
 * plain text to. The notifications aren't live themselves, so what changes
 * inside them, such as progress and buttons, isn't read.
 *
 * It also manages the stack, as Sonner does: the newest notification in
 * front, the rest tucked behind it until the pointer, a press or keyboard
 * focus expands it. Timers pause while it's expanded or the page is hidden.
 *
 * Light DOM on purpose: notifications are added straight into the regions,
 * and `resources/css/messages.css` styles them.
 *
 * @attr position - Which corner the stack sits in: `start-start`,
 *   `start-end`, `end-start` or `end-end`, block axis first. Defaults to the
 *   user's preference (`Craft.notificationPosition`).
 */
export class CpMessages extends HTMLElement {
  #instances = new Map<Element, Timed>();
  #resizeObserver?: ResizeObserver;
  #hovered = false;
  #interacting = false;
  #focusBefore: Element | null = null;
  #listening = false;
  #shortcut?: ShortcutRegistration;
  /** Notifications announced as needing a choice. */
  #awaiting = new WeakSet<Element>();
  /** Whether to remind of waiting choices once the open dialog closes. */
  #remindAfterDialog = false;

  get position(): string {
    const position = this.getAttribute('position') ?? '';
    return POSITIONS.includes(position) ? position : 'end-start';
  }

  set position(position: string) {
    this.setAttribute('position', position);
  }

  connectedCallback(): void {
    this.id ||= 'messages';
    this.classList.add('cp-messages');

    if (!this.hasAttribute('position')) {
      const preferred = (window.Craft as {notificationPosition?: string})
        ?.notificationPosition;
      this.position = preferred ?? 'end-start';
    }

    this.#render();
    this.updateStack();
    this.#listen();
    this.#connectLegacyNotifier();

    this.setAttribute('aria-keyshortcuts', GO_TO_MESSAGES_KEYS.join('+'));
    this.#shortcut ??= registerShortcut(GO_TO_MESSAGES, () => this.focus(), {
      description: () => t('Go to messages'),
      // Not while a modal hides the page, this element included
      isAvailable: () =>
        this.isConnected && this.#stacked().length > 0 && !isModalLayerOpen(),
    });
  }

  disconnectedCallback(): void {
    this.#shortcut?.unregister();
    this.#shortcut = undefined;
  }

  /** Adds a notification to its live region, newest in front. */
  addNotification(notification: Notification): void {
    const element = notification.element!;
    this.#instances.set(element, notification);
    this.#region(notification.type).append(element);
    this.updateStack();
  }

  removeNotification(notification: Notification): void {
    const inner = notification.element?.querySelector('.notification-inner');
    if (inner) {
      this.#resizeObserver?.unobserve(inner);
    }
    if (notification.element) {
      this.#instances.delete(notification.element);
    }
    this.updateStack();
  }

  /** Errors are announced assertively, everything else politely. */
  #region(type: string): Element {
    const region = this.querySelector(
      `.message-region[data-type="${type === 'error' ? 'error' : 'notice'}"]`
    );

    return region ?? this;
  }

  /** The notifications on screen, newest first, not counting any leaving. */
  #stacked(): HTMLElement[] {
    return [
      ...this.querySelectorAll<HTMLElement>(
        '.notification:not(.notification--leaving)'
      ),
    ].sort(
      (a, b) => Number(b.dataset.shownAt ?? 0) - Number(a.dataset.shownAt ?? 0)
    );
  }

  /** Lays the stack out again: offsets, which are hidden, and its size. */
  updateStack(): void {
    const notifications = this.#stacked();

    if (!this.#resizeObserver && window.ResizeObserver) {
      this.#resizeObserver = new ResizeObserver(() => this.updateStack());
    }

    // A notification's own height, whether or not the collapsed stack is
    // forcing it to the front one's
    const naturalHeight = (notification: HTMLElement) => {
      const inner = notification.querySelector<HTMLElement>(
        '.notification-inner'
      );
      if (!inner) {
        return notification.offsetHeight;
      }
      const style = getComputedStyle(notification);
      return (
        inner.offsetHeight +
        (parseFloat(style.paddingBlockStart) || 0) +
        (parseFloat(style.paddingBlockEnd) || 0)
      );
    };

    let offset = 0;

    notifications.forEach((notification, index) => {
      const inner = notification.querySelector('.notification-inner');
      if (inner) {
        this.#resizeObserver?.observe(inner);
      }
      notification.style.setProperty('--cp-message-index', String(index));
      notification.style.setProperty('--cp-message-offset', `${offset}px`);
      notification.style.zIndex = String(notifications.length - index);
      notification.toggleAttribute('data-stack-behind', index > 0);
      notification.toggleAttribute('data-stack-hidden', index >= VISIBLE_COUNT);
      // Hidden ones can't be reached until newer ones close
      notification.inert = index >= VISIBLE_COUNT;
      if (index < VISIBLE_COUNT) {
        offset += naturalHeight(notification);
      }
    });

    this.style.setProperty(
      '--cp-messages-behind',
      String(Math.max(Math.min(notifications.length, VISIBLE_COUNT) - 1, 0))
    );
    this.style.setProperty(
      '--cp-messages-front-height',
      `${notifications[0] ? naturalHeight(notifications[0]) : 0}px`
    );
    this.style.setProperty('--cp-messages-height', `${offset}px`);
    this.style.setProperty(
      '--cp-messages-count',
      String(Math.min(notifications.length, VISIBLE_COUNT))
    );
    this.querySelector('#cp-notification-heading')?.classList.toggle(
      'hidden',
      notifications.length === 0
    );
    // Shows the "Skip to messages" link (see messages.css).
    document.documentElement.toggleAttribute(
      'data-cp-messages',
      notifications.length > 0
    );

    this.#updateExpanded();
  }

  /**
   * Whether notifications should hold off closing: while the stack is
   * expanded or pressed, or the page is hidden.
   */
  timersPaused(): boolean {
    return (
      document.visibilityState === 'hidden' ||
      this.hasAttribute('data-expanded') ||
      this.#interacting
    );
  }

  /**
   * Announces a notification's text as a line of its own, removed after a few
   * seconds: in the top modal layer while one is open, as the page behind it is
   * hidden from assistive technology, and in this element's region otherwise.
   * The notifications themselves stay reachable here, so nothing is lost.
   */
  announce(
    text: string | null | undefined,
    {
      type,
      action = false,
      notification,
    }: {
      /** What kind of notification it is, as its icon is labeled: "Notice", "Error". */
      type?: string;
      /** Whether it needs a choice, which is made in the notification. */
      action?: boolean;
      notification?: Element | null;
    } = {}
  ): void {
    const region = this.#announcements();
    // Plain text, as screen readers would read the notification's markup
    const plain = text?.replace(/\s+/g, ' ').trim();
    if (!plain || !region) {
      return;
    }

    const parts = [
      type ? t('{type}: {message}', {type, message: plain}) : plain,
    ];

    if (action) {
      if (notification) {
        this.#awaiting.add(notification);
      }
      // A modal hides the messages until it closes, and the shortcut with them
      if (isModalLayerOpen()) {
        parts.push(t('Choose what to do in messages once this dialog closes.'));
        this.#remindAfterDialog = true;
      } else {
        parts.push(
          t('Choose what to do in messages ({shortcut}).', {
            shortcut: shortcutWords(),
          })
        );
      }
    }

    announceEach(parts.join(' '), {fallback: region});
  }

  /** The live region notifications announce to when no modal layer is open. */
  #announcements(): Element | null {
    return this.querySelector(':scope > [data-messages-announcements]');
  }

  /** Stops counting a notification as waiting for a choice, once it's made. */
  doneWaiting(notification: Element | null | undefined): void {
    if (notification) {
      this.#awaiting.delete(notification);
    }
  }

  /** Reminds of choices still waiting, once the dialog they arrived during has closed. */
  #remindOfChoices(): void {
    if (!this.#remindAfterDialog || isModalLayerOpen()) {
      return;
    }

    this.#remindAfterDialog = false;
    const count = this.#stacked().filter((element) =>
      this.#awaiting.has(element)
    ).length;
    const region = this.#announcements();

    if (count && region) {
      announceEach(
        t(
          '{count, plural, =1{# message needs} other{# messages need}} your choice. Go to messages ({shortcut}).',
          {count, shortcut: shortcutWords()}
        ),
        {fallback: region}
      );
    }
  }

  /** Dismisses every notification whose close button is showing. */
  clear(): void {
    this.returnFocus();

    for (const button of this.#closeButtons()) {
      button.click();
    }
  }

  /**
   * The close buttons of the notifications that can be closed. Ones without,
   * such as an upload waiting for a choice, stay until they're dealt with.
   */
  #closeButtons(): HTMLElement[] {
    return this.#stacked().flatMap((notification) => {
      const button = notification.querySelector<HTMLElement>(
        '.notification-close-btn'
      );
      return button && !button.hidden ? [button] : [];
    });
  }

  #listen(): void {
    if (this.#listening) {
      return;
    }

    this.#listening = true;
    this.setAttribute('role', 'region');
    this.setAttribute('aria-label', t('Messages'));
    this.tabIndex = -1;

    this.addEventListener('mouseenter', () => {
      this.#hovered = true;
      this.#updateExpanded();
    });
    this.addEventListener('mousemove', () => {
      if (!this.#hovered) {
        this.#hovered = true;
        this.#updateExpanded();
      }
    });
    this.addEventListener('mouseleave', () => {
      // A press that drags off the stack (a swipe) keeps it open
      if (!this.#interacting) {
        this.#hovered = false;
        this.#updateExpanded();
      }
    });
    this.addEventListener('pointerdown', () => {
      this.#interacting = true;
      this.#updateExpanded();
    });
    document.addEventListener('pointerup', () => {
      if (this.#interacting) {
        this.#interacting = false;
        this.#hovered = this.matches(':hover');
        this.#updateExpanded();
      }
    });
    this.addEventListener('focusin', (event) => {
      const from = event.relatedTarget as Element | null;
      // A dialog opened from a notification, such as an upload's Compare,
      // hands focus back when it closes: keep where focus was before that
      if (!this.contains(from) && !inModalDialog(from)) {
        this.#focusBefore = from;
      }
      this.#updateExpanded();
    });
    this.addEventListener('focusout', () => {
      // Wait for focus to land, so moving between notifications doesn't
      // briefly collapse the stack
      setTimeout(() => this.#updateExpanded());
    });
    this.addEventListener('keydown', (event) => {
      if (event.key === 'Escape') {
        this.returnFocus();
        this.#updateExpanded();
      }
    });
    document.addEventListener('visibilitychange', () => this.#syncTimers());
    // Focus coming back to the page is the sign a dialog has closed
    document.addEventListener('focusin', () => this.#remindOfChoices());
  }

  #updateExpanded(): void {
    const expanded =
      this.#stacked().length > 0 &&
      (this.#hovered ||
        this.#interacting ||
        this.contains(document.activeElement));

    if (this.hasAttribute('data-expanded') !== expanded) {
      this.toggleAttribute('data-expanded', expanded);
    }

    const clear = this.querySelector<HTMLElement>(':scope > .messages-clear');
    if (clear) {
      clear.hidden = this.#closeButtons().length < 2;
    }

    this.#syncTimers();
  }

  #syncTimers(): void {
    const paused = this.timersPaused();

    for (const element of this.#stacked()) {
      const notification = this.#instance(element);
      if (paused) {
        notification?.pauseTimer();
      } else {
        notification?.resumeTimer();
      }
    }
  }

  /** The notification shown in `element`, including legacy ones. */
  #instance(element: Element): Timed | undefined {
    return (
      this.#instances.get(element) ??
      (window.jQuery?.(element).data('notification') as Timed | undefined)
    );
  }

  /**
   * Moves focus on when what has it is going. While other notifications
   * remain after `leaving` closes, to the next one, so people can work through
   * the stack. Otherwise to `opener`, what had focus when a notification took
   * it as it appeared, or back to where it was before it went into the stack,
   * or, when that's gone, to the page's main heading. Never to `<body>`.
   */
  returnFocus(leaving?: Element, opener?: Element | null): void {
    if (!this.contains(document.activeElement)) {
      return;
    }

    const next = leaving
      ? this.#stacked().find(
          (notification) => notification !== leaving && !notification.inert
        )
      : undefined;
    const before = this.#focusBefore;
    const main = document.querySelector<HTMLElement>('#content-main, main');
    const targets = [
      next,
      opener?.isConnected ? opener : null,
      before instanceof HTMLElement &&
      before.isConnected &&
      !this.contains(before)
        ? before
        : null,
      main?.querySelector('h1'),
      main,
    ];

    for (const target of targets) {
      if (target instanceof HTMLElement && focusTemporarily(target)) {
        return;
      }
    }

    (document.activeElement as HTMLElement | null)?.blur();
  }

  #render(): void {
    if (this.querySelector(':scope > .messages-stack')) {
      return;
    }

    const heading = document.createElement('h2');
    heading.id = 'cp-notification-heading';
    heading.className = 'sr-only';
    heading.textContent = t('Messages');

    // Not live regions: everything that changes inside a notification, such as
    // an upload's progress and buttons, would be read. Each notification
    // announces a line of plain text instead (see `announce()`).
    const alerts = document.createElement('div');
    alerts.className = 'message-region';
    alerts.dataset.type = 'error';

    const statuses = document.createElement('div');
    statuses.className = 'message-region';
    statuses.dataset.type = 'notice';

    // Anything shown before the element was upgraded lands on the element
    // itself; move it into its region.
    for (const card of this.querySelectorAll(':scope > .notification')) {
      (card.getAttribute('data-type') === 'error' ? alerts : statuses).append(
        card
      );
    }

    // Notifications that legacy code adds itself, rather than through
    // `Notification`, are announced from what they say
    const observer = new MutationObserver((mutations) => {
      for (const mutation of mutations) {
        for (const node of mutation.addedNodes) {
          if (
            node instanceof HTMLElement &&
            node.classList.contains('notification') &&
            !this.#instances.has(node)
          ) {
            this.announce(node.textContent, {
              type: messageTypeLabel(node.dataset.type),
            });
          }
        }
      }
    });
    observer.observe(alerts, {childList: true});
    observer.observe(statuses, {childList: true});

    // Polite, errors included: each notification stays until it's read or
    // dismissed, so none needs to interrupt
    const announcements = document.createElement('div');
    announcements.className = 'sr-only';
    announcements.setAttribute('role', 'status');
    // Reads each line as it's added, not every line still in the region
    announcements.setAttribute('aria-atomic', 'false');
    announcements.dataset.messagesAnnouncements = '';

    const stack = document.createElement('div');
    stack.className = 'messages-stack';
    stack.append(alerts, statuses);

    // Shown while two or more notifications can be closed
    const clear = document.createElement('craft-button');
    clear.className = 'messages-clear';
    clear.setAttribute('type', 'button');
    clear.setAttribute('size', 'small');
    clear.textContent = t('Clear all');
    clear.hidden = true;
    clear.addEventListener('click', () => this.clear());

    this.append(heading, stack, announcements, clear);
  }

  /**
   * Points the CP singleton at this element, in case it looked for
   * `#notifications` (its old id) before the element existed.
   */
  #connectLegacyNotifier(): void {
    const cp = window.Craft?.cp;

    if (cp && window.$) {
      cp.$notificationContainer = window.$(this);
      cp.$notificationHeading = window.$('#cp-notification-heading', this);
    }
  }
}

if (!customElements.get('cp-messages')) {
  customElements.define('cp-messages', CpMessages);
}

declare global {
  interface HTMLElementTagNameMap {
    'cp-messages': CpMessages;
  }
}

/**
 * Focuses an element, making one that can't normally take focus focusable
 * until it loses it. Returns whether it took focus, which a hidden one can't.
 */
function focusTemporarily(element: HTMLElement): boolean {
  const added = !element.hasAttribute('tabindex') && element.tabIndex < 0;
  if (added) {
    element.tabIndex = -1;
  }
  element.focus();
  const focused = document.activeElement === element;
  if (added && !focused) {
    element.removeAttribute('tabindex');
  } else if (added) {
    element.addEventListener(
      'blur',
      () => element.removeAttribute('tabindex'),
      {
        once: true,
      }
    );
  }

  return focused;
}

/**
 * The "go to messages" shortcut's keys, named as screen readers read them:
 * Alt is Option on Apple platforms.
 */
function shortcutWords(): string {
  const [alt, shift, key] = GO_TO_MESSAGES_KEYS;

  return [
    detectPlatform() === 'mac' ? t('Option') : t(alt!),
    t(shift!),
    key,
  ].join(' ');
}
