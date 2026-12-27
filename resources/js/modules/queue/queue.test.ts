import {
  afterEach,
  beforeEach,
  describe,
  expect,
  onTestFinished,
  test,
  vi,
} from 'vite-plus/test';
import {QueueService} from './queue';
import {ConfigService} from '@craftcms/ui/services/Config';
import type {JobInfo, JobStatusKey} from './types';
import {JobStatus} from './types';

vi.mock('@craftcms/ui/utilities/api/http', async (importOriginal) => ({
  ...(await importOriginal<object>()),
  http: {
    post: vi.fn().mockResolvedValue({}),
    get: vi.fn().mockResolvedValue({data: {jobs: []}}),
  },
}));

// Mock ConfigService
vi.mock('@craftcms/ui/services/Config', () => ({
  ConfigService: {
    getInstance: vi.fn(() => ({
      getActionUrl: vi.fn(
        (path: string) => `https://example.com/actions/${path}`
      ),
    })),
  },
}));

describe('QueueService', () => {
  beforeEach(() => {
    QueueService.resetInstance();
    ConfigService.getInstance();
    vi.clearAllMocks();
  });

  afterEach(() => {
    QueueService.resetInstance();
  });

  describe('runQueue', () => {
    test('makes HTTP request and starts tracking when runAutomatically is true', async () => {
      const {http} = await import('@craftcms/ui/utilities/api/http');
      const postSpy = vi.spyOn(http, 'post');
      const queue = QueueService.getInstance();
      queue.initialize({runAutomatically: true});

      const startTrackingSpy = vi.spyOn(queue, 'startTracking');
      await queue.runQueue();

      expect(postSpy).toHaveBeenCalledWith(
        'https://example.com/actions/queue/run'
      );
      expect(startTrackingSpy).toHaveBeenCalledWith(false, true);
    });

    test('skips HTTP request but still tracks when runAutomatically is false', async () => {
      const {http} = await import('@craftcms/ui/utilities/api/http');
      const postSpy = vi.spyOn(http, 'post');
      const queue = QueueService.getInstance();
      queue.initialize({runAutomatically: false});

      const startTrackingSpy = vi.spyOn(queue, 'startTracking');
      await queue.runQueue();

      expect(postSpy).not.toHaveBeenCalled();
      expect(startTrackingSpy).toHaveBeenCalledWith(false, true);
    });
  });

  describe('startTracking', () => {
    test('does not restart after tracking is stopped mid-request', async () => {
      const {http, HttpCancelledError} =
        await import('@craftcms/ui/utilities/api/http');
      vi.mocked(http.get).mockImplementationOnce(
        (_url, config) =>
          new Promise((_resolve, reject) => {
            config!.signal!.addEventListener('abort', () =>
              reject(new HttpCancelledError({headers: {}}))
            );
          })
      );
      const queue = QueueService.getInstance();
      queue.initialize();
      queue.setJobData([createMockJob({id: 1, status: JobStatus.Reserved})]);

      vi.useFakeTimers();
      onTestFinished(() => {
        vi.useRealTimers();
      });
      queue.startTracking();
      queue.stopTracking();
      // Past the longest adaptive polling delay.
      await vi.advanceTimersByTimeAsync(60_000);

      expect(queue.isTracking).toBe(false);
      expect(http.get).toHaveBeenCalledOnce();
    });

    test('polls less often while the displayed job is unchanged', async () => {
      const stuckJob = createMockJob({id: 1, status: JobStatus.Reserved});

      const delays = await trackPollDelays([
        stuckJob,
        stuckJob,
        stuckJob,
        stuckJob,
      ]);

      expect(delays).toEqual([500, 1000, 1500]);
    });

    test('polls often again once another job is displayed', async () => {
      const firstJob = createMockJob({id: 1, status: JobStatus.Reserved});
      const secondJob = createMockJob({id: 2, status: JobStatus.Reserved});

      const delays = await trackPollDelays([
        firstJob,
        firstJob,
        secondJob,
        secondJob,
      ]);

      expect(delays).toEqual([500, 1000, 500]);
    });
  });

  describe('setJobData', () => {
    test('selects reserved job as displayed job over pending', () => {
      const queue = QueueService.getInstance();
      queue.initialize();

      queue.setJobData([
        createMockJob({id: 1, status: JobStatus.Pending}),
        createMockJob({id: 2, status: JobStatus.Reserved}),
      ]);

      expect(queue.displayedJob?.uid).toBe('uid-2');
    });

    test('selects failed job as displayed job over pending', () => {
      const queue = QueueService.getInstance();
      queue.initialize();

      queue.setJobData([
        createMockJob({id: 1, status: JobStatus.Pending}),
        createMockJob({id: 2, status: JobStatus.Failed}),
      ]);

      expect(queue.displayedJob?.uid).toBe('uid-2');
    });

    test('skips delayed pending jobs when selecting displayed job', () => {
      const queue = QueueService.getInstance();
      queue.initialize();

      queue.setJobData([
        createMockJob({id: 1, status: JobStatus.Pending, delay: 60}),
        createMockJob({id: 2, status: JobStatus.Pending, delay: 0}),
      ]);

      expect(queue.displayedJob?.uid).toBe('uid-2');
    });

    test('emits job-complete event when jobs become empty', () => {
      const queue = QueueService.getInstance();
      queue.initialize();
      queue.setJobData([createMockJob({id: 1, status: JobStatus.Pending})]);

      const handler = vi.fn();
      queue.addEventListener('job-complete', handler);
      queue.setJobData([]);

      expect(handler).toHaveBeenCalled();
    });

    test('emits job-failed event when displayed job is failed', () => {
      const queue = QueueService.getInstance();
      queue.initialize();

      const handler = vi.fn();
      queue.addEventListener('job-failed', handler);
      queue.setJobData([createMockJob({id: 1, status: JobStatus.Failed})]);

      expect(handler).toHaveBeenCalled();
    });
  });
});

async function trackPollDelays(jobs: JobInfo[]): Promise<number[]> {
  const {http} = await import('@craftcms/ui/utilities/api/http');
  const polledAt: number[] = [];

  vi.useFakeTimers();
  onTestFinished(() => {
    vi.useRealTimers();
  });
  for (const job of jobs) {
    vi.mocked(http.get).mockImplementationOnce(async () => {
      polledAt.push(Date.now());
      return {data: structuredClone({total: 1, jobs: [job]})} as any;
    });
  }

  const queue = QueueService.getInstance();
  queue.initialize();
  queue.startTracking();
  await vi.advanceTimersByTimeAsync(60_000);

  return polledAt.slice(1).map((time, i) => time - polledAt[i]!);
}

function createMockJob(overrides: {
  id?: number;
  status: JobStatusKey;
  delay?: number;
}): JobInfo {
  const id = overrides.id ?? 1;
  return {
    uid: `uid-${id}`,
    description: 'Test job',
    dateCreated: '2024-01-01',
    progress: 0,
    progressLabel: null,
    status: {
      label: overrides.status,
      value: overrides.status,
    },
    delay: overrides.delay ?? 0,
    label: 'Test job',
  };
}
