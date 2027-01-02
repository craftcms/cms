<?php

declare(strict_types=1);

use CraftCms\Cms\Auth\SessionAuth;

test('it can authorize actions', function (): void {
    expect(SessionAuth::checkAuthorization('foo'))->toBeFalse();

    SessionAuth::authorize('foo');

    expect(SessionAuth::checkAuthorization('foo'))->toBeTrue();

    SessionAuth::deauthorize('foo');

    expect(SessionAuth::checkAuthorization('foo'))->toBeFalse();
});
