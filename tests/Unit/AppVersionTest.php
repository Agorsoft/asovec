<?php

use App\Services\AppVersion;
use App\Services\UpdateHistory;

beforeEach(function () {
    $this->dir = sys_get_temp_dir().'/asovec-version-test-'.bin2hex(random_bytes(6));
    mkdir($this->dir, 0700);
});

afterEach(function () {
    foreach (glob($this->dir.'/*') ?: [] as $file) {
        unlink($file);
    }
    rmdir($this->dir);
});

it('reads a version manifest and accepts missing legacy metadata', function () {
    $path = $this->dir.'/version.json';
    expect(AppVersion::read($path))->toBeNull();
    file_put_contents($path, '{"version":"1.3.0"}');
    expect(AppVersion::read($path))->toBe('1.3.0');
});

it('rejects invalid version values', function (mixed $version) {
    $path = $this->dir.'/version.json';
    file_put_contents($path, json_encode(['version' => $version]));
    expect(fn () => AppVersion::read($path))->toThrow(RuntimeException::class);
})->with(['1.3', 'v1.3.0', '01.3.0', '1.3.0-beta', 123, null]);

it('rejects malformed JSON', function () {
    $path = $this->dir.'/version.json';
    file_put_contents($path, '{');
    expect(fn () => AppVersion::read($path))->toThrow(JsonException::class);
});

it('updates a history entry without creating a duplicate and orders newest first', function () {
    $history = new UpdateHistory($this->dir);
    $first = ['run_id' => 'first', 'started_at' => '2026-12-03T10:00:00+00:00', 'status' => 'running'];
    $history->save($first);
    $history->save(array_replace($first, ['status' => 'completed']));
    $history->save(['run_id' => 'second', 'started_at' => '2026-12-03T11:00:00+00:00', 'status' => 'failed']);
    file_put_contents($this->dir.'/bad.json', '{');
    expect(array_column($history->recent(), 'status'))->toBe(['failed', 'completed']);
    expect($history->recent(1))->toHaveCount(1);
    expect(fn () => $history->save(['run_id' => '../outside']))->toThrow(RuntimeException::class);
});
