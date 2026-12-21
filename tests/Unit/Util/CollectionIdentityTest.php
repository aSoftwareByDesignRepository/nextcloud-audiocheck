<?php

declare(strict_types=1);

namespace OCA\AudioCheck\Tests\Unit\Util;

use OCA\AudioCheck\Exception\ValidationException;
use OCA\AudioCheck\Util\CollectionIdentity;
use PHPUnit\Framework\TestCase;

/**
 * The collection key contract (decision 20261220-archive-filter-key-components):
 * base64url of album \0 albumArtist \0 kind, decoded parts drive the archive
 * LEFT JOIN, and malformed keys are rejected — never silently accepted.
 */
final class CollectionIdentityTest extends TestCase
{
	public function testKeyRoundTripsAndIsUrlSafe(): void
	{
		$key = CollectionIdentity::key('Sword of Kaigen', 'M.L. Wang', 'audiobook');
		self::assertMatchesRegularExpression('/^[A-Za-z0-9\-_]+$/', $key, 'base64url alphabet only (no +/=)');
		self::assertSame(
			['album' => 'Sword of Kaigen', 'albumArtist' => 'M.L. Wang', 'kind' => 'audiobook'],
			CollectionIdentity::tryDecodeKey($key),
		);
	}

	public function testKeyIsDeterministicAndInjective(): void
	{
		self::assertSame(
			CollectionIdentity::key('A', 'B', 'music'),
			CollectionIdentity::key('A', 'B', 'music'),
		);
		self::assertNotSame(
			CollectionIdentity::key('A', 'B', 'music'),
			CollectionIdentity::key('A', 'B2', 'music'),
		);
	}

	public function testEmptyAlbumArtistRoundTrips(): void
	{
		$key = CollectionIdentity::key('Book', '', 'audiobook');
		self::assertSame(
			['album' => 'Book', 'albumArtist' => '', 'kind' => 'audiobook'],
			CollectionIdentity::tryDecodeKey($key),
		);
	}

	public function testUtf8AndSpecialCharsRoundTrip(): void
	{
		$album = "Bände ünïcødé — \"quotes\" + slashes / percent %";
		$key = CollectionIdentity::key($album, 'Künstler:in', 'music');
		self::assertMatchesRegularExpression('/^[A-Za-z0-9\-_]+$/', $key);
		self::assertSame($album, CollectionIdentity::tryDecodeKey($key)['album'] ?? null);
	}

	public function testMalformedKeysAreRejected(): void
	{
		foreach (['', '!!!', 'aGk', '####', base64_encode('no-nul-parts'), 'AA=='] as $bad) {
			self::assertNull(CollectionIdentity::tryDecodeKey($bad), "key must be rejected: " . json_encode($bad));
		}
	}

	public function testPaddedVariantDecodesToSameTriple(): void
	{
		$canonical = CollectionIdentity::key('Al', 'Ar', 'music');
		$pad = strlen($canonical) % 4;
		$padded = $canonical . ($pad > 0 ? str_repeat('=', 4 - $pad) : '=');
		// '=' is not in the base64url alphabet the canonical form emits, but a
		// client may send the padded base64 form — decoding must tolerate it.
		self::assertSame('Al', CollectionIdentity::tryDecodeKey($padded)['album'] ?? null);
	}

	public function testNormalizeArchivedFilterDefaultsAndRoster(): void
	{
		self::assertSame(CollectionIdentity::ARCHIVED_EXCLUDE, CollectionIdentity::normalizeArchivedFilter(null));
		self::assertSame(CollectionIdentity::ARCHIVED_EXCLUDE, CollectionIdentity::normalizeArchivedFilter(''));
		foreach ([CollectionIdentity::ARCHIVED_EXCLUDE, CollectionIdentity::ARCHIVED_ONLY, CollectionIdentity::ARCHIVED_INCLUDE] as $mode) {
			self::assertSame($mode, CollectionIdentity::normalizeArchivedFilter($mode));
		}
	}

	public function testNormalizeArchivedFilterRejectsUnknownValues(): void
	{
		foreach (['all', 'hidden', 'EXCLUDE', ' exclude', 1, true, ['only']] as $bad) {
			try {
				CollectionIdentity::normalizeArchivedFilter($bad);
				self::fail('archived=' . json_encode($bad) . ' must be rejected');
			} catch (ValidationException $e) {
				self::assertSame(['archived' => 'invalid_value'], $e->getFields());
			}
		}
	}

	public function testEffectiveSqlAliasesAreParameterizable(): void
	{
		$sql = CollectionIdentity::effectiveAlbumSql('t2', 'm2', 'lib2');
		foreach (['t2.collection_folder', 'm2.album', 'm2.title', 't2.file_name', 'lib2.group_by_folder'] as $needle) {
			self::assertStringContainsString($needle, $sql);
		}
		self::assertStringContainsString('m3.kind', CollectionIdentity::effectiveKindSql('m3', 'lib3'));
		self::assertStringContainsString('lib3.content_kind', CollectionIdentity::effectiveKindSql('m3', 'lib3'));
	}
}
