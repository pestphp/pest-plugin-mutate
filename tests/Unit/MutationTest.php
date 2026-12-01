<?php

declare(strict_types=1);

use Pest\Mutate\Mutation;

/**
 * An in-memory stream wrapper that records which paths were opened for writing.
 */
final class InMemoryStream
{
    /** @var array<string, string> */
    public static array $files = [];

    /** @var array<int, string> */
    public static array $writes = [];

    public static bool $refuseRename = false;

    public static bool $failWrites = false;

    /** @var resource|null */
    public $context;

    private string $path = '';

    private int $position = 0;

    public function mkdir(string $path): bool
    {
        self::$files[rtrim($path, '/')] = '';

        return true;
    }

    /**
     * @return array<string, int>|false
     */
    public function url_stat(string $path): array|false
    {
        $path = rtrim($path, '/');

        if (! array_key_exists($path, self::$files)) {
            return false;
        }

        return ['mode' => self::$files[$path] === '' ? 0040777 : 0100666, 'size' => strlen(self::$files[$path])];
    }

    public function stream_open(string $path, string $mode): bool
    {
        $this->path = $path;

        if ($mode[0] === 'r') {
            return array_key_exists($path, self::$files);
        }

        self::$writes[] = $path;
        self::$files[$path] = '';

        return true;
    }

    public function stream_write(string $data): int
    {
        if (self::$failWrites) {
            self::$files[$this->path] .= substr($data, 0, 1);

            return 0;
        }

        self::$files[$this->path] .= $data;

        return strlen($data);
    }

    public function stream_read(int $count): string
    {
        $chunk = substr(self::$files[$this->path], $this->position, $count);
        $this->position += strlen($chunk);

        return $chunk;
    }

    public function stream_eof(): bool
    {
        return $this->position >= strlen(self::$files[$this->path]);
    }

    /**
     * @return array<string, int>
     */
    public function stream_stat(): array
    {
        return ['size' => strlen(self::$files[$this->path])];
    }

    public function rename(string $from, string $to): bool
    {
        if (self::$refuseRename) {
            return false;
        }

        self::$files[$to] = self::$files[$from];
        unset(self::$files[$from]);

        return true;
    }

    public function unlink(string $path): bool
    {
        unset(self::$files[$path]);

        return true;
    }
}

beforeEach(function (): void {
    $this->directory = sys_get_temp_dir().DIRECTORY_SEPARATOR.'pest-mutate-'.bin2hex(random_bytes(6));
});

afterEach(function (): void {
    $remove = function (string $path) use (&$remove): void {
        if (is_dir($path)) {
            foreach (scandir($path) ?: [] as $entry) {
                if ($entry !== '.' && $entry !== '..') {
                    $remove($path.DIRECTORY_SEPARATOR.$entry);
                }
            }

            rmdir($path);
        } elseif (file_exists($path)) {
            unlink($path);
        }
    };

    $remove($this->directory);
});

it('writes the modified source and returns its path', function (): void {
    mkdir($this->directory);

    $path = Mutation::writeModifiedSource($this->directory, '<?php echo 1;');

    expect($path)->toStartWith($this->directory)
        ->and(file_get_contents($path))->toBe('<?php echo 1;');
});

it('creates the directory when it is missing', function (): void {
    $directory = $this->directory.DIRECTORY_SEPARATOR.'nested'.DIRECTORY_SEPARATOR.'mutations';

    $path = Mutation::writeModifiedSource($directory, '<?php echo 2;');

    expect($directory)->toBeDirectory()
        ->and(file_get_contents($path))->toBe('<?php echo 2;');
});

it('throws when the directory cannot be created', function (): void {
    file_put_contents($this->directory, 'a regular file where the directory should be');

    Mutation::writeModifiedSource($this->directory, '<?php echo 3;');
})->throws(RuntimeException::class, 'Unable to create the mutations directory');

it('throws when the modified source cannot be written', function (): void {
    mkdir($this->directory);
    mkdir($this->directory.DIRECTORY_SEPARATOR.hash('xxh3', '<?php echo 4;'));

    Mutation::writeModifiedSource($this->directory, '<?php echo 4;');
})->throws(RuntimeException::class, 'Unable to write the modified source');

it('leaves no temporary file behind after a write', function (): void {
    $path = Mutation::writeModifiedSource($this->directory, '<?php echo 5;');

    expect(scandir($this->directory))->toBe(['.', '..', basename($path)]);
});

it('leaves no temporary file behind when the source cannot be moved into place', function (): void {
    mkdir($this->directory);
    mkdir($this->directory.DIRECTORY_SEPARATOR.hash('xxh3', '<?php echo 6;'));

    try {
        Mutation::writeModifiedSource($this->directory, '<?php echo 6;');
    } catch (RuntimeException) {
        // The message is checked by the test above.
    }

    expect(scandir($this->directory))->toBe(['.', '..', hash('xxh3', '<?php echo 6;')]);
});

it('keeps a complete file that is already in place', function (): void {
    $first = Mutation::writeModifiedSource($this->directory, '<?php echo 7;');

    $second = Mutation::writeModifiedSource($this->directory, '<?php echo 7;');

    expect($second)->toBe($first)
        ->and(file_get_contents($second))->toBe('<?php echo 7;')
        ->and(scandir($this->directory))->toBe(['.', '..', basename($first)]);
});

describe('on an in-memory file system', function (): void {
    beforeEach(function (): void {
        InMemoryStream::$files = ['pestmutate://mutations' => ''];
        InMemoryStream::$writes = [];
        InMemoryStream::$refuseRename = false;
        InMemoryStream::$failWrites = false;
        stream_wrapper_register('pestmutate', InMemoryStream::class);
    });

    afterEach(function (): void {
        stream_wrapper_unregister('pestmutate');
    });

    it('never opens the final path for writing', function (): void {
        $source = '<?php echo 9;';

        $path = Mutation::writeModifiedSource('pestmutate://mutations', $source);

        expect(InMemoryStream::$files[$path])->toBe($source)
            ->and(InMemoryStream::$writes)->not->toContain($path)
            ->and(array_keys(InMemoryStream::$files))->toBe(['pestmutate://mutations', $path]);
    });

    it('removes the temporary file when the write fails part way', function (): void {
        InMemoryStream::$failWrites = true;

        expect(fn (): string => Mutation::writeModifiedSource('pestmutate://mutations', '<?php echo 12;'))
            ->toThrow(RuntimeException::class, 'Unable to write the modified source')
            ->and(array_keys(InMemoryStream::$files))->toBe(['pestmutate://mutations']);
    });

    it('accepts a refused rename when a complete file is already in place', function (): void {
        $source = '<?php echo 10;';
        $path = 'pestmutate://mutations'.DIRECTORY_SEPARATOR.hash('xxh3', $source);
        InMemoryStream::$files[$path] = $source;
        InMemoryStream::$refuseRename = true;

        expect(Mutation::writeModifiedSource('pestmutate://mutations', $source))->toBe($path)
            ->and(array_keys(InMemoryStream::$files))->toBe(['pestmutate://mutations', $path]);
    });

    it('throws when a rename is refused and the file in place is not complete', function (): void {
        $source = '<?php echo 11;';
        $path = 'pestmutate://mutations'.DIRECTORY_SEPARATOR.hash('xxh3', $source);
        InMemoryStream::$files[$path] = '<?php';
        InMemoryStream::$refuseRename = true;

        expect(fn (): string => Mutation::writeModifiedSource('pestmutate://mutations', $source))
            ->toThrow(RuntimeException::class, 'Unable to write the modified source')
            ->and(array_keys(InMemoryStream::$files))->toBe(['pestmutate://mutations', $path]);
    });
});

it('replaces a partly written file instead of writing into it', function (): void {
    $source = '<?php echo 8;';
    mkdir($this->directory);
    $path = $this->directory.DIRECTORY_SEPARATOR.hash('xxh3', $source);
    file_put_contents($path, '<?php');

    // A reader that opened the partial file keeps reading the partial file: the new source
    // arrived as a different file, so a reader never sees the file change under it.
    $reader = fopen($path, 'r');

    Mutation::writeModifiedSource($this->directory, $source);

    expect(stream_get_contents($reader))->toBe('<?php')
        ->and(file_get_contents($path))->toBe($source);

    fclose($reader);
})->skip(PHP_OS_FAMILY === 'Windows', 'Windows refuses to replace a file another handle holds open.');
