<?php

declare(strict_types=1);

namespace Templates;

use Illuminate\Contracts\Encryption\DecryptException;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Support\Facades\Crypt;
use Pterodactyl\Models\Server;
use Pterodactyl\Models\User;

/**
 * Something that takes a while.
 *
 * @property int $id
 * @property string $kind look, make, put, back, new or bring
 * @property int|null $user_id
 * @property int|null $server_id
 * @property int|null $template_id
 * @property int|null $version_id
 * @property string|null $batch
 * @property int $row
 * @property string $status running, waiting, done, failed or cancelled
 * @property string $step
 * @property list<string> $steps
 * @property array<string, mixed> $data
 * @property string|null $secret
 * @property int $percent
 * @property int $tick
 * @property string|null $note
 * @property string|null $detail
 * @property bool $cancel
 * @property bool $kept
 * @property \Illuminate\Support\Carbon|null $finished_at
 * @property \Illuminate\Support\Carbon|null $created_at
 * @property \Illuminate\Support\Carbon|null $updated_at
 */
final class Job extends Model
{
    protected $table = 'tplx_jobs';

    protected $guarded = [];

    protected $hidden = ['secret', 'data'];

    protected $attributes = ['percent' => 0, 'tick' => 0, 'cancel' => false, 'kept' => false, 'row' => 0, 'data' => '{}'];

    protected function casts(): array
    {
        return ['steps' => 'array', 'data' => 'array', 'cancel' => 'boolean', 'kept' => 'boolean', 'finished_at' => 'datetime', 'percent' => 'integer', 'tick' => 'integer', 'row' => 'integer'];
    }

    /** What changes the files of a server, or reads them all. One at a time. */
    public static function runningOn(Server $server): ?self
    {
        return self::query()->where('server_id', $server->id)->where('status', 'running')->orderByDesc('id')->first();
    }

    /** @param list<string> $steps @param array<string, mixed> $with */
    public static function begin(string $kind, array $steps, array $with): self
    {
        $job = self::query()->create(['kind' => $kind, 'steps' => $steps, 'step' => $steps[0], 'status' => 'running'] + $with);
        Work::next($job, 0);

        return $job;
    }

    public function server(): ?Server
    {
        return $this->server_id === null ? null : Server::query()->find($this->server_id);
    }

    public function user(): ?User
    {
        return $this->user_id === null ? null : User::query()->find($this->user_id);
    }

    public function version(): Version
    {
        return Version::query()->where('status', 'ready')->find($this->version_id) ?? throw new Refused('template');
    }

    /** @param array<string, mixed> $new */
    public function remember(array $new): void
    {
        $this->data = array_filter($new + $this->data, fn (mixed $one): bool => $one !== null);
    }

    public function has(string $name): mixed
    {
        return $this->data[$name] ?? null;
    }

    /** @return array<string, mixed> */
    public function secrets(): array
    {
        try {
            return $this->secret === null ? [] : (array) json_decode(Crypt::decryptString($this->secret), true);
        } catch (DecryptException) {
            throw new Refused('key_changed');
        }
    }

    /** @param array<string, mixed> $new */
    public function keep(#[\SensitiveParameter] array $new): void
    {
        $this->secret = Crypt::encryptString((string) json_encode($new, JSON_THROW_ON_ERROR | JSON_INVALID_UTF8_SUBSTITUTE));
    }

    /** Until its own files are touched it can end at once and without a trace. */
    public function cancellable(): bool
    {
        return $this->status === 'running' && match ($this->kind) {
            'look', 'make', 'bring' => true,
            'put' => in_array($this->step, ['databases', 'send', 'fill', 'scan', 'stop'], true),
            default => false,
        };
    }

    /** @return array<string, mixed> */
    public function shown(): array
    {
        return ['id' => $this->id, 'kind' => $this->kind, 'status' => $this->status, 'step' => $this->step, 'steps' => $this->steps, 'percent' => $this->percent,
            'word' => $this->note, 'note' => $this->note === null ? null : Refused::sentence($this->note, $this->detail), 'cancel' => $this->cancellable(), 'cancelling' => $this->cancel,
            'template' => $this->template_id, 'version' => $this->version_id, 'at' => $this->created_at?->getTimestamp(), 'finished' => $this->finished_at?->getTimestamp(),
            'told' => $this->has('told') ?? []];
    }
}
