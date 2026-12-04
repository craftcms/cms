import '../../../css/cp.css';
import '@craftcms/ui/components/button/button';
import '@craftcms/ui/components/icon/icon';
import {afterEach, expect, it} from 'vite-plus/test';
import {page} from 'vite-plus/test/browser/context';
import {createUploadConflictDetails} from './upload-notification';

afterEach(() => {
  document.body.innerHTML = '';
});

function held(filename: string): HTMLElement {
  return createUploadConflictDetails(
    `“${filename}” looks like an image you already have.`,
    () => {},
    {filename, onCompare: () => {}}
  );
}

it('names each held upload’s choices after it, so several notifications can be told apart', async () => {
  document.body.append(held('portrait-copy.jpg'), held('stripes-copy.jpg'));

  for (const filename of ['portrait-copy.jpg', 'stripes-copy.jpg']) {
    await expect
      .element(
        page.getByRole('button', {name: `Keep it ${filename}`, exact: true})
      )
      .toBeVisible();
    await expect
      .element(
        page.getByRole('button', {name: `Compare ${filename}`, exact: true})
      )
      .toBeVisible();
  }
});
