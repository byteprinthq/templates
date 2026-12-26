<?php

// Every table of another extension that Near asks, held against the migrations that extension publishes.
// php others.php <folder with one folder per published extension>, after the panel was started like for the other tests.
declare(strict_types=1);

require __DIR__.'/kit.php';

use Templates\Near;

$published = $argv[1] ?? __DIR__.'/published';
$written = '';
foreach (glob("$published/*/database/migrations/*.php") ?: [] as $file) {
    $written .= file_get_contents($file);
}
foreach (Near::OTHERS as $table => $how) {
    // The columns of this table: what stands between its create and the end of that block.
    $block = preg_match("/create\('$table'.*?\}\);/s", $written, $found) ? $found[0] : '';
    is("$table: is published", true, $block !== '');
    foreach ([$how['server'] ?? 'server_id', $how['state'] ?? 'status', $how['time'] ?? 'updated_at'] as $column) {
        $there = str_contains($block, "'$column'") || $column === 'updated_at' && str_contains($block, 'timestamps()');
        is("$table: has $column", true, $there);
    }
    is("$table: its time is a number where it is compared as one", $how['unix'] ?? false, preg_match("/Integer\('".($how['time'] ?? 'updated_at')."'\)/", $block) === 1);
}

// In the panel itself: a table that is not as expected is passed by, and the others are still asked.
use Illuminate\Database\Events\QueryExecuted;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Log\Events\MessageLogged;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\Event;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;
use Pterodactyl\Models\Server;

$server = new Server();
$server->forceFill(['id' => 999999, 'uuid' => '00000000-0000-0000-0000-000000999999']);
$mine = array_filter(['eggsx_changes', 'factorio_changes'], fn (string $table): bool => ! Schema::hasTable($table));
is('two tables to try with', 2, count($mine));
$said = [];
Event::listen(MessageLogged::class, function (MessageLogged $one) use (&$said): void {
    $said[] = $one->message;
});
$times = function (string $part) use (&$said): int {
    return count(array_filter($said, fn (string $one): bool => str_contains($one, $part)));
};
Cache::forget('tplx:unknown:eggsx_changes');
try {
    is('a table that is not there says nothing', [false, false], [Near::atWork($server, true), Near::atWork($server, false)]);
    Schema::create('eggsx_changes', fn (Blueprint $table) => $table->increments('id'));
    is('nor does a table without the columns', [false, false], [Near::atWork($server, true), Near::atWork($server, false)]);
    is('that is written down, once', 1, $times('eggsx_changes is not as expected'));
    Schema::create('factorio_changes', function (Blueprint $table): void {
        $table->unsignedInteger('server_id');
        $table->string('state', 12);
        $table->unsignedBigInteger('beat');
    });
    DB::table('factorio_changes')->insert(['server_id' => 999999, 'state' => 'running', 'beat' => time()]);
    is('and the next one is still asked', true, Near::atWork($server, false));
    DB::table('factorio_changes')->update(['beat' => time() - 4 * 3600]);
    is('one that never ended does not count for ever', false, Near::atWork($server, false));
    // The question itself fails, as with a lock or a time limit.
    DB::listen(function (QueryExecuted $query): void {
        str_contains($query->sql, 'exists(select') && str_contains($query->sql, 'factorio_changes') && throw new RuntimeException('tplx test: lock wait');
    });
    is('not answered: whoever writes waits', true, Near::atWork($server, true));
    is('not answered: whoever only reads goes on', false, Near::atWork($server, false));
    is('and it is reported', true, $times('tplx test: lock wait') > 0);
} finally {
    array_map(Schema::dropIfExists(...), $mine);
}
done();
