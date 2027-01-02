<?php

declare(strict_types=1);

use CraftCms\Aliases\Aliases;
use CraftCms\Cms\Entry\Elements\Entry;
use CraftCms\Cms\Twig\Twig;
use CraftCms\Cms\View\Events\TemplateRendered;
use CraftCms\Cms\View\Events\TemplateRendering;
use CraftCms\Cms\View\TemplateEngine;
use CraftCms\Cms\View\TemplateManager;
use CraftCms\Cms\View\TemplateMode;
use Illuminate\Support\Facades\Date;
use Illuminate\Support\Facades\Event;
use Illuminate\Support\Facades\File;
use Twig\Extension\AbstractExtension;
use Twig\Extension\EscaperExtension;
use Twig\Extension\GlobalsInterface;
use Twig\Markup;
use Twig\Sandbox\SecurityError;
use Twig\Sandbox\SecurityNotAllowedMethodError;
use Yiisoft\Arrays\ArrayableInterface;

beforeEach(function (): void {
    $this->tempDir = sys_get_temp_dir().'/craft-template-renderer-test-'.uniqid();
    File::ensureDirectoryExists($this->tempDir);

    Aliases::set('@templates', $this->tempDir);
    TemplateMode::set(TemplateMode::Site);

    file_put_contents($this->tempDir.'/test-template.twig', 'Hello from test template');
    file_put_contents($this->tempDir.'/other-template.twig', 'Other template content');
    file_put_contents($this->tempDir.'/greeting.twig', 'Hello, {{ name }}!');

    app()->forgetScopedInstances();

    $this->manager = app(TemplateManager::class);
});

afterEach(function (): void {
    File::deleteDirectory($this->tempDir);
});

describe('renderString', function (): void {
    it('renders string templates', function (string $template, array $variables, string $expected): void {
        $result = $this->manager->renderTwigString($template, $variables);

        expect($result)->toBe($expected);
    })->with([
        'static string without dynamic tags' => ['Hello, world!', [], 'Hello, world!'],
        'twig variable interpolation' => ['Hello, {{ name }}!', ['name' => 'Craft'], 'Hello, Craft!'],
        'twig expression' => ['{{ 1 + 2 }}', [], '3'],
        'array variables with filter' => ['{{ items|join(", ") }}', ['items' => ['a', 'b', 'c']], 'a, b, c'],
    ]);

    it('short-circuits the null-safe operator instead of erroring', function (string $template, array $variables, string $expected): void {
        config(['app.debug' => true]);
        app()->forgetScopedInstances();

        $result = $this->manager->renderTwigString($template, $variables);

        expect($result)->toBe($expected);
    })->with([
        'property access on null' => ['{{ user?.name }}', ['user' => null], ''],
        'method call on null' => ['{{ user?.getName() }}', ['user' => null], ''],
        'chained null-safe access short-circuits at the first null' => ['{{ user?.profile?.name }}', ['user' => null], ''],
        'non-null case still resolves normally' => ['{{ user?.name }}', ['user' => ['name' => 'Bob']], 'Bob'],
    ]);

    it('does not escape HTML by default', function (): void {
        $result = $this->manager->renderTwigString('{{ html }}', ['html' => '<strong>bold</strong>']);

        expect($result)->toBe('<strong>bold</strong>');
    });

    it('restores the default escaper strategy after rendering', function (bool $escapeHtml): void {
        $twig = app(Twig::class)->get();
        $escaper = $twig->getExtension(EscaperExtension::class);
        $originalStrategy = $escaper->getDefaultStrategy('template.html');

        $this->manager->renderTwigString('{{ 1 + 1 }}', escapeHtml: $escapeHtml);

        expect($escaper->getDefaultStrategy('template.html'))->toBe($originalStrategy);
    })->with([
        'escapeHtml disabled' => [false],
        'escapeHtml enabled' => [true],
    ]);

    it('escapes HTML only when asked, whichever way the template was first rendered', function (bool $escapeFirst): void {
        $variables = ['html' => '<b>&</b>'];
        $template = '{{ html }}'.($escapeFirst ? '@escaped-first' : '@plain-first');
        $render = fn (bool $escapeHtml) => $this->manager->renderTwigString($template, $variables, escapeHtml: $escapeHtml);

        $renders = $escapeFirst ? [true, false] : [false, true];
        $results = array_combine(
            array_map(fn (bool $escapeHtml) => $escapeHtml ? 'escaped' : 'plain', $renders),
            array_map($render, $renders),
        );

        expect($results['plain'])->toStartWith('<b>&</b>')
            ->and($results['escaped'])->toStartWith('&lt;b&gt;&amp;&lt;/b&gt;');
    })->with([
        'plain first' => [false],
        'escaped first' => [true],
    ]);
});

describe('renderTemplate', function (): void {
    it('renders a template file', function (): void {
        $result = $this->manager->renderTemplate('test-template.twig', renderer: TemplateEngine::Twig);

        expect($result)->toBe('Hello from test template');
    });

    it('renders a template with variables', function (): void {
        $result = $this->manager->renderTemplate('greeting.twig', ['name' => 'World'], renderer: TemplateEngine::Twig);

        expect($result)->toBe('Hello, World!');
    });

    it('allows the TemplateRendering event to modify the template name', function (): void {
        Event::listen(TemplateRendering::class, function (TemplateRendering $event): void {
            $event->template = 'other-template.twig';
        });

        expect($this->manager->renderTemplate('test-template.twig', renderer: TemplateEngine::Twig))
            ->toBe('Other template content');
    });
});

describe('renderObjectTemplate', function (): void {
    it('renders object templates', function (string $template, object $object, array $variables, string $expected): void {
        $result = $this->manager->renderObjectTemplate($template, $object, $variables);

        expect($result)->toBe($expected);
    })->with([
        'static string without dynamic tags' => ['Hello, world!', new stdClass, [], 'Hello, world!'],
        'object property shorthand' => ['{name}', (object) ['name' => 'Craft'], [], 'Craft'],
        'property with surrounding text' => ['Entry: {title}', (object) ['title' => 'My Entry'], [], 'Entry: My Entry'],
        'additional variables' => ['{extra}', new stdClass, ['extra' => 'bonus'], 'bonus'],
        'object via explicit object variable' => ['{{ object.foo }}', (object) ['foo' => 'bar'], [], 'bar'],
        'multiple property shorthand tags' => ['{first} {last}', (object) ['first' => 'John', 'last' => 'Doe'], [], 'John Doe'],
        'additional variables take priority' => ['{name}', (object) ['name' => 'from object'], ['name' => 'from variables'], 'from variables'],
    ]);

    it('uses the current environment after warming an object template', function (bool $extension): void {
        $twig = app(Twig::class);
        foreach (['first', 'replacement'] as $value) {
            if ($extension) {
                $twig->registerExtension(new class($value) extends AbstractExtension implements GlobalsInterface
                {
                    public function __construct(private readonly string $value) {}

                    public function getGlobals(): array
                    {
                        return ['generation' => $this->value];
                    }
                }, TemplateMode::Site);
            } else {
                $environment = $twig->create();
                $environment->addGlobal('generation', $value);
                $twig->set($environment, TemplateMode::Site);
            }
            expect($this->manager->renderObjectTemplate('{{ generation }}', new stdClass))->toBe($value);
        }
    })->with([false, true]);

    it('selects the same original fields on cold and warm renders', function (): void {
        $object = Mockery::mock(ArrayableInterface::class);
        $object->shouldReceive('fields')->andReturn(['name', 'object', '_variables']);
        $object->shouldReceive('extraFields')->andReturn([]);
        $object->shouldReceive('toArray')->with(['name'], [], false)->twice()->andReturn(['name' => 'Craft']);

        expect($this->manager->renderObjectTemplate('{name}', $object))->toBe('Craft')
            ->and($this->manager->renderObjectTemplate('{name}', $object))->toBe('Craft');
    });

    it('trims the output', function (): void {
        $result = $this->manager->renderObjectTemplate('{name}', (object) ['name' => '  spaced  ']);

        expect($result)->toBe('spaced');
    });

    it('restores strict variables setting after rendering', function (): void {
        $twig = app(Twig::class)->get();
        $wasStrict = $twig->isStrictVariables();

        $this->manager->renderObjectTemplate('{foo}', (object) ['foo' => 'bar']);

        expect($twig->isStrictVariables())->toBe($wasStrict);
    });

    it('does not escape output by default', function (): void {
        $object = (object) ['value' => '<script>alert(1)</script>'];

        $result = $this->manager->renderObjectTemplate('{value}@1', $object);

        expect($result)->toBe('<script>alert(1)</script>@1');
    });

    it('escapes output per escaper strategy when the same template is rendered both ways', function (): void {
        $object = (object) ['value' => '<b>&</b>'];

        $plain = $this->manager->renderObjectTemplate('{value}@3', $object);
        $escaped = $this->manager->renderObjectTemplate('{value}@3', $object, escaperStrategy: 'html');

        expect($plain)->toBe('<b>&</b>@3')
            ->and($escaped)->toBe('&lt;b&gt;&amp;&lt;/b&gt;@3');
    });

    it('escapes output when an escaper strategy is given', function (): void {
        $object = (object) ['value' => '<script>alert(1)</script>'];

        $result = $this->manager->renderObjectTemplate('{value}@2', $object, escaperStrategy: 'html');

        expect($result)->toBe('&lt;script&gt;alert(1)&lt;/script&gt;@2');
    });
});

describe('normalizeObjectTemplate', function (): void {
    it('converts property shorthand to twig output', function (string $template, string $expected): void {
        $result = $this->manager->normalizeObjectTemplate($template);

        expect($result)->toBe($expected);
    })->with([
        'simple property' => ['{title}', '{{ (_variables.title ?? object.title) }}'],
        'property with filter' => ['{title|upper}', '{{ (_variables.title ?? object.title)|upper }}'],
        'function call' => ['{clone()}', '{{ clone() }}'],
    ]);

    it('leaves twig tags unchanged', function (string $template): void {
        $result = $this->manager->normalizeObjectTemplate($template);

        expect($result)->toBe($template);
    })->with([
        'print tag' => ['{{ someVar }}'],
        'block tag' => ['{% if true %}yes{% endif %}'],
        'verbatim block' => ['{% verbatim %}{title}{% endverbatim %}'],
        'hash literal' => ['{{ {key: "value"} }}'],
        'nested objects' => ['{{ {"outer": {"inner": "value"}} }}'],
    ]);

    it('does not convert object literals', function (string $template): void {
        $result = $this->manager->normalizeObjectTemplate($template);

        expect($result)->toBe($template);
    })->with([
        'double-quoted key' => ['{"key": "value"}'],
        'single-quoted key' => ["{  'key': 'value'}"],
    ]);

    it('handles multiple property tags in the same template', function (): void {
        $result = $this->manager->normalizeObjectTemplate('{title} - {slug}');

        expect($result)->toContain('(_variables.title ?? object.title)')
            ->toContain('(_variables.slug ?? object.slug)');
    });

    it('wraps code in verbatim blocks', function (string $template): void {
        $result = $this->manager->normalizeObjectTemplate($template);

        expect($result)->toContain('{% verbatim %}')
            ->toContain('{% endverbatim %}');
    })->with([
        'inline code' => ['`{title}`'],
        'code block' => ['```{title}```'],
    ]);

    it('returns plain text unchanged', function (): void {
        $result = $this->manager->normalizeObjectTemplate('Just plain text');

        expect($result)->toBe('Just plain text');
    });

    it('converts property tags mixed with twig tags', function (): void {
        $result = $this->manager->normalizeObjectTemplate('{title} {{ someGlobal }}');

        expect($result)->toContain('(_variables.title ?? object.title)')
            ->toContain('{{ someGlobal }}');
    });
});

describe('sandboxed rendering', function (): void {
    it('renders sandboxed strings', function (): void {
        $result = $this->manager->renderSandboxedString('{{ 1 + 1 }}');

        expect($result)->toBe('2');
    });

    it('does not allow Facade calls in sandbox', function (): void {
        $this->manager->renderSandboxedString('{{ Config.get("app.name") }}');
    })->throws(SecurityNotAllowedMethodError::class);

    it('allows dates to be converted to strings in sandbox', function (string $template, string $expected): void {
        $date = Date::parse('2026-01-02 12:04:05', 'UTC');

        expect($this->manager->renderSandboxedString($template, ['date' => $date]))->toBe($expected);
    })->with([
        'date filter' => ['{{ date|date("Y-m-d") }}', '2026-01-02'],
        'output' => ['{{ date }}', '2026-01-02 12:04:05'],
    ]);

    it('does not allow other date methods in sandbox', function (): void {
        $this->manager->renderSandboxedString('{{ date.addDay() }}', ['date' => now()]);
    })->throws(SecurityNotAllowedMethodError::class);

    it('does not allow the attribute() function in sandbox', function (): void {
        $this->manager->renderSandboxedString('{{ attribute(_context, "foo") }}');
    })->throws(SecurityError::class);

    it('does not let sandboxed templates replace the content of Markup objects', function (string $template): void {
        $this->manager->renderSandboxedString($template, ['safe' => new Markup('original', 'UTF-8')]);
    })->throws(SecurityNotAllowedMethodError::class)->with([
        'constructor' => ['{% set x = safe.__construct("<script>", "UTF-8") %}{{ safe }}'],
        'withContent()' => ['{{ safe.withContent("<script>") }}'],
    ]);

    it('allows tests that don’t convert values to strings in sandbox', function (string $template, string $expected): void {
        $stringable = new class implements Stringable
        {
            public function __toString(): string
            {
                return 'SECRET';
            }
        };

        expect($this->manager->renderSandboxedString($template, ['stringable' => $stringable, 'entry' => new Entry]))->toBe($expected);
    })->with([
        ['{{ stringable is object ? "y" : "n" }}', 'y'],
        ['{{ stringable is string ? "y" : "n" }}', 'n'],
        ['{{ stringable is instance of("Stringable") ? "y" : "n" }}', 'y'],
        ['{{ entry is empty ? "y" : "n" }}', 'n'],
        ['{{ [entry] is empty ? "y" : "n" }}', 'n'],
    ]);

    it('checks __toString() for the empty test in sandbox', function (): void {
        $stringable = new class implements Stringable
        {
            public function __toString(): string
            {
                return '';
            }
        };

        $this->manager->renderSandboxedString('{{ stringable is empty ? "y" : "n" }}', ['stringable' => $stringable]);
    })->throws(SecurityNotAllowedMethodError::class);

    it('renders sandboxed templates', function (): void {
        Event::fake([TemplateRendering::class, TemplateRendered::class]);

        $result = $this->manager->renderSandboxedTemplate('test-template.twig');

        expect($result)->toBe('Hello from test template');

        Event::assertDispatched(TemplateRendering::class);
        Event::assertDispatched(fn (TemplateRendered $event) => $event->rendererName === TemplateEngine::Twig->value);
    });

    it('returns the template as-is when sandbox is enabled and there are no dynamic tags', function (): void {
        Event::fake([TemplateRendering::class, TemplateRendered::class]);

        $result = $this->manager->renderSandboxedObjectTemplate('hello world', new stdClass);

        expect($result)->toBe('hello world');

        Event::assertNotDispatched(TemplateRendering::class);
        Event::assertNotDispatched(TemplateRendered::class);
    });
});
