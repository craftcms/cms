import type {LitElement} from 'lit';
import {property, state} from 'lit/decorators.js';
import {
  type ActionFeedback,
  type BaseAction,
  type ActionStateData,
  normalizeAction,
  runAction,
} from '@src/actions';
import {type AsyncState, AsyncStates} from '@src/types';

// eslint-disable-next-line @typescript-eslint/no-explicit-any
type Constructor<T = object> = new (...args: any[]) => T;

/** The action surface the mixin adds to a host element. */
export interface ActionableHost {
  /**
   * The action to run when the host is activated.
   *
   * A raw JSON string is accepted too: Vue's in-DOM compiler sets attribute
   * values as string properties on an upgraded element, so an element written
   * in a template arrives with a string where one written in JS has an object.
   */
  action: BaseAction | string | null;
  feedback: ActionFeedback | null;
  feedbackDuration: number;
  /** Idle / loading / success / error for the in-flight action. */
  actionState: AsyncState;
  /** Transient message surfaced during feedback (e.g. an error). */
  feedbackMessage: string | null;
  /** Run {@link action} now, driving state + emitting `craft-state-change`. */
  triggerAction(sourceEvent?: Event): Promise<void>;
  setActionState(state: AsyncState, detail?: ActionStateData): void;
}

/**
 * Adds a declarative `action` to any Lit element: clicking the host runs the
 * action through {@link runAction}, tracking idle/loading/success/error state,
 * surfacing feedback, and emitting a bubbling `craft-state-change` event so an
 * ancestor (menu, toolbar) can react. This is the shared implementation behind
 * `craft-action-item` and `craft-button` — components read `actionState` /
 * `feedbackMessage` to render their own spinners/checks.
 *
 * The host's own `disabled` (if any) is respected: a disabled host swallows the
 * click without running the action.
 */
export const Actionable = <T extends Constructor<LitElement>>(Base: T) => {
  class ActionableElement extends Base {
    @property({type: Object}) action: BaseAction | string | null = null;
    @property({type: Object}) feedback: ActionFeedback | null = null;
    @property({type: Number, attribute: 'feedback-duration'})
    feedbackDuration: number = 1000;

    // Reflected so it can be used as a CSS styling hook
    // (e.g. `:host([action-state='loading'])`), matching the built-in
    // `loading` attribute's centered-spinner treatment.
    @property({reflect: true, attribute: 'action-state'})
    actionState: AsyncState = AsyncStates.Idle;

    @state() feedbackMessage: string | null = null;

    /** Returns the element to idle once an action's feedback has shown. */
    #idleTimeout: ReturnType<typeof setTimeout> | null = null;

    override connectedCallback() {
      super.connectedCallback();
      this.addEventListener('click', this.#handleActionClick);
    }

    override disconnectedCallback() {
      this.removeEventListener('click', this.#handleActionClick);
      // A removed element has no feedback to clear, and its timer could
      // otherwise fire after its document is gone.
      this.#clearIdleTimeout();
      super.disconnectedCallback();
    }

    #clearIdleTimeout() {
      if (this.#idleTimeout !== null) {
        clearTimeout(this.#idleTimeout);
        this.#idleTimeout = null;
      }
    }

    #handleActionClick = (event: Event) => {
      // Respect a host-provided `disabled` (craft-button, craft-action-item):
      // a disabled host swallows the click whether or not it has an action.
      if ((this as unknown as {disabled?: boolean}).disabled) {
        event.preventDefault();
        return;
      }

      if (!normalizeAction(this.action)) {
        return;
      }

      // An element that both links somewhere and carries an action runs the
      // action rather than doing both.
      event.preventDefault();

      void this.triggerAction(event);
    };

    setActionState(state: AsyncState, detail: ActionStateData = {}) {
      this.actionState = state;
      this.feedbackMessage = detail.message ?? null;

      this.dispatchEvent(
        new CustomEvent('craft-state-change', {
          bubbles: true,
          composed: true,
          detail: {
            state,
            actionType: normalizeAction(this.action)?.type,
            ...detail,
          },
        })
      );
    }

    async triggerAction(sourceEvent?: Event) {
      const action = normalizeAction(this.action);

      if (!action) {
        return;
      }

      // A new run's feedback replaces the last one's, so its pending reset to
      // idle mustn't cut the new feedback short.
      this.#clearIdleTimeout();

      try {
        // The trigger lets an action target the element that ran it — a
        // confirm prompt anchors to it, a redirect can read its context.
        // Loading lasts only while a request is in flight, not while a
        // confirm dialog waits for an answer.
        const data = await runAction(action, {
          trigger: this,
          sourceEvent,
          onRequest: () =>
            this.setActionState(AsyncStates.Loading, this.feedback?.loading),
        });
        this.setActionState(AsyncStates.Success, {
          ...this.feedback?.success,
          ...(data ? {data} : {}),
        });
      } catch (error) {
        this.setActionState(AsyncStates.Error, {
          message: error instanceof Error ? error.message : undefined,
          ...(this.feedback?.error ?? {}),
        });
      } finally {
        this.#clearIdleTimeout();

        if (this.isConnected) {
          this.#idleTimeout = setTimeout(() => {
            this.#idleTimeout = null;
            this.setActionState(AsyncStates.Idle);
          }, this.feedbackDuration);
        } else {
          this.actionState = AsyncStates.Idle;
          this.feedbackMessage = null;
        }
      }
    }
  }

  // Cast through named types only (`ActionableHost` + `T`). Returning the
  // anonymous `ActionableElement` class directly would leak Lit's protected
  // members into consumers' declaration emit (TS4094).
  return ActionableElement as unknown as Constructor<ActionableHost> & T;
};
