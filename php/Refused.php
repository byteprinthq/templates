<?php

declare(strict_types=1);

namespace Templates;

use Illuminate\Http\JsonResponse;
use RuntimeException;

/** Something cannot be done. The word has a sentence in resources/lang/<language>/stops.php, the detail is a name in that sentence. */
final class Refused extends RuntimeException
{
    public function __construct(public readonly string $word, public readonly ?string $detail = null, private readonly int $status = 422)
    {
        parent::__construct(self::sentence($word, $detail));
    }

    public static function sentence(string $word, ?string $detail = null): string
    {
        return (string) trans("ext-templates::stops.$word", ['name' => (string) $detail], request()->user()?->language);
    }

    /** A "no" to a person is no failure: the panel would write it down and show the extension as broken. */
    public function report(): bool
    {
        return true;
    }

    public function render(): JsonResponse
    {
        return new JsonResponse(['word' => $this->word, 'message' => $this->getMessage(), 'errors' => [['code' => $this->word, 'status' => (string) $this->status, 'detail' => $this->getMessage()]]], $this->status);
    }
}
