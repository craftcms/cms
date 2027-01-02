<?php

declare(strict_types=1);

use CraftCms\Aliases\Aliases;
use CraftCms\Cms\Cms;
use CraftCms\Cms\Site\Data\Site;
use CraftCms\Cms\Support\Facades\Sites;
use CraftCms\Cms\Support\File as Path;
use CraftCms\Cms\View\TemplateMode;
use CraftCms\Cms\View\TemplateResolver;
use CraftCms\Cms\View\TemplateRoots;
use Illuminate\Support\Facades\File;
use Twig\Error\LoaderError;

beforeEach(function (): void {
    $this->tempDir = sys_get_temp_dir().'/craft-template-resolver-test-'.uniqid();
    File::ensureDirectoryExists($this->tempDir);

    $this->resolver = new TemplateResolver;

    Aliases::set('@templates', $this->tempDir);
    TemplateMode::set(TemplateMode::Site);
    Cms::setIsInstalled(false);
});

afterEach(function (): void {
    File::deleteDirectory($this->tempDir);
});

describe('exists', function (): void {
    it('returns true when template file exists', function (): void {
        file_put_contents($this->tempDir.'/my-template.twig', 'hello');

        expect($this->resolver->exists('my-template'))->toBeTrue();
    });

    it('returns false when template does not exist', function (): void {
        expect($this->resolver->exists('nonexistent'))->toBeFalse();
    });

    it('returns false for templates with NUL bytes', function (): void {
        expect($this->resolver->exists("bad\0template"))->toBeFalse();
    });

    it('returns false for path traversal attempts', function (): void {
        expect($this->resolver->exists('../../../etc/passwd'))->toBeFalse();
    });

    it('accepts explicit template mode parameter', function (): void {
        file_put_contents($this->tempDir.'/site-template.html', 'site content');

        TemplateMode::set(TemplateMode::Cp);

        expect($this->resolver->exists('site-template', TemplateMode::Site))->toBeTrue();
    });

    it('filters private templates when publicOnly is true', function (): void {
        mkdir($this->tempDir.'/_private', 0777, true);
        file_put_contents($this->tempDir.'/_private/secret.twig', 'secret');

        expect($this->resolver->exists('_private/secret'))->toBeTrue()
            ->and($this->resolver->exists('_private/secret', publicOnly: true))->toBeFalse()
            ->and($this->resolver->exists('_private/secret'))->toBeTrue();
    });
});

describe('resolve', function (): void {
    it('resolves exact file path', function (): void {
        file_put_contents($this->tempDir.'/exact-file.html', 'content');

        expect($this->resolver->resolve('exact-file.html'))->toBe(Path::normalizePath($this->tempDir.'/exact-file.html'));
    });

    it('resolves template with .twig extension', function (): void {
        file_put_contents($this->tempDir.'/my-page.twig', 'content');

        expect($this->resolver->resolve('my-page'))->toBe(Path::normalizePath($this->tempDir.'/my-page.twig'));
    });

    it('resolves template with .html extension', function (): void {
        file_put_contents($this->tempDir.'/my-page.html', 'content');

        expect($this->resolver->resolve('my-page'))->toBe(Path::normalizePath($this->tempDir.'/my-page.html'));
    });

    it('prefers .twig over .html for site mode', function (): void {
        Cms::config()->templates->defaultExtensions = ['twig', 'html'];

        file_put_contents($this->tempDir.'/page.twig', 'twig content');
        file_put_contents($this->tempDir.'/page.html', 'html content');

        $result = $this->resolver->resolve('page');

        expect($result)->toBe(Path::normalizePath($this->tempDir.'/page.twig'));

        Cms::config()->templates->defaultExtensions = ['html', 'twig'];
        expect($this->resolver->resolve('page'))->toBe(Path::normalizePath($this->tempDir.'/page.html'));
    });

    it('resolves index template in directory', function (): void {
        mkdir($this->tempDir.'/section', 0777, true);
        file_put_contents($this->tempDir.'/section/index.twig', 'index content');

        expect($this->resolver->resolve('section'))->toBe(Path::normalizePath($this->tempDir.'/section/index.twig'));
    });

    it('resolves index.html template in directory', function (): void {
        mkdir($this->tempDir.'/section', 0777, true);
        file_put_contents($this->tempDir.'/section/index.html', 'index content');

        expect($this->resolver->resolve('section'))->toBe(Path::normalizePath($this->tempDir.'/section/index.html'));
    });

    it('resolves empty name to index template (homepage)', function (): void {
        file_put_contents($this->tempDir.'/index.twig', 'homepage');

        expect($this->resolver->resolve(''))->toBe(Path::normalizePath($this->tempDir.'/index.twig'));
    });

    it('returns false when template does not exist', function (): void {
        expect($this->resolver->resolve('nonexistent'))->toBeFalse();
    });

    it('normalizes backslashes in template names', function (): void {
        mkdir($this->tempDir.'/sub', 0777, true);
        file_put_contents($this->tempDir.'/sub/page.twig', 'content');

        expect($this->resolver->resolve('sub\\page'))->toBe(Path::normalizePath($this->tempDir.'/sub/page.twig'));
    });

    it('normalizes multiple slashes in template names', function (): void {
        mkdir($this->tempDir.'/sub', 0777, true);
        file_put_contents($this->tempDir.'/sub/page.twig', 'content');

        expect($this->resolver->resolve('sub///page'))->toBe(Path::normalizePath($this->tempDir.'/sub/page.twig'));
    });

    it('resolves the current site after switching sites', function (): void {
        Cms::setIsInstalled(true);
        $site = new Site(['handle' => 'a']);
        Sites::shouldReceive('getCurrentSite')->times(3)->andReturn($site);

        foreach (['a', 'b', 'a'] as $handle) {
            $site->handle = $handle;
            File::ensureDirectoryExists($this->tempDir.'/'.$handle);
            file_put_contents($this->tempDir.'/'.$handle.'/page.twig', $handle);

            expect($this->resolver->resolve('page'))->toBe(Path::normalizePath($this->tempDir.'/'.$handle.'/page.twig'));
        }
    });

    it('caches resolved paths for the same template', function (): void {
        file_put_contents($this->tempDir.'/cached.twig', 'content');

        $first = $this->resolver->resolve('cached');
        $second = $this->resolver->resolve('cached');

        expect($first)->toBe($second)
            ->and($first)->toBe(Path::normalizePath($this->tempDir.'/cached.twig'));
    });

    it('strips NUL bytes during name normalization', function (): void {
        file_put_contents($this->tempDir.'/badtemplate.twig', 'content');

        // NUL bytes are stripped by Str::convertToUtf8, so "bad\0template" resolves as "badtemplate"
        expect($this->resolver->resolve("bad\0template"))->toBe(Path::normalizePath($this->tempDir.'/badtemplate.twig'));
    });

    it('throws LoaderError for path traversal', function (): void {
        $this->resolver->resolve('../../../etc/passwd');
    })->throws(LoaderError::class, 'outside the template folder');

    it('returns false for private templates when publicOnly is true', function (): void {
        file_put_contents($this->tempDir.'/_partial.twig', 'private');

        expect($this->resolver->resolve('_partial', publicOnly: true))->toBeFalse();
    });

    it('resolves private templates when publicOnly is false', function (): void {
        file_put_contents($this->tempDir.'/_partial.twig', 'private');

        expect($this->resolver->resolve('_partial', publicOnly: false))->toBe(Path::normalizePath($this->tempDir.'/_partial.twig'));
    });

    it('uses custom private template trigger from config', function (): void {
        file_put_contents($this->tempDir.'/.hidden.twig', 'hidden');
        expect($this->resolver->exists('.hidden', publicOnly: true))->toBeTrue();

        Cms::config()->templates->privateTrigger = '.';

        expect($this->resolver->resolve('.hidden', publicOnly: true))->toBeFalse();
        expect($this->resolver->resolve('.hidden', publicOnly: false))->toBe(Path::normalizePath($this->tempDir.'/.hidden.twig'));
    });
});

describe('custom template extensions', function (): void {
    it('resolves templates with custom extensions', function (): void {
        Cms::config()->templates->defaultExtensions = ['htm'];

        file_put_contents($this->tempDir.'/page.htm', 'content');

        expect($this->resolver->resolve('page'))->toBe(Path::normalizePath($this->tempDir.'/page.htm'));
    });

    it('does not resolve templates with non-configured extensions', function (): void {
        Cms::config()->templates->defaultExtensions = ['htm'];

        file_put_contents($this->tempDir.'/page.twig', 'content');

        // Should not find .twig since only .htm is configured
        // But exact file match still works
        expect($this->resolver->resolve('page'))->toBeFalse();
    });
});

describe('custom index filenames', function (): void {
    it('resolves custom index filenames', function (): void {
        Cms::config()->templates->indexFilenames = ['default'];

        mkdir($this->tempDir.'/section', 0777, true);
        file_put_contents($this->tempDir.'/section/default.twig', 'default content');

        expect($this->resolver->resolve('section'))->toBe(Path::normalizePath($this->tempDir.'/section/default.twig'));
    });

    it('does not resolve standard index when custom filenames are set', function (): void {
        mkdir($this->tempDir.'/section', 0777, true);
        file_put_contents($this->tempDir.'/section/index.twig', 'index content');

        Cms::config()->templates->indexFilenames = ['index'];
        expect($this->resolver->resolve('section'))->not->toBeFalse();

        Cms::config()->templates->indexFilenames = ['default'];
        expect($this->resolver->resolve('section'))->toBeFalse();
    });
});

describe('template roots', function (): void {
    it('resolves templates from registered template roots', function (): void {
        $rootDir = $this->tempDir.'/custom-root';
        mkdir($rootDir, 0777, true);
        file_put_contents($rootDir.'/page.twig', 'root content');

        app(TemplateRoots::class)->register(TemplateMode::Cp, 'myroot', $rootDir);

        TemplateMode::set(TemplateMode::Cp);

        // New resolver to avoid cache
        $resolver = new TemplateResolver;

        expect($resolver->resolve('myroot/page'))->toBe(Path::normalizePath($rootDir.'/page.twig'));
    });

    it('resolves template root with empty prefix', function (): void {
        $rootDir = $this->tempDir.'/fallback-root';
        mkdir($rootDir, 0777, true);
        file_put_contents($rootDir.'/fallback.twig', 'fallback content');

        app(TemplateRoots::class)->register(TemplateMode::Cp, '', $rootDir);

        TemplateMode::set(TemplateMode::Cp);

        $resolver = new TemplateResolver;

        expect($resolver->resolve('fallback'))->toBe(Path::normalizePath($rootDir.'/fallback.twig'));

        $overrideDir = $this->tempDir.'/override-root';
        mkdir($overrideDir);
        file_put_contents($overrideDir.'/index.twig', 'override');
        app(TemplateRoots::class)->register(TemplateMode::Cp, 'fallback', $overrideDir);

        expect($resolver->resolve('fallback'))->toBe(Path::normalizePath($overrideDir.'/index.twig'));
    });
});

describe('template mode', function (): void {
    it('resolves templates in CP mode', function (): void {
        TemplateMode::set(TemplateMode::Cp);

        $cpTemplatesPath = TemplateMode::Cp->templatesPath();

        // CP templates path should contain actual Craft CP templates
        $resolver = new TemplateResolver;

        // The _layouts directory exists in CP templates
        expect($resolver->exists('_layouts/cp'))->toBeTrue();
    });

    it('resolves templates using the specified template mode', function (): void {
        file_put_contents($this->tempDir.'/site-only.twig', 'site content');

        TemplateMode::set(TemplateMode::Cp);

        // Should find it in Site mode even though current mode is CP
        expect($this->resolver->resolve('site-only', TemplateMode::Site))->toBe(Path::normalizePath($this->tempDir.'/site-only.twig'));
    });

    it('restores template mode after resolve with explicit mode', function (): void {
        TemplateMode::set(TemplateMode::Cp);

        file_put_contents($this->tempDir.'/test.twig', 'content');

        $this->resolver->resolve('test', TemplateMode::Site);

        expect(TemplateMode::get())->toBe(TemplateMode::Cp);
    });
});

describe('nested templates', function (): void {
    it('resolves deeply nested templates', function (): void {
        mkdir($this->tempDir.'/a/b/c', 0777, true);
        file_put_contents($this->tempDir.'/a/b/c/deep.twig', 'deep content');

        expect($this->resolver->resolve('a/b/c/deep'))->toBe(Path::normalizePath($this->tempDir.'/a/b/c/deep.twig'));
    });

    it('resolves nested index templates', function (): void {
        mkdir($this->tempDir.'/a/b', 0777, true);
        file_put_contents($this->tempDir.'/a/b/index.twig', 'nested index');

        expect($this->resolver->resolve('a/b'))->toBe(Path::normalizePath($this->tempDir.'/a/b/index.twig'));
    });
});
