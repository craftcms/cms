<?php

declare(strict_types=1);

namespace CraftCms\Cms\Twig\Extensions;

use CraftCms\Cms\Support\Arr;
use CraftCms\Cms\Support\Html;
use CraftCms\Cms\Support\Str;
use Illuminate\Support\Collection;
use Illuminate\Support\Facades\Crypt;
use Override;
use Stringable;
use Twig\Error\RuntimeError;
use Twig\Extension\AbstractExtension;
use Twig\Extension\CoreExtension;
use Twig\TwigFilter;
use Twig\TwigFunction;

/**
 * @since 6.0.0
 */
class TextTwigExtension extends AbstractExtension
{
    #[Override]
    public function getFilters(): array
    {
        return [
            new TwigFilter('ascii', Str::ascii(...)),
            new TwigFilter('camel', $this->camelFilter(...)),
            new TwigFilter('capitalize', $this->capitalizeFilter(...), ['needs_charset' => true]),
            new TwigFilter('encenc', $this->encencFilter(...)),
            new TwigFilter('hash', $this->hashFilter(...)),
            new TwigFilter('kebab', $this->kebabFilter(...)),
            new TwigFilter('lcfirst', $this->lcfirstFilter(...)),
            new TwigFilter('lower', $this->lowerFilter(...)),
            new TwigFilter('pascal', $this->pascalFilter(...)),
            new TwigFilter('replace', $this->replaceFilter(...)),
            new TwigFilter('snake', $this->snakeFilter(...)),
            new TwigFilter('title', $this->titleFilter(...)),
            new TwigFilter('truncate', $this->truncateFilter(...)),
            new TwigFilter('upper', $this->upperFilter(...)),
            new TwigFilter('url_encode', $this->urlEncodeFilter(...), ['needs_is_sandboxed' => true]),
            new TwigFilter('widont', $this->widontFilter(...), ['is_safe' => ['html']]),
        ];
    }

    #[Override]
    public function getFunctions(): array
    {
        return [
            new TwigFunction('randomString', fn (int $length = 36, bool $extendedChars = false): string => Str::random($length, $extendedChars)),
            new TwigFunction('uuid', Str::uuid(...)),
            new TwigFunction('uuid7', Str::uuid7(...)),
        ];
    }

    public function truncateFilter(string $string, int $length, string $suffix = '…', bool $splitSingleWord = true): string
    {
        if ($string === '' || $length <= 0) {
            return $string;
        }

        $length -= mb_strlen($suffix);

        return Str::limit($string, $length, $suffix, preserveWords: true);
    }

    public function lcfirstFilter(mixed $string): string
    {
        return mb_lcfirst((string) $string);
    }

    public function kebabFilter(mixed $string, string $glue = '-', bool $lower = true, bool $removePunctuation = true): string
    {
        $words = Str::toWords((string) $string, $lower, $removePunctuation);

        return implode($glue, Arr::whereNotEmpty(array_map(fn (string $word): string => trim($word, $glue), $words)));
    }

    public function camelFilter(mixed $string): string
    {
        $words = Str::toWords((string) $string, true, true);

        return array_shift($words).implode('', array_map(mb_ucfirst(...), $words));
    }

    /**
     * Capitalizes a string, respecting language-specific casing rules.
     */
    public function capitalizeFilter(string $charset, ?string $string, ?string $language = null): string
    {
        return Str::upper(mb_substr($string ?? '', 0, 1, $charset), $language).Str::lower(mb_substr($string ?? '', 1, null, $charset), $language);
    }

    public function pascalFilter(mixed $string): string
    {
        return implode('', array_map(mb_ucfirst(...), Str::toWords((string) $string, true, true)));
    }

    public function snakeFilter(mixed $string): string
    {
        return $this->kebabFilter($string, '_');
    }

    /**
     * Lower-cases a string, respecting language-specific casing rules.
     */
    public function lowerFilter(?string $string, ?string $language = null): string
    {
        return Str::lower($string ?? '', $language);
    }

    /**
     * Title-cases a string, respecting language-specific casing rules.
     */
    public function titleFilter(?string $string, ?string $language = null): string
    {
        return Str::title($string ?? '', $language);
    }

    /**
     * Upper-cases a string, respecting language-specific casing rules.
     */
    public function upperFilter(?string $string, ?string $language = null): string
    {
        return Str::upper($string ?? '', $language);
    }

    /**
     * URL-encodes a string, or an array as a query string.
     *
     * @throws RuntimeError if an array contains objects in a sandboxed environment
     */
    public function urlEncodeFilter(bool $isSandboxed, mixed $url): string
    {
        // http_build_query() encodes objects’ public properties without any sandbox checks
        if ($isSandboxed && is_array($url)) {
            array_walk_recursive($url, function (mixed $value): void {
                if (is_object($value)) {
                    throw new RuntimeError('Arrays passed to the "url_encode" filter must not contain objects in sandbox mode.');
                }
            });
        }

        return CoreExtension::urlencode($url);
    }

    public function encencFilter(mixed $str): string
    {
        return Str::encenc((string) $str);
    }

    public function hashFilter(string $data, ?string $algo = null): string
    {
        if ($algo === null) {
            return Crypt::encrypt($data);
        }

        return hash($algo, $data);
    }

    public function widontFilter(string $string): string
    {
        return Html::widont($string);
    }

    public function replaceFilter(mixed $str, mixed $search, mixed $replace = null, ?bool $regex = null): mixed
    {
        if ($str instanceof Stringable || is_int($str) || is_float($str)) {
            $str = (string) $str;
        }

        if (! is_string($str)) {
            return $str;
        }

        if (is_array($search)) {
            if (
                $regex === false ||
                (
                    $regex === null &&
                    Collection::make($search)->keys()->doesntContain(fn (string $pattern): bool => $this->isRegex($pattern))
                )
            ) {
                return strtr($str, $search);
            }
        } else {
            $search = [$search => $replace];
        }

        foreach ($search as $s => $r) {
            if ($regex ?? $this->isRegex((string) $s)) {
                $str = preg_replace((string) $s, (string) $r, (string) $str);
            } else {
                $str = str_replace((string) $s, (string) $r, $str);
            }
        }

        return $str;
    }

    private function isRegex(string $str): bool
    {
        if (! preg_match('/^\/([^\r\n]+)\/([imsxADSUXJun]*)$/', $str, $match)) {
            return false;
        }

        return ! preg_match('/(?<!\\\)\//', $match[1]);
    }
}
