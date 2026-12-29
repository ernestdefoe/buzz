<?php

namespace ErnestDefoe\Buzz;

use Flarum\Extend\ExtenderInterface;
use Flarum\Extension\Extension;
use Flarum\User\User;
use IanM\Gravatar\Gravatar;
use Illuminate\Contracts\Container\Container;

/**
 * The address of the picture a member uploaded (or an admin set as a full URL),
 * or null for Buzz's own initial. Registered in extend.php while Gravatar
 * (ianm-gravatar) is on, it follows that extension's settings, and needs the
 * member's `email` for that. A poll never runs an avatar driver: no generation
 * and no write per poll.
 */
class Pictures implements ExtenderInterface
{
    private ?Container $container = null;

    public function extend(Container $container, ?Extension $extension = null): void
    {
        $container->resolving(self::class, function (self $pictures) use ($container) {
            $pictures->container = $container;
        });
    }

    public function of(User $user): ?string
    {
        $uploaded = (string) ($user->getAttributes()['avatar_url'] ?? '') !== '';
        // Fetched here, not in extend(): Gravatar needs the routes, which may still be being built then.
        $gravatar = $this->container?->make(Gravatar::class);

        // usesGravatar() reads avatar_url, which runs the driver when nothing is uploaded: don't ask then.
        if ($gravatar && (! $uploaded || $gravatar->usesGravatar($user))) {
            return $gravatar->getForUser($user);
        }

        return $uploaded ? $user->avatar_url : null;
    }
}
