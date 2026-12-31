<?php

declare(strict_types=1);

namespace Teme\Directory\Tests\Teme;

use PHPUnit\Framework\TestCase;
use Teme\Directory\GitHub\GitHubApi;
use Teme\Directory\Teme\TemeVersions;

final class TemeVersionsTest extends TestCase
{
    private TemeVersions $versions;

    protected function setUp(): void
    {
        $this->versions = TemeVersions::fromTags(['v1.0.0', 'v1.0.3', 'v1.1.0', '1.2.0-beta.1', 'v1.2.0', 'v1.2.1', 'nightly', 'v0.7.0-alpha.1']);
    }

    public function test_works_with_lists_each_minor_series_with_a_release_inside_the_range(): void
    {
        self::assertSame(['1.1', '1.2'], $this->versions->worksWith('^1.1'));
        self::assertSame(['1.0', '1.1', '1.2'], $this->versions->worksWith('>=1.0 <2.0'));
        self::assertSame(['1.0'], $this->versions->worksWith('~1.0.2'));
        self::assertSame(['0.7'], $this->versions->worksWith('^0.7'));
    }

    public function test_a_range_that_matches_nothing_or_cannot_be_read_works_with_nothing(): void
    {
        self::assertSame([], $this->versions->worksWith('^3.0'));
        self::assertSame([], $this->versions->worksWith('not a range'));
        self::assertSame([], $this->versions->worksWith(null));
    }

    public function test_the_versions_to_install_on_are_the_newest_of_each_series_in_range(): void
    {
        self::assertSame(['v1.1.0', 'v1.2.1'], $this->versions->tagsToTest('^1.1'));
        self::assertSame(['v1.0.3'], $this->versions->tagsToTest('1.0.*'));
    }

    public function test_versions_that_share_a_plugin_kit_are_tried_once_besides_the_oldest_and_the_newest(): void
    {
        $kits = [
            'v2.8.0' => '1.30.0', 'v2.8.1' => '1.30.0', 'v2.9.0' => '1.30.0', 'v2.10.0' => '1.30.1',
            'v2.11.0' => '1.31.0', 'v2.12.0' => '1.31.0', 'v2.12.3' => '1.31.2',
            'v2.13.0' => '1.32.0', 'v2.14.0' => '1.32.0',
        ];
        $versions = TemeVersions::fromTags(array_keys($kits), static fn (string $tag): string => $kits[$tag]);

        self::assertSame(['v2.8.1', 'v2.10.0', 'v2.12.3', 'v2.14.0'], $versions->tagsToTest('^2.8'));
        self::assertSame(['2.8', '2.9', '2.10', '2.11', '2.12', '2.13', '2.14'], $versions->worksWith('^2.8'));
        // The oldest and the newest are there once each, also when they are the same or share a kit.
        self::assertSame(['v2.14.0'], $versions->tagsToTest('^2.14'));
        self::assertSame(['v2.13.0', 'v2.14.0'], $versions->tagsToTest('^2.13'));
    }

    public function test_a_teme_without_a_kit_version_is_tried_once_a_series(): void
    {
        $kits = ['v2.0.0' => '1.24.0', 'v2.1.0' => '1.24.0', 'v2.2.0' => null, 'v2.3.0' => null, 'v2.4.0' => '1.25.0'];
        $versions = TemeVersions::fromTags(['v1.8.0', 'v1.8.2', 'v1.9.0', ...array_keys($kits)], static fn (string $tag): ?string => $kits[$tag]);

        self::assertSame(['v1.8.2', 'v1.9.0', 'v2.1.0', 'v2.2.0', 'v2.3.0', 'v2.4.0'], $versions->tagsToTest('>=1.8'));
    }

    public function test_a_range_is_met_by_the_teme_version_or_by_its_plugin_kit(): void
    {
        $kits = ['v1.24.7' => '1.24.0', 'v2.0.0' => '1.24.0', 'v2.1.0' => '1.25.0', 'v2.2.0' => null];
        $asked = [];
        $versions = TemeVersions::fromTags(array_keys($kits), static function (string $tag) use ($kits, &$asked): ?string {
            $asked[] = $tag;

            return $kits[$tag];
        });

        self::assertSame(['2.1'], $versions->worksWith('^1.25'));
        self::assertSame(['v2.1.0'], $versions->tagsToTest('^1.25'));
        self::assertSame(['1.24', '2.0', '2.1'], $versions->worksWith('^1.16'));
        self::assertSame(['2.1', '2.2'], $versions->worksWith('^2.1'));
        self::assertSame([], $versions->worksWith('^3.0'));

        // Before 2.0.0 Teme compares its own version only.
        self::assertSame(['v2.0.0', 'v2.1.0', 'v2.2.0'], $asked);
    }

    public function test_a_range_the_last_teme_2_met_is_met_by_every_later_teme(): void
    {
        $versions = TemeVersions::fromTags(['v2.3.0', 'v2.4.0', 'v2.14.1', 'v3.0.0-beta.1', 'v3.0.0', 'v4.9.11']);

        self::assertSame(['2.4', '2.14', '3.0', '4.9'], $versions->worksWith('^2.4'));
        self::assertSame(['v2.4.0', 'v2.14.1', 'v3.0.0', 'v4.9.11'], $versions->tagsToTest('^2.4'));
        // One that stops before the last Teme 2, or starts after it, says only what it says.
        self::assertSame(['2.4'], $versions->worksWith('~2.4.0'));
        self::assertSame(['2.3', '2.4'], $versions->worksWith('>=2.3 <2.14'));
        self::assertSame(['3.0'], $versions->worksWith('^3.0'));
        self::assertSame(['4.9'], $versions->worksWith('^4.1'));
    }

    public function test_kit_2_is_told_from_teme_2_by_what_composer_asks_for(): void
    {
        $kits = ['v2.4.0' => '1.25.0', 'v4.12.5' => '1.42.0', 'v5.0.0-rc.2' => '2.0.0', 'v5.0.0' => '2.0.0', 'v5.1.0' => '2.1.0'];
        $versions = TemeVersions::fromTags(array_keys($kits), static fn (string $tag): string => $kits[$tag]);

        self::assertSame(['5.0', '5.1'], $versions->worksWith('^2.0', '^2.0'));
        self::assertSame(['v5.0.0', 'v5.1.0'], $versions->tagsToTest('^2.0', '^2.0'));
        self::assertSame(['5.1'], $versions->worksWith('^2.1', '^2.1'));
        // One built on kit 1 that names Teme 2 keeps every Teme it had.
        self::assertSame(['2.4', '4.12', '5.0', '5.1'], $versions->worksWith('^2.4', '^1.25'));
        // Without Composer's word the range is all there is.
        self::assertSame(['2.4', '4.12', '5.0', '5.1'], $versions->worksWith('^2.0'));
    }

    public function test_what_is_built_on_kit_1_works_on_the_teme_whose_kit_is_2(): void
    {
        $kits = ['v4.11.0' => '1.40.0', 'v4.12.5' => '1.42.0', 'v5.0.0' => '2.0.0', 'v5.1.0' => '2.1.0'];
        $versions = TemeVersions::fromTags(array_keys($kits), static fn (string $tag): string => $kits[$tag]);

        self::assertSame(['4.12', '5.0', '5.1'], $versions->worksWith('^1.41', '^1.41'));
        self::assertSame(['v4.12.5', 'v5.0.0', 'v5.1.0'], $versions->tagsToTest('^1.41', '^1.41'));
        self::assertSame([], $versions->worksWith('^1.99', '^1.99'));
    }

    public function test_the_kit_version_is_read_from_temes_composer_file(): void
    {
        self::assertSame('1.25.0', GitHubApi::kitVersion('{"repositories": [{"type": "path", "url": "packages/other"}, {"type": "path", "options": {"versions": {"teme/contracts": "1.25.0"}}}]}'));
        self::assertNull(GitHubApi::kitVersion('{"repositories": [{"type": "path"}]}'));
        self::assertNull(GitHubApi::kitVersion(''));
    }
}
