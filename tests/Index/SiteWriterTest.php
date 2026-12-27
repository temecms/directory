<?php

declare(strict_types=1);

namespace Teme\Directory\Tests\Index;

use DateTimeImmutable;
use PHPUnit\Framework\TestCase;
use Teme\Directory\Index\IndexBuilder;
use Teme\Directory\Index\SiteWriter;
use Teme\Directory\Tests\Support\Records;

final class SiteWriterTest extends TestCase
{
    private string $site;

    protected function setUp(): void
    {
        $this->site = sys_get_temp_dir().'/directory-site-'.bin2hex(random_bytes(4));
        mkdir($this->site.'/packages/acme', 0777, true);
        mkdir($this->site.'/assets/acme/gone/1.0.0', 0777, true);
        file_put_contents($this->site.'/packages/acme/gone.json', '{}');
        file_put_contents($this->site.'/assets/acme/gone/1.0.0/a.png', 'png');
    }

    public function test_it_writes_the_build_and_the_signature_and_removes_stale_detail_files(): void
    {
        (new SiteWriter($this->site))->write([
            'index.json' => "{}\n",
            'composer/packages.json' => "{}\n",
            'packages/acme/seo-audit.json' => "{}\n",
        ], 'c2lnbmF0dXJl', new DateTimeImmutable('2026-12-27T19:00:00Z'));

        self::assertSame("{}\n", file_get_contents($this->site.'/packages/acme/seo-audit.json'));
        self::assertSame('c2lnbmF0dXJl', file_get_contents($this->site.'/index.json.sig'));
        self::assertFileDoesNotExist($this->site.'/packages/acme/gone.json');
        self::assertFileExists($this->site.'/.nojekyll');
    }

    public function test_a_site_that_keeps_an_older_index_still_finds_every_file_it_names(): void
    {
        $at = static fn (string $time): DateTimeImmutable => new DateTimeImmutable($time);
        $publish = function (string $summary, DateTimeImmutable $now): array {
            $package = Records::package();
            $latest = array_key_last($package['releases']);
            $package['releases'][$latest]['page']['summary'] = $summary;
            $package['releases'][$latest]['composer']['description'] = $summary;
            $build = (new IndexBuilder)->build([$package], 1, $now);
            (new SiteWriter($this->site))->write($build->files, 'c2lnbmF0dXJl', $now);
            $index = json_decode($build->files['index.json'], true);

            return [$index['composer']['path'] => $index['composer']['sha256'], $index['packages'][0]['detail'] => $index['packages'][0]['detail_sha256']];
        };
        $holds = fn (array $named): bool => array_all($named, fn (string $sha256, string $path): bool => is_file("{$this->site}/{$path}") && hash_file('sha256', "{$this->site}/{$path}") === $sha256);

        $kept = $publish('First words.', $at('2026-12-27T19:00:00Z'));
        $new = $publish('Second words.', $at('2026-12-27T19:20:00Z'));

        self::assertSame([], array_intersect_key($kept, $new));
        self::assertTrue($holds($kept));
        self::assertTrue($holds($new));

        // Counted from when it was left out, not from the last publication.
        $publish('Third words.', $at('2026-12-29T19:00:00Z'));
        self::assertTrue($holds($kept));
        self::assertTrue($holds($new));

        $publish('Third words.', $at('2026-12-29T19:20:00Z'));
        self::assertFalse($holds($kept));
        self::assertTrue($holds($new));
    }

    public function test_a_file_named_again_is_no_longer_counted_as_left_out(): void
    {
        $file = 'files/'.hash('sha256', '{}').'.json';
        $write = fn (array $files, string $now) => (new SiteWriter($this->site))->write(['index.json' => '{}'] + $files, 'c2lnbmF0dXJl', new DateTimeImmutable($now));
        $write([$file => '{}'], '2026-12-01T00:00:00Z');
        $write([], '2026-12-02T00:00:00Z');
        $write([$file => '{}'], '2026-12-03T00:00:00Z');
        $write([], '2026-12-10T00:00:00Z');

        self::assertFileExists($this->site.'/'.$file);
    }

    public function test_published_images_are_kept_and_never_rewritten(): void
    {
        $writer = new SiteWriter($this->site);

        $writer->assets(['assets/acme/gone/1.0.0/a.png' => 'other', 'assets/acme/new/1.0.0/b.png' => 'png']);

        self::assertSame('png', file_get_contents($this->site.'/assets/acme/gone/1.0.0/a.png'));
        self::assertSame('png', file_get_contents($this->site.'/assets/acme/new/1.0.0/b.png'));
    }

    public function test_it_refuses_a_path_outside_the_site(): void
    {
        $this->expectException(\InvalidArgumentException::class);

        (new SiteWriter($this->site))->assets(['../escape.png' => 'png']);
    }
}
