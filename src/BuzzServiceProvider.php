<?php

namespace ErnestDefoe\Buzz;

use Flarum\Foundation\AbstractServiceProvider;

class BuzzServiceProvider extends AbstractServiceProvider
{
    public function register(): void
    {
        $this->container->singleton(Types::class);

        // The namespace was Ernestdefoe\Buzz\ (lower-case d) until this release: an extension that still
        // resolves these by that spelling gets the same shared instance (container keys are case-sensitive).
        foreach ([Types::class] as $abstract) {
            $this->container->alias($abstract, 'Ernestdefoe'.substr($abstract, 11)); // standards-ok: compat spelling
        }
    }
}
