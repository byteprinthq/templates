<?php

declare(strict_types=1);

namespace Templates;

use Illuminate\Database\Eloquent\Builder;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Database\Eloquent\Relations\HasMany;
use Illuminate\Database\Eloquent\Relations\HasOne;
use Pterodactyl\Models\User;

/**
 * @property int $id
 * @property int|null $user_id whose it is
 * @property string $name
 * @property string $note
 * @property bool $all everybody of the panel may use it
 * @property array<string, array{name: string, text: string}>|null $words by language
 * @property list<int> $eggs what it fits
 * @property string|null $picture
 * @property bool $foreign it came in as a file
 * @property \Illuminate\Support\Carbon|null $created_at
 */
final class Template extends Model
{
    protected $table = 'tplx_templates';

    protected $guarded = [];

    protected $attributes = ['note' => '', 'eggs' => '[]', 'all' => false, 'foreign' => false];

    protected function casts(): array
    {
        return ['all' => 'boolean', 'foreign' => 'boolean', 'words' => 'array', 'eggs' => 'array'];
    }

    /** @return HasMany<Version, $this> */
    public function versions(): HasMany
    {
        return $this->hasMany(Version::class);
    }

    /** @return HasMany<Person, $this> */
    public function people(): HasMany
    {
        return $this->hasMany(Person::class);
    }

    /** @return HasOne<Version, $this> the newest one that is ready */
    public function latest(): HasOne
    {
        return $this->hasOne(Version::class)->ofMany(['number' => 'max'], fn ($version) => $version->where('status', 'ready'));
    }

    /** @return BelongsTo<User, $this> */
    public function owner(): BelongsTo
    {
        return $this->belongsTo(User::class, 'user_id');
    }

    /** What a list of them needs, fetched once for all: not a question or three for each of a thousand. */
    public static function listed(Builder $any): Builder
    {
        return $any->whereHas('versions', fn ($version) => $version->where('status', 'ready'))->with(['latest', 'owner'])
            ->withCount(['people', 'versions as ready_count' => fn ($version) => $version->where('status', 'ready')]);
    }

    /** What a person may see and use. An administrator who works with a server sees no more here than what is meant for them. */
    public static function for(User $user): Builder
    {
        return self::query()->where(fn (Builder $any) => $any->where('user_id', $user->id)->orWhere('all', true)->orWhereHas('people', fn (Builder $people) => $people->where('user_id', $user->id)));
    }

    /** One of those, or "not found": whether it exists is nobody's business. An administrator may open every template. */
    public static function open(User $user, int $id): self
    {
        return ($user->root_admin ? self::query() : self::for($user))->find($id) ?? throw new Refused('template', status: 404);
    }

    /** For changes: only one's own. */
    public static function own(User $user, int $id): self
    {
        $template = self::open($user, $id);
        $user->root_admin || $template->user_id === $user->id || throw new Refused('not_yours', status: 403);

        return $template;
    }

    public function usableBy(User $user): bool
    {
        return $user->root_admin || self::for($user)->whereKey($this->id)->exists();
    }

    public function newest(): ?Version
    {
        return $this->versions()->where('status', 'ready')->orderByDesc('number')->first();
    }

    /** Bytes a person's templates take. */
    public static function taken(int $user): int
    {
        return (int) Version::query()->whereIn('template_id', self::query()->where('user_id', $user)->select('id'))->sum('packed');
    }

    /** What is left for a person, null without a limit. */
    public static function room(User $user): ?int
    {
        $limit = (int) Options::get('space_mb') * 1024 * 1024;

        return $user->root_admin || $limit === 0 ? null : max(0, $limit - self::taken($user->id));
    }

    /** Is there room for one more? */
    public static function fits(User $user): void
    {
        $most = (int) Options::get('count');
        if (! $user->root_admin && $most > 0 && self::query()->where('user_id', $user->id)->count() >= $most) {
            throw new Refused('count', (string) $most);
        }
    }

    /** Whole, with its files. */
    public function erase(): void
    {
        foreach ($this->versions()->get() as $version) {
            $version->erase();
        }
        $this->delete();
        PictureController::tidy();
    }

    /** @return array{name: string, text: string} in the language of the person */
    public function said(?string $language): array
    {
        $words = $this->words[substr((string) $language, 0, 2)] ?? $this->words['en'] ?? [];

        return ['name' => ($words['name'] ?? '') ?: $this->name, 'text' => ($words['text'] ?? '') ?: $this->note];
    }

    /** @return array<string, mixed> */
    public function shown(User $user): array
    {
        $newest = $this->relationLoaded('latest') ? $this->latest : $this->newest();

        return [
            'id' => $this->id, ...$this->said($user->language), 'all' => $this->all, 'foreign' => $this->foreign, 'eggs' => $this->eggs,
            'mine' => $this->user_id === $user->id, 'from' => $this->user_id === null || $this->user_id === $user->id ? null : $this->owner?->username,
            'picture' => $this->picture === null ? null : '/template-pictures/'.$this->picture,
            'at' => $this->created_at?->getTimestamp(), 'shared' => $this->user_id === $user->id ? (int) ($this->people_count ?? $this->people()->count()) : 0,
            'newest' => $newest?->shown(), 'versions' => (int) ($this->ready_count ?? $this->versions()->where('status', 'ready')->count()),
        ];
    }
}
