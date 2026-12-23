import {afterEach, expect, it, vi} from 'vite-plus/test';

const request = vi.hoisted(() => vi.fn());
const showMessagesFromResponse = vi.hoisted(() => vi.fn());
vi.mock('@craftcms/ui', () => ({actionClient: {request}}));
vi.mock('@/modules/messages/messages', () => ({showMessagesFromResponse}));

const {exportElementIndex} = await import('./export-element-index');

afterEach(() => {
  vi.restoreAllMocks();
  request.mockReset();
  showMessagesFromResponse.mockReset();
});

it('shows the message of an export queued to run in the background, rather than saving it', async () => {
  const click = vi.spyOn(HTMLAnchorElement.prototype, 'click');
  request.mockResolvedValue({
    data: new Blob(['{"message":"Exporting in the background."}']),
    headers: {'content-type': 'application/json'},
  });

  await exportElementIndex({}, 'csv', 'all');

  expect(showMessagesFromResponse).toHaveBeenCalledWith({
    message: 'Exporting in the background.',
  });
  expect(click).not.toHaveBeenCalled();
});

it('saves an export file under the name the server gives it, even a JSON file', async () => {
  let saved: string | undefined;
  vi.spyOn(HTMLAnchorElement.prototype, 'click').mockImplementation(function (
    this: HTMLAnchorElement
  ) {
    saved = this.download;
  });
  request.mockResolvedValue({
    data: new Blob(['[{"title":"Home"}]']),
    headers: {
      'content-type': 'application/json; charset=UTF-8',
      'content-disposition': 'attachment; filename=entries.json',
    },
  });

  await exportElementIndex({}, 'json', 'visible');

  expect(saved).toBe('entries.json');
  expect(showMessagesFromResponse).not.toHaveBeenCalled();
});
