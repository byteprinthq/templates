<?php

declare(strict_types=1);

namespace Templates;

use Illuminate\Support\Facades\Auth;
use Illuminate\Validation\ValidationException;
use Pterodactyl\Exceptions\DisplayException;
use Pterodactyl\Exceptions\Http\Connection\DaemonConnectionException;
use Throwable;

/** Does a turn of a job and decides what a problem means: wait, try again, or put everything back. */
final class Worker
{
    /** A step that took the worker down this often is not tried again. */
    private const int STARTS = 5;

    /** How long a node may be away before what was begun is taken back. */
    private const int AWAY = 1800;

    public function run(Job $job): int
    {
        $user = $job->user();
        $user === null ? Auth::forgetGuards() : Auth::setUser($user);
        $steps = self::steps($job);
        try {
            // Counted and written down before the work: a worker that dies runs no catch, and would be given the same work again.
            $starts = (int) ($job->has('starts') ?? 0);
            if ($starts >= self::STARTS && $job->has('undoing') === null) {
                return $this->back($job, $steps, 'failed', 'stuck');
            }
            if ($starts >= 3 * self::STARTS) {
                $steps->finish('failed', 'half');

                return 0;
            }
            $job->remember(['starts' => $starts + 1]);
            $job->save();
            if (($undoing = $job->has('undoing')) !== null) {
                return $this->back($job, $steps, ...$undoing);
            }
            if ($job->cancel && $job->cancellable()) {
                return $this->back($job, $steps, 'cancelled', 'stopped');
            }
            if ($job->user_id !== null && $user === null) {
                throw new Refused('person_gone');
            }
            $steps->allowed();
            $wait = $steps->go();
            $job->remember(['again' => null, 'away' => null]);

            return $wait;
        } catch (Refused $no) {
            return $this->back($job, $steps, 'failed', $no->word, $no->detail);
        } catch (ValidationException $no) {
            return $this->back($job, $steps, 'failed', 'panel', $no->validator->errors()->first());
        } catch (Throwable $problem) {
            if ($problem instanceof DaemonConnectionException && Files::full($problem)) {
                return $this->back($job, $steps, 'failed', 'server_full');
            }
            if (Files::away($problem)) {
                $since = $job->has('away') ?? time();
                $job->remember(['away' => $since]);

                return time() - $since < self::AWAY ? 30 : $this->back($job, $steps, 'failed', 'node');
            }
            if ($problem instanceof DisplayException && ! $problem instanceof DaemonConnectionException) {
                return $this->back($job, $steps, 'failed', 'panel', $problem->getMessage());
            }
            $again = (int) ($job->has('again') ?? 0) + 1;
            $job->remember(['again' => $again]);
            if ($again <= 4) {
                return 3 * $again;
            }
            Files::note($problem);

            return $this->back($job, $steps, 'failed', $problem instanceof DaemonConnectionException ? 'node' : 'inside');
        } finally {
            $job->remember(['starts' => null]);
            Auth::forgetGuards();
        }
    }

    private function back(Job $job, Steps $steps, string $status, string $note, ?string $detail = null): int
    {
        $job->remember(['undoing' => [$status, $note, $detail]]);
        try {
            if (! $steps->undo()) {
                return 0;
            }
        } catch (Throwable $problem) {
            $tries = (int) ($job->has('undo_tries') ?? 0) + 1;
            $job->remember(['undo_tries' => $tries]);
            // The old files are still in their folder. Nothing is lost, and it goes on when the node answers again.
            if ($tries < 60 && ! $problem instanceof Refused) {
                return 30;
            }
            Files::note($problem);
            $steps->finish('failed', 'half', $detail);

            return 0;
        }
        $job->remember(['undoing' => null]);
        $steps->finish($status, $note, $detail);

        return 0;
    }

    private static function steps(Job $job): Steps
    {
        return match ($job->kind) {
            'look' => new Look($job),
            'make' => new Make($job),
            'put' => new Put($job),
            'back' => new Back($job),
            'new' => new Fresh($job),
            default => new Bring($job),
        };
    }
}
