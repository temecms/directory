<?php

declare(strict_types=1);

namespace Teme\Directory\Index;

use DateInterval;
use DateTimeImmutable;
use InvalidArgumentException;
use Teme\Directory\Json;
use Teme\Directory\Paths;

/**
 * Writes the published site: the index, its signature, the detail files and
 * the Composer repository, replacing the last build's, and images, which are
 * kept for good once published. A file named by its contents stays for two
 * days after the index last named it, so a site that still keeps an older
 * index finds every file that index names.
 */
final class SiteWriter
{
    public const KEPT_FOR = 'P2D';

    /** When each file that the index no longer names was left out of it. */
    public const LEFT_OUT = 'left-out.json';

    public function __construct(private readonly string $site) {}

    /**
     * @param  array<string, string>  $files  A build's files.
     */
    public function write(array $files, string $signature, DateTimeImmutable $now): void
    {
        $this->clearLeftOut($files, $now);
        foreach (['packages', 'composer'] as $folder) {
            foreach ($this->filesUnder($this->site.'/'.$folder) as $old) {
                $path = substr($old, strlen($this->site) + 1);
                if (! isset($files[$path])) {
                    unlink($old);
                }
            }
        }
        foreach ($files as $path => $bytes) {
            $this->put($path, $bytes);
        }
        $this->put('index.json.sig', $signature);
        $this->put('.nojekyll', '');
    }

    /**
     * Removes the files named by their contents that no index has named for two days, and notes those left out now.
     *
     * @param  array<string, string>  $files
     */
    private function clearLeftOut(array $files, DateTimeImmutable $now): void
    {
        $since = Json::decode((string) @file_get_contents($this->site.'/'.self::LEFT_OUT)) ?? [];
        $leftOut = [];
        foreach ($this->filesUnder($this->site.'/'.IndexBuilder::FILES) as $old) {
            $path = substr($old, strlen($this->site) + 1);
            if (isset($files[$path])) {
                continue;
            }
            $at = is_string($since[$path] ?? null) ? $since[$path] : $now->format('Y-m-d\TH:i:s\Z');
            if ((new DateTimeImmutable($at))->add(new DateInterval(self::KEPT_FOR)) <= $now) {
                unlink($old);
            } else {
                $leftOut[$path] = $at;
            }
        }
        ksort($leftOut);
        $this->put(self::LEFT_OUT, Json::encode($leftOut === [] ? new \stdClass : $leftOut));
    }

    /**
     * @param  array<string, string>  $assets  Path, then the image's bytes.
     */
    public function assets(array $assets): void
    {
        foreach ($assets as $path => $bytes) {
            if (! is_file($this->target($path))) {
                $this->put($path, $bytes);
            }
        }
    }

    private function put(string $path, string $bytes): void
    {
        $target = $this->target($path);
        @mkdir(dirname($target), 0777, true);
        file_put_contents($target, $bytes);
    }

    private function target(string $path): string
    {
        $normalized = Paths::normalize($path);
        if ($normalized === null || $normalized !== $path) {
            throw new InvalidArgumentException("{$path} is not a path inside the site.");
        }

        return $this->site.'/'.$normalized;
    }

    /**
     * @return list<string>
     */
    private function filesUnder(string $folder): array
    {
        if (! is_dir($folder)) {
            return [];
        }
        $files = [];
        foreach (new \RecursiveIteratorIterator(new \RecursiveDirectoryIterator($folder, \FilesystemIterator::SKIP_DOTS)) as $file) {
            $files[] = (string) $file;
        }

        return $files;
    }
}
