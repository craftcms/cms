<?php

declare(strict_types=1);

use CraftCms\Cms\View\TemplateManager;
use Illuminate\Http\Exceptions\HttpResponseException;
use Twig\Error\RuntimeError;

beforeEach(function (): void {
    $this->manager = app(TemplateManager::class);
});

it('renders a redirect response for the default status', function (): void {
    $this->expectException(RuntimeError::class);
    $this->manager->renderString('{% redirect "/foo" %}');
});

it('renders a redirect response for a custom status', function (): void {
    try {
        $this->manager->renderString('{% redirect "/bar" 301 %}');
    } catch (RuntimeError $e) {
        /** @var HttpResponseException $responseException */
        $responseException = $e->getPrevious();

        expect($responseException->getResponse()->getStatusCode())->toBe(301);
        expect($responseException->getResponse()->headers->get('Location'))->toContain('/bar');
    }
});

it('sets flash notice on redirect', function (): void {
    try {
        $this->manager->renderString('{% redirect "/foo" with notice "Saved!" %}');
    } catch (RuntimeError) {
    }

    expect(session()->get('notice'))->toBe('Saved!');
});

it('sets flash error on redirect', function (): void {
    try {
        $this->manager->renderString('{% redirect "/foo" with error "Oops" %}');
    } catch (RuntimeError) {
    }

    expect(session()->get('error'))->toBe('Oops');
});
