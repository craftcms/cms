<?php

declare(strict_types=1);

namespace CraftCms\Cms\Support;

use CraftCms\Aliases\Aliases;
use CraftCms\Cms\Asset\Elements\Asset;
use CraftCms\Cms\Http\Middleware\PreventRequestForgery;
use CraftCms\Cms\Image\SvgAllowedAttributes;
use CraftCms\Cms\Support\Exceptions\InvalidHtmlTagException;
use CraftCms\Cms\Support\Facades\HtmlStack;
use CraftCms\Cms\Support\Facades\Security;
use DOMElement;
use enshrined\svgSanitize\Sanitizer;
use Exception;
use Illuminate\Support\Collection;
use Illuminate\Support\Facades\Crypt;
use Illuminate\Support\Facades\Log;
use InvalidArgumentException;
use RuntimeException;
use Stringable;
use Symfony\Component\DomCrawler\Crawler;
use Throwable;
use Yiisoft\Html\Html as YiiHtml;
use Yiisoft\Html\NoEncode;
use Yiisoft\Html\Tag\Button;
use Yiisoft\Html\Tag\Input;
use Yiisoft\Html\Tag\Ol;
use Yiisoft\Html\Tag\Script;
use Yiisoft\Html\Tag\Ul;

use function CraftCms\Cms\template;

/**
 * @mixin YiiHtml
 *
 * @since 6.0.0
 */
class Html
{
    public const string TITLE_TAG_RE = '/<title(\s+([\s\S]*?))?>.*?<\/title>\s*/is';

    /**
     * Matches an SVG's leading XML declaration.
     *
     * Worth stripping from anything bound for the CP: an XML processing
     * instruction is not valid HTML, and Vue's runtime template compiler
     * throws on it in a production build.
     */
    public const string XML_DECLARATION_RE = '/<\?xml.*?\?>\s*/';

    /**
     * @var string[] List of tag attributes that should be specially handled when their values are of array type.
     *               In particular, if the value of the `data` attribute is `['name' => 'xyz', 'age' => 13]`, two attributes
     *               will be generated instead of one: `data-name="xyz" data-age="13"`.
     */
    public static array $dataAttributes = [
        'aria',
        'data',
        'data-ng',
        'ng',
    ];

    /**
     * List of void elements. These only have a start tag; end tags must not be specified.
     *
     * {@see https://www.w3.org/TR/html-markup/syntax.html#void-element}
     */
    private const array VOID_ELEMENTS = [
        'area' => 1,
        'base' => 1,
        'br' => 1,
        'col' => 1,
        'command' => 1,
        'embed' => 1,
        'hr' => 1,
        'img' => 1,
        'input' => 1,
        'keygen' => 1,
        'link' => 1,
        'meta' => 1,
        'param' => 1,
        'source' => 1,
        'track' => 1,
        'wbr' => 1,
    ];

    /**
     * @var string[]
     *
     * @see _sortedDataAttributes()
     */
    private static array $_sortedDataAttributes;

    /**
     * Reduces HTML to its text: block ends become line breaks, and list items get bullets. Entities are decoded, so
     * the text can still contain tags; check it with {@see isPlainText()} before showing it as text.
     *
     * @since 6.0.0
     */
    public static function toText(string $html): string
    {
        if (strip_tags($html) === $html) {
            return html_entity_decode($html, ENT_QUOTES | ENT_HTML5);
        }

        $text = preg_replace('/<li\\b[^>]*>/i', '• ', $html) ?? $html;
        $text = preg_replace('/<br\\b(?:[^>"\']|"[^"]*"|\'[^\']*\')*>|<\\/(p|div|li|h[1-6]|blockquote|pre|tr|figure)>/i', "\n", $text) ?? $text;
        $text = html_entity_decode(strip_tags($text), ENT_QUOTES | ENT_HTML5);
        $text = preg_replace("/[ \t]+\n/", "\n", $text) ?? $text;

        return trim(preg_replace("/\n{3,}/", "\n\n", $text) ?? $text);
    }

    /**
     * Returns whether a string is valid UTF-8 without HTML tags, so it’s safe to show as text, such as in a diff.
     *
     * @since 6.0.0
     */
    public static function isPlainText(string $value): bool
    {
        return mb_check_encoding($value, 'UTF-8') && strip_tags($value) === $value;
    }

    public static function decode(string $content): string
    {
        return htmlspecialchars_decode($content, ENT_QUOTES | ENT_HTML5);
    }

    /**
     * Will take an HTML string and an associative array of key=>value pairs, HTML encode the values and swap them back
     * into the original string using the keys as tokens.
     *
     * @param  string  $html  The HTML string.
     * @param  array<array-key, Stringable|string>  $variables  An associative array of key => value pairs to be applied to the HTML string using `strtr`.
     * @return string The HTML string with the encoded variable values swapped in.
     */
    public static function encodeParams(string $html, array $variables = []): string
    {
        // Normalize the param keys
        $normalizedVariables = [];

        foreach ($variables as $key => $value) {
            $key = '{'.trim((string) $key, '{}').'}';
            $normalizedVariables[$key] = self::encode($value);
        }

        return strtr($html, $normalizedVariables);
    }

    /**
     * Converts spaces into `%20` entities.
     */
    public static function encodeSpaces(string $str): string
    {
        return str_replace(' ', '%20', $str);
    }

    /**
     * Disables any form inputs in the given HTML.
     */
    public static function disableInputs(callable|string|null $html): ?string
    {
        if (! is_string($html) && is_callable($html)) {
            // Call it to get the HTML, but disregard the JS
            HtmlStack::startJsBuffer();
            try {
                $html = $html();
            } finally {
                HtmlStack::clearJsBuffer();
            }
        }

        if ($html === null || $html === '') {
            return $html;
        }

        $crawler = new Crawler("<html><body>$html</body></html>");

        $inputContainers = $crawler->filter('.field > .input');
        foreach ($inputContainers as $inputContainer) {
            /** @var DOMElement $inputContainer */
            $class = Str::of($inputContainer->getAttribute('class'))
                ->explode(' ')
                ->filter()
                ->add('disabled')
                ->unique()
                ->join(' ');

            $inputContainer->setAttribute('class', $class);
        }

        $inputs = $crawler->filter('input,textarea,select,button:not(.fieldtoggle)');
        foreach ($inputs as $input) {
            /** @var DOMElement $input */
            if (! $input->hasAttribute('disabled')) {
                $input->setAttribute('disabled', '');
            }
        }

        return $crawler->filter('body')->first()->html();
    }

    /**
     * Generates a hidden CSRF input tag.
     *
     * Printing the token saves the visitor’s session and marks the response `no-cache`. Forms posted from
     * the same origin don’t need one, as `PreventRequestForgery` accepts them by their `Sec-Fetch-Site` or `Origin` header.
     * Nothing is printed when `PreventRequestForgery::useOriginOnly()` is enabled, as tokens are never checked then.
     */
    public static function csrfInput(): string
    {
        if (PreventRequestForgery::checksOriginOnly()) {
            return '';
        }

        return (string) csrf_field();
    }

    /**
     * @param  array<array-key, mixed>|string  $action
     * @param  array<string, mixed>  $options
     */
    public static function beginForm(array|string $action = '', string $method = 'post', array $options = []): string
    {
        $options['accept-charset'] ??= 'UTF-8';

        return YiiHtml::form($action, $method, $options)->open();
    }

    /**
     * Generates a hidden `action` input tag.
     *
     * @param  string  $route  The action route
     * @param  array<string, mixed>  $options  The tag options in terms of name-value pairs. These will be rendered as
     *                                         the attributes of the resulting tag. The values will be HTML-encoded using [[encode()]].
     *                                         If a value is null, the corresponding attribute will not be rendered.
     *                                         See [[renderTagAttributes()]] for details on how attributes are being rendered.
     * @return string The generated hidden input tag
     */
    public static function actionInput(string $route, array $options = []): string
    {
        return self::hiddenInput('action', $route, $options)->render();
    }

    /**
     * Generates a hidden `redirect` input tag.
     *
     * @param  string  $url  The URL to redirect to
     * @param  array<string, mixed>  $options  The tag options in terms of name-value pairs. These will be rendered as
     *                                         the attributes of the resulting tag. The values will be HTML-encoded using [[encode()]].
     *                                         If a value is null, the corresponding attribute will not be rendered.
     *                                         See [[renderTagAttributes()]] for details on how attributes are being rendered.
     * @return string The generated hidden input tag
     *
     * @throws Exception if the validation key could not be written
     * @throws RuntimeException when HMAC generation fails
     */
    public static function redirectInput(string $url, array $options = []): string
    {
        return self::hiddenInput('redirect', Crypt::encrypt($url), $options)->render();
    }

    /**
     * Generates a hidden `failMessage` input tag.
     *
     * @param  string  $message  The flash message to shown on failure
     * @param  array<string, mixed>  $options  The tag options in terms of name-value pairs. These will be rendered as
     *                                         the attributes of the resulting tag. The values will be HTML-encoded using [[encode()]].
     *                                         If a value is null, the corresponding attribute will not be rendered.
     *                                         See [[renderTagAttributes()]] for details on how attributes are being rendered.
     * @return string The generated hidden input tag
     *
     * @throws Exception if the validation key could not be written
     * @throws RuntimeException when HMAC generation fails
     */
    public static function failMessageInput(string $message, array $options = []): string
    {
        return self::hiddenInput('failMessage', Crypt::encrypt($message), $options)->render();
    }

    /**
     * Generates a hidden `successMessage` input tag.
     *
     * @param  string  $message  The flash message to shown on success
     * @param  array<string, mixed>  $options  The tag options in terms of name-value pairs. These will be rendered as
     *                                         the attributes of the resulting tag. The values will be HTML-encoded using [[encode()]].
     *                                         If a value is null, the corresponding attribute will not be rendered.
     *                                         See [[renderTagAttributes()]] for details on how attributes are being rendered.
     * @return string The generated hidden input tag
     *
     * @throws Exception if the validation key could not be written
     * @throws RuntimeException when HMAC generation fails
     */
    public static function successMessageInput(string $message, array $options = []): string
    {
        return self::hiddenInput('successMessage', Crypt::encrypt($message), $options)->render();
    }

    /** @param array<string, mixed> $attributes */
    public static function hiddenInput(
        ?string $name = null,
        bool|float|int|string|Stringable|null $value = null,
        array $attributes = [],
    ): Input {
        $tag = Input::hidden($name, $value);

        return $attributes === [] ? $tag : $tag->addAttributes(self::normalizeTagAttributes($attributes));
    }

    /** @param array<string, mixed> $attributes */
    public static function button(string $content = 'Button', array $attributes = []): Button
    {
        $tag = YiiHtml::button($content);

        return $attributes === [] ? $tag : $tag->addAttributes(self::normalizeTagAttributes($attributes));
    }

    /** @param array<string, mixed> $attributes */
    public static function tag(string $name, bool|float|int|string|Stringable|null $content = '', array $attributes = []): string
    {
        return YiiHtml::tag($name)
            ->content(NoEncode::string((string) $content))
            ->attributes(self::normalizeTagAttributes($attributes))
            ->render();
    }

    /** {@see YiiHtml::openTag} */
    /** @param array<string, mixed> $options */
    public static function beginTag(string $name, array $options = []): string
    {
        return YiiHtml::openTag($name, self::normalizeTagAttributes($options));
    }

    /** {@see YiiHtml::closeTag} */
    public static function endTag(string $name): string
    {
        return YiiHtml::closeTag($name);
    }

    /**
     * @param  array<array-key, mixed>|string|null  $url
     * @param  array<string, mixed>  $options
     */
    public static function a(Stringable|string $text, array|string|null $url = null, array $options = []): string
    {
        if ($url !== null) {
            // Use UrlHelper::url() instead of Url::to()
            $options['href'] = Url::url($url);
        }

        return self::tag('a', $text, $options);
    }

    /**
     * @param  array<array-key, Stringable|string>  $items
     * @param  array<string, mixed>  $attributes
     */
    public static function ul(array $items = [], array $attributes = [], bool $encode = true): Ul
    {
        return YiiHtml::ul(self::normalizeTagAttributes($attributes))
            ->strings(array_map(strval(...), $items), encode: $encode);
    }

    /**
     * @param  array<array-key, Stringable|string>  $items
     * @param  array<string, mixed>  $attributes
     */
    public static function ol(array $items = [], array $attributes = [], bool $encode = true): Ol
    {
        return YiiHtml::ol(self::normalizeTagAttributes($attributes))
            ->strings(array_map(strval(...), $items), encode: $encode);
    }

    /**
     * Appends HTML to the end of the given tag.
     *
     * @param  string  $tag  The HTML tag that `$html` should be appended to
     * @param  string  $html  The HTML to append to `$tag`.
     * @param  string|null  $ifExists  What to do if `$tag` already contains a child of the same type as the element
     *                                 defined by `$html`. Set to `'keep'` if no action should be taken, or `'replace'` if it should be replaced
     *                                 by `$tag`.
     * @return string The modified HTML
     */
    public static function appendToTag(string $tag, string $html, ?string $ifExists = null): string
    {
        return self::_addToTagInternal($tag, $html, 'htmlEnd', $ifExists);
    }

    /**
     * Prepends HTML to the beginning of given tag.
     *
     * @param  string  $tag  The HTML tag that `$html` should be prepended to
     * @param  string  $html  The HTML to prepend to `$tag`.
     * @param  string|null  $ifExists  What to do if `$tag` already contains a child of the same type as the element
     *                                 defined by `$html`. Set to `'keep'` if no action should be taken, or `'replace'` if it should be replaced
     *                                 by `$tag`.
     * @return string The modified HTML
     */
    public static function prependToTag(string $tag, string $html, ?string $ifExists = null): string
    {
        return self::_addToTagInternal($tag, $html, 'htmlStart', $ifExists);
    }

    /**
     * Parses an HTML tag and returns info about it and its children.
     *
     * @param  string  $tag  The HTML tag
     * @param  int  $offset  The offset to start looking for a tag
     * @return array{type: string, attributes: array<string, mixed>, children: list<array<string, mixed>>, start: int, end: int, htmlStart: ?int, htmlEnd: ?int} An array containing `type`, `attributes`, `children`, `start`, `end`, `htmlStart`, and `htmlEnd`
     *                                                                                                                                                           properties. Nested text nodes will be represented as arrays within `children` with `type` set to `'text'`, and a
     *                                                                                                                                                           `value` key containing the text value.
     *
     * @throws InvalidHtmlTagException if `$tag` doesn't contain a valid HTML tag
     */
    public static function parseTag(string $tag, int $offset = 0): array
    {
        [$type, $start] = self::_findTag($tag, $offset);
        $attributes = self::parseTagAttributes($tag, $start, $attrStart, $attrEnd);
        $end = strpos($tag, '>', $attrEnd) + 1;
        $isVoid = $tag[$end - 2] === '/' || isset(self::VOID_ELEMENTS[$type]);
        $children = [];

        // If this is a void element, we're done here
        if ($isVoid) {
            $htmlStart = null;
            $htmlEnd = null;

            return [
                'type' => $type,
                'attributes' => $attributes,
                'children' => $children,
                'start' => $start,
                'htmlStart' => $htmlStart,
                'htmlEnd' => $htmlEnd,
                'end' => $end,
            ];
        }

        // Otherwise look for nested tags
        $htmlStart = $end;
        $cursor = $end;

        if (! in_array($type, ['script', 'style'])) {
            do {
                try {
                    $subtag = self::parseTag($tag, $cursor);
                    // Did we skip some text to get there?
                    if ($subtag['start'] > $cursor) {
                        $children[] = [
                            'type' => 'text',
                            'value' => substr($tag, $cursor, $subtag['start'] - $cursor),
                        ];
                    }
                    $children[] = $subtag;
                    $cursor = $subtag['end'];
                } catch (InvalidHtmlTagException) {
                    // We must have just reached the end
                    break;
                }
            } while (true);
        }

        // Find the closing tag
        if (($htmlEnd = stripos($tag, "</$type>", $cursor)) === false) {
            throw new InvalidHtmlTagException("Could not find a </$type> tag in string: $tag", $type, $attributes, $start, $htmlStart);
        }

        $end = $htmlEnd + strlen($type) + 3;

        if ($htmlEnd > $cursor) {
            $children[] = [
                'type' => 'text',
                'value' => substr($tag, $cursor, $htmlEnd - $cursor),
            ];
        }

        return [
            'type' => $type,
            'attributes' => $attributes,
            'children' => $children,
            'start' => $start,
            'htmlStart' => $htmlStart,
            'htmlEnd' => $htmlEnd,
            'end' => $end,
        ];
    }

    /**
     * Modifies a HTML tag’s attributes, supporting the same attribute definitions as [[renderTagAttributes()]].
     *
     * @param  string  $tag  The HTML tag whose attributes should be modified.
     * @param  array<string, mixed>  $attributes  The attributes to be added to the tag.
     * @return string The modified HTML tag.
     *
     * @throws InvalidArgumentException if `$tag` doesn't contain a valid HTML tag
     */
    public static function modifyTagAttributes(string $tag, array $attributes): string
    {
        // Normalize the attributes & merge with the old attributes
        $attributes = self::normalizeTagAttributes($attributes);
        $oldAttributes = self::parseTagAttributes($tag, 0, $start, $end, true);
        $attributes = Arr::merge($oldAttributes, $attributes);

        // Ensure we don't have any duplicate classes
        if (isset($attributes['class']) && is_array($attributes['class'])) {
            $attributes['class'] = array_unique($attributes['class']);
        }

        return substr($tag, 0, $start).
            self::renderTagAttributes($attributes).
            substr($tag, $end);
    }

    /**
     * Parses an HTML tag to find its attributes.
     *
     * @param  string  $tag  The HTML tag to parse
     * @param  int  $offset  The offset to start looking for a tag
     * @param  int|null  $start  The start position of the first attribute in the given tag
     *
     * @param-out int $start
     *
     * @param  int|null  $end  The end position of the last attribute in the given tag
     * @param  bool  $decode  Whether the attributes should be HTML decoded in the process
     * @return array<string, mixed> The parsed HTML tag attributes
     *
     * @throws InvalidHtmlTagException if `$tag` doesn't contain a valid HTML tag
     */
    public static function parseTagAttributes(string $tag, int $offset = 0, ?int &$start = null, ?int &$end = null, bool $decode = false): array
    {
        [$type, $tagStart] = self::_findTag($tag, $offset);
        $start = $tagStart + strlen($type) + 1;
        $anchor = $start;
        $attributes = [];

        do {
            try {
                $attribute = self::parseTagAttribute($tag, $anchor, $attrStart, $attrEnd);
            } catch (InvalidArgumentException $e) {
                throw new InvalidHtmlTagException($e->getMessage(), $type, null, $tagStart);
            }

            // Did we just reach the end of the tag?
            if ($attribute === null) {
                $end = $anchor;
                break;
            }

            [$name, $value] = $attribute;
            $attributes[$name] = $value;
            $anchor = $attrEnd;
        } while (true);

        $attributes = self::normalizeTagAttributes($attributes);

        if ($decode) {
            foreach ($attributes as &$value) {
                if (is_string($value)) {
                    $value = self::decode($value);
                }
            }
        }

        return $attributes;
    }

    /**
     * Parses the next HTML tag attribute in a given string.
     *
     * @param  string  $html  The HTML to parse
     * @param  int  $offset  The offset to start looking for an attribute
     * @param  int|null  $start  The start position of the attribute in the given HTML
     * @param  int|null  $end  The end position of the attribute in the given HTML
     * @return array{string, bool|string}|null The name and value of the attribute, or `null` if no complete attribute was found
     *
     * @throws InvalidArgumentException if `$html` doesn't begin with a valid HTML attribute
     */
    public static function parseTagAttribute(string $html, int $offset = 0, ?int &$start = null, ?int &$end = null): ?array
    {
        if (! preg_match('/\s*([^=\/>\s]+)/A', $html, $match, PREG_OFFSET_CAPTURE, $offset)) {
            if (! preg_match('/(\s*)\/?>/A', $html, $m, 0, $offset)) {
                // No `>`
                throw new InvalidArgumentException("Malformed HTML tag attribute in string: $html");
            }

            // No more attributes here
            return null;
        }

        $value = true;

        // Does the tag have an explicit value?
        $offset += strlen($match[0][0]);

        if (preg_match('/\s*=\s*/A', $html, $m, 0, $offset)) {
            $offset += strlen($m[0]);

            // Wrapped in quotes?
            if (isset($html[$offset]) && in_array($html[$offset], ['\'', '"'])) {
                $q = preg_quote($html[$offset], '/');
                if (! preg_match("/$q(.*?)$q/sA", $html, $m, 0, $offset)) {
                    // No matching end quote
                    throw new InvalidArgumentException("Malformed HTML tag attribute in string: $html");
                }

                $offset += strlen($m[0]);
                if (isset($m[1]) && $m[1] !== '') {
                    $value = self::decode($m[1]);
                }
            } elseif (preg_match('/[^\s>]+/A', $html, $m, 0, $offset)) {
                $offset += strlen($m[0]);
                $value = self::decode($m[0]);
            }
        }

        $start = $match[1][1];
        $end = $offset;

        return [$match[1][0], $value];
    }

    /**
     * Normalizes attributes.
     */
    /**
     * @param  array<string, mixed>  $attributes
     * @return array<string, mixed>
     */
    public static function normalizeTagAttributes(array $attributes): array
    {
        $normalized = [];

        foreach ($attributes as $name => $value) {
            if (empty($name)) {
                continue;
            }

            // Vue prop bindings need booleans rendered as "true"/"false" strings
            if (is_bool($value) && str_starts_with((string) $name, ':')) {
                $normalized[$name] = $value ? 'true' : 'false';

                continue;
            }

            if ($value === false || $value === null) {
                $normalized[$name] = false;

                continue;
            }

            switch ($name) {
                case 'class':
                case 'removeClass':
                    $normalized[$name] = self::explodeClass($value);
                    break;
                case 'style':
                    $normalized[$name] = self::explodeStyle($value);
                    break;
                default:
                    if (! is_array($value)) {
                        $normalized[$name] = $value;

                        break;
                    }

                    // See if it's a data attribute
                    foreach (self::_sortedDataAttributes() as $dataAttribute) {
                        if (str_starts_with((string) $name, (string) $dataAttribute)) {
                            foreach ($value as $n => $v) {
                                $normalized[$name.'-'.$n] = $v;
                            }
                            break 2;
                        }
                    }

                    $normalized[$name] = $value;
            }
        }

        if (isset($normalized['removeClass'])) {
            $removeClasses = Arr::pull($normalized, 'removeClass');
            $normalized['class'] = array_diff($normalized['class'] ?? [], $removeClasses);
        }

        foreach ($normalized as &$value) {
            if (is_array($value)) {
                $value = array_filter($value, fn ($v): bool => $v !== null && $v !== false);
            }
        }

        return $normalized;
    }

    /**
     * Explodes a `class` attribute into an array.
     *
     * @return string[]
     */
    public static function explodeClass(mixed $value): array
    {
        if ($value === null || is_bool($value)) {
            return [];
        }

        if (is_array($value)) {
            return $value;
        }

        if (is_string($value)) {
            return Arr::whereNotEmpty(explode(' ', $value));
        }

        throw new InvalidArgumentException('Invalid class value');
    }

    /**
     * Explodes a `style` attribute into an array of property/value pairs.
     *
     * @return string[]
     */
    public static function explodeStyle(mixed $value): array
    {
        if ($value === null || is_bool($value)) {
            return [];
        }

        if (is_array($value)) {
            return $value;
        }

        if (is_string($value)) {
            // first match any css properties that contain 'url()'
            $markers = [];
            $value = preg_replace_callback('/\burl\(.*\)/i', function ($match) use (&$markers): string {
                $marker = sprintf('{marker:%s}', mt_rand());
                $markers[$marker] = $match[0];

                return $marker;
            }, $value);

            // now split the styles string on semicolons
            $styles = Arr::whereNotEmpty(preg_split('/\s*;\s*/', (string) $value));

            // and proceed with the array of styles
            $normalized = [];
            foreach ($styles as $style) {
                [$n, $v] = array_pad(preg_split('/\s*:\s*/', (string) $style, 2), 2, '');
                $normalized[$n] = strtr($v, $markers);
            }

            return $normalized;
        }

        throw new InvalidArgumentException('Invalid style value');
    }

    /**
     * Finds the first tag defined in some HTML that isn't a comment or DTD.
     *
     * @return array{non-empty-string, int} The tag type and starting position
     *
     * @throws InvalidHtmlTagException
     */
    private static function _findTag(string $html, int $offset = 0): array
    {
        // Find the first HTML tag that isn't a DTD or a comment
        if (! preg_match('/<(\/?[\w\-]+)/', $html, $match, PREG_OFFSET_CAPTURE, $offset) || $match[1][0][0] === '/') {
            throw new InvalidHtmlTagException(
                "Could not find an HTML tag in string: $html",
                isset($match[1][0]) ? strtolower($match[1][0]) : null,
                null,
                $match[0][1] ?? null
            );
        }

        return [strtolower($match[1][0]), $match[0][1]];
    }

    /**
     * Appends or prepends HTML to the beginning of a string.
     */
    private static function _addToTagInternal(string $tag, string $html, string $position, ?string $ifExists = null): string
    {
        $info = self::parseTag($tag);

        // Make sure it’s not a void tag
        if (! isset($info['htmlStart'])) {
            throw new InvalidArgumentException("<{$info['type']}> can't have children.");
        }

        if ($ifExists) {
            // See if we have a child of the same type
            [$type] = self::_findTag($html);
            $child = Collection::make($info['children'])->firstWhere('type', $type);

            if ($child) {
                return match ($ifExists) {
                    'keep' => $tag,
                    'replace' => substr($tag, 0, $child['start']).
                        $html.
                        substr($tag, $child['end']),
                    default => throw new InvalidArgumentException('Invalid $ifExists value: '.$ifExists),
                };
            }
        }

        return substr($tag, 0, $info[$position]).
            $html.
            substr($tag, $info[$position]);
    }

    /** @return string[] */
    private static function _sortedDataAttributes(): array
    {
        if (! isset(self::$_sortedDataAttributes)) {
            self::$_sortedDataAttributes = array_merge(self::$dataAttributes);
            usort(self::$_sortedDataAttributes, fn (string $a, string $b): int => strlen($b) - strlen($a));
        }

        return self::$_sortedDataAttributes;
    }

    /**
     * Unwraps an IE conditional comment from the given HTML.
     *
     * @return array[] An array containing the HTML content, and the condition (if there is one).
     *
     * @phpstan-return array{string,string|null}
     *
     * @see wrapIntoCondition()
     */
    public static function unwrapCondition(string $content): array
    {
        if (preg_match('/^<!--\[if (.*?)]>(?:<!-->)?\\n(.*)\\n<!(?:--<!)?\[endif]-->$/s', $content, $match)) {
            [, $condition, $content] = $match;
        } else {
            $condition = null;
        }

        return [$content, $condition];
    }

    /**
     * Unwraps a `<noscript>` tag from the given HTML.
     *
     * @return array[] An array containing the HTML content, and whether a `<noscript>` tag was found.
     *
     * @phpstan-return array{string,bool}
     */
    public static function unwrapNoscript(string $content): array
    {
        if (preg_match('/^<noscript>(.*)<\/noscript>$/s', $content, $match)) {
            $noscript = true;
            $content = $match[1];
        } else {
            $noscript = false;
        }

        return [$content, $noscript];
    }

    /**
     * Normalizes an element ID into only alphanumeric characters, underscores, and hyphens, or generates one at random.
     */
    public static function id(string $id = ''): string
    {
        // Ignore if it looks like a placeholder
        // or starts with a placeholder (e.g. widgets > __NAMESPACE__-fieldId)
        if (preg_match('/^__[A-Z_]+__/', $id)) {
            return $id;
        }

        // remove any non-alphanumeric characters that are already preceded/followed by a hyphen
        $id = preg_replace('/(?<=-)[^A-Za-z0-9_.-]+|[^A-Za-z0-9_.-]+(?=-)/', '', $id);

        // convert any remaining consecutive non-alphanumeric characters to hyphens
        $id = trim((string) preg_replace('/[^A-Za-z0-9_.-]+/', '-', (string) $id), '-');

        return $id ?: Str::random(10, extendedChars: false);
    }

    /**
     * @param  string  $inputName  The input name
     * @param  string|null  $namespace  The namespace
     * @return string The namespaced input name
     */
    public static function namespaceInputName(string $inputName, ?string $namespace): string
    {
        if ($namespace === null) {
            return $inputName;
        }

        return preg_replace('/([^\'"\[\]]+)([^\'"]*)/', $namespace.'[$1]$2', $inputName);
    }

    /**
     * @param  string  $id  The ID
     * @param  string|null  $namespace  The namespace
     * @return string The namespaced ID
     */
    public static function namespaceId(string $id, ?string $namespace): string
    {
        if ($namespace === null) {
            return self::id($id);
        }

        return self::id("$namespace-$id");
    }

    /**
     * Namespaces input names and other HTML attributes, as well as CSS selectors.
     *
     * This is a shortcut for calling [[namespaceInputs()]] and [[namespaceAttributes()]].
     *
     * @param  string  $html  The HTML code
     * @param  string  $namespace  The namespace
     * @param  bool  $withClasses  Whether class names should be namespaced as well (affects both `class` attributes and class name CSS selectors)
     * @return string The HTML with namespaced attributes
     */
    public static function namespaceHtml(string $html, string $namespace, bool $withClasses = false): string
    {
        $markers = self::_escapeTextareas($html);

        self::_namespaceInputs($html, $namespace);
        self::_namespaceAttributes($html, $namespace, $withClasses);

        return self::_restoreTextareas($html, $markers);
    }

    /**
     * Renames HTML input names so they belong to a namespace.
     *
     * This method will go through the passed-in HTML code looking for `name` attributes, and namespace their values.
     *
     * For example, this:
     *
     * ```html
     * <input type="text" name="title">
     * <textarea name="fields[body]"></textarea>
     * ```
     *
     * would become this, if it were namespaced with `foo`:
     *
     * ```html
     * <input type="text" name="foo[title]">
     * <textarea name="foo[fields][body]"></textarea>
     * ```
     *
     * @param  string  $html  The HTML code
     * @param  string  $namespace  The namespace
     * @return string The HTML with namespaced input names
     *
     * @see namespaceHtml()
     * @see namespaceAttributes()
     */
    public static function namespaceInputs(string $html, string $namespace): string
    {
        $markers = self::_escapeTextareas($html);
        self::_namespaceInputs($html, $namespace);

        return self::_restoreTextareas($html, $markers);
    }

    private static function _namespaceInputs(string &$html, string $namespace): void
    {
        // Escape elements that use name= for non-form purposes
        $markers = self::_escapeNonFormNameAttributes($html);

        $html = preg_replace('/(?<![\w\-])(name=(\'|"))([^\'"\[\]]+)([^\'"]*)\2/i', '${1}'.$namespace.'[$3]$4$2', $html) ?? '';

        // Restore escaped elements
        if ($markers !== []) {
            $html = strtr($html, $markers);
        }
    }

    /**
     * Escapes name= attributes on elements that shouldn't be namespaced.
     *
     * @return array<string, string> Markers to original content mapping
     */
    private static function _escapeNonFormNameAttributes(string &$html): array
    {
        $markers = [];

        // Elements that use name= for non-form purposes
        $excludedElements = ['slot', 'craft-icon'];

        $html = preg_replace_callback(
            '/<('.implode('|', $excludedElements).')\b[^>]*>/i',
            function (array $match) use (&$markers): string {
                $marker = sprintf('{ns-marker:%s}', mt_rand());
                $markers[$marker] = $match[0];

                return $marker;
            },
            $html
        ) ?? $html;

        return $markers;
    }

    /**
     * Prepends a namespace to `id` attributes, and any of the following things that reference those IDs:
     *
     * - `for`, `list`, `href`, `aria-labelledby`, `aria-describedby`, `aria-controls`, `data-target`, `data-reverse-target`, and `data-target-prefix` attributes
     * - ID selectors within `<style>` tags
     *
     * For example, this:
     *
     * ```html
     * <style>#summary { font-size: larger }</style>
     * <p id="summary">...</p>
     * ```
     *
     * would become this, if it were namespaced with `foo`:
     *
     * ```html
     * <style>#foo-summary { font-size: larger }</style>
     * <p id="foo-summary">...</p>
     * ```
     *
     * @param  string  $html  The HTML code
     * @param  string  $namespace  The namespace
     * @param  bool  $withClasses  Whether class names should be namespaced as well (affects both `class` attributes and class name CSS selectors)
     * @return string The HTML with namespaced attributes
     *
     * @see namespaceHtml()
     * @see namespaceInputs()
     */
    public static function namespaceAttributes(string $html, string $namespace, bool $withClasses = false): string
    {
        $markers = self::_escapeTextareas($html);

        self::_namespaceAttributes($html, $namespace, $withClasses);

        return self::_restoreTextareas($html, $markers);
    }

    private static function _namespaceAttributes(string &$html, string $namespace, bool $withClasses): void
    {
        // normalize the namespace
        $namespace = self::id($namespace);

        // Namespace & capture the ID attributes
        $ids = [];
        $html = preg_replace_callback('/(?<=\sid=)(\'|")([^\'"\s]*)\1/i', function ($match) use ($namespace, &$ids): string {
            $ids[] = $match[2];

            return $match[1].$namespace.'-'.$match[2].$match[1];
        }, $html) ?? '';
        $ids = array_flip($ids);

        // normal HTML attributes
        $html = preg_replace_callback(
            "/(?<=\\s)((for|list|xlink:href|href|aria\\-labelledby|aria\\-describedby|aria\\-controls|aria\\-activedescendant|aria\\-flowto|aria\\-owns|data\\-target|data\\-reverse\\-target|data\\-target\\-prefix)=('|\"))([^'\"]+)\\3/i",
            function (array $match) use ($namespace, $ids): string {
                $matchIds = preg_split('/([,\s+]+)/', $match[4], flags: PREG_SPLIT_DELIM_CAPTURE);
                $namespacedIds = '';
                foreach ($matchIds as $i => $id) {
                    if (
                        $i % 2 === 0 && // not a delimiter
                        $id !== '' && // check if it's not an empty string, or the next line will error
                        $id[0] !== '.' // not a class name
                    ) {
                        $isHash = $id[0] === '#';
                        if ($isHash) {
                            $id = substr($id, 1);
                        }
                        if (
                            isset($ids[$id]) ||
                            $match[2] === 'data-target-prefix' ||
                            ($isHash && $match[2] === 'href')
                        ) {
                            $id = sprintf('%s-%s', $namespace, $id);
                        }
                        if ($isHash) {
                            $id = "#$id";
                        }
                    }

                    $namespacedIds .= $id;
                }

                return sprintf('%s%s%s', $match[1], $namespacedIds, $match[3]);
            }, $html) ?? '';

        // ID references in url() calls
        $html = preg_replace_callback(
            "/(?<=url\\(#)[^'\"\s\)]*(?=\\))/i",
            function (array $match) use ($namespace, $ids): string {
                if (isset($ids[$match[0]])) {
                    return $namespace.'-'.$match[0];
                }

                return $match[0];
            }, $html) ?? '';

        // class attributes
        if ($withClasses) {
            $html = preg_replace_callback('/(?<![\w\-])\bclass=(\'|")([^\'"]+)\\1/i', function ($match) use ($namespace): string {
                $newClasses = [];
                foreach (preg_split('/\s+/', $match[2]) as $class) {
                    $newClasses[] = "$namespace-$class";
                }

                return 'class='.$match[1].implode(' ', $newClasses).$match[1];
            }, $html) ?? '';
        }

        // CSS selectors. Only the text before each `{` is a selector (or an at-rule prelude), so declaration values,
        // such as `light-dark(#000,#fff)` or a URL's host name, are left alone. `url(#id)` references were handled above.
        $html = preg_replace_callback(
            '/(<style\b[^>]*>)(.*?)(<\/style>)/is',
            fn (array $match): string => $match[1].preg_replace_callback(
                '/[^{};]+(?:\{|$)/',
                function (array $selector) use ($namespace, $withClasses, $ids): string {
                    $selector = preg_replace_callback(
                        "/(?<![\w'\"])#([^\s'\",{}.:\[\]>+~#();]+)(?=[\s,{.:\[>+~)])/",
                        fn (array $match): string => isset($ids[$match[1]]) ? '#'.$namespace.'-'.$match[1] : $match[0],
                        $selector[0],
                    ) ?? $selector[0];

                    if ($withClasses) {
                        $selector = preg_replace("/(?<!['\"])\\.((?:--|-?[a-zA-Z_])[\\w\\-]*)(?=[\\s,{.:\\[>+~)])/", ".$namespace-$1", $selector) ?? $selector;
                    }

                    return $selector;
                },
                $match[2],
            ).$match[3],
            $html,
        ) ?? '';
    }

    /**
     * Replaces textareas with markers
     *
     * @return array<string, string>
     */
    private static function _escapeTextareas(string &$html): array
    {
        $markers = [];
        $offset = 0;
        $r = '';

        while (($pos = stripos($html, '<textarea', $offset)) !== false) {
            $gtPos = strpos($html, '>', $pos + 9);
            if ($gtPos === false) {
                break;
            }
            $innerHtmlPos = $gtPos + 1;
            $closePos = stripos($html, '</textarea>', $innerHtmlPos);
            if ($closePos === false) {
                break;
            }
            $outerPos = $closePos + 11;
            $innerHtml = $closePos !== $innerHtmlPos ? substr($html, $innerHtmlPos, $closePos - $innerHtmlPos) : null;

            if ($innerHtml !== null && str_contains($innerHtml, '<')) {
                $marker = sprintf('{marker:%s}', mt_rand());
                $r .= substr($html, $offset, $innerHtmlPos - $offset).$marker.substr($html, $closePos, 11);
                $markers[$marker] = $innerHtml;
            } else {
                $r .= substr($html, $offset, $outerPos - $offset);
            }

            $offset = $outerPos;
        }

        if ($offset !== 0) {
            $html = $r.substr($html, $offset);
        }

        return $markers;
    }

    /**
     * Replaces markers with textareas.
     *
     * @param  array<string, string>  $markers
     */
    private static function _restoreTextareas(string $html, array $markers): string
    {
        if ($markers === []) {
            return $html;
        }

        $r = '';
        $offset = 0;

        foreach ($markers as $marker => $textarea) {
            $pos = strpos($html, $marker, $offset);
            if ($pos !== false) {
                $r .= substr($html, $offset, $pos - $offset).$textarea;
                $offset = $pos + strlen($marker);
            }
        }

        return $r.substr($html, $offset);
    }

    /**
     * @throws InvalidArgumentException if the SVG can’t be sanitized, such as when it’s malformed or its root isn’t `<svg>`
     */
    public static function sanitizeSvg(string $svg): string
    {
        $sanitizer = new Sanitizer;
        $sanitizer->setAllowedAttrs(new SvgAllowedAttributes);
        $svg = $sanitizer->sanitize($svg);

        if ($svg === false) {
            throw new InvalidArgumentException('The SVG could not be sanitized.');
        }

        // Remove comments, title & desc
        $svg = preg_replace('/<!--.*?-->\s*/s', '', $svg);
        $svg = preg_replace(self::TITLE_TAG_RE, '', (string) $svg);

        return preg_replace('/<desc>.*?<\/desc>\s*/is', '', (string) $svg);
    }

    /**
     * Generates a base64-encoded [data URL](https://developer.mozilla.org/en-US/docs/Web/HTTP/Basics_of_HTTP/Data_URIs) for the given file path.
     *
     * @param  string  $file  The file path
     * @param  string|null  $mimeType  The file’s MIME type. If `null` then it will be determined automatically.
     * @return string The data URL
     *
     * @throws InvalidArgumentException if `$file` is an invalid file path
     */
    public static function dataUrl(string $file, ?string $mimeType = null): string
    {
        if (! is_file($file)) {
            throw new InvalidArgumentException("Invalid file path: $file");
        }

        $file = File::absolutePath(Aliases::get($file), '/');

        // make sure it's contained within the project root
        $rootPath = File::absolutePath(Aliases::get('@root'), '/');
        if (! str_starts_with($file, "$rootPath/")) {
            throw new InvalidArgumentException(sprintf('%s cannot be passed a path outside of the project root.', __METHOD__));
        }

        if (Security::isSystemDir(dirname($file))) {
            throw new InvalidArgumentException(sprintf('%s cannot be passed a path within or above system directories.', __METHOD__));
        }

        $ext = pathinfo($file, PATHINFO_EXTENSION);
        if (strtolower($ext) === 'php') {
            throw new InvalidArgumentException(sprintf('%s cannot be passed a path to a PHP file.', __METHOD__));
        }

        if ($mimeType === null) {
            try {
                $mimeType = File::getMimeType($file);
            } catch (Throwable $e) {
                Log::warning("Unable to determine the MIME type for $file: ".$e->getMessage(), [__METHOD__]);
                report($e);
            }
        }

        return self::dataUrlFromString(file_get_contents($file), $mimeType);
    }

    /**
     * Generates a base64-encoded [data URL](https://developer.mozilla.org/en-US/docs/Web/HTTP/Basics_of_HTTP/Data_URIs) based on the given file contents and MIME type.
     *
     * @param  string  $contents  The file path
     * @param  string|null  $mimeType  The file’s MIME type. If `null` then it will be determined automatically.
     * @return string The data URL
     *
     * @throws InvalidArgumentException if `$file` is an invalid file path
     */
    public static function dataUrlFromString(string $contents, ?string $mimeType = null): string
    {
        return 'data:'.($mimeType ? "$mimeType;" : '').'base64,'.base64_encode($contents);
    }

    /**
     * Inserts a non-breaking space between the last two words of a string.
     */
    public static function widont(string $string): string
    {
        return preg_replace('/(?<=\S)\s+(\S+\s*)$/', '&nbsp;$1', $string);
    }

    /**
     * Returns a visually-hidden input label.
     */
    /** @param array<string, mixed> $options */
    public static function hiddenLabel(string $content, ?string $for = null, array $options = []): string
    {
        return self::label($content, $for)
            ->attributes(array_merge($options, [
                'class' => array_merge(self::explodeClass($options['class'] ?? []), [
                    'visually-hidden',
                ]),
            ]))
            ->render();
    }

    /**
     * Encodes invalid (unclosed) HTML tags so they appear as plain text.
     */
    public static function encodeInvalidTags(string $html): string
    {
        $offset = 0;
        $return = '';

        while (true) {
            try {
                $tag = self::parseTag($html, $offset);
            } catch (InvalidHtmlTagException $e) {
                if ($e->type === null) {
                    // No more HTML tags in the string
                    return $return.substr($html, $offset);
                }

                if ($e->htmlStart) {
                    $preTagLength = $e->start - $offset;
                    $innerTagOffset = $e->start + 1;
                    $innerTagLength = $e->htmlStart - $innerTagOffset - 1;
                    $return .= sprintf('%s&lt;%s&gt;', substr($html, $offset, $preTagLength), substr($html, $innerTagOffset, $innerTagLength));
                    $offset = $e->htmlStart;
                } else {
                    // Found a tag, but it wasn't closed (e.g. `<input`)
                    $newOffset = $e->start + strlen($e->type) + 1;
                    $return .= substr($html, $offset, $newOffset - $offset);
                    $offset = $newOffset;
                }

                continue;
            }

            $return .= substr($html, $offset, $tag['end'] - $offset);
            $offset = $tag['end'];
        }
    }

    /**
     * Decodes any double-encoded entities.
     */
    public static function decodeDoubles(string $html): string
    {
        return preg_replace('/&amp;(\w+);/', '&$1;', $html);
    }

    /**
     * Returns the contents of a given SVG file.
     *
     * @param  string|Asset  $svg  An SVG asset, a file path, or raw SVG markup
     * @param  bool|null  $sanitize  Whether the SVG should be sanitized of potentially
     *                               malicious scripts. By default, the SVG will only be sanitized if an asset
     *                               or markup is passed in. (File paths are assumed to be safe.)
     * @param  bool|null  $namespace  Whether class names and IDs within the SVG
     *                                should be namespaced to avoid conflicts with other elements in the DOM.
     *                                By default, the SVG will only be namespaced if an asset or markup is passed in.
     * @param  bool  $throwException  Whether to throw an exception on error
     */
    public static function svg(
        Asset|string $svg,
        ?bool $sanitize = null,
        ?bool $namespace = null,
        bool $throwException = false,
    ): string {
        if ($svg instanceof Asset) {
            try {
                $svg = $svg->getContents();
            } catch (Throwable $e) {
                if ($throwException) {
                    throw $e;
                }
                Log::error("Could not get the contents of {$svg->getPath()}: {$e->getMessage()}", [__METHOD__]);
                report($e);

                return '';
            }
        } elseif (stripos($svg, '<svg') === false) {
            // No <svg> tag, so it's probably a file path
            try {
                $svg = Aliases::get($svg);
            } catch (InvalidArgumentException $e) {
                if ($throwException) {
                    throw $e;
                }
                Log::error("Could not get the contents of $svg: {$e->getMessage()}", [__METHOD__]);
                report($e);

                return '';
            }
            $contents = self::svgFileContents($svg);
            if ($contents === null) {
                if ($throwException) {
                    throw new InvalidArgumentException("Invalid SVG path: $svg");
                }
                Log::warning("Could not get the contents of $svg: The file doesn't exist", [__METHOD__]);

                return '';
            }
            $svg = $contents;

            // This came from a file path, so pretty good chance that the SVG can be trusted.
            $sanitize ??= false;
            $namespace ??= false;
        }

        // Sanitize and namespace the SVG by default
        $sanitize ??= true;
        $namespace ??= true;

        // Sanitize?
        if ($sanitize) {
            try {
                $svg = self::sanitizeSvg($svg);
            } catch (InvalidArgumentException $e) {
                if ($throwException) {
                    throw $e;
                }
                Log::error("Could not sanitize the SVG: {$e->getMessage()}", [__METHOD__]);

                return '';
            }
        }

        // Remove the XML declaration
        $svg = preg_replace(self::XML_DECLARATION_RE, '', $svg);

        // Namespace class names and IDs
        if ($namespace) {
            $ns = Str::random(10, extendedChars: false);
            $svg = self::namespaceAttributes($svg, $ns, true);
        }

        return $svg;
    }

    /**
     * Returns the contents of a local SVG file, or `null` if the path isn’t for one.
     */
    private static function svgFileContents(string $path): ?string
    {
        // Only local file paths are allowed, not stream wrapper URLs (`ftp://`, `phar://`, etc.)
        if (str_contains($path, '://') || ! is_file($path)) {
            return null;
        }

        $contents = null;

        if (strtolower(pathinfo($path, PATHINFO_EXTENSION)) === 'svg') {
            $contents = file_get_contents($path);

            // Detecting the MIME type is slow, so skip it if the file clearly contains an SVG
            if ($contents !== false && preg_match('/^\s*(?:<\?xml\b[^>]*\?>\s*)?<svg[\s>]/i', $contents)) {
                return $contents;
            }
        }

        if (! File::isSvg($path)) {
            return null;
        }

        $contents ??= file_get_contents($path);

        return $contents === false ? null : $contents;
    }

    /** @param array<string, mixed> $options */
    public static function jsFile(string $url, array $options = []): Script
    {
        return YiiHtml::javaScriptFile($url, $options);
    }

    /**
     * Returns JavaScript code with the given variables, pre-JSON-encoded.
     *
     * @param  callable  $jsFn  callback function that returns the JS code to be registered.
     * @param  array<array-key, mixed>  $vars  Array of variables that will be JSON-encoded before being passed to `$jsFn`.
     */
    public static function jsWithVars(callable $jsFn, array $vars): string
    {
        $jsVars = array_map(fn ($variable): string|false => Json::encode($variable), $vars);

        return call_user_func($jsFn, ...array_values($jsVars));
    }

    public static function endForm(): string
    {
        return self::endTag('form');
    }

    /** @param list<mixed> $arguments */
    public static function __callStatic(string $name, array $arguments): mixed
    {
        return YiiHtml::$name(...$arguments);
    }
}
