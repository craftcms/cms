import {readFileSync} from 'node:fs';
import {fileURLToPath} from 'node:url';

/**
 * A media or container query can't read a custom property, so
 * `var(--breakpoint-*)` inside one is substituted here instead, from the same declarations the stylesheets
 * publish and `useCpBreakpoints` reads. Authoring stays plain CSS an editor can
 * parse, and the widths have one home.
 */
const VARIABLES = fileURLToPath(
  new URL(
    './packages/craftcms-ui/src/styles/shared/variables.css',
    import.meta.url
  )
);

const BREAKPOINT = /(?<![\w-])var\(\s*(--breakpoint-[a-z0-9]+)\s*\)/gi;

let widths;

function breakpoints() {
  if (widths) {
    return widths;
  }

  widths = new Map();

  for (const [, name, value] of readFileSync(VARIABLES, 'utf8').matchAll(
    /(--breakpoint-[a-z0-9]+):\s*([^;]+);/g
  )) {
    widths.set(name, value.trim());
  }

  return widths;
}

function resolveBreakpoints(rule) {
  if (!rule.params.includes('--breakpoint-')) {
    return;
  }

  rule.params = rule.params.replace(BREAKPOINT, (match, name) => {
    const width = breakpoints().get(name);

    if (!width) {
      throw rule.error(`Unknown breakpoint \`${name}\`.`);
    }

    return width;
  });

  if (rule.params.includes('--breakpoint-')) {
    throw rule.error(
      `Couldn't resolve every breakpoint in \`@${rule.name} ${rule.params}\`.`
    );
  }
}

const breakpointVars = {
  postcssPlugin: 'craft-breakpoint-vars',
  Once: (_root, {result}) => {
    result.messages.push({
      type: 'dependency',
      plugin: 'craft-breakpoint-vars',
      file: VARIABLES,
      parent: result.opts.from ?? '',
    });
  },
  AtRule: {
    media: resolveBreakpoints,
    container: resolveBreakpoints,
  },
};

const SITE_STYLESHEET = fileURLToPath(
  new URL('./resources/css/site.css', import.meta.url)
);

const THEME_PREFIX = '--c-theme-';

/**
 * Keeps the site stylesheet from changing a site's own styles.
 *
 * Craft's theme variables share Tailwind's unprefixed names (`--spacing`,
 * `--color-slate-500`, …) with Craft's own values, so a site using Tailwind
 * would get one theme or the other wherever both are declared, whichever
 * wins the cascade. This renames each one, and its keyframes, under
 * `--c-theme-`/`c-theme-`, drops every declaration that isn't a custom
 * property (such as `color-scheme` on `:root`), and replaces
 * `@craft-theme-hosts <selector>;` with a rule declaring the original names on
 * those elements only, for the components' shadow styles that read them.
 */
const siteTheme = {
  postcssPlugin: 'craft-site-theme',
  OnceExit(root, {result, rule: createRule, decl: createDecl}) {
    if (result.opts.from?.split('?')[0] !== SITE_STYLESHEET) {
      return;
    }

    const names = new Set();
    const keyframes = new Set();

    root.walkDecls(/^--/, (decl) => {
      if (!decl.prop.startsWith('--c-')) {
        names.add(decl.prop);
      }
    });

    root.walkAtRules('keyframes', (atRule) => {
      keyframes.add(atRule.params);
      atRule.params = `c-theme-${atRule.params}`;
    });

    root.walkDecls((decl) => {
      if (decl.parent.type === 'atrule') {
        return;
      }

      if (!decl.prop.startsWith('--')) {
        if (decl.parent.parent?.name !== 'keyframes') {
          decl.remove();
        }

        return;
      }

      decl.value = decl.value.replace(/var\(\s*(--[\w-]+)/g, (match, name) =>
        names.has(name) ? `var(${THEME_PREFIX}${name.slice(2)}` : match
      );

      if (decl.prop.startsWith('--animate-')) {
        decl.value = decl.value.replace(/^[\w-]+/, (name) =>
          keyframes.has(name) ? `c-theme-${name}` : name
        );
      }

      if (names.has(decl.prop)) {
        decl.prop = THEME_PREFIX + decl.prop.slice(2);
      }
    });

    root.walkAtRules('craft-theme-hosts', (atRule) => {
      atRule.replaceWith(
        createRule({
          selector: `:where(${atRule.params.replace(/\s+/g, ' ')})`,
          nodes: [...names].map((name) =>
            createDecl({
              prop: name,
              value: `var(${THEME_PREFIX}${name.slice(2)})`,
            })
          ),
        })
      );
    });

    root.walkRules((rule) => {
      if (!rule.nodes.length) {
        rule.remove();
      }
    });
  },
};

export default {
  plugins: [breakpointVars, siteTheme],
};
