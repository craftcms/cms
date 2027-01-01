import {defineConfig, loadEnv, lazyPlugins} from 'vite-plus';
import {exec} from 'child_process';
import fs from 'fs';
import path from 'path';
import {promisify} from 'util';
import vue from '@vitejs/plugin-vue';

const execAsync = promisify(exec);

const MIME_TYPES = {
  '.js': 'application/javascript',
  '.mjs': 'application/javascript',
  '.css': 'text/css',
  '.svg': 'image/svg+xml',
  '.png': 'image/png',
  '.jpg': 'image/jpeg',
  '.jpeg': 'image/jpeg',
  '.gif': 'image/gif',
  '.woff': 'font/woff',
  '.woff2': 'font/woff2',
  '.ttf': 'font/ttf',
  '.map': 'application/json',
};

function serveResourcesLegacy() {
  return {
    name: 'serve-resources-legacy',
    configureServer(server) {
      server.middlewares.use((req, res, next) => {
        if (!req.url?.startsWith('/legacy/')) return next();
        const filePath = path.resolve(
          'cms-assets/resources' + req.url.split('?')[0]
        );
        if (fs.existsSync(filePath) && fs.statSync(filePath).isFile()) {
          const ext = path.extname(filePath);
          res.writeHead(200, {
            'Content-Type': MIME_TYPES[ext] ?? 'application/octet-stream',
          });
          fs.createReadStream(filePath).pipe(res);
          return;
        }
        next();
      });
    },
  };
}

/** Everything the PHP-backed codegen plugins write into resources/js. */
const PHP_GENERATED_PATHS = [
  'resources/js/generated',
  'resources/js/actions',
  'resources/js/routes',
  'resources/js/wayfinder',
];

/**
 * Whether to bundle the PHP-generated sources already on disk rather than
 * regenerating them.
 *
 * Both the TypeScript transformer and Wayfinder shell out to
 * `./vendor/bin/testbench`, so any build that regenerates needs a PHP runtime
 * matching Composer's resolved platform — under an older PHP the whole of
 * `vendor` parses as syntax errors. Builds that only bundle output someone
 * else generated (the Storybook deploy jobs restore these paths from the
 * build-assets cache) opt out and skip installing PHP altogether.
 */
function skipPhpCodegen(env) {
  if (
    !['1', 'true'].includes(
      String(env.CRAFT_SKIP_PHP_CODEGEN ?? '').toLowerCase()
    )
  ) {
    return false;
  }

  // Opting out only makes sense when that output is actually present. Bundling
  // without it yields a broken build that surfaces as unrelated-looking module
  // resolution errors, so fail loudly and early instead.
  const missing = PHP_GENERATED_PATHS.filter(
    (dir) => !fs.existsSync(dir) || !fs.readdirSync(dir).length
  );

  if (missing.length) {
    throw new Error(
      'CRAFT_SKIP_PHP_CODEGEN is set, but these are missing or empty:\n' +
        missing.map((dir) => `  - ${dir}`).join('\n') +
        '\n\nGenerate them first with `vp run generate:types` and ' +
        '`vp run generate:wayfinder`\n(both need PHP), or unset the variable ' +
        'to generate them as part of this build.'
    );
  }

  return true;
}

function typescriptTransformer(skip = false) {
  const command = './vendor/bin/testbench typescript:transform';

  let context;

  async function runCommand() {
    try {
      await execAsync(command);
    } catch (error) {
      context.error('Error generating TypeScript transformer types: ' + error);
    }

    context.info('Types generated for TypeScript transformer');
  }

  function shouldRun(file, root) {
    const relativePath = path.relative(root, file).replaceAll(path.sep, '/');

    return (
      (relativePath.startsWith('src/') && relativePath.endsWith('.php')) ||
      relativePath ===
        'workbench/app/Providers/TypeScriptTransformerServiceProvider.php' ||
      (relativePath.startsWith('workbench/app/TypeScript/') &&
        relativePath.endsWith('.php'))
    );
  }

  return {
    name: 'craftcms-typescript-transformer',
    enforce: 'pre',
    buildStart() {
      context = this;

      if (skip) {
        context.info(
          'Reusing existing TypeScript transformer types (CRAFT_SKIP_PHP_CODEGEN)'
        );

        return;
      }

      return runCommand();
    },
    async handleHotUpdate({file, server}) {
      context = this;

      if (shouldRun(file, server.config.root)) {
        await runCommand();
      }
    },
  };
}

export default defineConfig(async ({mode}) => {
  // Only Vitest's browser project uses this, and loading it slows down every
  // other `vp` command that reads this config.
  const {playwright} = process.env.VITEST
    ? await import('vite-plus/test/browser-playwright')
    : {};
  const env = loadEnv(mode, process.cwd(), '');
  const publicDirectory = 'cms-assets/resources';
  const skipCodegen = skipPhpCodegen(env);

  let server = undefined;
  if (env.APP_URL) {
    const url = new URL(env.APP_URL || 'http://localhost');
    const host = url.hostname;

    server = url.hostname.includes('.ddev.site')
      ? {
          host: true,
          cors: url.toString(),
          hmr: {host},
          https: {
            key: fs.readFileSync(env.VITE_SERVER_HTTPS_PATH_KEY),
            cert: fs.readFileSync(env.VITE_SERVER_HTTPS_PATH_CERT),
          },
        }
      : undefined;
  }

  return {
    // `pnpm run build` runs `frontend:build`, which builds @craftcms/ui and the
    // CP bundle, overlapping whatever doesn't depend on something else:
    //
    //   generate:types, generate:wayfinder, format resources ┐
    //   @craftcms/ui: format → clean ─┬─▶ runtime ───────────┴─▶ CP bundle ─┐
    //                                 └─▶ declarations ─────────────────────┴─▶ done
    //
    // Caching is off: Vite Task tracks a cached task's file access, which this
    // build can't rely on — it fails to start statically linked binaries like
    // esbuild in containers whose seccomp filters already have a listener.
    run: {
      tasks: {
        'frontend:build': {
          command: 'echo Frontend build complete',
          cache: false,
          dependsOn: ['frontend:cp', 'frontend:ui-types'],
        },
        'frontend:ui-prepare': {
          command: 'node scripts/build.js --prepare',
          cwd: 'packages/craftcms-ui',
          cache: false,
          dependsOn: ['@craftcms/ui#format'],
        },
        'frontend:ui-runtime': {
          command: 'node scripts/build.js --runtime',
          cwd: 'packages/craftcms-ui',
          cache: false,
          dependsOn: ['frontend:ui-prepare'],
        },
        'frontend:ui-types': {
          command: 'node scripts/build.js --types',
          cwd: 'packages/craftcms-ui',
          cache: false,
          dependsOn: ['frontend:ui-prepare'],
        },
        // `fix-prettier`, holding back some cores: the CP bundle waits on both
        // this and @craftcms/ui's build, which starts with its own formatting,
        // and an uncapped run would hold that up.
        'frontend:format': {
          command: 'vp fmt --threads=6 ./resources',
          cache: false,
        },
        'frontend:cp': {
          // The codegen already ran, so the Vite plugins needn't run it again.
          command: 'CRAFT_SKIP_PHP_CODEGEN=1 vp build',
          cache: false,
          dependsOn: [
            'frontend:ui-runtime',
            'frontend:format',
            'generate:types',
            'generate:wayfinder',
          ],
        },
      },
    },
    lint: {
      plugins: ['oxc', 'typescript', 'unicorn', 'react', 'vue'],
      categories: {
        correctness: 'warn',
      },
      env: {
        browser: true,
        builtin: true,
      },
      ignorePatterns: [
        '**/*',
        '!resources/js/**',
        '!workbench/resources/js/**',
        '!yii2-adapter/resources/js/**',
        'resources/build/**',
        'resources/js/**/fixtures/**',
      ],
      overrides: [
        {
          files: [
            'resources/js/**/*.{ts,vue}',
            'yii2-adapter/resources/js/**/*.{ts,vue}',
          ],
          rules: {
            'no-undef': 'off',
            'vue/require-default-prop': 'off',
            'typescript/no-explicit-any': 'off',
            'no-restricted-properties': [
              'error',
              {
                object: 'crypto',
                property: 'randomUUID',
                message:
                  'Use uuid() from @/common/craft/strings; crypto.randomUUID() only exists in secure contexts.',
              },
            ],
          },
          globals: {
            Craft: 'readonly',
            Garnish: 'readonly',
          },
        },
      ],
      options: {
        typeAware: true,
        typeCheck: true,
      },
      jsPlugins: [
        {
          name: 'vite-plus',
          specifier: 'vite-plus/oxlint-plugin',
        },
      ],
    },
    staged: {
      'yii2-adapter/**/*.php':
        './yii2-adapter/vendor/bin/ecs check --config ./yii2-adapter/ecs.php --ansi --fix',
      '!(yii2-adapter)/**/*.php': ['./vendor/bin/rector', './vendor/bin/pint'],
      // No --fix: a logical property isn't always a drop-in swap for a
      // physical one (e.g. alongside a translateX()), so a person decides.
      '!(yii2-adapter)/**/*.{css,scss,vue,ts,html}':
        'stylelint --allow-empty-input',
      '!(yii2-adapter)/**/*.{html,json,css,scss}': 'vp fmt --write',
      '{resources,yii2-adapter/resources}/js/**/*.{ts,vue}': 'vp check --fix',
      // Scripts outside those, such as @craftcms/ui's, still need formatting.
      '!(resources|yii2-adapter)/**/*.{ts,mts,cts,js,mjs,cjs,vue}':
        'vp fmt --write',
      // Blocks on physical Tailwind classes. Spacing-scale warnings are
      // printed by .vite-hooks/pre-commit, since this hides passing output.
      '{resources,workbench/resources}/**/*.{vue,ts,js,twig,php,html}':
        'node scripts/lint-tailwind-classes.mjs --quiet',
    },
    fmt: {
      singleQuote: true,
      bracketSpacing: false,
      vueIndentScriptAndStyle: true,
      trailingComma: 'es5',
      printWidth: 80,
      sortPackageJson: false,
      ignorePatterns: [
        '*.md',
        '*.php',
        'composer.lock',
        '**/dist/*',
        'vendor/*',
        '.ddev/*',
        'resources/build/*',
        'resources/public/*',
        'resources/js/actions/*',
        'resources/js/routes/*',
        'resources/js/wayfinder/*',
        'yii2-adapter/*',
        '!yii2-adapter/resources',
        'yii2-adapter/resources/*',
        '!yii2-adapter/resources/js',
        // Written by `boost:install`
        '.mcp.json',
        'boost.json',
        'opencode.json',
      ],
    },
    base: './',

    publicDir: 'resources/public',

    resolve: {
      tsconfigPaths: true,
      alias: {
        vue: 'vue/dist/vue.esm-bundler.js',
      },
      dedupe: ['@awesome.me/webawesome', 'lit'],
    },

    // Otherwise the dev server watches the Composer dependencies' tens of
    // thousands of files, and its memory grows until it runs out. Storybook
    // replaces this `server` block with its own, so .storybook/main.ts sets
    // the same. One block with the DDEV settings above: a second `server` key
    // would replace them, leaving the dev server on plain HTTP.
    server: {
      ...server,
      watch: {
        ignored: ['**/vendor/**', '**/cms-assets/**'],
      },
    },

    // Vitest picks up this config's resolve/aliases. The unit tests colocated
    // under resources/js (e.g. modules/auth/elevated-session) need a DOM
    // environment; the craftcms-ui package has its own vitest projects.
    // `*.browser.test.ts` files run in headless Chromium instead, for checks
    // that need real layout and stacking, which happy-dom doesn't compute.
    test: {
      server: {deps: {inline: ['@uppy/tus']}},
      projects: [
        {
          extends: true,
          test: {
            name: 'unit',
            environment: 'happy-dom',
            // Many tests import their module inside the test, and that first
            // import can outlast the 5s default when every worker is busy.
            testTimeout: 30_000,
            // Vitest resolves packages for Node, which skips tus-js-client's
            // legacy `browser` field; its Node build rejects browser Files.
            alias: [
              {
                find: /^tus-js-client$/,
                replacement: 'tus-js-client/lib.esm/browser/index.js',
              },
            ],
            include: [
              'resources/js/**/*.test.ts',
              'yii2-adapter/resources/js/**/*.test.ts',
            ],
            exclude: ['**/node_modules/**', '**/*.browser.test.ts'],
          },
        },
        {
          extends: true,
          test: {
            name: 'browser',
            include: [
              'resources/js/**/*.browser.test.ts',
              'yii2-adapter/resources/js/**/*.browser.test.ts',
            ],
            browser: {
              locators: {
                // Vitest v4 compatibility: keep partial, case-insensitive locator matching.
                // Remove after updating locators for full, case-sensitive matches.
                // https://viteplus.dev/guide/vitest-v5#remove-unneeded-compatibility-settings
                // https://vitest.dev/guide/migration/#locators-are-strict-by-default
                exact: false,
              },
              enabled: true,
              headless: true,
              // Headless Chromium hides scrollbars; showing them lets tests
              // measure the room classic scrollbars take, as on Windows.
              provider: playwright?.({
                launchOptions: {ignoreDefaultArgs: ['--hide-scrollbars']},
              }),
              instances: [{browser: 'chromium'}],
            },
          },
        },
      ],
    },

    build: {
      emptyOutDir: true,
      rollupOptions: {
        // App builds drop entry exports by default, which would empty the
        // `vue.ts`/`inertia.ts`/`cp-module.ts`/`garnish.ts` entries that plugin bundles
        // import through the import map.
        preserveEntrySignatures: 'exports-only',
      },
    },

    optimizeDeps: {
      include: [
        'lit',
        // Found late, they'd reload the browser tests mid-run.
        '@tanstack/highlight/core',
        '@tanstack/highlight/languages/*',
      ],
      // WebAwesome must NOT be pre-bundled. It's imported through many deep
      // entry points (dist/components/*/*.js), and esbuild's dep optimizer
      // duplicates their shared component modules across chunks — which makes
      // custom elements like `wa-icon` get registered twice
      // (NotSupportedError: "wa-icon" has already been used). Serving it as
      // native ESM means each module file loads once, so each element is
      // defined once.
      exclude: ['@awesome.me/webawesome'],
    },

    // Plugins are imported where they're used so that commands that only read
    // the lint/fmt settings above (`vp fmt` runs several times per build) skip
    // loading them. Vite resolves the promises in place, keeping their order.
    // Vue stays a static import: .storybook/main.ts removes it by name before
    // Vite gets to resolve anything.
    plugins: lazyPlugins(() => [
      serveResourcesLegacy(),
      import('@tailwindcss/vite').then(({default: tailwindcss}) =>
        tailwindcss()
      ),
      typescriptTransformer(skipCodegen),
      // Wayfinder has no opt-out of its own, and its only hooks are buildStart
      // and handleHotUpdate — both of which shell out to PHP — so drop it
      // entirely rather than let it regenerate what the cache already holds.
      ...(skipCodegen
        ? []
        : [
            import('@laravel/vite-plugin-wayfinder').then(({wayfinder}) =>
              wayfinder({
                path: 'resources/js',
                command: './vendor/bin/testbench wayfinder:generate',
              })
            ),
          ]),
      vue({
        script: {
          // vue-tsc resolves the ambient `CraftCms.*` namespace (generated by
          // the typescript transformer) through tsconfig, but compiler-sfc's
          // build-time defineProps<> resolver only sees global declarations
          // from files listed here.
          globalTypeFiles: [path.resolve('resources/js/generated/types.d.ts')],
        },
        template: {
          compilerOptions: {
            isCustomElement: (tag) => tag.includes('-'),
          },
          transformAssetUrls: {
            base: null,
            includeAbsolute: false,
          },
        },
      }),
      // Skipped under Vitest, which builds its own Vite server from this same
      // config. The Laravel plugin owns the hot file — writing it when a server
      // starts and deleting it when one closes — so leaving it in means every
      // test run deletes the hot file out from under a running `npm run dev`.
      // The CP then silently falls back to stale built assets, which looks like
      // "my changes aren't showing up" rather than anything to do with tests.
      ...(process.env.VITEST
        ? []
        : [
            import('laravel-vite-plugin').then(({default: laravel}) =>
              laravel({
                input: [
                  'resources/js/cp.ts',
                  'yii2-adapter/resources/js/cp-compat.ts',
                  'yii2-adapter/resources/js/element-editor.ts',
                  'resources/js/cp-module.ts',
                  'resources/js/garnish.ts',
                  'resources/js/inertia.ts',
                  'resources/js/legacy.ts',
                  'resources/js/uploads.ts',
                  'resources/js/vue.ts',
                  'resources/css/cp.css',
                  'resources/js/site.ts',
                  'resources/css/site.css',
                  'workbench/resources/js/cp.ts',
                ],
                publicDirectory,
                hotFile: `${publicDirectory}/hot`,
                refresh: [
                  // The defaults
                  'resources/lang/**',
                  'resources/views/**',
                  'routes/**',
                  // Plus ours
                  'resources/templates/**',
                ],
                detectTls: env.VITE_DETECT_TLS ?? undefined,
              })
            ),
          ]),
      import('@inertiajs/vite').then(({default: inertia}) =>
        inertia({
          ssr: false,
        })
      ),
    ]),
  };
});
