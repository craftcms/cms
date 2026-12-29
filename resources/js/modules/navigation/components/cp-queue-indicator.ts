import {css, html, LitElement, nothing, type PropertyValues} from 'lit';
import {customElement, property} from 'lit/decorators.js';
import {JobStatus} from '@/modules/queue/types';
import type {JobInfo} from '@/modules/queue/types';

import '@craftcms/ui/components/progress/progress';
import {QueueService} from '@/modules/queue/queue';
import {getCpUrl} from '@/common/craft/url';

@customElement('cp-queue-indicator')
class CpQueueIndicator extends LitElement {
  static override styles = css`
    :host {
      display: contents;
    }

    :host(:not([visible])) {
      display: none;
    }

    /* Truncated to one line. Screen readers still read the whole description,
       and a collapsed nav's tooltip shows it all. Clipped only across: the nav
       item trims the label's box to its cap height, so clipping down too would
       cut off descenders. */
    :host(:not([icon-only])) .title {
      display: block;
      overflow: clip visible;
      text-overflow: ellipsis;
      white-space: nowrap;
    }

    .progress-label {
      display: block;
      font-size: 0.85em;
      opacity: 0.7;
    }
  `;

  @property({type: Object, attribute: 'displayed-job'})
  displayedJob: JobInfo | null = null;
  @property({type: Boolean, attribute: 'has-reserved-jobs'})
  hasReservedJobs: boolean = false;
  @property({type: Boolean, attribute: 'has-waiting-jobs'})
  hasWaitingJobs: boolean = false;
  /** Collapsed to a rail, like the nav's other items. */
  @property({type: Boolean, reflect: true, attribute: 'icon-only'})
  iconOnly: boolean = false;

  #queue: QueueService = QueueService.getInstance();

  override connectedCallback() {
    super.connectedCallback();

    // Use service's displayed job if we don't have one from props
    if (!this.displayedJob) {
      this.displayedJob = this.#queue.displayedJob;
    }

    this.#queue.addEventListener('job-update', this.#handleJobUpdate);
  }

  override disconnectedCallback() {
    super.disconnectedCallback();
    this.#queue.removeEventListener('job-update', this.#handleJobUpdate);
  }

  protected override updated(changedProperties: PropertyValues) {
    if (
      changedProperties.has('hasReservedJobs') ||
      changedProperties.has('hasWaitingJobs')
    ) {
      this.#updateQueue();
    }

    if (changedProperties.has('displayedJob')) {
      this.#updateVisibility();
    }
  }

  #handleJobUpdate = (event: Event) => {
    if (event instanceof CustomEvent) {
      this.displayedJob = event.detail.displayedJob;
    }
  };

  #updateQueue() {
    if (this.hasReservedJobs) {
      this.#queue.startTracking();
    } else if (this.hasWaitingJobs) {
      this.#queue.runQueue();
    }
  }

  #updateVisibility() {
    if (this.displayedJob) {
      this.setAttribute('visible', '');
    } else {
      this.removeAttribute('visible');
    }
  }

  get #progress(): number {
    if (!this.displayedJob) return 0;
    if (this.displayedJob.status.value === JobStatus.Failed) return 100;
    return this.displayedJob.progress ?? 0;
  }

  get #isFailed(): boolean {
    return this.displayedJob?.status.value === JobStatus.Failed;
  }

  get #queueManagerUrl(): string | null {
    if (!this.#queue.canAccessQueueManager) {
      return null;
    }

    return getCpUrl('utilities/queue-manager');
  }

  protected override render() {
    if (!this.displayedJob) {
      return nothing;
    }

    const url = this.#queueManagerUrl;

    return html`
      <!-- Collapsed, the job's details are only in the tooltip, so a row with
        no link is a button that keyboard users can focus to show it. -->
      <craft-nav-item
        .href=${url}
        ?icon-only=${this.iconOnly}
        ?button=${this.iconOnly && !url}
      >
        <craft-progress
          slot="prefix"
          progress=${this.#progress}
          ?failed=${this.#isFailed}
          label=${this.displayedJob.description || 'Queue'}
        ></craft-progress>
        <div class="label">
          <span class="title">${this.displayedJob.description}</span>
          ${
            this.displayedJob.progressLabel
              ? html`<span class="progress-label"
                  >${this.displayedJob.progressLabel}</span
                >`
              : nothing
          }
        </div>
      </craft-nav-item>
    `;
  }
}

export default CpQueueIndicator;
