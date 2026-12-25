<?php

declare(strict_types=1);

namespace Templates;

use Illuminate\Database\Eloquent\Model;

/**
 * One state of a template. Its files lie in the store as parts, each a small tar.gz of its own, beside a list of them.
 *
 * @property int $id
 * @property int $template_id
 * @property int $number
 * @property string $note
 * @property string $status making or ready
 * @property string $folder
 * @property string $store
 * @property int $packed bytes in the store
 * @property int $bytes
 * @property int $files
 * @property int $parts
 * @property array<string, mixed> $facts
 * @property \Illuminate\Support\Carbon|null $created_at
 */
final class Version extends Model
{
    protected $table = 'tplx_versions';

    protected $guarded = [];

    protected $attributes = ['note' => '', 'facts' => '{}'];

    protected function casts(): array
    {
        return ['facts' => 'array', 'packed' => 'integer', 'bytes' => 'integer', 'files' => 'integer', 'parts' => 'integer', 'number' => 'integer'];
    }

    public function template(): Template
    {
        return Template::query()->findOrFail($this->template_id);
    }

    public function erase(): void
    {
        rescue(fn () => Store::at($this->store)->clear($this->folder));
        $this->delete();
    }

    /** @return array<string, mixed> without the names of files */
    public function shown(): array
    {
        $facts = $this->facts;

        return ['id' => $this->id, 'number' => $this->number, 'note' => $this->note, 'at' => $this->created_at?->getTimestamp(), 'packed' => $this->packed, 'bytes' => $this->bytes, 'files' => $this->files,
            'game' => $facts['egg']['name'] ?? '', 'game_version' => $facts['game_version'] ?? null];
    }
}
