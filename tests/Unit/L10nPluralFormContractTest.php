<?php

declare(strict_types=1);

namespace OCA\AudioCheck\Tests\Unit;

use PHPUnit\Framework\TestCase;

/**
 * Gettext metadata feeds PHP n()/translation tooling, while the browser
 * mirror must stay CSP-safe two-argument OC.L10N.register(). The farm gate
 * is the enforcement layer; this local contract fails before regenerating a
 * catalog with a missing or locale-wrong plural rule.
 */
final class L10nPluralFormContractTest extends TestCase
{
	private const PLURALS = [
		'en' => 'nplurals=2; plural=(n != 1);',
		'de' => 'nplurals=2; plural=(n != 1);',
		'da' => 'nplurals=2; plural=(n != 1);',
		'nb' => 'nplurals=2; plural=(n != 1);',
		'es' => 'nplurals=2; plural=(n != 1);',
		'it' => 'nplurals=2; plural=(n != 1);',
		'nl' => 'nplurals=2; plural=(n != 1);',
		'sv' => 'nplurals=2; plural=(n != 1);',
		'fr' => 'nplurals=2; plural=(n > 1);',
		'pt_BR' => 'nplurals=2; plural=(n > 1);',
		'pt' => 'nplurals=2; plural=(n != 1);',
		'pl' => 'nplurals=3; plural=(n==1 ? 0 : n%10>=2 && n%10<=4 && (n%100<10 || n%100>=20) ? 1 : 2);',
		'ru' => 'nplurals=3; plural=(n%10==1 && n%100!=11 ? 0 : n%10>=2 && n%10<=4 && (n%100<10 || n%100>=20) ? 1 : 2);',
		'uk' => 'nplurals=3; plural=(n%10==1 && n%100!=11 ? 0 : n%10>=2 && n%10<=4 && (n%100<10 || n%100>=20) ? 1 : 2);',
		'cs' => 'nplurals=3; plural=(n==1) ? 0 : (n>=2 && n<=4) ? 1 : 2;',
		'sk' => 'nplurals=3; plural=(n==1) ? 0 : (n>=2 && n<=4) ? 1 : 2;',
		'ja' => 'nplurals=1; plural=0;',
		'ko' => 'nplurals=1; plural=1;',
		'zh_CN' => 'nplurals=1; plural=0;',
		'zh_TW' => 'nplurals=1; plural=0;',
		'tr' => 'nplurals=1; plural=0;',
		'ar' => 'nplurals=6; plural=n==0 ? 0 : n==1 ? 1 : n==2 ? 2 : n%100>=3 && n%100<=10 ? 3 : n%100>=11 && n%100<=99 ? 4 : 5;',
	];

	public function testEveryCatalogDeclaresCanonicalPluralForm(): void
	{
		$root = dirname(__DIR__, 2);
		$files = glob($root . '/l10n/*.json') ?: [];
		self::assertNotEmpty($files);
		foreach ($files as $path) {
			$lang = basename($path, '.json');
			self::assertArrayHasKey($lang, self::PLURALS, "no canonical plural rule registered for {$lang}");
			$catalog = json_decode((string)file_get_contents($path), true, 512, JSON_THROW_ON_ERROR);
			self::assertSame(self::PLURALS[$lang], $catalog['pluralForm'] ?? null, "{$lang}.json pluralForm drifted — correct the catalog metadata, then run php scripts/regenerate-l10n-js.php");
		}
	}

	public function testJsMirrorsNeverCarryEvaluablePluralArgument(): void
	{
		$root = dirname(__DIR__, 2);
		$files = glob($root . '/l10n/*.js') ?: [];
		self::assertNotEmpty($files);
		foreach ($files as $path) {
			$src = (string)file_get_contents($path);
			self::assertStringContainsString('OC.L10N.register(', $src, basename($path));
			self::assertStringNotContainsString('nplurals', $src, basename($path) . ' must not carry gettext pluralForm into the CSP-safe JS mirror');
		}
	}
}
