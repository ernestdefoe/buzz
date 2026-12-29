<?php

namespace ErnestDefoe\Buzz\Tests\integration\api;

use ErnestDefoe\Buzz\Tests\integration\BuzzTestCase;
use Flarum\Extend;
use Flarum\User\Avatar\DriverInterface as AvatarDriver;
use Flarum\User\User;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\Attributes\Test;

/**
 * With Gravatar the feed shows the picture the rest of the forum shows, still
 * without running an avatar driver, and never for a masked name: the address
 * would tell who it is. Member 2 has no picture, member 3 uploaded one.
 */
class GravatarTest extends BuzzTestCase
{
    /** @return array{array<int, string|null>, string} the pictures by member id, and the whole answer */
    private function feed(): array
    {
        $this->prepareDatabase([User::class => [
            $this->normalUser(),
            ['id' => 3, 'username' => 'uploaded', 'email' => 'u3@machine.local', 'is_email_confirmed' => 1, 'avatar_url' => 'own.png'],
        ]]);
        $this->boot();
        User::query()->whereKey(2)->update(['avatar_url' => null]); // the test factory invents one
        $this->insertEvent('member', 2);
        $this->insertEvent('member', 3);

        $poll = $this->poll(1, ['after' => 0]);
        $this->assertSame(200, $poll['status'], json_encode($poll['body']));

        return [array_combine([2, 3], array_column(array_column($poll['body']['events'], 'user'), 'avatar')), json_encode($poll['body'], JSON_UNESCAPED_SLASHES)];
    }

    /** @param list<string> $settings */
    #[Test]
    #[DataProvider('settings')]
    public function the_feed_shows_the_pictures_the_rest_of_the_forum_shows(array $settings, string $address): void
    {
        $this->extension('ernestdefoe-buzz', 'ianm-gravatar');
        foreach ($settings as $setting) {
            $this->setting("ianm-gravatar.$setting", true);
        }

        [$pictures] = $this->feed();

        $this->assertStringContainsString($address, (string) $pictures[2]);
        foreach ($pictures as $id => $picture) {
            $user = json_decode((string) $this->send($this->request('GET', "/api/users/$id", ['authenticatedAs' => 1]))->getBody(), true);
            $this->assertSame($user['data']['attributes']['avatarUrl'], $picture, "member $id");
        }
    }

    /** @return array<string, array{list<string>, string}> */
    public static function settings(): array
    {
        $hash = 'gravatar.com/avatar/'.md5('normal@machine.local');

        return [
            'as installed' => [[], $hash],
            'instead of uploads' => [['replace-flarum-custom'], $hash],
            'through the forum' => [['proxy'], '/api/users/2/gravatar.jpg'],
        ];
    }

    /** @param list<string> $settings */
    #[Test]
    #[DataProvider('settings')]
    public function a_masked_name_gets_no_picture(array $settings, string $address): void
    {
        $this->extension('ernestdefoe-buzz', 'ianm-gravatar');
        $this->setting('ernestdefoe-buzz.mask_names', true);
        foreach ($settings as $setting) {
            $this->setting("ianm-gravatar.$setting", true);
        }

        [$pictures, $answer] = $this->feed();

        $this->assertNull($pictures[2]);
        $this->assertNull($pictures[3]);
        $this->assertStringNotContainsString($address, $answer);
        $this->assertStringNotContainsStringIgnoringCase('gravatar', $answer);
        $this->assertStringNotContainsString('machine.local', $answer);
    }

    #[Test]
    public function an_avatar_driver_still_never_runs(): void
    {
        $this->extension('ernestdefoe-buzz', 'ianm-gravatar');
        $this->extend((new Extend\User())->avatarDriver('counting', CountingAvatarDriver::class));
        $this->setting('avatar_driver', 'counting');
        CountingAvatarDriver::$feedCalls = 0;

        [$pictures] = $this->feed();

        $this->assertStringContainsString('gravatar.com', (string) $pictures[2]);
        $this->assertSame(0, CountingAvatarDriver::$feedCalls);
    }
}

/** Counts how often it is asked about anyone but the admin who polls. */
class CountingAvatarDriver implements AvatarDriver
{
    public static int $feedCalls = 0;

    public function avatarUrl(User $user): ?string
    {
        self::$feedCalls += $user->id === 1 ? 0 : 1;

        return null;
    }

    public function avatarSrcset(User $user): ?string
    {
        return null;
    }
}
