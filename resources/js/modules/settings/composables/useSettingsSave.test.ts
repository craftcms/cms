import {effectScope, ref} from 'vue';
import {type InertiaForm, useForm} from '@inertiajs/vue3';
import {afterEach, beforeEach, describe, expect, it, vi} from 'vite-plus/test';
import {
  useSettingsSave,
  type SettingsSaveDependencies,
  type UseSettingsSaveOptions,
} from './useSettingsSave';
import type {SlideoutSaveResult} from '@/common/slideouts';

const layers = vi.hoisted(() => ({top: null as null | {element: HTMLElement}}));
vi.mock('@/common/slideouts/panel-stack', () => ({
  topStackedPanel: () => layers.top,
}));
const broadcast = vi.hoisted(() => vi.fn());
vi.mock('@/common/craft/broadcast', () => ({broadcast}));
const showError = vi.hoisted(() => vi.fn());
vi.mock('@/modules/messages/messages', async (importOriginal) => ({
  ...(await importOriginal<Record<string, unknown>>()),
  showError,
}));

const httpRequest = vi.fn();
const routerReload = vi.fn();
let slideout: SettingsSaveDependencies['slideout'] = null;
const elevated = {require: vi.fn()};
const redirectUrl = ref<string>();

interface TestFormData {
  name: string;
  fieldLayout?: string;
}

function dependencies(): SettingsSaveDependencies {
  return {
    request: httpRequest,
    reload: routerReload,
    elevatedSession: elevated,
    slideout,
    redirectUrl,
  };
}

function makeForm(
  data: TestFormData = {name: 'Widgets'}
): InertiaForm<TestFormData> {
  const form = useForm<TestFormData>(data);

  Object.assign(form, {
    clearErrors: vi.fn(() => {
      form.errors = {};
      return form;
    }),
    setError: vi.fn((errors: Record<string, string>) => {
      form.errors = errors;
      return form;
    }),
    transform: vi.fn(() => form),
    submit: vi.fn(),
  });

  return form;
}

const action = () => ({url: '/admin/entry-types/save', method: 'post'});

function useTestSettingsSave(
  form: InertiaForm<TestFormData>,
  options: UseSettingsSaveOptions<TestFormData> = {}
) {
  return useSettingsSave(form, action, options, dependencies());
}

let scope: ReturnType<typeof effectScope>;

function run<T>(fn: () => T): T {
  scope = effectScope();

  const result = scope.run(fn);
  if (result === undefined)
    throw new Error('Expected the effect scope callback to run.');

  return result;
}

beforeEach(() => {
  layers.top = null;
  httpRequest.mockReset().mockResolvedValue({data: {message: 'Saved.'}});
  routerReload.mockReset();
  redirectUrl.value = undefined;
  elevated.require.mockReset().mockResolvedValue(true);
  slideout = {
    instance: {containerId: 'slideout-1'},
    close: vi.fn(),
    reload: vi.fn(async () => {}),
    // Nobody listening, so the panel falls back to reloading the page behind.
    saved: vi.fn((_result?: SlideoutSaveResult) => false),
  };
});

afterEach(() => scope?.stop());

describe('save shortcut with an open editor', () => {
  it.each([false, true])(
    'only saves the page when no panel is open (legacy panel open: %s)',
    (panelOpen) => {
      slideout = null;
      const form = makeForm();
      run(() => useTestSettingsSave(form));
      layers.top = panelOpen ? {element: document.createElement('div')} : null;

      document.dispatchEvent(
        new KeyboardEvent('keydown', {key: 's', ctrlKey: true})
      );

      expect(form.submit).toHaveBeenCalledTimes(panelOpen ? 0 : 1);
      expect(httpRequest).not.toHaveBeenCalled();
    }
  );

  it('routes one Ctrl+S to the top slideout, never the owner page', async () => {
    const ownerForm = makeForm();
    const childForm = makeForm();
    const ownerScope = effectScope();
    slideout = null;
    ownerScope.run(() => useTestSettingsSave(ownerForm));
    const childScope = effectScope();
    slideout = {
      instance: {containerId: 'child'},
      close: vi.fn(),
      reload: vi.fn(async () => {}),
      saved: vi.fn(() => true),
    };
    childScope.run(() => useTestSettingsSave(childForm));
    const element = document.createElement('div');
    element.dataset.slideoutId = 'child';
    layers.top = {element};

    try {
      document.dispatchEvent(
        new KeyboardEvent('keydown', {key: 's', ctrlKey: true})
      );
      await vi.waitFor(() => expect(httpRequest).toHaveBeenCalledOnce());
      expect(ownerForm.submit).not.toHaveBeenCalled();
    } finally {
      ownerScope.stop();
      childScope.stop();
    }
  });
});

describe('useSettingsSave in a slideout', () => {
  it('posts directly instead of making an Inertia visit', async () => {
    const form = makeForm();
    const {save} = run(() => useTestSettingsSave(form));

    save();
    await vi.waitFor(() => expect(httpRequest).toHaveBeenCalled());

    // An Inertia visit would replace the page behind the panel.
    expect(form.submit).not.toHaveBeenCalled();

    const request = httpRequest.mock.calls[0];
    if (!request) throw new Error('Expected the slideout request.');
    const req = request[0];
    expect(req.url).toBe('/admin/entry-types/save');
    expect(req.method).toBe('post');
    expect(req.headers['X-Craft-Container-Id']).toBe('slideout-1');
  });

  it('never sends a redirect — a slideout closes instead of navigating', async () => {
    const {save} = run(() => useTestSettingsSave(makeForm()));

    save();
    await vi.waitFor(() => expect(httpRequest).toHaveBeenCalled());

    const request = httpRequest.mock.calls[0];
    if (!request) throw new Error('Expected the slideout request.');
    expect(request[0].data).not.toHaveProperty('redirect');
  });

  it('applies the transform to the payload', async () => {
    const form = makeForm({name: 'Widgets'});
    const {save} = run(() =>
      useTestSettingsSave(form, {
        transform: (data: TestFormData) => ({...data, fieldLayout: '[]'}),
      })
    );

    save();
    await vi.waitFor(() => expect(httpRequest).toHaveBeenCalled());

    expect(httpRequest.mock.calls[0]![0].data).toMatchObject({
      name: 'Widgets',
      fieldLayout: '[]',
    });
  });

  it('closes the panel and refreshes the page behind on success', async () => {
    const close = vi.fn();
    slideout = {
      instance: {containerId: 'slideout-1'},
      close,
      reload: vi.fn(async () => {}),
      saved: vi.fn(() => false),
    };
    const form = makeForm();
    const {save} = run(() => useTestSettingsSave(form));

    save();
    await vi.waitFor(() => expect(routerReload).toHaveBeenCalled());

    expect(close).toHaveBeenCalled();
    expect(form.processing).toBe(false);
  });

  it('keeps the panel open for save-and-continue', async () => {
    const close = vi.fn();
    slideout = {
      instance: {containerId: 'slideout-1'},
      close,
      reload: vi.fn(async () => {}),
      saved: vi.fn(() => false),
    };
    const {save} = run(() => useTestSettingsSave(makeForm()));

    save({redirect: false});
    await vi.waitFor(() => expect(routerReload).toHaveBeenCalled());

    expect(close).not.toHaveBeenCalled();
  });

  /**
   * As after an Inertia visit, the screen gets the saved props while the form
   * is still processing, so `onSuccess` can take them as what was saved.
   */
  it.each([
    {redirect: false, reloads: true},
    {redirect: true, reloads: false},
  ])(
    'reloads a panel the save keeps open before onSuccess (%o)',
    async ({redirect, reloads}) => {
      const form = makeForm();
      const events: string[] = [];
      slideout = {
        instance: {containerId: 'slideout-1'},
        close: vi.fn(() => events.push('close')),
        reload: vi.fn(async (options) => {
          events.push(`reload ${JSON.stringify(options)} ${form.processing}`);
        }),
        saved: vi.fn(() => true),
      };
      const {save} = run(() =>
        useTestSettingsSave(form, {
          reloadKeptOpen: () => true,
          onSuccess: () => events.push(`success ${form.processing}`),
        })
      );

      save({redirect});
      await vi.waitFor(() => expect(form.processing).toBe(false));

      expect(events).toEqual(
        reloads
          ? ['reload {"preserveState":true} true', 'success true']
          : ['success true', 'close']
      );
    }
  );

  it('loads a panel afresh when reloading it after the save fails', async () => {
    const reload = vi
      .fn()
      .mockRejectedValueOnce(new Error('Offline'))
      .mockResolvedValue(undefined);
    slideout = {
      instance: {containerId: 'slideout-1'},
      close: vi.fn(),
      reload,
      saved: vi.fn(() => true),
    };
    const onSuccess = vi.fn();
    const form = makeForm();
    const {save} = run(() =>
      useTestSettingsSave(form, {reloadKeptOpen: () => true, onSuccess})
    );

    save({redirect: false});
    await vi.waitFor(() => expect(reload).toHaveBeenCalledTimes(2));

    expect(reload.mock.calls).toEqual([[{preserveState: true}], []]);
    expect(onSuccess).toHaveBeenCalledOnce();
    expect(form.processing).toBe(false);
  });

  /**
   * An opener that registered `onSaved` refreshes itself, and knows better than
   * the panel does what needs refreshing — so the blanket reload is skipped.
   */
  it('leaves refreshing to the opener when it handles the save', async () => {
    const saved = vi.fn((_result?: SlideoutSaveResult) => true);
    const close = vi.fn();
    slideout = {
      instance: {containerId: 'slideout-1'},
      close,
      reload: vi.fn(async () => {}),
      saved,
    };

    const {save} = run(() => useTestSettingsSave(makeForm()));

    save();
    await vi.waitFor(() => expect(saved).toHaveBeenCalled());

    const savedCall = saved.mock.calls[0];
    if (!savedCall) throw new Error('Expected the slideout saved callback.');
    expect(savedCall[0]).toEqual({data: {message: 'Saved.'}});
    expect(routerReload).not.toHaveBeenCalled();
    expect(close).toHaveBeenCalled();
  });

  it('maps a 400 validation failure onto the form', async () => {
    // `asJsonFailure()` answers 400 — not Laravel's usual 422 — and sends
    // `{field: [message, …]}`, which has to flatten to one message per field
    // to match the full-page path.
    httpRequest.mockRejectedValue({
      isHttpError: true,
      response: {status: 400, data: {errors: {name: ['Name is required.']}}},
    });

    const form = makeForm();
    const {save} = run(() => useTestSettingsSave(form));

    save();
    await vi.waitFor(() =>
      expect(form.errors).toEqual({name: 'Name is required.'})
    );

    expect(form.errors).toEqual({name: 'Name is required.'});
    expect(form.processing).toBe(false);
    // A failed save must not close the panel or discard the user's input.
    expect(routerReload).not.toHaveBeenCalled();
  });

  it('retries once behind an elevated session on 423', async () => {
    httpRequest
      .mockRejectedValueOnce({isHttpError: true, response: {status: 423}})
      .mockResolvedValueOnce({data: {message: 'Saved.'}});

    const {save} = run(() =>
      useTestSettingsSave(makeForm(), {elevatedFields: '*'})
    );

    save();
    await vi.waitFor(() => expect(httpRequest).toHaveBeenCalledTimes(2));

    expect(elevated.require).toHaveBeenCalled();
  });
});

describe('useSettingsSave on a full page', () => {
  beforeEach(() => {
    slideout = null;
  });

  it('still makes an ordinary Inertia visit', async () => {
    const form = makeForm();
    const {save} = run(() => useTestSettingsSave(form));

    save();

    expect(form.submit).toHaveBeenCalled();
    expect(httpRequest).not.toHaveBeenCalled();
  });

  /**
   * A failure flashed to the session goes to whichever request the session
   * makes next, so when several tabs fail at once, some get none and take the
   * page that follows for a successful save, losing the input. The failure
   * comes back in the save's own response instead.
   */
  it('keeps the input and shows the errors from the failed save’s own response', () => {
    const form = makeForm({name: 'Unsaved'});
    const onError = vi.fn();
    const {save} = run(() => useTestSettingsSave(form, {onError}));

    save();

    const options = vi.mocked(form.submit).mock.calls[0]![1] as any;
    expect(options.headers).toEqual({'X-Craft-Json-Failure': '1'});

    const handled = options.onHttpException({
      status: 400,
      // The draft a failed save still writes, for the other tabs.
      headers: {'x-craft-broadcast': '[{"event":"saveElement","id":5}]'},
      data: {
        message: 'Couldn’t save.',
        messages: [{type: 'error', message: 'Couldn’t save.'}],
        errors: {name: ['Name is taken.', 'Name is too long.']},
        invalidNestedElementIds: [4],
      },
    });

    expect(handled).toBe(false);
    expect(broadcast).toHaveBeenCalledWith({event: 'saveElement', id: 5});
    expect(form.errors).toEqual({name: 'Name is taken.'});
    expect(form.name).toBe('Unsaved');
    // One message per field, as Inertia gives a failure on the next page.
    expect(onError).toHaveBeenCalledWith({
      errors: {name: 'Name is taken.'},
      invalidNestedElementIds: [4],
    });

    // A failed `validate()` answers 422, and anything else, such as an HTML
    // error page, still goes to Inertia's own handling.
    expect(
      options.onHttpException({
        status: 422,
        headers: {},
        data: {errors: {name: ['Name is required.']}},
      })
    ).toBe(false);
    expect(form.errors).toEqual({name: 'Name is required.'});
    expect(
      options.onHttpException({status: 500, headers: {}, data: '<html>'})
    ).toBeUndefined();

    // A bare message is an error, and a body with nothing to show is left
    // to Inertia.
    expect(
      options.onHttpException({
        status: 400,
        headers: {},
        data: {message: 'Couldn’t delete.'},
      })
    ).toBe(false);
    expect(showError).toHaveBeenCalledWith('Couldn’t delete.');
    expect(
      options.onHttpException({status: 400, headers: {}, data: {}})
    ).toBeUndefined();
  });

  it('preserves validation errors when redirecting and page state when continuing', () => {
    redirectUrl.value = '/admin/entry-types';
    const redirectingForm = makeForm();
    const continuingForm = makeForm();
    const {save: saveAndRedirect} = run(() =>
      useTestSettingsSave(redirectingForm)
    );
    const {save: saveAndContinue} = useTestSettingsSave(continuingForm);

    saveAndRedirect();
    saveAndContinue({redirect: false});

    expect(redirectingForm.submit).toHaveBeenCalledWith(
      action(),
      expect.objectContaining({preserveState: 'errors'})
    );
    expect(continuingForm.submit).toHaveBeenCalledWith(
      action(),
      expect.objectContaining({replace: true})
    );
  });

  /** The submitted payload, as the composable's `transform` builds it. */
  function submittedData(
    form: ReturnType<typeof makeForm>
  ): Partial<TestFormData> & {redirect?: string} {
    const call = vi.mocked(form.transform).mock.calls[0];
    if (!call) throw new Error('Expected a form transform callback.');
    const result: Partial<TestFormData> & {redirect?: string} = {};
    Object.assign(result, call[0](form.data()));

    return result;
  }

  it('sends the screen’s redirect when the save asked for one', () => {
    redirectUrl.value = '/admin/entry-types';

    const form = makeForm();
    const {save} = run(() => useTestSettingsSave(form));

    save();

    expect(submittedData(form).redirect).toBe('/admin/entry-types');
  });

  /**
   * `save({redirect: false})` means "don't layer this screen's redirect on
   * top" — not "drop the one the caller supplied". The element editor's
   * "Create a draft" rides on that: its own redirect points at the draft it
   * creates, so clobbering it strands the user on the canonical element.
   */
  it('keeps a redirect the caller’s transform supplied', () => {
    redirectUrl.value = '/admin/entry-types';

    const form = makeForm();
    const {save} = run(() =>
      useTestSettingsSave(form, {
        transform: (data) => ({...data, redirect: 'encrypted-cp-edit-url'}),
      })
    );

    save({redirect: false});

    expect(submittedData(form).redirect).toBe('encrypted-cp-edit-url');
  });

  it('sends no redirect at all for a plain save-and-continue', () => {
    redirectUrl.value = '/admin/entry-types';

    const form = makeForm();
    const {save} = run(() => useTestSettingsSave(form));

    save({redirect: false});

    expect(submittedData(form)).not.toHaveProperty('redirect');
  });
});

// https://github.com/craftcms/cms/issues/1972
describe('repeated saves', () => {
  it('ignores saves on a full page while the first is processing', () => {
    slideout = null;
    const form = makeForm();
    // Inertia marks the form as processing once the visit starts.
    vi.mocked(form.submit).mockImplementation(() => {
      form.processing = true;
    });
    const {save} = run(() => useTestSettingsSave(form));

    save();
    save({redirect: false});

    expect(form.submit).toHaveBeenCalledOnce();

    form.processing = false;
    save();

    expect(form.submit).toHaveBeenCalledTimes(2);
  });

  it('ignores saves in a slideout while the first is processing', async () => {
    let respond!: (value: unknown) => void;
    httpRequest.mockReturnValueOnce(
      new Promise((resolve) => (respond = resolve))
    );
    const {save} = run(() => useTestSettingsSave(makeForm()));

    save();
    save();
    respond({data: {message: 'Saved.'}});
    await vi.waitFor(() => expect(slideout!.close).toHaveBeenCalled());

    expect(httpRequest).toHaveBeenCalledOnce();
  });

  it('ignores saves while the first is still preparing', async () => {
    let ready!: (value: boolean) => void;
    const prepare = vi.fn(
      () => new Promise<boolean>((resolve) => (ready = resolve))
    );
    const {save} = run(() => useTestSettingsSave(makeForm(), {prepare}));

    save();
    save();
    ready(true);
    await vi.waitFor(() => expect(httpRequest).toHaveBeenCalled());

    expect(prepare).toHaveBeenCalledOnce();
    expect(httpRequest).toHaveBeenCalledOnce();
  });

  it('ignores saves while a password confirmation is pending', async () => {
    let confirm!: (value: boolean) => void;
    elevated.require.mockImplementation(
      () => new Promise<boolean>((resolve) => (confirm = resolve))
    );
    const {save} = run(() =>
      useTestSettingsSave(makeForm(), {
        passwordConfirmation: {required: () => true},
      })
    );

    // Cancelling the confirmation lets the next save ask again.
    save();
    save();
    confirm(false);
    await vi.waitFor(() => {
      save();
      expect(elevated.require).toHaveBeenCalledTimes(2);
    });

    save();
    confirm(true);
    await vi.waitFor(() => expect(httpRequest).toHaveBeenCalled());

    expect(elevated.require).toHaveBeenCalledTimes(2);
    expect(httpRequest).toHaveBeenCalledOnce();
  });
});
