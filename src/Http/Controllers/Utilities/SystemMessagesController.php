<?php

declare(strict_types=1);

namespace CraftCms\Cms\Http\Controllers\Utilities;

use CraftCms\Cms\Edition;
use CraftCms\Cms\Http\RespondsWithFlash;
use CraftCms\Cms\Http\Responses\CpScreenResponse;
use CraftCms\Cms\Support\Facades\I18N;
use CraftCms\Cms\SystemMessage\Models\SystemMessage;
use CraftCms\Cms\SystemMessage\SystemMessages;
use CraftCms\Cms\Translation\Locale;
use CraftCms\Cms\Ui\Controls\Choice;
use CraftCms\Cms\Ui\Controls\Markdown;
use CraftCms\Cms\Ui\Controls\Text;
use CraftCms\Cms\Ui\Enums\ChoicePresentation;
use CraftCms\Cms\Ui\Nodes\Field;
use CraftCms\Cms\Ui\Nodes\Heading;
use CraftCms\Cms\Ui\Nodes\HiddenField;
use CraftCms\Cms\Ui\Ui;
use CraftCms\Cms\Ui\UiContext;
use CraftCms\Cms\Utility\Utilities;
use CraftCms\Cms\Validation\Rules\LanguageRule;
use Illuminate\Http\Request;
use Symfony\Component\HttpFoundation\Response;

use function CraftCms\Cms\t;

/**
 * @since 6.0.0
 */
readonly class SystemMessagesController
{
    use RespondsWithFlash;

    public function __construct(
        private SystemMessages $systemMessages,
        Utilities $utilities,
    ) {
        if (! $utilities->checkAuthorization(Utilities\SystemMessages::class)) {
            abort(403, 'User is not authorized to perform this action.');
        }

        Edition::require(Edition::Pro);
    }

    public function show(Request $request, string $key): CpScreenResponse
    {
        $data = $request->validate([
            'language' => ['nullable', new LanguageRule],
        ]);

        $message = $this->systemMessages->getMessage($key, $data['language'] ?? null);

        abort_if($message === null, 404);

        $triggers = Utilities\SystemMessages::textExpanderTriggersFor($message);
        $tip = t('Type <kbd>{{</kbd> to choose a message variable.');
        $locales = I18N::getSiteLocales()->map(fn (Locale $locale): array => [
            'value' => $locale->id,
            'label' => $locale->getDisplayName(app()->getLocale()),
        ])->values()->all();

        return new CpScreenResponse()
            ->title(t('Edit Message'))
            ->ui(
                Ui::make([
                    HiddenField::make('key'),
                    Heading::make('heading', $message->heading)->level(3),
                    count($locales) > 1
                        ? Field::make(t('Language'), Choice::make('language')
                            ->presentation(ChoicePresentation::Select)
                            ->options($locales)
                            ->withoutPlaceholder()
                            ->reloadsScreen())
                        : HiddenField::make('language'),
                    Field::make(t('Subject'), Text::make('subject')->maxLength(1000)->textExpanderTriggers($triggers))
                        ->required()
                        ->instructions(t('Evaluated as a Twig template.'))
                        ->tip($tip),
                    Field::make(t('Body'), Markdown::make('body')
                        ->rows(16)
                        ->toolbarButtons(['bold', 'italic', 'code', 'h3', 'quote', 'unordered-list', 'ordered-list', 'check-list', 'link'])
                        ->textExpanderTriggers($triggers))
                        ->required()
                        ->instructions(t('Evaluated as a twig template, then parsed as markdown.'))
                        ->tip($tip),
                ]),
                new UiContext(values: [
                    'key' => $message->key,
                    'language' => $message->language,
                    'subject' => $message->subject,
                    'body' => $message->body,
                ]),
                ['submit' => ['method' => 'post', 'url' => action([self::class, 'store'])]],
            );
    }

    public function store(Request $request): Response
    {
        $message = new SystemMessage($request->validate([
            'key' => ['required', 'string', 'max:150'],
            'language' => ['required', new LanguageRule],
            'subject' => ['required', 'string', 'max:1000'],
            'body' => ['required', 'string'],
        ]));

        $this->systemMessages->saveMessage($message);

        return $this->asSuccess(t('Message saved.'), data: [
            'subject' => $message->subject,
            'language' => $message->language,
            'body' => $message->body,
        ]);
    }
}
