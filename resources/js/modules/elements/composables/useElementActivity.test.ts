import {createApp, defineComponent, ref} from 'vue';
import {afterEach, beforeEach, describe, expect, it, vi} from 'vite-plus/test';
import {useElementActivity} from './useElementActivity';

const {postSpy} = vi.hoisted(() => ({postSpy: vi.fn()}));

vi.mock('@craftcms/ui', () => ({
  actionClient: {post: postSpy},
}));

describe('useElementActivity', () => {
  let app: ReturnType<typeof createApp>;
  let container: HTMLElement;

  /** What the canonical element reads as, before anyone touches anything. */
  const canonicalStamp = 1000;

  beforeEach(() => {
    postSpy.mockReset();
    postSpy.mockResolvedValue({
      data: {
        activity: [],
        updatedTimestamp: canonicalStamp,
        canonicalUpdatedTimestamp: canonicalStamp,
      },
    });
  });

  afterEach(() => {
    app?.unmount();
    container?.remove();
  });

  function mount(overrides: Record<string, any> = {}) {
    let activity!: ReturnType<typeof useElementActivity>;

    container = document.createElement('div');
    document.body.append(container);
    app = createApp(
      defineComponent({
        setup() {
          activity = useElementActivity({
            url: '/actions/elements/recent-activity',
            elementType: 'craft\\elements\\Entry',
            elementId: 12,
            draftId: () => null,
            siteId: 1,
            isProvisionalDraft: () => false,
            updatedTimestamps: {
              element: canonicalStamp,
              canonical: canonicalStamp,
            },
            ...overrides,
          });

          return () => null;
        },
      })
    );
    app.mount(container);

    return activity;
  }

  it('reports a change made elsewhere', async () => {
    const activity = mount();

    postSpy.mockResolvedValue({
      data: {
        activity: [],
        updatedTimestamp: canonicalStamp + 60,
        canonicalUpdatedTimestamp: canonicalStamp + 60,
      },
    });

    await activity.poll();

    expect(activity.isStale.value).toBe(true);
    expect(activity.staleType.value).toBe('element');
  });

  it('ignores stamps from the user’s own nested element saves', async () => {
    const activity = mount();

    // Saving a nested entry in a slideout bumps the owner's stamps
    postSpy.mockResolvedValue({
      data: {
        activity: [],
        updatedTimestamp: canonicalStamp + 60,
        canonicalUpdatedTimestamp: canonicalStamp + 60,
        updatedBySelf: true,
        canonicalUpdatedBySelf: true,
      },
    });
    await activity.poll();

    expect(activity.isStale.value).toBe(false);

    // A later change by someone else is still reported
    postSpy.mockResolvedValue({
      data: {
        activity: [],
        updatedTimestamp: canonicalStamp + 120,
        canonicalUpdatedTimestamp: canonicalStamp + 120,
      },
    });
    await activity.poll();

    expect(activity.isStale.value).toBe(true);
  });

  it('stays quiet while nothing changes', async () => {
    const activity = mount();

    await activity.poll();

    expect(activity.isStale.value).toBe(false);
  });

  /**
   * The regression: autosave creates a provisional draft partway through a
   * session and re-baselines against *its* timestamp. A poll that kept asking
   * about the canonical would compare the two and report a change the user
   * made themselves.
   */
  it('follows the provisional draft autosave creates', async () => {
    const draftId = ref<number | null>(null);
    const draftStamp = canonicalStamp + 30;

    const activity = mount({
      draftId: () => draftId.value,
      isProvisionalDraft: () => draftId.value !== null,
    });

    // Autosave creates the draft and hands back its stamps. The save reports
    // the same instant the poll reads back, so the stamp carries over as is.
    draftId.value = 99;
    activity.rebase({element: draftStamp, canonical: canonicalStamp});

    postSpy.mockImplementation(
      (_url: string, payload: Record<string, any>) => ({
        data: {
          activity: [],
          // The server answers for whichever element the poll identified.
          updatedTimestamp:
            payload.draftId === 99 ? draftStamp : canonicalStamp,
          canonicalUpdatedTimestamp: canonicalStamp,
        },
      })
    );

    await activity.poll();

    expect(postSpy).toHaveBeenLastCalledWith(
      '/actions/elements/recent-activity',
      expect.objectContaining({draftId: 99, provisional: 1})
    );
    expect(activity.isStale.value).toBe(false);
  });

  it('reports a change to the draft made elsewhere', async () => {
    const draftStamp = canonicalStamp + 30;
    const activity = mount({
      draftId: () => 99,
      isProvisionalDraft: () => false,
    });

    activity.rebase({element: draftStamp, canonical: canonicalStamp});

    postSpy.mockResolvedValue({
      data: {
        activity: [],
        updatedTimestamp: draftStamp + 60,
        canonicalUpdatedTimestamp: canonicalStamp,
      },
    });

    await activity.poll();

    expect(activity.isStale.value).toBe(true);
    expect(activity.staleType.value).toBe('element');
  });

  it('still reports an upstream change to the canonical while on a draft', async () => {
    const draftStamp = canonicalStamp + 30;
    const activity = mount({
      draftId: () => 99,
      isProvisionalDraft: () => true,
    });

    activity.rebase({element: draftStamp, canonical: canonicalStamp});

    postSpy.mockResolvedValue({
      data: {
        activity: [],
        updatedTimestamp: draftStamp,
        canonicalUpdatedTimestamp: canonicalStamp + 120,
      },
    });

    await activity.poll();

    expect(activity.isStale.value).toBe(true);
    expect(activity.staleType.value).toBe('canonical');
  });

  /**
   * A failed save can write the draft without the screen loading anything, so
   * the stamps it left are adopted rather than reported. A notice already
   * showing stays.
   */
  it('adopts stamps without reporting them, keeping a notice already shown', async () => {
    const draftStamp = canonicalStamp + 30;
    const activity = mount({draftId: () => 99, isProvisionalDraft: () => true});
    activity.rebase({element: draftStamp, canonical: canonicalStamp});

    postSpy.mockResolvedValue({
      data: {
        activity: [],
        updatedTimestamp: draftStamp + 10,
        canonicalUpdatedTimestamp: canonicalStamp,
      },
    });
    await activity.poll({adopt: true});
    await activity.poll();
    expect(activity.isStale.value).toBe(false);

    postSpy.mockResolvedValue({
      data: {
        activity: [],
        updatedTimestamp: draftStamp + 10,
        canonicalUpdatedTimestamp: canonicalStamp + 120,
      },
    });
    await activity.poll();
    expect(activity.staleType.value).toBe('canonical');

    postSpy.mockResolvedValue({
      data: {
        activity: [],
        updatedTimestamp: draftStamp + 20,
        canonicalUpdatedTimestamp: canonicalStamp + 120,
      },
    });
    await activity.poll({adopt: true});
    expect(activity.staleType.value).toBe('canonical');
  });

  it('reports a change to the canonical first seen while adopting', async () => {
    const draftStamp = canonicalStamp + 30;
    const activity = mount({draftId: () => 99, isProvisionalDraft: () => true});
    activity.rebase({element: draftStamp, canonical: canonicalStamp});

    postSpy.mockResolvedValue({
      data: {
        activity: [],
        updatedTimestamp: draftStamp + 10,
        canonicalUpdatedTimestamp: canonicalStamp + 120,
      },
    });
    await activity.poll({adopt: true});

    expect(activity.staleType.value).toBe('canonical');
  });

  it('adopts both stamps of an unpublished draft, which is its own canonical', async () => {
    const draftStamp = canonicalStamp + 30;
    const activity = mount({draftId: () => 99});
    activity.rebase({element: draftStamp, canonical: draftStamp});

    postSpy.mockResolvedValue({
      data: {
        activity: [],
        updatedTimestamp: draftStamp + 10,
        canonicalUpdatedTimestamp: draftStamp + 10,
        canonicalIsElement: true,
      },
    });
    await activity.poll({adopt: true});
    await activity.poll();

    expect(activity.isStale.value).toBe(false);
  });

  it('has polls made while adopting wait for it', async () => {
    const draftStamp = canonicalStamp + 30;
    const activity = mount({draftId: () => 99, isProvisionalDraft: () => true});
    activity.rebase({element: draftStamp, canonical: canonicalStamp});

    let release!: () => void;
    postSpy.mockReturnValueOnce(
      new Promise((resolve) => {
        release = () =>
          resolve({
            data: {
              activity: [],
              updatedTimestamp: draftStamp + 10,
              canonicalUpdatedTimestamp: canonicalStamp,
            },
          });
      })
    );

    const calls = postSpy.mock.calls.length;
    const adopting = activity.poll({adopt: true});
    const interval = activity.poll();
    release();
    await Promise.all([adopting, interval]);

    expect(postSpy).toHaveBeenCalledTimes(calls + 1);
    expect(activity.isStale.value).toBe(false);
  });

  /**
   * A poll that was already in flight when the screen saved describes the
   * state before that save, so its stamps would read as someone else's change.
   */
  it('discards a poll that was in flight when the screen saved', async () => {
    const activity = mount({draftId: () => 99});
    const draftStamp = canonicalStamp + 30;

    let release!: () => void;
    postSpy.mockReturnValue(
      new Promise((resolve) => {
        release = () =>
          resolve({
            data: {
              activity: [],
              // Pre-save state, which no longer matches the saved element.
              updatedTimestamp: canonicalStamp,
              canonicalUpdatedTimestamp: canonicalStamp,
            },
          });
      })
    );

    const inFlight = activity.poll();

    activity.rebase({element: draftStamp, canonical: canonicalStamp});

    release();
    await inFlight;

    expect(activity.isStale.value).toBe(false);

    // …and the discarded response didn't become the baseline either.
    postSpy.mockResolvedValue({
      data: {
        activity: [],
        updatedTimestamp: draftStamp,
        canonicalUpdatedTimestamp: canonicalStamp,
      },
    });

    await activity.poll();

    expect(activity.isStale.value).toBe(false);
  });
});
