<?php

declare(strict_types=1);

namespace CraftCms\Cms\Twig;

use CraftCms\Cms\Support\Facades\Deprecator;
use Override;
use PhpToken;
use ReflectionClass;
use ReflectionMethod;
use Twig\Compiler as TwigCompiler;
use Twig\Extension\ExtensionInterface;
use Twig\Node\ModuleNode;
use Twig\Node\Node;
use Twig\TokenParser\TokenParserInterface;

/**
 * Compiles templates, and logs deprecation warnings for code that Twig 4 will reject, which Twig 3 doesn't report.
 *
 * @since 6.0.0
 */
class Compiler extends TwigCompiler
{
    /**
     * Methods that Twig 4 requires to declare a return type, by the interface or class that declares them.
     */
    private const array RETURN_TYPED_METHODS = [
        ExtensionInterface::class => ['getTokenParsers', 'getNodeVisitors', 'getFilters', 'getTests', 'getFunctions'],
        TokenParserInterface::class => ['parse', 'getTag'],
        Node::class => ['compile'],
    ];

    /**
     * @var array<class-string, true> Classes whose return types have been checked
     */
    private array $checkedClasses = [];

    /**
     * @var list<array{int, int, Node}> Where each compiled node's code starts and ends in the source, with nodes listed before the nodes that contain them
     */
    private array $nodeRanges = [];

    #[Override]
    public function compile(Node $node, int $indentation = 0)
    {
        if ($node instanceof ModuleNode) {
            foreach ($this->getEnvironment()->getExtensions() as $extension) {
                $this->checkReturnTypes($extension);
            }
            foreach ($this->getEnvironment()->getTokenParsers() as $tokenParser) {
                $this->checkReturnTypes($tokenParser);
            }
        }

        // parent::compile() resets the source too, but only after compileNode() has recorded where the node's code starts
        $this->reset($indentation);
        $this->nodeRanges = [];

        try {
            $result = $this->compileNode($node, fn () => parent::compile($node, $indentation));
            $this->checkForOutputBuffering();

            return $result;
        } finally {
            $this->nodeRanges = [];
        }
    }

    #[Override]
    public function subcompile(Node $node, bool $raw = true)
    {
        return $this->compileNode($node, fn () => parent::subcompile($node, $raw));
    }

    /**
     * @template T
     *
     * @param  callable(): T  $compile
     * @return T
     */
    private function compileNode(Node $node, callable $compile): mixed
    {
        $this->checkReturnTypes($node);
        $start = strlen($this->getSource());

        try {
            return $compile();
        } finally {
            $this->nodeRanges[] = [$start, strlen($this->getSource()), $node];
        }
    }

    private function checkReturnTypes(object $object): void
    {
        if (isset($this->checkedClasses[$object::class])) {
            return;
        }

        $this->checkedClasses[$object::class] = true;

        foreach (self::RETURN_TYPED_METHODS as $type => $methods) {
            if (! $object instanceof $type) {
                continue;
            }

            foreach ($methods as $name) {
                $method = new ReflectionMethod($object, $name);
                $class = $method->getDeclaringClass()->getName();

                if (! $method->hasReturnType() && ! $this->isTwigClass($class)) {
                    Deprecator::log(
                        sprintf('twig4-return-type:%s::%s', $this->storableClassName($class), $name),
                        sprintf('`%s::%s()` must declare a return type to be compatible with Twig 4.', $this->readableClassName($class), $name),
                        $method->getFileName() ?: null,
                        $method->getStartLine() ?: null,
                    );
                }
            }
        }
    }

    /**
     * Returns whether a class is part of Twig itself, judging by its file, as anonymous subclasses of Twig classes share their namespace.
     */
    private function isTwigClass(string $class): bool
    {
        $twigDir = dirname((string) new ReflectionClass(TwigCompiler::class)->getFileName()).DIRECTORY_SEPARATOR;

        return str_starts_with((string) new ReflectionClass($class)->getFileName(), $twigDir);
    }

    /**
     * Returns a class name without the NUL byte that anonymous class names contain, which PostgreSQL can't store.
     * Anonymous classes keep their file and line, so each one gets its own deprecation warning.
     */
    private function storableClassName(string $class): string
    {
        return str_replace("\0", '', $class);
    }

    /**
     * Returns a class name as PHP shows it, such as `Twig\Node\Node@anonymous`.
     */
    private function readableClassName(string $class): string
    {
        return strstr($class, "\0", true) ?: $class;
    }

    /**
     * Logs custom nodes that capture their output with `ob_start()`, which captures nothing on Twig 4, as Twig 4 yields output instead of echoing it.
     * The whole source is checked at once, as nodes can write a call or a string across several `raw()` and `write()` calls.
     */
    private function checkForOutputBuffering(): void
    {
        $source = $this->getSource();

        if (stripos($source, 'ob_start') === false) {
            return;
        }

        $prefix = str_starts_with($source, '<?php') ? '' : '<?php ';
        $tokens = array_values(array_filter(PhpToken::tokenize($prefix.$source), fn (PhpToken $token): bool => ! $token->isIgnorable()));
        $logged = [];

        foreach ($tokens as $i => $token) {
            if (
                ! $token->is([T_STRING, T_NAME_FULLY_QUALIFIED]) ||
                strcasecmp(ltrim($token->text, '\\'), 'ob_start') !== 0 ||
                ($tokens[$i + 1] ?? null)?->text !== '(' ||
                ($tokens[$i - 1] ?? null)?->is([T_OBJECT_OPERATOR, T_NULLSAFE_OBJECT_OPERATOR, T_DOUBLE_COLON, T_FUNCTION])
            ) {
                continue;
            }

            // The innermost node whose code contains the call
            $position = $token->pos - strlen($prefix);
            $node = array_find($this->nodeRanges, fn (array $range): bool => $range[0] <= $position && $position < $range[1])[2] ?? null;

            if ($node === null || isset($logged[$node::class]) || $this->isTwigClass($node::class)) {
                continue;
            }

            $logged[$node::class] = true;

            Deprecator::log(
                sprintf('twig4-ob-start:%s', $this->storableClassName($node::class)),
                sprintf("`%s` captures output with `ob_start()`, which won't capture anything on Twig 4. Wrap the nodes it captures in `Twig\\Node\\CaptureNode` instead.", $this->readableClassName($node::class)),
                $node->getTemplateName(),
                $node->getTemplateLine() ?: null,
            );
        }
    }
}
