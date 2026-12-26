<?php

declare(strict_types=1);

namespace CraftCms\Cms\Section\Validation\Rules;

use Closure;
use CraftCms\Cms\Database\Table;
use CraftCms\Cms\Element\Validation\Rules\ElementUriRule;
use CraftCms\Cms\Section\Data\Section;
use CraftCms\Cms\Support\Facades\Sections;
use CraftCms\Cms\Support\Facades\Sites;
use CraftCms\Cms\Support\Facades\Template;
use CraftCms\Cms\Support\Facades\Twig;
use CraftCms\Cms\View\TemplateMode;
use Exception;
use Illuminate\Contracts\Validation\DataAwareRule;
use Illuminate\Contracts\Validation\ValidationRule;
use Illuminate\Database\Query\Builder;
use Illuminate\Support\Facades\DB;
use Tpetry\QueryExpressions\Function\String\Lower;
use Twig\Error\SyntaxError;
use Twig\Source;
use Twig\Token;

use function CraftCms\Cms\t;

/**
 * @since 6.0.0
 */
class SingleSectionUriRule implements DataAwareRule, ValidationRule
{
    /**
     * All of the data under validation.
     *
     * @var array<string, mixed>
     */
    private array $data = [];

    public function __construct(
        private readonly ?Section $section = null,
    ) {}

    public function validate(string $attribute, mixed $value, Closure $fail): void
    {
        $uri = preg_replace('~/+~', '/', trim((string) $value, '/'));
        $literal = $uri;
        if (str_contains($uri, '{')) {
            $source = new Source(Template::normalizeObjectTemplate($value), 'URI');
            try {
                $tokens = Twig::get(TemplateMode::Site)->tokenize($source);
            } catch (SyntaxError) {
                $fail(t('{attribute} is not a valid URI', ['attribute' => ':attribute']));

                return;
            }

            $literal = '';
            while (! $tokens->isEOF()) {
                $token = $tokens->next();
                if ($token->test(Token::TEXT_TYPE)) {
                    $literal .= $token->getValue();
                }
            }
        }

        (new ElementUriRule)->validate('uri', $literal, $fail);

        $section = $this->section ?? Sections::getSectionById($this->data['sectionId']);

        // Make sure no other elements are using this URI already
        $query = DB::table(Table::ELEMENTS_SITES, 'elements_sites')
            ->join(Table::ELEMENTS.' as elements', 'elements.id', '=', 'elements_sites.elementId')
            ->where('elements_sites.siteId', $this->data['siteId'])
            ->whereNull(['elements.draftId', 'elements.revisionId', 'elements.dateDeleted'])
            ->when(
                DB::isMysql(),
                fn (Builder $query) => $query->where('elements_sites.uri', $uri),
                fn (Builder $query) => $query->where(new Lower('elements_sites.uri'), mb_strtolower($uri)),
            )
            ->when(
                $section->id,
                fn (Builder $query) => $query->join(Table::ENTRIES.' as entries', 'entries.id', '=', 'elements.id')
                    ->whereNot('entries.sectionId', $section->id),
            );

        if (! $query->exists()) {
            return;
        }

        $site = Sites::getSiteById($this->data['siteId']);

        if (! $site) {
            throw new Exception('Invalid site ID: '.$this->data['siteId']);
        }

        if ($uri === '__home__') {
            $message = '{site} already has a homepage.';
        } else {
            $message = '{site} already has an element with the URI “{value}”.';
        }

        $fail(t($message, [
            'site' => t($site->getName(), category: 'site'),
            'value' => $uri,
        ]));
    }

    /** @param array<string, mixed> $data */
    public function setData(array $data): static
    {
        $this->data = $data;

        return $this;
    }
}
