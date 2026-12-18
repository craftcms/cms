import {afterEach, beforeEach, expect, it, vi} from 'vite-plus/test';
import {AssetMover} from './asset-mover';

const post = vi.hoisted(() => vi.fn());
const showError = vi.hoisted(() => vi.fn());

vi.mock('@craftcms/ui/utilities/api/actionClient', () => ({
  actionClient: {post},
}));

vi.mock('@/modules/messages/messages', () => ({
  showError,
  showNotice: vi.fn(),
}));

vi.mock('@/modules/queue/queue', () => ({
  QueueService: {getInstance: () => ({runQueue: vi.fn()})},
}));

const transferList = Array.from({length: 12}, (_, assetId) => ({
  assetId,
  folderId: 30,
  force: true,
}));

beforeEach(() => {
  post.mockReset();
  showError.mockReset();
  (window as any).Craft = {
    elementIndex: {
      setIndexBusy: vi.fn(),
      _positionProgressBar: vi.fn(),
      setIndexAvailable: vi.fn(),
      progressBar: {
        resetProgressBar: vi.fn(),
        setItemCount: vi.fn(),
        showProgressBar: vi.fn(),
        hideProgressBar: vi.fn(),
        incrementProcessedItemCount: vi.fn(),
        updateProgressBar: vi.fn(),
      },
      promptHandler: {resetPrompts: vi.fn(), getPromptCount: () => 0},
    },
  };
});

afterEach(() => {
  delete (window as any).Craft;
});

function respond(failMoveAsset: (assetId: number) => unknown) {
  let inFlight = 0;
  let maxInFlight = 0;

  post.mockImplementation(async (action: string, params: any) => {
    inFlight++;
    maxInFlight = Math.max(maxInFlight, inFlight);
    await new Promise((resolve) => setTimeout(resolve));
    inFlight--;

    if (action === 'assets/move-folder') {
      return {data: {transferList, newFolderId: 31}};
    }

    if (action === 'assets/move-asset') {
      const failure = failMoveAsset(params.assetId);
      if (failure) {
        throw failure;
      }
    }

    return {data: {}};
  });

  return () => maxInFlight;
}

it('keeps the source folder when file moves fail without a JSON error', async () => {
  respond((assetId) => {
    switch (assetId) {
      case 3:
        return new Error('Network Error');
      case 4:
        return {response: {status: 504, data: '<html>Gateway Timeout</html>'}};
      default:
        return null;
    }
  });

  await expect(new AssetMover().moveFolders([11], 30)).resolves.toBe(0);

  expect(post.mock.calls.map(([action]) => action)).not.toContain(
    'assets/delete-folder'
  );
  expect(showError).toHaveBeenCalledOnce();
});

it('deletes the source folder once its files have moved, a few requests at a time', async () => {
  const maxInFlight = respond(() => null);

  await expect(new AssetMover().moveFolders([11], 30)).resolves.toBe(1);

  expect(post).toHaveBeenLastCalledWith('assets/delete-folder', {
    folderId: 11,
  });
  expect(maxInFlight()).toBe(AssetMover.maxConcurrentRequests);
  expect(showError).not.toHaveBeenCalled();
});
