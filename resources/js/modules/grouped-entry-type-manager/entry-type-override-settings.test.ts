import {beforeEach, describe, expect, it, vi} from 'vitest';

const {openSlideoutWith, post} = vi.hoisted(() => ({
  openSlideoutWith: vi.fn(),
  post: vi.fn(),
}));

vi.mock('@/common/slideouts', () => ({openSlideoutWith}));
vi.mock('@craftcms/ui/utilities/api/actionClient', () => ({
  actionClient: {post},
}));
vi.mock('./EntryTypeOverrideSettings.vue', () => ({default: {}}));

const {editEntryTypeOverrides} = await import('./entry-type-override-settings');

describe('editEntryTypeOverrides', () => {
  beforeEach(() => {
    openSlideoutWith.mockReset().mockResolvedValue({});
    post.mockReset().mockResolvedValue({
      data: {settingsHtml: '', namespace: 'overrides'},
    });
  });

  it('titles the slideout with the entry type’s name, not its description', async () => {
    // The label an overridden chip gets, with its description in an info icon.
    const chip = document.createElement('craft-chip');
    chip.dataset.id = '5';
    chip.dataset.label = 'Promo';
    chip.innerHTML = `
      <div id="chip-5-label">
        <div>Promo text<craft-info-icon><p>Short promo copy</p></craft-info-icon></div>
        <div class="cp-code">promo</div>
      </div>
      <input type="hidden" value='{"id":5,"name":"Promo text","description":"Short promo copy"}'>
    `;

    await editEntryTypeOverrides(chip);

    expect(openSlideoutWith).toHaveBeenCalledWith(
      expect.anything(),
      expect.objectContaining({title: 'Promo text Settings'}),
      {opener: chip}
    );
  });
});
