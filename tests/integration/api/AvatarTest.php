<?php

namespace ErnestDefoe\Buzz\Tests\integration\api;

use ErnestDefoe\Buzz\Tests\integration\BuzzTestCase;
use Flarum\Extend;
use Flarum\User\Avatar\DriverInterface as AvatarDriver;
use Flarum\User\DisplayName\DriverInterface as DisplayNameDriver;
use Flarum\User\User;
use PHPUnit\Framework\Attributes\Test;

/**
 * A poll reads only what is stored: it never runs an avatar driver, so a
 * driver that generates and saves (Boring Avatars) can't make it write or
 * fail, and one event that can't be drawn is left out instead of a 500
 * (Forogramero, Discuss d/40247 #7).
 */
class AvatarTest extends BuzzTestCase
{
    protected function setUp(): void
    {
        parent::setUp();

        SavingAvatarDriver::$calls = 0;
        $this->extension('ernestdefoe-buzz');
        $this->extend(
            (new Extend\User())
                ->avatarDriver('saving', SavingAvatarDriver::class)
                ->displayNameDriver('picky', PickyDisplayName::class)
        );
        $this->setting('avatar_driver', 'saving');
        $this->prepareDatabase([User::class => [
            $this->normalUser(),
            ['id' => 3, 'username' => 'uploaded', 'email' => 'u3@machine.local', 'is_email_confirmed' => 1, 'avatar_url' => 'abc123.png'],
            ['id' => 4, 'username' => 'linked', 'email' => 'u4@machine.local', 'is_email_confirmed' => 1, 'avatar_url' => 'https://cdn.example.com/a.png'],
            ['id' => 5, 'username' => 'explodes', 'email' => 'u5@machine.local', 'is_email_confirmed' => 1],
        ]]);
    }

    /** @return string[] the SQL of every query that writes */
    private function writesDuring(callable $fn): array
    {
        $writes = [];
        $this->database()->listen(function ($query) use (&$writes) {
            if (preg_match('/^\s*(insert|update|delete|replace)\b/i', $query->sql)) {
                $writes[] = $query->sql;
            }
        });
        $fn();
        $this->database()->setEventDispatcher(new \Illuminate\Events\Dispatcher());

        return $writes;
    }

    #[Test]
    public function a_saving_avatar_driver_never_runs_and_the_poll_writes_nothing(): void
    {
        $this->boot();
        $this->insertEvent('member', 1);
        $this->insertEvent('member', 3);
        $this->insertEvent('member', 4);

        $polls = [];
        $guest = $this->writesDuring(function () use (&$polls) {
            $polls[] = $this->poll(null, ['after' => 0]);
            $polls[] = $this->poll(null, ['recent' => 3]);
        });
        $member = $this->writesDuring(function () use (&$polls) {
            $polls[] = $this->poll(2, ['after' => 0]);
            $polls[] = $this->poll(2, ['recent' => 3]);
        });

        foreach ($polls as $poll) {
            $this->assertSame(200, $poll['status'], json_encode($poll['body']));
            $this->assertCount(3, $poll['body']['events']);
        }

        $this->assertSame([], $guest, 'a guest poll writes nothing');
        // Core's own bookkeeping for a signed-in request (the test's session token, last seen) is all a member's poll writes.
        $this->assertSame([], array_values(array_filter($member, fn ($sql) => ! str_contains($sql, 'access_tokens') && ! preg_match('/update ["`]?\w*users["`]? set ["`]?last_seen_at["`]? = \? where/', $sql))), 'a member poll writes nothing of its own');
        $this->assertSame(0, SavingAvatarDriver::$calls, 'the avatar driver is never asked');
        $this->assertSame(5, User::query()->count());

        $avatars = array_column(array_column($polls[2]['body']['events'], 'user'), 'avatar');
        $this->assertNull($avatars[0], 'no upload: Buzz draws the initial');
        $this->assertStringEndsWith('/assets/avatars/abc123.png', $avatars[1], 'an upload is served from the avatars disk');
        $this->assertSame('https://cdn.example.com/a.png', $avatars[2], 'a full URL is passed through');
    }

    #[Test]
    public function one_event_that_cannot_be_drawn_is_left_out_not_a_500(): void
    {
        $this->setting('display_name_driver', 'picky');
        $this->boot();
        $this->insertEvent('member', 1);
        $this->insertEvent('member', 5);
        $last = $this->insertEvent('member', 3);

        foreach ([null, 2] as $as) {
            $poll = $this->poll($as, ['after' => 0]);
            $this->assertSame(200, $poll['status'], json_encode($poll['body']));
            $this->assertSame(['admin', 'uploaded'], array_column(array_column($poll['body']['events'], 'user'), 'name'));
            $this->assertSame($last, $poll['body']['cursor'], 'the cursor still moves past the row left out');
        }
    }
}

/** Generates on read and saves, as Boring Avatars does. */
class SavingAvatarDriver implements AvatarDriver
{
    public static int $calls = 0;

    public function avatarUrl(User $user): ?string
    {
        self::$calls++;
        $user->save();

        return 'data:image/svg+xml;base64,AAAA';
    }

    public function avatarSrcset(User $user): ?string
    {
        return null;
    }
}

/** Throws for one member, standing in for any other extension failing on one row. */
class PickyDisplayName implements DisplayNameDriver
{
    public function displayName(User $user): string
    {
        if ($user->username === 'explodes') {
            throw new \RuntimeException('cannot name this one');
        }

        return (string) $user->username;
    }
}
