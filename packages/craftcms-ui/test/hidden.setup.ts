// happy-dom has no user-agent stylesheet, so a `[hidden]` element keeps its
// display, and `checkVisibility()` reports what's inside it as visible. Browsers
// hide it, which `isFocusable()` relies on, so give the document the same rule.
// Like any document stylesheet, it doesn't reach into shadow roots.
import {beforeEach} from 'vite-plus/test';

beforeEach(() => {
  if (document.getElementById('user-agent-hidden')) {
    return;
  }

  const style = document.createElement('style');
  style.id = 'user-agent-hidden';
  style.textContent =
    '[hidden]:not([hidden="until-found" i]) { display: none !important; }';
  document.head.append(style);
});
