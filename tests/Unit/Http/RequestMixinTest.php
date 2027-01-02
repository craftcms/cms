<?php

declare(strict_types=1);

use CraftCms\Cms\Cms;
use CraftCms\Cms\Http\Middleware\HandleTokenRequest;
use CraftCms\Cms\Http\Routing\ActionRoute;
use CraftCms\Cms\User\Models\User;
use Illuminate\Auth\AuthenticationException;
use Illuminate\Contracts\Auth\Authenticatable;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Context;
use Illuminate\Support\Facades\Crypt;
use Symfony\Component\HttpKernel\Exception\HttpException;

beforeEach(function (): void {
    Cms::config()->routing->cpTrigger = 'admin';
    Cms::config()->routing->actionTrigger = 'actions';
    Cms::config()->routing->pageTrigger = 'p';
    Cms::config()->routing->tokenParam = 'token';
});

afterEach(function (): void {
    Context::forgetHidden(HandleTokenRequest::TOKEN_KEY);
    Context::forgetHidden(HandleTokenRequest::HAD_TOKEN_KEY);
});

describe('craftUser', function (): void {
    it('returns the current Craft user', function (): void {
        $user = new User(['id' => 123]);
        $request = Request::create('/admin');
        $request->setUserResolver(fn () => $user);

        expect($request->craftUser())->toBe($user);
    });

    it('throws when the current user is not a Craft user', function (): void {
        $request = Request::create('/admin');
        $request->setUserResolver(fn () => new class implements Authenticatable
        {
            public function getAuthIdentifierName()
            {
                return 'id';
            }

            public function getAuthIdentifier()
            {
                return 123;
            }

            public function getAuthPasswordName()
            {
                return 'password';
            }

            public function getAuthPassword()
            {
                return '';
            }

            public function getRememberToken()
            {
                return null;
            }

            public function setRememberToken($value): void {}

            public function getRememberTokenName()
            {
                return 'remember_token';
            }
        });

        expect(fn () => $request->craftUser())
            ->toThrow(AuthenticationException::class, 'The request user must implement');
    });

    it('returns null when there is no current user', function (): void {
        $request = Request::create('/admin');

        expect($request->craftUser())->toBeNull();
    });
});

describe('isCpRequest', function (): void {
    it('returns true for control panel requests', function (): void {
        expect(Request::create('/admin/settings')->isCpRequest())->toBeTrue();
    });

    it('returns false for site requests', function (): void {
        expect(Request::create('/news')->isCpRequest())->toBeFalse();
    });

    it('returns true for root control panel requests', function (?string $cpTrigger): void {
        Cms::config()->routing->cpTrigger = $cpTrigger;

        expect(Request::create('/dashboard')->isCpRequest())->toBeTrue();
    })->with([
        'null' => [null],
        'slash' => ['/'],
    ]);
});

describe('getToken', function (): void {
    it('returns the token from the query params', function (): void {
        expect(Request::create('/news?token=query-token')->getToken())->toBe('query-token');
    });

    it('falls back to the token header', function (): void {
        expect(Request::create('/news', server: [
            'HTTP_X_CRAFT_TOKEN' => 'header-token',
        ])->getToken())->toBe('header-token');
    });
});

describe('getHadToken', function (): void {
    it('returns false when the current request has an unvalidated token', function (): void {
        expect(Request::create('/news?token=query-token')->getHadToken())->toBeFalse();
    });

    it('returns true when a token was previously handled', function (): void {
        Context::addHidden(HandleTokenRequest::HAD_TOKEN_KEY, true);

        expect(Request::create('/news')->getHadToken())->toBeTrue();
    });

    it('returns false when no token is present or has been handled', function (): void {
        expect(Request::create('/news')->getHadToken())->toBeFalse();
    });
});

describe('isSiteRequest', function (): void {
    it('returns true for site requests', function (): void {
        expect(Request::create('/news')->isSiteRequest())->toBeTrue();
    });

    it('returns false for control panel requests', function (): void {
        expect(Request::create('/admin/settings')->isSiteRequest())->toBeFalse();
    });
});

describe('isFromStatefulDomain', function (): void {
    afterEach(function (): void {
        Cms::config()->security->statefulDomains = [];
    });

    it('matches the Origin or Referer against the stateful domains', function (bool $expected, array $domains, array $headers): void {
        Cms::config()->security->statefulDomains = $domains;
        $request = Request::create('/api', 'POST');
        $request->headers->add($headers);

        expect($request->isFromStatefulDomain())->toBe($expected);
    })->with([
        'not configured' => [false, [], ['Origin' => 'https://shop.example.com']],
        'exact host' => [true, ['shop.example.com'], ['Origin' => 'https://shop.example.com']],
        'case-insensitive' => [true, ['Shop.Example.com'], ['Origin' => 'https://SHOP.example.com']],
        'scheme in config is ignored' => [true, ['https://shop.example.com/'], ['Origin' => 'http://shop.example.com']],
        'lookalike suffix' => [false, ['example.com'], ['Origin' => 'https://evil-example.com']],
        'lookalike prefix' => [false, ['shop.example.com'], ['Origin' => 'https://shop.example.com.evil.test']],
        'port must match' => [false, ['localhost:3000'], ['Origin' => 'http://localhost:4000']],
        'port matches' => [true, ['localhost:3000'], ['Origin' => 'http://localhost:3000']],
        'port required when configured without one' => [false, ['localhost'], ['Origin' => 'http://localhost:3000']],
        'wildcard subdomain' => [true, ['*.example.com'], ['Origin' => 'https://shop.example.com']],
        'wildcard needs a subdomain' => [false, ['*.example.com'], ['Origin' => 'https://example.com']],
        'dots are literal' => [false, ['shop.example.com'], ['Origin' => 'https://shopxexample.com']],
        'referer fallback' => [true, ['shop.example.com'], ['Referer' => 'https://shop.example.com/cart?x=1']],
        'null origin falls back to referer' => [true, ['shop.example.com'], ['Origin' => 'null', 'Referer' => 'https://shop.example.com/']],
        'origin wins over referer' => [false, ['shop.example.com'], ['Origin' => 'https://evil.test', 'Referer' => 'https://shop.example.com/']],
        'no headers' => [false, ['shop.example.com'], []],
    ]);
});

describe('craftPath', function (): void {
    it('returns the trimmed site request path', function (): void {
        expect(Request::create('/news/latest')->craftPath())->toBe('news/latest');
    });

    it('normalizes repeated slashes', function (): void {
        expect(Request::create('/news//latest')->craftPath())->toBe('news/latest');
    });

    it('returns the control panel path without the control panel trigger', function (): void {
        expect(Request::create('/admin/assets')->craftPath())->toBe('assets');
    });

    it('returns an empty string for the control panel root', function (): void {
        expect(Request::create('/admin')->craftPath())->toBe('');
    });

    it('returns site action paths without the action trigger', function (): void {
        expect(Request::create('/actions/users/login')->craftPath())->toBe('users/login');
    });

    it('returns control panel action paths without the control panel or action triggers', function (): void {
        expect(Request::create('/admin/actions/users/login')->craftPath())->toBe('users/login');
    });
});

describe('actionSegments and isActionRequest', function (): void {
    it('extracts action segments from the path for site requests', function (): void {
        $request = Request::create('/actions/users/login');

        expect($request->actionSegments())->toBe(['users', 'login'])
            ->and($request->isActionRequest())->toBeTrue();
    });

    it('extracts action segments from the path for control panel requests', function (): void {
        $request = Request::create('/admin/actions/users/login');

        expect($request->actionSegments())->toBe(['users', 'login'])
            ->and($request->isActionRequest())->toBeTrue();
    });

    it('extracts action segments from the action query param', function (): void {
        $request = Request::create('/news?action=users/login');

        expect($request->actionSegments())->toBe(['users', 'login'])
            ->and($request->isActionRequest())->toBeTrue();
    });

    it('returns an empty array when there is no action request', function (): void {
        $request = Request::create('/news');

        expect($request->actionSegments())->toBe([])
            ->and($request->isActionRequest())->toBeFalse();
    });

    it('aborts when the action query param is not a string', function (): void {
        $request = Request::create('/news', 'GET', [
            'action' => ['users/login'],
        ]);

        expect(fn () => $request->actionSegments())
            ->toThrow(HttpException::class, 'Invalid action param');
    });
});

describe('actionSegmentsToRoute', function (): void {
    it('builds a site action route from the current request', function (): void {
        expect(Request::create('/actions/users/login')->actionSegmentsToRoute())
            ->toBe('/actions/users/login');
    });

    it('builds a control panel action route from the current request', function (): void {
        expect(Request::create('/admin/actions/users/login')->actionSegmentsToRoute())
            ->toBe('/admin/actions/users/login');
    });

    it('returns an empty string when the current request is not an action request', function (): void {
        expect(Request::create('/news')->actionSegmentsToRoute())
            ->toBe('');
    });
});

describe('previewParam', function (): void {
    it('returns null when no preview param was provided', function (): void {
        expect(Request::create('/news')->previewParam())->toBeNull();
    });

    it('returns a preview param via the x-craft-preview query string param', function (): void {
        expect(Request::create('/news', parameters: ['x-craft-preview' => 'foobar'])->previewParam())->toBe('foobar');
    });

    it('returns a preview param via the x-craft-live-preview query string param', function (): void {
        expect(Request::create('/news', parameters: ['x-craft-live-preview' => 'foobar'])->previewParam())->toBe('foobar');
    });

    it('returns a preview param via the X-Craft-Preview-Token header', function (): void {
        expect(Request::create('/news', server: ['HTTP_X_CRAFT_PREVIEW_TOKEN' => ['foobar']])->previewParam())->toBe('foobar');
    });

    it('returns null for array preview params', function (string $param): void {
        $request = Request::create('/news', parameters: [$param => ['foobar']]);

        expect($request->previewParam())->toBeNull()
            ->and($request->isPreview())->toBeFalse();
    })->with(['x-craft-preview', 'x-craft-live-preview']);
});

describe('isPreview', function (): void {
    it('returns false without a token', function (): void {
        $previewParam = Crypt::encrypt('preview-param');

        expect(Request::create('/news')->isPreview())->toBeFalse()
            ->and(Request::create("/news?x-craft-preview={$previewParam}")->isPreview())->toBeFalse();
    });

    it('returns false for a token that is not a preview token, even with a preview param', function (): void {
        $previewParam = Crypt::encrypt('preview-param');
        Context::addHidden(HandleTokenRequest::TOKEN_KEY, 'route-token');

        expect(Request::create("/news?x-craft-live-preview={$previewParam}")->isPreview())->toBeFalse();
    });

    it('returns true for a preview token, without a preview param', function (): void {
        Context::addHidden(HandleTokenRequest::TOKEN_KEY, 'route-token');
        Context::addHidden(HandleTokenRequest::IS_PREVIEW_KEY, true);

        expect(Request::create('/news')->isPreview())->toBeTrue();
    });
});

describe('duplicateWithUri', function (): void {
    it('duplicates the request with a new uri and keeps query params by default', function (): void {
        $request = Request::create('/news?foo=bar');
        $duplicate = $request->duplicateWithUri('/entries');

        expect($duplicate->query())->toBe(['foo' => 'bar'])
            ->and($duplicate->server('REQUEST_URI'))->toBe('/entries');
    });

    it('duplicates the request with explicit query params and server overrides', function (): void {
        $request = Request::create('/news?foo=bar');
        $duplicate = $request->duplicateWithUri('/entries', ['page' => '2'], ['HTTP_HOST' => 'example.test']);

        expect($duplicate->query())->toBe(['page' => '2'])
            ->and($duplicate->server('REQUEST_URI'))->toBe('/entries')
            ->and($duplicate->server('HTTP_HOST'))->toBe('example.test');
    });

    it('preserves the session on the duplicated request', function (): void {
        $request = Request::create('/news?foo=bar');
        $request->setLaravelSession(session()->driver());

        $duplicate = $request->duplicateWithUri('/entries');

        expect($duplicate->hasSession())->toBeTrue()
            ->and($duplicate->session())->toBe($request->session());
    });

    it('does not preserve resolved action routes on the duplicated request', function (): void {
        $request = Request::create('/actions/users/login');
        $request->attributes->set(ActionRoute::class, ActionRoute::fromSegments(['users', 'login'], false));

        $duplicate = $request->duplicateWithUri('/entries');

        expect($duplicate->attributes->has(ActionRoute::class))->toBeFalse();
    });
});

describe('getSigned', function (): void {
    it('returns the default value when the key is not present', function (): void {
        expect(Request::create('/news')->getSigned('missing', 'default'))->toBe('default');
    });

    it('decrypts signed request values', function (): void {
        $request = Request::create('/news', 'GET', [
            'payload' => Crypt::encrypt(['id' => 1]),
        ]);

        expect($request->getSigned('payload'))->toBe(['id' => 1]);
    });

    it('aborts when the signed value cannot be decrypted', function (): void {
        $request = Request::create('/news', 'GET', [
            'payload' => 'invalid',
        ]);

        expect(fn () => $request->getSigned('payload'))
            ->toThrow(HttpException::class, 'Request contained an invalid body param');
    });
});

describe('clientOs', function (): void {
    it('detects the OS from the user agent', function (): void {
        $request = Request::create('/admin', server: ['HTTP_USER_AGENT' => 'Mozilla/5.0 (Windows NT 10.0; Win64; x64)']);

        expect($request->clientOs())->toBe('Windows');
    });

    it('returns Other when the request has no user agent', function (): void {
        $request = Request::create('/admin');
        $request->headers->remove('User-Agent');

        expect($request->clientOs())->toBe('Other');
    });
});
