<?php

declare(strict_types=1);

namespace Dopbase\Tests\Stores;

use Dopbase\Stores\FileStore;
use Dopbase\Tests\Support\TestCase;
use PHPUnit\Framework\Attributes\RequiresOperatingSystemFamily;

final class FileStoreTest extends TestCase
{
    private const UNIX = 'Linux';

    public function testReadsBackWhatItWroteAndReplacesIt(): void
    {
        $store = new FileStore($this->folder() . '/new/nested');
        self::assertNull($store->get('ab12'));
        $store->set('ab12', "\0binary\xff");
        self::assertSame("\0binary\xff", $store->get('ab12'));
        $store->set('ab12', 'second');
        self::assertSame('second', $store->get('ab12'));
    }

    public function testLeavesOnlyTheFinishedFile(): void
    {
        $store = new FileStore($this->folder());
        $store->set('ab12', 'x');
        self::assertSame(['.', '..', 'ab12.bin'], scandir($store->directory));
    }

    public function testRemovesItsTempFileWhenTheWriteFails(): void
    {
        $store = new FileStore($this->folder());
        mkdir("{$store->directory}/ab12.bin");
        self::thrown(\RuntimeException::class, static fn() => $store->set('ab12', 'x'));
        self::assertSame(['.', '..', 'ab12.bin'], scandir($store->directory));
    }

    #[RequiresOperatingSystemFamily(self::UNIX)]
    public function testMakesTheFolderAndFilesOwnerOnly(): void
    {
        $store = new FileStore($this->folder() . '/cache');
        $umask = umask(0);
        try {
            $store->set('ab12', 'x');
        } finally {
            umask($umask);
        }
        self::assertSame(0o700, fileperms($store->directory) & 0o777);
        self::assertSame(0o600, fileperms("{$store->directory}/ab12.bin") & 0o777);
    }

    #[RequiresOperatingSystemFamily(self::UNIX)]
    public function testRefusesAFolderOthersCanWriteTo(): void
    {
        $store = new FileStore($this->folder());
        $store->set('ab12', 'x');
        chmod($store->directory, 0o777);
        foreach ([static fn() => $store->get('ab12'), static fn() => $store->set('ab12', 'y')] as $call) {
            $error = self::thrown(\RuntimeException::class, $call);
            self::assertStringContainsString("others can't write to", $error->getMessage());
        }
    }

    #[RequiresOperatingSystemFamily(self::UNIX)]
    public function testRefusesAFolderThatIsALink(): void
    {
        $target = $this->folder();
        $link = $this->folder() . '/link';
        symlink($target, $link);
        self::thrown(\RuntimeException::class, static fn() => (new FileStore($link))->set('ab12', 'x'));
        self::assertSame(['.', '..'], scandir($target));
    }

    public function testRefusesKeysThatCouldEscapeTheFolder(): void
    {
        $store = new FileStore($this->folder());
        foreach (['../evil', '', "ab\n", 'AB'] as $key) {
            self::thrown(\InvalidArgumentException::class, static fn() => $store->set($key, 'x'));
        }
    }

    public function testKeepsWarningsAwayFromTheAppsErrorHandler(): void
    {
        $store = new FileStore($this->folder());
        mkdir("{$store->directory}/ab12.bin");
        $seen = [];
        set_error_handler(static function (int $level, string $message) use (&$seen): bool {
            $seen[] = $message;

            return true;
        });
        try {
            self::thrown(\RuntimeException::class, static fn() => $store->set('ab12', 'x'));
        } finally {
            restore_error_handler();
        }
        self::assertSame([], $seen);
    }

    public function testDefaultsToDopbaseCacheDirThenAFolderOfItsOwnInTheTempDir(): void
    {
        self::assertMatchesRegularExpression('~/dopbase-\w+$~', str_replace('\\', '/', (new FileStore())->directory));
        self::setEnv('DOPBASE_CACHE_DIR', '/somewhere');
        self::assertSame('/somewhere', (new FileStore())->directory);
    }
}
