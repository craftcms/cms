<?php

declare(strict_types=1);

namespace CraftCms\Cms\Http;

use CraftCms\Cms\Component\Contracts\CpEditable;
use CraftCms\Cms\Component\Contracts\Identifiable;
use CraftCms\Cms\Support\Arr;
use CraftCms\Cms\Support\Flash;
use CraftCms\Cms\Support\Json;
use CraftCms\Cms\Support\Url;
use CraftCms\Cms\Validation\Contracts\Validatable;
use Illuminate\Contracts\Encryption\DecryptException;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\RedirectResponse;
use Illuminate\Support\Facades\Crypt;
use InvalidArgumentException;
use Symfony\Component\HttpFoundation\Response;

use function CraftCms\Cms\currentUser;
use function CraftCms\Cms\renderObjectTemplate;

trait RespondsWithFlash
{
    /** @param array<string, mixed> $data */
    public function asFailure(?string $message = null, array $data = []): Response
    {
        if (request()->expectsJson()) {
            return $this->asJsonFailure($message, $data);
        }

        request()->flash();

        // Errors only reach the session through the error bag. Inertia's
        // middleware 500s on an attribute with no messages, and on an
        // `errors` key that holds a plain array instead of the bag.
        $errors = array_filter($data['errors'] ?? []);

        $response = back()->with(Arr::except($data, 'errors'));

        if ($errors !== []) {
            $response->withErrors($errors);
        }

        // After `$data`, so an `error` key in it can't replace the message.
        Flash::error($message);

        return $response;
    }

    /** @param array<string, mixed> $data */
    public function asJsonFailure(?string $message = null, array $data = []): JsonResponse
    {
        return new JsonResponse($data + self::messageData('error', $message), 400);
    }

    /**
     * @param  array<string, mixed>  $data
     * @param  array<string, mixed>  $notificationSettings
     * @param  string|null  $target  The inline message outlet to show the message in, when it's on the page.
     */
    public function asSuccess(?string $message = null, array $data = [], ?string $redirect = null, array $notificationSettings = [], ?string $target = null): Response
    {
        $redirect ??= $this->getPostedRedirectUrl();

        // A JSON response carries its message in the body for the client to
        // show, rather than in the session, where the next unrelated page
        // load would show it a second time.
        if (request()->expectsJson()) {
            $message = request()->getSigned('successMessage', $message);

            return $this->asJsonSuccess($message, $data, $redirect, $notificationSettings, $target);
        }

        Flash::success($message, $notificationSettings, $target);

        if ($redirect) {
            return redirect($redirect)->with($data);
        }

        return back()->with($data);
    }

    /**
     * @param  array<string, mixed>  $data
     * @param  array<string, mixed>  $notificationSettings
     */
    public function asJsonSuccess(?string $message = null, array $data = [], ?string $redirect = null, array $notificationSettings = [], ?string $target = null): JsonResponse
    {
        return new JsonResponse($data + self::messageData('success', $message, $notificationSettings, $target) + array_filter([
            'redirect' => $redirect,
        ]), 200);
    }

    /**
     * The `message` key JSON clients have always read, plus on control panel
     * requests `messages` (the full message, in a list like the Inertia prop)
     * and the `notificationSettings` that
     * `Craft.cp.displaySuccess(data.message, data.notificationSettings)`
     * passes along. The message's `id` rides in the settings, so a client
     * showing it either way shows it once.
     *
     * @param  'success'|'error'  $type
     * @param  array<string, mixed>  $settings
     * @return array<string, mixed>
     */
    private static function messageData(string $type, ?string $message, array $settings = [], ?string $target = null): array
    {
        if ($message === null) {
            return [];
        }

        if (! request()->isCpRequest()) {
            return ['message' => $message];
        }

        $flashed = Flash::make($type, $message, $settings, $target);

        return [
            'message' => $message,
            'messages' => [$flashed],
            'notificationSettings' => $flashed['settings'] + ['id' => $flashed['id']],
        ];
    }

    /** @param array<string, mixed> $data */
    public function asModelFailure(
        object $model,
        ?string $message = null,
        ?string $modelName = null,
        array $data = [],
    ): Response {
        $modelName ??= 'model';
        $data += array_filter([
            'modelName' => $modelName,
            'modelClass' => $model::class,
            $modelName => $this->modelResponseData($model),
            'errors' => $model instanceof Validatable
                ? $model->errors()->getMessages()
                : null,
        ]);

        return $this->asFailure($message, $data);
    }

    /**
     * @param  array<string, mixed>  $data
     * @param  array<string, mixed>  $notificationSettings
     */
    public function asModelSuccess(
        object $model,
        ?string $message = null,
        ?string $modelName = null,
        array $data = [],
        ?string $redirect = null,
        array $notificationSettings = [],
        ?string $target = null,
    ): Response {
        $modelName ??= 'model';

        $data += [
            'modelName' => $modelName,
            'modelClass' => $model::class,
            $modelName => $this->modelResponseData($model),
        ];

        if ($model instanceof Identifiable) {
            $data['modelId'] = $model->getId();
        }

        $redirect ??= $this->getPostedRedirectUrl($model);

        if ($redirect === null && ! request()->expectsJson() && request()->isCpRequest() && $model instanceof CpEditable) {
            $redirect = $model->getCpEditUrl();
        }

        return $this->asSuccess($message, $data, $redirect, $notificationSettings, $target);
    }

    /** @return array<array-key, mixed> */
    private function modelResponseData(object $model): array
    {
        $data = Arr::toArray($model);

        if (array_key_exists('cpEditUrl', $data) && ! request()->isCpRequest() && ! currentUser()?->can('accessCp')) {
            unset($data['cpEditUrl']);
        }

        return $data;
    }

    public function redirectToPostedUrl(?object $object = null, ?string $redirect = null): RedirectResponse
    {
        return redirect()->to($this->getPostedRedirectUrl($object) ?? $redirect);
    }

    /**
     * Where saving a newly-created record lands when no redirect was posted, as
     * with Save and continue editing: its edit page, rather than back to the
     * blank form that created it. JSON requests handle their own navigation.
     */
    protected function createdRedirectUrl(string $editUrl): ?string
    {
        return $this->getPostedRedirectUrl()
            ?? (request()->expectsJson() ? null : $editUrl);
    }

    protected function getPostedRedirectUrl(?object $object = null): ?string
    {
        $url = request('redirect');

        if (! $url) {
            return null;
        }

        try {
            $url = Crypt::decrypt($url);
        } catch (DecryptException) {
            abort(400, 'Request contained an invalid body param');
        }

        if (! is_string($url)) {
            return null;
        }

        if ($object) {
            $url = renderObjectTemplate($url, $object);
        }

        $params = request()->input('redirectParams');

        if ($params !== null && $params !== '') {
            try {
                $params = Json::decode($params);
            } catch (InvalidArgumentException $e) {
                abort(400, $e->getMessage());
            }

            abort_unless(is_string($params) || (is_array($params) && ! is_array($params['#'] ?? null)), 400, 'Invalid redirect parameters.');
            $url = Url::urlWithParams($url, $params);
        }

        if (request()->isCpRequest()) {
            return Url::cpUrl($url);
        }

        return Url::url($url);
    }
}
