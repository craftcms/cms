<?php

/**
 * @link https://github.com/yii2tech
 *
 * @copyright Copyright (c) 2019 Yii2tech
 * @license [New BSD License](http://www.opensource.org/licenses/bsd-license.php)
 */

namespace CraftCms\Yii2Adapter\Web;

use craft\config\GeneralConfig;
use CraftCms\Yii2Adapter\Http\CaptureOriginalActionRequestUri;
use Illuminate\Foundation\Http\Middleware\PreventRequestForgery;
use Illuminate\Http\Request as IlluminateRequest;
use Yii;
use yii\base\InvalidConfigException;
use yii\web\Cookie;
use yii\web\HeaderCollection;

/**
 * Request uses Laravel HTTP request as an input source.
 *
 * This class allows avoiding problems when request handling requires raw body reading.
 * Also it provides some useful methods from Laravel request, which can be used in Yii.
 *
 * Application configuration example:
 *
 * ```php
 * return [
 *     'components' => [
 *         'request' => [
 *             'class' => CraftCms\Cms\Yii\Web\Request::class,
 *         ],
 *         // ...
 *     ],
 *     // ...
 * ];
 * ```
 *
 * @see IlluminateRequest
 *
 * @author Paul Klimov <klimov.paul@gmail.com>
 *
 * @since 1.0
 */
class Request extends \yii\web\Request
{
    /**
     * {@inheritdoc}
     */
    public $csrfParam = '_token';

    private ?HeaderCollection $_headers = null;

    /** @phpstan-ignore property.unusedType */
    private ?string $_rawBody;

    /** @phpstan-ignore property.unusedType */
    private ?array $_bodyParams;

    public function getIlluminateRequest(): IlluminateRequest
    {
        /** @var IlluminateRequest $request */
        $request = app('request');

        $request->setLaravelSession(session()->driver());

        return $request;
    }

    /**
     * {@inheritdoc}
     */
    public function getHeaders(): HeaderCollection
    {
        if ($this->_headers === null) {
            $request = $this->getIlluminateRequest();
            $this->_headers = new HeaderCollection();
            foreach ($request->headers->all() as $name => $values) {
                /** @phpstan-ignore argument.type */
                $this->_headers->set($name, $values);
            }

            // Only accept proxy headers from proxies that Laravel trusts. Yii's defaults are always included, as Yii
            // reads some of them (such as `X-Forwarded-Host`) even when a narrower list is configured.
            if (!$request->isFromTrustedProxy()) {
                $defaults = get_class_vars(\yii\web\Request::class);
                foreach (array_merge(
                    $defaults['secureHeaders'],
                    $this->secureHeaders,
                    $this->ipHeaders,
                    $this->portHeaders,
                    array_keys($defaults['secureProtocolHeaders']),
                    array_keys($this->secureProtocolHeaders),
                ) as $name) {
                    $this->_headers->remove($name);
                }
            }
        }

        return $this->_headers;
    }

    /**
     * {@inheritdoc}
     */
    public function getMethod(): string
    {
        return $this->getIlluminateRequest()->getMethod();
    }

    /**
     * {@inheritdoc}
     */
    public function getRawBody()
    {
        return $this->_rawBody ??= $this->getIlluminateRequest()->getContent();
    }

    /**
     * {@inheritdoc}
     */
    public function setRawBody($rawBody): void
    {
        $this->_rawBody = $rawBody;
    }

    /**
     * {@inheritdoc}
     */
    public function getBodyParams(): array
    {
        return $this->_bodyParams ??= match (true) {
            $this->getIlluminateRequest()->isJson() => $this->getIlluminateRequest()->json()->all(),
            $this->getContentType() === 'application/x-www-form-urlencoded' => $this->getIlluminateRequest()->request->all(),
            default => parent::getBodyParams(),
        };
    }

    /**
     * {@inheritdoc}
     */
    public function setBodyParams($values): void
    {
        $this->_bodyParams = $values;
    }

    /**
     * {@inheritdoc}
     */
    public function getScriptUrl(): string
    {
        try {
            return parent::getScriptUrl();
        } catch (InvalidConfigException $e) {
            // Illuminate request does not provide script URL, thus set up a mock, if Yii fails to determine it
            $this->setScriptUrl('/index.php');
        }

        return parent::getScriptUrl();
    }

    /**
     * {@inheritdoc}
     */
    protected function resolveRequestUri(): bool|string
    {
        $originalUri = $this->getIlluminateRequest()->attributes->get(CaptureOriginalActionRequestUri::ORIGINAL_ACTION_REQUEST_URI);

        if (is_string($originalUri)) {
            return $originalUri;
        }

        return $this->getIlluminateRequest()->getRequestUri();
    }

    /**
     * {@inheritdoc}
     */
    protected function loadCookies(): array
    {
        $cookies = [];

        $this->enableCookieValidation = !empty(GeneralConfig::current()->securityKey);

        if ($this->enableCookieValidation && $this->cookieValidationKey !== '') {
            foreach ($this->getIlluminateRequest()->cookies as $name => $value) {
                if (!is_string($value)) {
                    continue;
                }

                $data = @unserialize($value);

                if (is_array($data) && isset($data[0], $data[1]) && $data[0] === $name) {
                    $cookies[$name] = Yii::createObject([
                        'class' => Cookie::class,
                        'name' => $name,
                        'value' => $data[1],
                        'expire' => null,
                    ]);
                }
            }

            return $cookies;
        }

        foreach ($this->getIlluminateRequest()->cookies as $name => $value) {
            $cookies[$name] = Yii::createObject([
                'class' => Cookie::class,
                'name' => $name,
                'value' => $value,
                'expire' => null,
            ]);
        }

        return $cookies;
    }

    /**
     * {@inheritdoc}
     *
     * @deprecated 6.0.0 use {@see csrf_token()} instead.
     */
    public function getCsrfToken($regenerate = false): ?string
    {
        return csrf_token();
    }

    /**
     * {@inheritdoc}
     *
     * @deprecated 6.0.0 use {@see csrf_token()} instead.
     */
    protected function loadCsrfToken(): ?string
    {
        return $this->getIlluminateRequest()->session()->token();
    }

    /**
     * {@inheritdoc}
     *
     * @deprecated 6.0.0 use `session()->regenerateToken()` instead.
     */
    protected function generateCsrfToken(): string
    {
        session()->regenerateToken();

        return csrf_token();
    }

    /**
     * {@inheritdoc}
     *
     * @deprecated 6.0.0 use {@see PreventRequestForgery} instead.
     */
    public function validateCsrfToken($clientSuppliedToken = null): bool
    {
        // Laravel will already have validated the CSRF token.
        return true;
    }
}
