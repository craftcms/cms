<?php

declare(strict_types=1);

use CraftCms\Cms\Deprecator\Deprecator;
use CraftCms\Cms\Support\Facades\Twig;
use Twig\Compiler;
use Twig\Extension\AbstractExtension;
use Twig\Node\Node;
use Twig\Node\TextNode;
use Twig\Token;
use Twig\TokenParser\AbstractTokenParser;

use function CraftCms\Cms\renderString;

beforeEach(function (): void {
    Deprecator::$logTarget = 'db';
    Deprecator::$throwExceptions = false;
});

/**
 * Returns a comment that gives a template a source of its own, so it's compiled rather than loaded from the compiled template cache.
 */
function uniqueTwigComment(): string
{
    return '{# '.uniqid('', true).' #}';
}

function twigDeprecationLogs(): array
{
    return collect(app(Deprecator::class)->getRequestLogs())
        ->map(fn ($log) => ['message' => $log->message, 'line' => $log->line])
        ->values()
        ->all();
}

it('logs Twig deprecations with the template line', function (): void {
    expect(renderString("\n\n{{ '42' ~ 1 + 41 }}".uniqueTwigComment()))->toBe("\n\n462");

    expect(twigDeprecationLogs())->toBe([[
        'message' => 'Since twig/twig 3.15: As the "~" infix operator will change its precedence in the next major version, add explicit parentheses to avoid behavior change.',
        'line' => 3,
    ]]);
});

it('logs extensions, token parsers, and nodes that Twig 4 will reject', function (): void {
    $node = new class(['body' => new TextNode('hi', 1)], [], 1) extends Node
    {
        public function compile(Compiler $compiler)
        {
            $compiler->write('\\OB_START')->raw(" ();\n")->subcompile($this->getNode('body'))->write("yield strtoupper(ob_get_clean());\n");
        }
    };

    $tokenParser = new class($node) extends AbstractTokenParser
    {
        public function __construct(private readonly Node $node) {}

        public function parse(Token $token)
        {
            $this->parser->getStream()->expect(Token::BLOCK_END_TYPE);

            return $this->node;
        }

        public function getTag()
        {
            return 'shout';
        }
    };

    Twig::registerExtension(new class($tokenParser) extends AbstractExtension
    {
        public function __construct(private readonly AbstractTokenParser $tokenParser) {}

        public function getFilters()
        {
            return [];
        }

        public function getTokenParsers(): array
        {
            return [$this->tokenParser];
        }
    });

    expect(renderString('{% shout %}'.uniqueTwigComment()))->toBe('HI');

    $messages = array_column(twigDeprecationLogs(), 'message');

    expect($messages)
        ->toContain('`'.get_debug_type($tokenParser).'::parse()` must declare a return type to be compatible with Twig 4.')
        ->toContain('`'.get_debug_type($tokenParser).'::getTag()` must declare a return type to be compatible with Twig 4.')
        ->toContain('`'.get_debug_type($node).'::compile()` must declare a return type to be compatible with Twig 4.')
        ->toContain('`'.get_debug_type($node)."` captures output with `ob_start()`, which won't capture anything on Twig 4. Wrap the nodes it captures in `Twig\\Node\\CaptureNode` instead.")
        ->and(collect($messages)->contains(fn (string $message) => str_ends_with($message, '::getFilters()` must declare a return type to be compatible with Twig 4.')))->toBeTrue()
        ->and(collect($messages)->contains(fn (string $message) => str_contains($message, '::getTokenParsers()')))->toBeFalse();

    // Anonymous class names contain a NUL byte, which PostgreSQL can't store
    expect(collect($messages)->contains(fn (string $message) => str_contains($message, "\0")))->toBeFalse()
        ->and(collect(app(Deprecator::class)->getRequestLogs())->pluck('key'))
        ->toContain('twig4-return-type:'.str_replace("\0", '', $node::class).'::compile');
});

it('logs duplicate macros with their template line', function (): void {
    renderString("{% macro a() %}{% endmacro %}\n{% macro a() %}{% endmacro %}".uniqueTwigComment());

    $log = collect(app(Deprecator::class)->getRequestLogs())
        ->first(fn ($log) => str_contains($log->message, 'Defining the macro "a" more than once'));

    expect($log->file)->not->toEndWith('.php')
        ->and($log->line)->toBe(2);
});

it('keeps the names of templates that Craft can’t resolve', function (): void {
    $template = Twig::get()->createTemplate("{{ '42' ~ 1 + 41 }}".uniqueTwigComment(), '../preview');

    expect($template->render())->toBe('462')
        ->and(collect(app(Deprecator::class)->getRequestLogs())->pluck('file'))->toContain('../preview');
});

it('doesn’t mistake strings and methods named `ob_start` for output buffering', function (): void {
    $node = new class([], [], 1) extends Node
    {
        public function compile(Compiler $compiler): void
        {
            $compiler->write("yield '")->raw('ob_start()')->raw("'; // ob_start()\n")->write('if (false) { $this->ob_start(); }'."\n");
        }
    };

    Twig::registerExtension(new class($node) extends AbstractExtension
    {
        public function __construct(private readonly Node $node) {}

        public function getTokenParsers(): array
        {
            return [new class($this->node) extends AbstractTokenParser
            {
                public function __construct(private readonly Node $node) {}

                public function parse(Token $token): Node
                {
                    $this->parser->getStream()->expect(Token::BLOCK_END_TYPE);

                    return $this->node;
                }

                public function getTag(): string
                {
                    return 'quoted';
                }
            }];
        }
    });

    expect(renderString('{% quoted %}'.uniqueTwigComment()))->toBe('ob_start()')
        ->and(collect(app(Deprecator::class)->getRequestLogs())->pluck('key')->filter(fn (string $key) => str_starts_with($key, 'twig4-ob-start:')))->toBeEmpty();
});

it('attributes deprecations to unquoted template names that contain spaces', function (): void {
    app(Deprecator::class)->logTwigDeprecation('Since twig/twig 3.0: Twig Filter "split in two" is deprecated in my templates/page at line 3.', []);

    $log = collect(app(Deprecator::class)->getRequestLogs())->last();

    expect($log->file)->toBe('my templates/page')
        ->and($log->line)->toBe(3)
        ->and($log->message)->toBe('Since twig/twig 3.0: Twig Filter "split in two" is deprecated.');
});
