<?php

declare(strict_types=1);

namespace Templates;

use Illuminate\Database\Eloquent\Model;

/**
 * Somebody a template is shared with, as the owner wrote them. Whether there is such an account is never said.
 *
 * @property int $id
 * @property int $template_id
 * @property string $address
 * @property int|null $user_id
 */
final class Person extends Model
{
    public $timestamps = false;

    protected $table = 'tplx_people';

    protected $guarded = [];
}
