import {afterEach, beforeEach, expect, it, vi} from 'vite-plus/test';
import {createApp, defineComponent, h, ref, type App} from 'vue';
import {FabricImage} from 'fabric';
import {useImageEditor} from './useImageEditor';

vi.mock('@/common/composables/useCraftData', () => ({
  useHelpers: () => ({
    getActionUrl: (action: string) => `http://localhost/actions/${action}`,
  }),
}));

// An 800×500 image, so no request goes out.
vi.mock('./fabric', async (importOriginal) => ({
  ...(await importOriginal<typeof import('./fabric')>()),
  loadImage: async () => {
    const el = document.createElement('canvas');
    el.width = 800;
    el.height = 500;
    const ctx = el.getContext('2d')!;
    ctx.fillStyle = '#c00';
    ctx.fillRect(0, 0, 800, 500);
    return new FabricImage(el);
  },
}));

let app: App;
let editor: ReturnType<typeof useImageEditor>;
let errors: unknown[];

beforeEach(async () => {
  errors = [];
  window.addEventListener('error', onError);

  // The editor loads its move icon from the surrounding markup.
  const container = document.createElement('div');
  container.className = 'image-editor';
  container.innerHTML =
    '<div id="move-icon-wrapper" hidden><svg viewBox="0 0 10 10"><rect width="10" height="10"/></svg></div>';
  const host = document.createElement('div');
  host.style.cssText = 'position: relative; width: 840px; height: 590px';
  container.append(host);
  document.body.append(container);

  app = createApp(
    defineComponent({
      setup() {
        const editorEl = ref<HTMLElement>();
        const imageCanvas = ref<HTMLCanvasElement>();
        const croppingCanvas = ref<HTMLCanvasElement>();
        editor = useImageEditor({
          assetId: 1,
          focalPoint: null,
          elements: {editor: editorEl, imageCanvas, croppingCanvas},
        });
        return () =>
          h('div', {ref: editorEl, style: 'width: 100%; height: 100%'}, [
            h('canvas', {ref: imageCanvas}),
            h('canvas', {ref: croppingCanvas}),
          ]);
      },
    })
  );
  app.mount(host);

  editor.start();
  await vi.waitFor(() => expect(editor.isReady.value).toBe(true));
});

afterEach(() => {
  app.unmount();
  document.body.innerHTML = '';
  window.removeEventListener('error', onError);
});

function onError(event: ErrorEvent): void {
  errors.push(event.error);
}

async function settle(): Promise<void> {
  await vi.waitFor(() =>
    expect(editor.state.animationInProgress.value).toBe(false)
  );
}

async function showView(view: 'rotate' | 'crop'): Promise<void> {
  editor.showView(view);
  await vi.waitFor(() =>
    expect(!!editor.state.croppingCanvas.value).toBe(view === 'crop')
  );
  await settle();
}

async function cropToSquare(): Promise<void> {
  await showView('crop');
  editor.applyConstraint(1);
  await vi.waitFor(() => {
    const clipper = editor.state.clipper.value!;
    expect(Math.round(clipper.width)).toBe(Math.round(clipper.height));
  });
  await settle();
  await showView('rotate');
}

it('shows the cropper again when the crop view is reopened', async () => {
  await cropToSquare();

  await showView('crop');
  expect(
    editor.state.croppingCanvas.value!.getObjects().length
  ).toBeGreaterThan(0);

  await showView('rotate');
  expect(errors).toEqual([]);
});

it('keeps the crop when a cropped image is rotated', async () => {
  await cropToSquare();

  editor.rotate(-90);
  await settle();

  // The rotated image is taller than the square crop, so the image canvas is
  // opaque inside the crop and transparent just above it.
  await vi.waitFor(() => {
    const canvas = editor.state.canvas.value!;
    const {width, height} = editor.state.viewport.value!;
    const scale = canvas.getRetinaScaling();
    const x = editor.state.editorWidth.value / 2;
    const top = editor.state.editorHeight.value / 2 - height / 2;
    const alphaAt = (y: number) =>
      canvas.getContext().getImageData(x * scale, y * scale, 1, 1).data[3];

    expect({
      square: Math.round(width) === Math.round(height),
      insideCrop: alphaAt(top + 10),
      aboveCrop: top > 10 ? alphaAt(top - 10) : null,
    }).toEqual({square: true, insideCrop: 255, aboveCrop: 0});
  });
});

it('centers the move icon on whatever is picked up', async () => {
  await showView('crop');
  const moveIcon = editor.state.moveIcon.value!;
  const center = (object: {getCenterPoint(): {x: number; y: number}}) => {
    const {x, y} = object.getCenterPoint();
    return [Math.round(x), Math.round(y)];
  };

  editor.onEditButtonClick('rectangle', false);
  expect(center(moveIcon)).toEqual(center(editor.state.clipper.value!));
  editor.onEditButtonClick('rectangle', true);

  editor.onEditButtonClick('tl', false);
  expect(center(moveIcon)).toEqual(
    center(editor.state.handleFocusIndicator.value!)
  );
});
