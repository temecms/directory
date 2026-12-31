<?php

declare(strict_types=1);

namespace Teme\Directory\Teme;

use Composer\Semver\Constraint\ConstraintInterface;
use Composer\Semver\VersionParser;
use Throwable;

/**
 * Teme's released versions, read from its tags, and which of them a package's
 * Teme range takes in. From 2.0.0 the plugin kit (teme/contracts) has its own
 * version, and Teme accepts a range that either number meets, so both are
 * compared here too. From 3.0.0 Teme also accepts a range that the last Teme 2
 * met, since nothing a package uses changed there (temecms/teme#1410), and from
 * 5.0.0, whose kit is 2, one that the last kit 1 met (temecms/teme#820).
 *
 * A range alone can't tell kit 2 from Teme 2: ^2.0 is either. The version of
 * teme/contracts that a package's composer.json asks for can, and Composer
 * holds a site to it, so where it is given a Teme has to meet both.
 */
final class TemeVersions
{
    /** The first Teme whose plugin kit is numbered on its own. */
    private const string OWN_KIT_SINCE = '2.0.0.0';

    /** The first Teme that accepts what the last Teme 2 did, pre-releases included. */
    private const string KEEPS_TEME_2_SINCE = '3.0.0.0-dev';

    /** The last Teme 2 a range may name, as Teme's own TemeVersion::LAST_NAMED. */
    private const string LAST_TEME_2 = '2.14.99.0';

    /** The first Teme whose kit is 2, which runs what is built on kit 1 too, pre-releases included. */
    private const string KEEPS_KIT_1_SINCE = '5.0.0.0-dev';

    /** The last kit 1, as Teme's own TemeVersion::LAST_KIT_ONE. */
    private const string LAST_KIT_1 = '1.42.99.0';

    /**
     * @param  array<string, string>  $tags  Tag, then its normalised version, oldest first.
     * @param  array<string, string>  $kits  Tag, then its plugin kit's normalised version, for the tags that have their own.
     */
    private function __construct(private readonly array $tags, private readonly array $kits) {}

    /**
     * @param  list<string>  $tags  Teme's Git tags; tags that are not versions are ignored.
     * @param  (callable(string): ?string)|null  $kit  A tag's plugin kit version; asked only of a Teme that numbers it on its own.
     */
    public static function fromTags(array $tags, ?callable $kit = null): self
    {
        $parser = new VersionParser;
        $versions = [];
        foreach ($tags as $tag) {
            try {
                $versions[$tag] = $parser->normalize($tag);
            } catch (Throwable) {
                continue;
            }
        }
        uasort($versions, 'version_compare');

        $kits = [];
        foreach ($versions as $tag => $normalized) {
            if ($kit === null || version_compare($normalized, self::OWN_KIT_SINCE, '<')) {
                continue;
            }
            $version = $kit((string) $tag);
            if ($version !== null) {
                $kits[$tag] = $parser->normalize($version);
            }
        }

        return new self($versions, $kits);
    }

    /**
     * The tags, oldest first.
     *
     * @return list<string>
     */
    public function tags(): array
    {
        return array_keys($this->tags);
    }

    /**
     * Each minor series, such as 1.2, with at least one release inside the range.
     *
     * @param  string|null  $contracts  The teme/contracts range in the package's composer.json, when it has one.
     * @return list<string>
     */
    public function worksWith(?string $range, ?string $contracts = null): array
    {
        return array_values(array_unique(array_map(
            static fn (string $tag): string => self::series($tag),
            $this->matching($range, $contracts),
        )));
    }

    /**
     * The Teme versions a package is installed on to check it: the oldest series
     * inside the range, the newest release, and one release for each minor of the
     * plugin kit in between, since that kit is what a package is built on. A Teme
     * without a kit version of its own is tried once a series.
     *
     * @param  string|null  $contracts  The teme/contracts range in the package's composer.json, when it has one.
     * @return list<string>
     */
    public function tagsToTest(?string $range, ?string $contracts = null): array
    {
        $matching = $this->matching($range, $contracts);
        if ($matching === []) {
            return [];
        }

        $oldest = self::series($matching[0]);
        $chosen = [];
        foreach ($matching as $tag) {
            if (self::series($tag) === $oldest) {
                $chosen['oldest'] = $tag;
            }
            $kit = $this->kits[$tag] ?? null;
            $chosen[$kit === null ? 'teme '.self::series($tag) : 'kit '.self::series($kit)] = $tag;
        }

        return array_values(array_intersect($matching, $chosen));
    }

    /**
     * @return list<string>
     */
    private function matching(?string $range, ?string $contracts): array
    {
        $constraint = $this->constraint($range);
        if ($constraint === null) {
            return [];
        }

        $built = $this->constraint($contracts);
        $parser = new VersionParser;
        $namesTeme2 = $constraint->matches($parser->parseConstraints(self::LAST_TEME_2));
        $matching = [];
        foreach ($this->tags as $tag => $normalized) {
            $met = $constraint->matches($parser->parseConstraints($normalized))
                || ($namesTeme2 && version_compare($normalized, self::KEEPS_TEME_2_SINCE, '>='))
                || $this->kitMeets($constraint, (string) $tag, $normalized) === true;
            if ($met && ($built === null || $this->kitMeets($built, (string) $tag, $normalized) !== false)) {
                $matching[] = (string) $tag;
            }
        }

        return $matching;
    }

    /**
     * Whether a Teme's plugin kit is one the constraint takes in. Null when the
     * kit's version isn't known, so nothing can be said.
     */
    private function kitMeets(ConstraintInterface $constraint, string $tag, string $normalized): ?bool
    {
        $kit = $this->kits[$tag] ?? null;
        if ($kit === null) {
            return null;
        }

        $parser = new VersionParser;

        return $constraint->matches($parser->parseConstraints($kit))
            || (version_compare($normalized, self::KEEPS_KIT_1_SINCE, '>=') && $constraint->matches($parser->parseConstraints(self::LAST_KIT_1)));
    }

    private function constraint(?string $range): ?ConstraintInterface
    {
        if ($range === null || trim($range) === '') {
            return null;
        }
        try {
            return (new VersionParser)->parseConstraints($range);
        } catch (Throwable) {
            return null;
        }
    }

    private static function series(string $tag): string
    {
        preg_match('/^v?(\d+)\.(\d+)/', $tag, $match);

        return $match[1].'.'.$match[2];
    }
}
