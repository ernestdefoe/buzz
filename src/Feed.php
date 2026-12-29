<?php

namespace ErnestDefoe\Buzz;

use Carbon\Carbon;
use Flarum\Extension\ExtensionManager;
use Flarum\Http\SlugManager;
use Flarum\Post\Post;
use Flarum\User\Guest;
use Flarum\User\User;
use Illuminate\Contracts\Cache\Repository as Cache;
use Illuminate\Contracts\Filesystem\Factory as Filesystem;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Support\Collection;
use Psr\Log\LoggerInterface;
use Symfony\Contracts\Translation\TranslatorInterface;

/**
 * Reads broadcasts for one viewer.
 *
 * 🚨 ONE query per poll, whatever the number of rows or types: the author's
 * account (name, avatar, suspension) and its opt-out come in by two joins, the post a
 * row points at is checked with core's own post visibility scope as a
 * correlated EXISTS (tags, approval, hiding, private discussions and every
 * other extension's rules, without Buzz knowing them), and each type's own
 * rule is another where-clause. Walking the primary key down from the top
 * makes it cost the same with ten rows or ten thousand.
 */
class Feed
{
    /** The character the text carries where the member's name goes. */
    public const USER_MARK = "\u{1}";

    /** Around the event's subject in its text, which the card shows in bold. */
    public const SUBJECT_MARK = "\u{2}";

    public const MAX = 20;

    public function __construct(
        private Types $types,
        private Settings $settings,
        private Cache $cache,
        private ExtensionManager $extensions,
        private SlugManager $slugs,
        private TranslatorInterface $translator,
        private Filesystem $filesystem,
        private LoggerInterface $log,
    ) {
    }

    /** The newest id, kept in the cache by the recorder; one query only when the cache was cleared. */
    public function latest(): int
    {
        $latest = $this->cache->get(Recorder::LATEST);

        if ($latest === null) {
            $latest = (int) BuzzEvent::query()->max('id');
            $this->cache->forever(Recorder::LATEST, $latest);
        }

        return (int) $latest;
    }

    /**
     * Rows after a cursor, oldest first, as the browser draws them.
     *
     * @return list<array<string, mixed>>
     */
    public function since(User $actor, int $after, int $limit = self::MAX, ?Carbon $notBefore = null): array
    {
        $query = $this->query($actor);

        if (! $query) {
            return [];
        }

        $query->where('buzz_events.id', '>', $after);

        if ($notBefore) {
            $query->where('buzz_events.created_at', '>=', $notBefore);
        }

        return $this->present($query->orderByDesc('buzz_events.id')->limit($limit)->get()->reverse()->values());
    }

    /**
     * Guests all see the same thing, so they share one cached copy of the
     * newest rows: a thousand guests polling cost one query per new row (or
     * per minute), not a thousand.
     *
     * @return list<array<string, mixed>>
     */
    public function guestStream(int $latest): array
    {
        $key = 'ernestdefoe-buzz.guest.'.$this->translator->getLocale().'.'.$latest;

        return $this->cache->remember($key, 60, fn () => $this->since(new Guest(), 0, self::MAX, Carbon::now('UTC')->subHours($this->settings->keepHours())));
    }

    /**
     * Which of these rows the actor may see. Used to decide whether a row may
     * be announced on realtime's public channel.
     *
     * @param int[] $ids
     * @return int[]
     */
    public function visibleIds(User $actor, array $ids): array
    {
        $query = $this->query($actor);

        return $query ? $query->whereIn('buzz_events.id', $ids)->pluck('buzz_events.id')->map(fn ($id) => (int) $id)->all() : [];
    }

    /** @return Builder<BuzzEvent>|null */
    private function query(User $actor): ?Builder
    {
        $types = $this->types->visibleTo($actor);

        if (! $types || ! $actor->hasPermission('viewForum')) {
            return null;
        }

        $columns = ['buzz_events.*', 'users.username as buzz_username', 'users.avatar_url as buzz_avatar'];
        $nicknames = $this->extensions->isEnabled('flarum-nicknames');

        if ($nicknames) {
            $columns[] = 'users.nickname as buzz_nickname';
        }

        $query = BuzzEvent::query()
            ->select($columns)
            ->leftJoin('users', 'users.id', '=', 'buzz_events.user_id')
            ->leftJoin('buzz_user_settings', 'buzz_user_settings.user_id', '=', 'buzz_events.user_id');

        $query->where(fn (Builder $q) => $this->whereAuthorShown($q));

        if ($actor->isGuest()) {
            $query->where('buzz_events.members_only', false);
        } else {
            // Never the viewer's own activity, of any type: they just did it.
            $query->where(fn (Builder $q) => $q->whereNull('buzz_events.user_id')->orWhere('buzz_events.user_id', '!=', $actor->id));
        }

        // The post a row points at must be one this viewer can open.
        $query->where(function (Builder $q) use ($actor) {
            $q->whereNull('buzz_events.post_id');
            self::whereExists($q, Post::query()->whereVisibleTo($actor), 'posts.id', 'buzz_events.post_id', 'or');
        });

        $query->where(fn (Builder $q) => $this->whereTypeVisible($q, $types, $actor));

        return $query;
    }

    /**
     * The author: a confirmed, unsuspended member who has not opted out.
     *
     * @param Builder<BuzzEvent> $q
     */
    private function whereAuthorShown(Builder $q): void
    {
        $q->whereNull('buzz_events.user_id')->orWhere(function (Builder $q) {
            $q->where('users.is_email_confirmed', true);

            if ($this->extensions->isEnabled('flarum-suspend')) {
                $q->where(fn (Builder $q) => $q->whereNull('users.suspended_until')->orWhere('users.suspended_until', '<', Carbon::now('UTC')));
            }

            if ($this->settings->optIn()) {
                $q->where('buzz_user_settings.buzz_share', true);
            } else {
                // No row (never chose) or a yes.
                $q->where(fn (Builder $q) => $q->whereNull('buzz_user_settings.buzz_share')->orWhere('buzz_user_settings.buzz_share', true));
            }
        });
    }

    /**
     * Types this viewer may see; a type with its own scope adds that check to its rows.
     *
     * @param Builder<BuzzEvent> $q
     * @param Type[] $types
     */
    private function whereTypeVisible(Builder $q, array $types, User $actor): void
    {
        $plain = [];

        foreach ($types as $type) {
            if ($type->scope) {
                $q->orWhere(function (Builder $q) use ($type, $actor) {
                    $q->where('buzz_events.type', $type->key);
                    ($type->scope)($q, $actor);
                });
            } else {
                $plain[] = $type->key;
            }
        }

        if ($plain) {
            $q->orWhereIn('buzz_events.type', $plain);
        }
    }

    /**
     * Add "EXISTS (a row of $subject this viewer may see, matching this row)".
     * For type scopes: pass the subject's own visibility-scoped query.
     *
     * @param Builder<BuzzEvent> $query
     * @param Builder<covariant \Illuminate\Database\Eloquent\Model> $subject
     */
    public static function whereExists(Builder $query, Builder $subject, string $subjectColumn, string $buzzColumn = 'buzz_events.subject_id', string $boolean = 'and'): void
    {
        $query->getQuery()->addWhereExistsQuery(
            $subject->whereColumn($subjectColumn, $buzzColumn)->select($subjectColumn)->toBase(),
            $boolean
        );
    }

    /**
     * @param Collection<int, BuzzEvent> $rows
     * @return list<array<string, mixed>>
     */
    private function present(Collection $rows): array
    {
        $someone = $this->translator->trans('ernestdefoe-buzz.forum.someone');
        $out = [];

        foreach ($rows as $row) {
            $type = $this->types->get($row->type);

            if (! $type) {
                continue;
            }

            // One row that cannot be drawn (another extension's translator or slug
            // driver throwing) is left out; it never turns the whole poll into a 500.
            try {
                $out[] = $this->presentRow($row, $type, $someone);
            } catch (\Throwable $e) {
                $this->log->warning('[ernestdefoe/buzz] left out event '.$row->id.': '.$e->getMessage());
            }
        }

        return $out;
    }

    /** @return array<string, mixed> */
    private function presentRow(BuzzEvent $row, Type $type, string $someone): array
    {
        $data = $row->data ?? [];
        $anonymous = ! empty($data['anonymous']) || ! $row->user_id;
        $params = self::markSubjects((array) ($data['params'] ?? []));
        $params['user'] = $anonymous ? $someone : self::USER_MARK;
        $user = $anonymous ? null : $this->author($row);

        return [
            'id' => $row->id,
            'type' => $row->type,
            'icon' => $type->icon,
            'text' => $this->translator->trans($type->label, $params),
            'user' => $user,
            'route' => $data['route'] ?? null,
            'url' => $data['url'] ?? null,
            'at' => $row->created_at->toIso8601String(),
        ];
    }

    /**
     * What the event is about (a title, a rank, a quiz) is marked so the card can set it in bold.
     *
     * @param array<mixed> $params
     * @return array<mixed>
     */
    private static function markSubjects(array $params): array
    {
        foreach ($params as $key => $value) {
            if (is_string($value) && $value !== '') {
                $params[$key] = self::SUBJECT_MARK.str_replace([self::SUBJECT_MARK, self::USER_MARK], '', $value).self::SUBJECT_MARK;
            }
        }

        return $params;
    }

    /**
     * The member a row names, from the columns joined in: name, avatar and profile slug.
     *
     * @return array{name: string, avatar: string|null, slug: string|null}
     */
    private function author(BuzzEvent $row): array
    {
        // A read-only stand-in for the name and slug. Its avatar is never asked
        // for: an avatar driver may generate one and save() the model, which on a
        // stand-in is an INSERT of a member who already exists (Boring Avatars
        // did, and every poll answered 500).
        $model = new User();
        $model->forceFill(['id' => $row->user_id, 'username' => $row->getAttribute('buzz_username')]);

        if ($row->getAttribute('buzz_nickname') !== null) {
            $model->setAttribute('nickname', $row->getAttribute('buzz_nickname'));
        }

        // Masked here, not in the browser, so the full name and the picture never leave the server.
        $masked = $this->settings->bool('mask_names', false);

        return [
            'name' => $masked ? self::mask((string) $model->display_name) : $model->display_name,
            // The same picture stands on their profile, so a masked member gets the initial.
            'avatar' => $masked ? null : $this->storedAvatar($row->getAttribute('buzz_avatar')),
            'slug' => $masked ? null : $this->slugs->forResource(User::class)->toSlug($model),
        ];
    }

    /**
     * The avatar a member uploaded (or an admin set as a full URL), as core
     * turns it into a URL. A member without one gets Buzz's own initial, so a
     * poll never runs an avatar driver: no generation and no write per poll.
     */
    private function storedAvatar(mixed $path): ?string
    {
        if (! is_string($path) || $path === '') {
            return null;
        }

        return str_contains($path, '://') ? $path : $this->filesystem->disk('flarum-avatars')->url($path);
    }

    /** "John Doe" → "J…e", as Invision's Live Activity masks names. */
    public static function mask(string $name): string
    {
        $chars = mb_str_split(trim($name));
        $n = count($chars);

        return $n <= 2 ? ($chars[0] ?? '').'…' : $chars[0].'…'.$chars[$n - 1];
    }
}
