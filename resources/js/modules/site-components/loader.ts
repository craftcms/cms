import {protectStyles} from './protect-styles';
import {cpOnlyComponents, siteComponents} from './registry';

const loading = new Map<string, Promise<void>>();

/** Covers the components that the loaded ones brought with them, too. */
function protectDefined() {
  for (const tag of Object.keys(siteComponents)) {
    const element = customElements.get(tag);

    if (element) {
      protectStyles(element);
    }
  }
}

function load(tag: string): Promise<void> {
  let promise = loading.get(tag);

  if (!promise) {
    promise = siteComponents[tag]!().then(protectDefined, (error) => {
      loading.delete(tag);
      console.error(`Couldn’t load <${tag}>.`, error);
    });
    loading.set(tag, promise);
  }

  return promise;
}

/** Loads the given components, whether or not the page uses them yet. */
export async function loadComponents(tags: string[]): Promise<void> {
  await Promise.all(
    tags.map((tag) => {
      if (Object.hasOwn(siteComponents, tag)) {
        return load(tag);
      }

      console.warn(
        Object.hasOwn(cpOnlyComponents, tag)
          ? `<${tag}> isn’t available on site pages: ${cpOnlyComponents[tag]}.`
          : `Craft has no web component called <${tag}>.`
      );

      return undefined;
    })
  );
}

function tagsIn(root: Element): Set<string> {
  const tags = new Set<string>();

  for (const element of [root, ...root.querySelectorAll(':not(:defined)')]) {
    if (Object.hasOwn(siteComponents, element.localName)) {
      tags.add(element.localName);
    }
  }

  return tags;
}

/** Loads each component when its tag is first on the page, now or later. */
export function loadComponentsOnDemand(): MutationObserver {
  const observer = new MutationObserver((records) => {
    const tags = new Set<string>();

    for (const {addedNodes} of records) {
      for (const node of addedNodes) {
        if (node instanceof Element) {
          tagsIn(node).forEach((tag) => tags.add(tag));
        }
      }
    }

    void loadComponents([...tags]);
  });

  observer.observe(document.documentElement, {childList: true, subtree: true});
  void loadComponents([...tagsIn(document.documentElement)]);

  return observer;
}
