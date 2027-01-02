<?php

declare(strict_types=1);

use CraftCms\Cms\Twig\Nodes\ProfileNode;
use Twig\Compiler;
use Twig\Environment;
use Twig\Loader\ArrayLoader;

it('compiles begin profile', function (): void {
    $node = new ProfileNode('begin', 'template', 'index.twig');
    $compiler = new Compiler(new Environment(new ArrayLoader));

    expect(trim($compiler->compile($node)->getSource()))->toMatchSnapshot();
});

it('compiles end profile', function (): void {
    $node = new ProfileNode('end', 'block', 'content');
    $compiler = new Compiler(new Environment(new ArrayLoader));

    expect(trim($compiler->compile($node)->getSource()))->toMatchSnapshot();
});
