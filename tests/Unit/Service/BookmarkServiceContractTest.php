<?php

declare(strict_types=1);

namespace OCA\AudioCheck\Tests\Unit\Service;

use OCA\AudioCheck\Exception\ValidationException;
use OCA\AudioCheck\Service\BookmarkService;
use PHPUnit\Framework\TestCase;
use ReflectionClass;

/**
 * BE-15 structural contract + pure-logic coverage for the parts of
 * BookmarkService that do not need a DB handle.
 */
final class BookmarkServiceContractTest extends TestCase
{
	private static function source(): string
	{
		$source = file_get_contents(dirname(__DIR__, 3) . '/lib/Service/BookmarkService.php');
		self::assertIsString($source);
		return $source;
	}

	// ── pure helpers (executed, not scanned) ─────────────────────────────

	public function testNormalizeFingerprintAcceptsSha256Hex(): void
	{
		$fp = str_repeat('a', 64);
		self::assertSame($fp, BookmarkService::normalizeFingerprint($fp));
		self::assertSame($fp, BookmarkService::normalizeFingerprint(strtoupper($fp)));
		self::assertSame($fp, BookmarkService::normalizeFingerprint('  ' . $fp . ' '));
	}

	public function testNormalizeFingerprintRejectsBadShapes(): void
	{
		foreach (['', 'abc', str_repeat('g', 64), str_repeat('a', 63), str_repeat('a', 65), 'not a fingerprint at all'] as $bad) {
			try {
				BookmarkService::normalizeFingerprint($bad);
				self::fail('Expected ValidationException for fingerprint: ' . $bad);
			} catch (ValidationException $e) {
				self::assertArrayHasKey('fingerprint', $e->getFields() ?? []);
			}
		}
	}

	public function testNormalizeNoteTrimsAndNulls(): void
	{
		self::assertNull(BookmarkService::normalizeNote(null));
		self::assertNull(BookmarkService::normalizeNote(''));
		self::assertNull(BookmarkService::normalizeNote("   \n\t  "));
		self::assertSame('hello', BookmarkService::normalizeNote('  hello  '));
		// Line breaks / emoji are stored as text (UX-03 failure mode).
		self::assertSame("line1\nline2 🎧", BookmarkService::normalizeNote("line1\nline2 🎧"));
	}

	public function testNormalizeNoteBoundary(): void
	{
		$ok = str_repeat('x', BookmarkService::NOTE_MAX_LENGTH);
		self::assertSame($ok, BookmarkService::normalizeNote($ok));

		$tooLong = str_repeat('x', BookmarkService::NOTE_MAX_LENGTH + 1);
		try {
			BookmarkService::normalizeNote($tooLong);
			self::fail('Expected ValidationException for over-cap note');
		} catch (ValidationException $e) {
			self::assertArrayHasKey('note', $e->getFields() ?? []);
		}

		// Multi-byte chars count as chars, not bytes (utf8mb4 varchar(1000)).
		$mb = str_repeat('ä', BookmarkService::NOTE_MAX_LENGTH);
		self::assertSame($mb, BookmarkService::normalizeNote($mb));
		$mbTooLong = str_repeat('ä', BookmarkService::NOTE_MAX_LENGTH + 1);
		try {
			BookmarkService::normalizeNote($mbTooLong);
			self::fail('Expected ValidationException for over-cap multibyte note');
		} catch (ValidationException) {
			$this->addToAssertionCount(1);
		}
	}

	public function testClampPositionMs(): void
	{
		self::assertSame(0, BookmarkService::clampPositionMs(-5, null));
		self::assertSame(0, BookmarkService::clampPositionMs(-5, 1000));
		self::assertSame(500, BookmarkService::clampPositionMs(500, 1000));
		self::assertSame(1000, BookmarkService::clampPositionMs(1500, 1000));
		self::assertSame(1500, BookmarkService::clampPositionMs(1500, null));
		self::assertSame(1500, BookmarkService::clampPositionMs(1500, 0));
	}

	// ── structural contract ──────────────────────────────────────────────

	public function testPublicApiSurface(): void
	{
		$ref = new ReflectionClass(BookmarkService::class);
		foreach (['listBookmarks', 'createBookmark', 'updateBookmark', 'deleteBookmark', 'purgeFile', 'purgeUser', 'repairInvalidIdentities'] as $method) {
			self::assertTrue($ref->hasMethod($method), 'BookmarkService::' . $method . ' must exist');
			self::assertTrue($ref->getMethod($method)->isPublic(), $method . ' must be public');
		}
		self::assertSame(1000, BookmarkService::NOTE_MAX_LENGTH);
		self::assertSame(10000, BookmarkService::MAX_PER_USER);
		self::assertSame(1000, BookmarkService::MERGE_WINDOW_MS);
	}

	public function testOwnershipCollapsesToNotFound(): void
	{
		// update + delete go through findValidRow → NotFoundException for
		// missing/foreign/tombstoned/orphaned ids — the uniform-404 boundary.
		$source = self::source();
		self::assertMatchesRegularExpression('/function findValidRow/', $source);
		self::assertGreaterThanOrEqual(
			4,
			substr_count($source, 'throw new NotFoundException'),
			'missing/foreign/tombstoned/invalid-identity/orphaned must all raise NotFoundException',
		);
	}

	public function testExactlyOneIdentityEnforced(): void
	{
		$source = self::source();
		// create path XOR check + read-path skip + repair query orX.
		self::assertStringContainsString('($fileId === null) === ($fingerprint === null)', $source);
		self::assertStringContainsString('isNotNull(\'file_id\')', $source);
		self::assertStringContainsString('isNotNull(\'fingerprint\')', $source);
	}

	public function testUniqueViolationIdempotencyHandled(): void
	{
		$source = self::source();
		self::assertStringContainsString('REASON_UNIQUE_CONSTRAINT_VIOLATION', $source);
		self::assertStringContainsString('findByClientUuid', $source);
	}

	public function testNoteNeverHtmlEscapedServerSide(): void
	{
		// TH-03: API returns raw text; renderers escape. No output encoding
		// may be applied inside the service.
		$source = self::source();
		foreach (['htmlspecialchars', 'htmlentities', 'strip_tags', 'OC_Util::sanitizeHTML', 'purify'] as $escaper) {
			self::assertStringNotContainsString($escaper, $source, "service must not mutate note content via $escaper");
		}
	}

	public function testNoteAndFingerprintNeverLogged(): void
	{
		// IN-01 privacy: notes/fingerprints never reach the log.
		$source = self::source();
		self::assertDoesNotMatchRegularExpression('/->(debug|info|warning|error|notice|critical|emergency|alert)\([^)]*(note|fingerprint)/is', $source);
	}

	public function testTraitEndpointsAndRateLimits(): void
	{
		$source = file_get_contents(dirname(__DIR__, 3) . '/lib/Controller/BookmarkApiTrait.php');
		self::assertIsString($source);
		foreach (['listBookmarks', 'createBookmark', 'updateBookmark', 'deleteBookmark'] as $endpoint) {
			self::assertMatchesRegularExpression('/public function ' . $endpoint . '\(/', $source);
		}
		// Every route passes through RateLimitService (BE-10).
		self::assertSame(4, substr_count($source, 'assertAllowed'));
		// Mutations must not opt out of CSRF; the GET may.
		$csrfCount = substr_count($source, '#[NoCSRFRequired]');
		self::assertSame(1, $csrfCount, 'exactly the read route may carry NoCSRFRequired');
	}
}
