import {expect, it, vi} from 'vite-plus/test';
import {router} from '@inertiajs/vue3';
import {
  appendIndexQuery,
  createDetachedIndexVisitor,
  createIndexVisitor,
} from './useElementIndexVisits';

vi.mock('@inertiajs/vue3', () => ({router: {visit: vi.fn()}}));

it.each([
  [
    'columns[]=plainText&columns[]=dropdown&columns[]=number',
    'columns[0]=plainText&columns[1]=dropdown&columns[2]=number',
  ],
  [
    'columns[0]=plainText&columns[]=dropdown&columns[]=number',
    'columns[0]=plainText&columns[1]=dropdown&columns[2]=number',
  ],
  [
    'columns[01]=plainText&columns[]=dropdown&columns[1]=number',
    'columns[01]=plainText&columns[0]=dropdown&columns[1]=number',
  ],
  ['constructor[]=a&constructor[]=b', 'constructor[0]=a&constructor[1]=b'],
])(
  'keeps every value of a list param in the page URL through a merge: %s',
  (columns, expected) => {
    window.history.replaceState(
      null,
      '',
      `/cp/entries?viewMode=table&${columns}`
    );
    const visitor = createIndexVisitor({
      url: (query = {}) => appendIndexQuery('/cp/entries', query),
    });

    visitor.merge({editable: true});
    window.history.replaceState(null, '', '/');

    expect(
      decodeURIComponent(vi.mocked(router).visit.mock.lastCall![0] as string)
    ).toBe(`/cp/entries?viewMode=table&${expected}&editable=true`);
  }
);

it('keeps its query locally rather than in the page URL', () => {
  const load = vi.fn().mockResolvedValue(true);
  const visitor = createDetachedIndexVisitor((query) => load(query), {
    source: 'admins',
  });

  expect(visitor.currentQuery()).toEqual({source: 'admins'});
  expect(window.location.search).toBe('');
});

it('loads a fresh payload instead of navigating', async () => {
  const load = vi.fn().mockResolvedValue(true);
  const visitor = createDetachedIndexVisitor((query) => load(query));

  visitor.merge({search: 'cat'});

  expect(load).toHaveBeenCalledWith({search: 'cat'});
});

it('merges into the existing query, replacing named keys', () => {
  const load = vi.fn().mockResolvedValue(true);
  const visitor = createDetachedIndexVisitor((query) => load(query), {
    source: 'admins',
    page: '2',
  });

  visitor.merge({search: 'cat'});

  expect(visitor.currentQuery()).toEqual({
    source: 'admins',
    page: '2',
    search: 'cat',
  });
});

it('drops a param set to null', () => {
  const load = vi.fn().mockResolvedValue(true);
  const visitor = createDetachedIndexVisitor((query) => load(query), {
    search: 'cat',
  });

  visitor.merge({search: null});

  expect(visitor.currentQuery()).toEqual({});
});

it('resets the page when asked, so a filter change starts at page 1', () => {
  const load = vi.fn().mockResolvedValue(true);
  const visitor = createDetachedIndexVisitor((query) => load(query), {
    page: '3',
    source: 'admins',
  });

  visitor.merge({search: 'cat'}, {resetPage: true});

  expect(visitor.currentQuery()).toEqual({source: 'admins', search: 'cat'});
});

it('strips bracketed forms of a replaced key', () => {
  const load = vi.fn().mockResolvedValue(true);
  const visitor = createDetachedIndexVisitor((query) => load(query), {
    'sort[0][field]': 'title',
    source: 'admins',
  });

  visitor.merge({sort: 'dateCreated'});

  expect(visitor.currentQuery()).toEqual({
    source: 'admins',
    sort: 'dateCreated',
  });
});

it('keeps structured values intact rather than stringifying them', async () => {
  const load = vi.fn().mockResolvedValue(true);
  const visitor = createDetachedIndexVisitor((query) => load(query));
  const sort = {0: {field: 'title', direction: 'asc'}};

  await visitor.visit({source: 'admins', sort});

  expect(load).toHaveBeenCalledWith({source: 'admins', sort});
  expect(visitor.currentQuery().sort).toEqual(sort);
});

it('carries the chosen source through a later sort or page change', async () => {
  const load = vi.fn().mockResolvedValue(true);
  const visitor = createDetachedIndexVisitor((query) => load(query));

  visitor.merge({source: 'section:news'}, {resetPage: true});

  const next = {...visitor.currentQuery(['sort']), sort: {0: {field: 'title'}}};
  await visitor.visit(next);

  expect(load).toHaveBeenLastCalledWith(
    expect.objectContaining({source: 'section:news'})
  );
});

it('keeps the last applied query when a newer request fails', async () => {
  let finishFirst!: (applied: boolean) => void;
  let failSecond!: (error: Error) => void;
  const first = new Promise<boolean>((resolve) => {
    finishFirst = resolve;
  });
  const second = new Promise<boolean>((_, reject) => {
    failSecond = reject;
  });
  const error = new Error('Index request failed');
  const load = vi.fn().mockReturnValueOnce(first).mockReturnValueOnce(second);
  const visitor = createDetachedIndexVisitor((query) => load(query));
  const initial = visitor.visit({search: 'foo'});
  const next = visitor.visit({search: 'foobar'});
  finishFirst(true);
  await initial;
  failSecond(error);
  await expect(next).rejects.toBe(error);

  expect(visitor.currentQuery()).toEqual({search: 'foo'});
});

it('cancels its Inertia visit in flight', () => {
  const cancel = vi.fn();
  vi.mocked(router).visit.mockImplementationOnce((_url, options) => {
    options?.onCancelToken?.({cancel});
  });
  const visitor = createIndexVisitor({url: () => '/cp/entries'});

  visitor.merge({page: 3});
  visitor.cancel?.();

  expect(cancel).toHaveBeenCalledOnce();
});

it('drops a cancelled request and keeps the last applied query', async () => {
  let isLoadCurrent: () => boolean = () => true;
  let finishLoad: () => void = () => {};
  const visitor = createDetachedIndexVisitor(
    (_query, isCurrent) =>
      new Promise<boolean>((resolve) => {
        isLoadCurrent = isCurrent;
        finishLoad = () => resolve(isCurrent());
      }),
    {page: '2'}
  );
  const onFinish = vi.fn();

  visitor.merge({page: '3'}, {onFinish});
  visitor.cancel?.();
  finishLoad();
  await Promise.resolve();
  await Promise.resolve();

  expect(isLoadCurrent()).toBe(false);
  expect(visitor.currentQuery()).toEqual({page: '2'});
  expect(onFinish).toHaveBeenCalledWith({completed: false});
});
