<?php

declare(strict_types=1);

use Pest\Mutate\Support\StreamWrapper;

beforeEach(function (): void {
    $this->directory = sys_get_temp_dir().'/pest-mutate-stream-wrapper-'.uniqid();
    mkdir($this->directory);

    $this->original = $this->directory.'/Original.php';
    $this->override = $this->directory.'/Override.php';
    $this->unreadable = $this->directory.'/unreadable.txt';

    file_put_contents($this->original, '<?php ');
    file_put_contents($this->override, '<?php ');
    file_put_contents($this->unreadable, 'content');
    chmod($this->unreadable, 0000);
});

afterEach(function (): void {
    StreamWrapper::disable();

    chmod($this->unreadable, 0600);
    unlink($this->unreadable);
    unlink($this->original);
    unlink($this->override);
    rmdir($this->directory);
});

it('reports unreadable files as existing while the stream wrapper is active', function (): void {
    StreamWrapper::start($this->original, $this->override);
    clearstatcache();

    expect(file_exists($this->unreadable))->toBeTrue()
        ->and(is_file($this->unreadable))->toBeTrue()
        ->and(filesize($this->unreadable))->toBe(7)
        ->and(is_readable($this->unreadable))->toBeFalse();
})->skip(
    fn (): bool => PHP_OS_FAMILY === 'Windows' || (function_exists('posix_geteuid') && posix_geteuid() === 0),
    'File permissions cannot be restricted on Windows or for the root user.',
);

it('still reports missing files as not existing while the stream wrapper is active', function (): void {
    StreamWrapper::start($this->original, $this->override);
    clearstatcache();

    expect(file_exists($this->directory.'/missing.txt'))->toBeFalse();
});
